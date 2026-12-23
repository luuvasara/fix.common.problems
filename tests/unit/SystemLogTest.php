<?php
# Checks that read the system log, the memory and the hardware
require PLUGIN."/include/helpers.php";
require PLUGIN."/include/tests.php";

# lines of a syslog file, each with the time and the host name in front
function logLines($lines,$file="syslog",$stamp="Sep 21 10:00:00") {
  Server::file("/var/log/$file",implode("",array_map(function($line) use ($stamp) { return "$stamp Tower $line\n"; },(array)$lines)));
}

# ---- outOfMemory ----

const OOM = "kernel: Out of memory: Killed process 21907 (java) total-vm:9412340kB, anon-rss:7340032kB, file-rss:0kB, shmem-rss:0kB, UID:99 pgtables:15200kB oom_score_adj:0";

test("outOfMemory: nothing in the log",function() {
  logLines("kernel: Memory: 16276012K/16663552K available");
  outOfMemory();
  reportsNothing();
});
test("outOfMemory: the kernel killed a process",function() {
  logLines(["kernel: java invoked oom-killer: gfp_mask=0x140cca(GFP_HIGHUSER_MOVABLE|__GFP_COMP), order=0, oom_score_adj=0",OOM,"emhttpd: spinning down /dev/sdb"]);
  outOfMemory();
  reports("error: Out Of Memory errors detected on your server");
  contains("acknowledgeOOM(",suggestion("Out Of Memory"));
});
test("outOfMemory: not after it was acknowledged",function() {
  logLines(OOM);
  Server::file("/tmp/fix.common.problems/OOMFlag");
  outOfMemory();
  reportsNothing();
});
# the search for "out of memory" also finds "Memory cgroup out of memory"
knownBug("outOfMemory: a container that reaches its own memory limit is not a server without memory",'did not expect ["error: Out Of Memory',function() {
  logLines("kernel: Memory cgroup out of memory: Killed process 4711 (node) total-vm:1412340kB, anon-rss:520032kB, file-rss:0kB, shmem-rss:0kB, UID:99 pgtables:2200kB oom_score_adj:0");
  outOfMemory();
  reportsNothing();
});

# ---- mceCheck ----

const MCE = "kernel: mce: [Hardware Error]: Machine check events logged";

test("mceCheck: no hardware errors in the log",function() {
  logLines("kernel: mce: CPU0: Thermal monitoring enabled (TM1)");
  mceCheck();
  reportsNothing();
});
test("mceCheck: without mcelog it is suggested to install it",function() {
  logLines(MCE);
  mceCheck();
  reports("error: Machine Check Events detected on your server");
  contains("acknowledgeMCE(",suggestion("Machine Check"));
  contains("should install mcelog",suggestion("Machine Check"));
  ok(! ran("mcelog >"),"mcelog was started");
});
test("mceCheck: what mcelog prints goes to the log",function() {
  logLines(MCE);
  Server::file("/usr/sbin/mcelog");
  Server::command("~^mcelog > ~",function($command) {
    preg_match('~> (\S+)~',$command,$m);
    Server::file($m[1],"Hardware event. This is not a software error.\nMCE 0\nCPU 2 BANK 8\n");
    return [[],0];
  });
  mceCheck();
  reports("error: Machine Check Events detected on your server");
  lacks("should install mcelog",suggestion("Machine Check"));
  ok(ran("logger -- 'CPU 2 BANK 8'"),"the output of mcelog was not logged");
});
test("mceCheck: not after it was acknowledged",function() {
  logLines(MCE);
  Server::file("/tmp/fix.common.problems/mceFlag");
  mceCheck();
  reportsNothing();
});
test("mceCheck: a failed DIMM lookup of the EDAC driver is no hardware error",function() {
  logLines([MCE,"mcelog: failed to prefill DIMM database from DMI data"]);
  mceCheck();
  reportsNothing();
});

# ---- checkForHack ----

function failedLogins($count,$text="Failed password for root from 203.0.113.9 port 50222 ssh2") { return array_fill(0,$count,"sshd[4242]: $text"); }

test("checkForHack: no failed logins",function() {
  logLines("sshd[4242]: Accepted password for root from 192.168.1.20 port 50222 ssh2");
  checkForHack();
  reportsNothing();
});
test("checkForHack: fewer than the allowed number a day",function() {
  logLines(failedLogins(9));
  checkForHack();
  reportsNothing();
});
test("checkForHack: exactly the allowed number a day is allowed",function() {
  logLines(failedLogins(10));
  checkForHack();
  reportsNothing();
});
test("checkForHack: more than the allowed number a day",function() {
  logLines(failedLogins(11));
  checkForHack();
  reports("error: Possible Hack Attempt on Sep 21");
});
test("checkForHack: tells the number of failed logins",function() {
  logLines(failedLogins(25));
  checkForHack();
  contains("<b>25</b> invalid login attempts",suggestion("Hack Attempt"));
});
test("checkForHack: the user can allow more",function() {
  $GLOBALS['fixSettings']['hacksPerDay'] = 50;
  logLines(failedLogins(40));
  checkForHack();
  reportsNothing();
});
test("checkForHack: each day counts for itself",function() {
  logLines(failedLogins(8),"syslog.1","Sep  9 23:50:00");
  logLines(failedLogins(8),"syslog","Sep 10 00:10:00");
  checkForHack();
  reportsNothing();
});
test("checkForHack: one day over two log files, ssh and telnet together",function() {
  logLines(failedLogins(8),"syslog.1","Sep  9 10:00:00");
  logLines(array_fill(0,8,"login[812]: invalid password for 'root' on '/dev/pts/0' from '192.168.1.66'"),"syslog","Sep  9 20:00:00");
  checkForHack();
  reports("error: Possible Hack Attempt on Sep 9");
});
test("checkForHack: two bad days are two errors",function() {
  logLines(failedLogins(20),"syslog.1","Aug 31 10:00:00");
  logLines(failedLogins(20),"syslog","Sep  1 10:00:00");
  checkForHack();
  reports("error: on Aug 31","error: on Sep 1");
});
test("checkForHack: other log files are not read",function() {
  logLines(failedLogins(30),"docker.log");
  logLines("kernel: ok");
  checkForHack();
  reportsNothing();
});
test("checkForHack: the title shows no HTML code on the page",function() {
  logLines(failedLogins(30));
  checkForHack();
  lacks("&lt;font",safeHTML($GLOBALS['errors'][0]['error'],false,false));
});

# ---- macvlan ----

const TRACE = "kernel: Modules linked in: xt_nat veth macvlan xt_conntrack nf_conntrack_netlink br_netfilter xfs md_mod igc";

test("macvlan: a call trace with macvlan, on 6.12.0 and older",function() {
  logLines(["kernel: WARNING: CPU: 3 PID: 0 at net/netfilter/nf_conntrack_core.c:1210",TRACE]);
  foreach ( ["6.12.1","7.2.0"] as $GLOBALS['unRaidVersion'] ) macvlan();
  reportsNothing();
  $GLOBALS['unRaidVersion'] = "6.12.0";
  macvlan();
  reports("error: macvlan call traces found");
});
test("macvlan: call traces without macvlan, and macvlan without a call trace",function() {
  $GLOBALS['unRaidVersion'] = "6.11.5";
  logLines([str_replace("macvlan","ipvlan",TRACE),"kernel: eth0: entered promiscuous mode for macvlan"]);
  macvlan();
  reportsNothing();
});
test("macvlan: several call traces are one error",function() {
  $GLOBALS['unRaidVersion'] = "6.11.5";
  logLines([TRACE,TRACE,TRACE]);
  macvlan();
  reports("error: macvlan call traces found");
});

# ---- nobodyCared (scan.php does not run it) ----

const NOBODY = 'kernel: irq 16: nobody cared (try booting with the "irqpoll" option)';

test("nobodyCared: names the interrupt and logs those in use",function() {
  logLines(["kernel: ok",NOBODY]);
  Server::file("/proc/interrupts","           CPU0       CPU1\n 16:     100000          0  IR-IO-APIC   16-fasteoi   ehci_hcd:usb1\n");
  nobodyCared();
  reports("warning: irq 16: nobody cared found on your server");
  ok(ran("16-fasteoi   ehci_hcd:usb1"),"the interrupts were not logged");
});
test("nobodyCared: nothing in the log",function() {
  logLines("kernel: ahci 0000:00:17.0: irq 128, AHCI 0001.0301");
  nobodyCared();
  reportsNothing();
  ok(! ran("logger"),"something was logged");
});
# the line that the plugin logs for this warning has the same words
knownBug("nobodyCared: the plugin's own line in the log is not counted",'did not expect ["warning: irq 16',function() {
  logLines([NOBODY,"root: Fix Common Problems: Warning: irq 16: nobody cared found on your server"]);
  Server::file("/proc/interrupts","           CPU0\n");
  nobodyCared();
  reports("warning: irq 16: nobody cared found on your server");
});

# ---- aspmNotDisabled ----

function aspmLine($driver,$address) { return "kernel: $driver $address: can't disable ASPM; OS doesn't have ASPM control"; }
function pciDevice($address,$aspm) {
  Server::folder("/sys/bus/pci/devices/$address");
  Server::command("lspci -D -vv -s '$address'",["$address Ethernet controller: Intel Corporation Ethernet Controller I225-V (rev 03)",
    "\tCapabilities: [a0] Express (v2) Endpoint, IntMsgNum 0","\t\tLnkCap:\tPort #0, Speed 5GT/s, Width x1, ASPM L1, Exit Latency L1 <4us",
    "\t\tLnkCtl:\tASPM $aspm; RCB 64 bytes, LnkDisable- CommClk+"]);
}

test("aspmNotDisabled: a device that has ASPM enabled now",function() {
  logLines(aspmLine("igc","0000:03:00.0"));
  pciDevice("0000:03:00.0","L1 Enabled");
  aspmNotDisabled();
  reports("other: The igc driver could not switch off ASPM for device 0000:03:00.0");
  contains("ASPM L1 is enabled",suggestion("igc"));
  lacks("going down",suggestion("igc"));
});
test("aspmNotDisabled: tells how often the link of that device went down",function() {
  $down = "kernel: igc 0000:03:00.0 eth0: NIC Link is Down";
  logLines([aspmLine("igc","0000:03:00.0"),aspmLine("e1000e","0000:00:1f.6"),$down,"kernel: igc 0000:03:00.0 eth0: NIC Link is Up 1000 Mbps Full Duplex, Flow Control: RX/TX"],"syslog.1");
  logLines([$down,"kernel: e1000e 0000:00:1f.6 eth1: NIC Link is Down","root: igc 0000:03:00.0 eth0: NIC Link is Down"]);
  pciDevice("0000:03:00.0","L0s L1 Enabled");
  pciDevice("0000:00:1f.6","L0s Enabled");
  aspmNotDisabled();
  reports("other: The igc driver","other: The e1000e driver");
  contains("ASPM L0s L1 is enabled",suggestion("igc"));
  contains("<b>2</b> times,",suggestion("igc"));
  contains("<b>1</b> time,",suggestion("e1000e"));
});
test("aspmNotDisabled: ASPM is off, the device is gone, or its setting cannot be read",function() {
  logLines([aspmLine("igc","0000:03:00.0"),aspmLine("e1000e","0000:00:1f.6"),aspmLine("ixgbe","0000:05:00.0")]);
  pciDevice("0000:03:00.0","Disabled");
  Server::folder("/sys/bus/pci/devices/0000:00:1f.6");
  Server::command("lspci -D -vv -s '0000:05:00.0'",["\t\tLnkCtl:\tASPM L1 Enabled; RCB 64 bytes"]);
  aspmNotDisabled();
  reportsNothing();
});
test("aspmNotDisabled: not for r8169 or a request of the bus itself",function() {
  logLines([aspmLine("r8169","0000:03:00.0"),aspmLine("pci","0000:04:00.0")]);
  pciDevice("0000:03:00.0","L1 Enabled");
  pciDevice("0000:04:00.0","L1 Enabled");
  aspmNotDisabled();
  reportsNothing();
});
test("aspmNotDisabled: a line that another program wrote does not count",function() {
  logLines(["root: igc 0000:03:00.0: can't disable ASPM; OS doesn't have ASPM control",aspmLine("igc","0000:03:00.0")." or so","root: ".aspmLine("igc","0000:03:00.0")]);
  pciDevice("0000:03:00.0","L1 Enabled");
  aspmNotDisabled();
  reportsNothing();
});

# ---- marvelControllerTest ----

test("marvelControllerTest: only a controller that uses the mvsas driver, and only once",function() {
  $card = function($driver) { return ["02:00.0 RAID bus controller: Marvell Technology Group Ltd. 88SE9485 SAS/SATA 6Gb/s controller (rev c3)","\tSubsystem: Super Micro Computer Inc Device 0500","\tKernel driver in use: $driver","\tKernel modules: mvsas"]; };
  Server::command("lspci -k",$card("vfio-pci"));
  marvelControllerTest();
  reportsNothing();
  Server::command("lspci -k",array_merge($card("mvsas"),$card("mvsas")));
  marvelControllerTest();
  reports("warning: Marvel Hard Drive Controller Installed");
});

# ---- breadTest, logline ----

const BREAD = "kernel: FAT-fs (sda1): Directory bread(block 29440) failed";

test("breadTest: read errors of the flash drive, reported once",function() {
  logLines(BREAD,"syslog.1");
  logLines(["kernel: ok",BREAD,BREAD]);
  breadTest();
  reports("error: Directory Bread Errors found");
});
test("breadTest: no errors, or those of another drive",function() {
  breadTest();
  logLines(["kernel: FAT-fs (sda1): Volume was not properly unmounted.",str_replace("sda1","sdk1",BREAD)]);
  logLines(BREAD,"docker.log");
  breadTest();
  reportsNothing();
});
test("breadTest: not when the flash remount plugin is installed",function() {
  logLines(BREAD);
  Server::plugin("flash.remount.plg",[],"/boot/config/plugins");
  breadTest();
  reportsNothing();
});
test("breadTest: a flash drive that came back with another name",function() {
  Server::disks(["flash"=>["device"=>"sdf","type"=>"Flash","fsType"=>"vfat"]]);
  Server::file("/proc/mounts","rootfs / rootfs rw 0 0\n/dev/sdc1 /boot vfat rw,noatime 0 0\n");
  logLines(BREAD);
  breadTest();
  reportsNothing();
  foreach ( ["sdc1","sdf1"] as $partition ) {
    $GLOBALS['errors'] = [];
    logLines(str_replace("sda1",$partition,BREAD));
    breadTest();
    reports("error: Directory Bread Errors found");
  }
});
test("breadTest: a flash drive that is not sda",function() {
  forEachCase(["sda","sdb"],function($device) {
    Server::disks(["flash"=>["device"=>$device,"type"=>"Flash","fsType"=>"vfat"]]);
    logLines(str_replace("sda1","{$device}1",BREAD));
    breadTest();
    reports("error: Directory Bread Errors found");
  });
});
test("logline: gives the lines of a log file one by one",function() {
  Server::file("/var/log/syslog.1","one\n\ntwo");
  same(["one\n","\n","two"],iterator_to_array(logline("syslog.1")));
});

# ---- lessThan2G ----

function memory($kB) { Server::file("/proc/meminfo",sprintf("MemTotal:       %8d kB\nMemFree:          912344 kB\nMemAvailable:    1012344 kB\n",$kB)); }

test("lessThan2G: a server of 2 GB reports a little less, and is fine",function() {
  foreach ( [1500000,1986512,16276012] as $kB ) { memory($kB); lessThan2G(); }
  reportsNothing();
});
test("lessThan2G: tells how much there is",function() {
  memory(1499999);
  lessThan2G();
  reports("warning: Less than 2GB Memory Installed");
  contains("1499999 kB",suggestion("Less than 2GB"));
});

# ---- atomC2000AVR54 ----

function atom($changes=[]) {
  $is = $changes + ["family"=>"6","model"=>"77","name"=>"Intel(R) Atom(TM) CPU  C2750  @ 2.40GHz","vendor"=>"0x8086","device"=>"0x1f00","revision"=>"0x02"];
  Server::file("/proc/cpuinfo","processor\t: 0\nvendor_id\t: GenuineIntel\ncpu family\t: {$is['family']}\nmodel\t\t: {$is['model']}\nmodel name\t: {$is['name']}\nstepping\t: 8\nmicrocode\t: 0x12d\n\n");
  foreach ( ["vendor","device","revision"] as $file ) Server::file("/sys/bus/pci/devices/0000:00:00.0/$file",$is[$file]."\n");
}

test("atomC2000AVR54: a C2000 of stepping B0",function() {
  atom();
  atomC2000AVR54();
  reports("warning: Intel Atom C2000 processor (C2750) is an early stepping affected by erratum AVR54");
});
test("atomC2000AVR54: the corrected stepping, another processor, or a virtual machine",function() {
  $others = [["revision"=>"0x03"],["family"=>"15"],["model"=>"76"],["model"=>"177"],["name"=>"Intel(R) Atom(TM) CPU  E3845  @ 1.91GHz"],["vendor"=>"0x1022"],["device"=>"0x29c0"]];
  foreach ( $others as $other ) {
    atom($other);
    atomC2000AVR54();
    same([],found()['warning'],json_encode($other));
  }
});
test("atomC2000AVR54: the processor or its host bridge cannot be read",function() {
  atomC2000AVR54();
  atom();
  unlink("/sys/bus/pci/devices/0000:00:00.0/revision");
  atomC2000AVR54();
  reportsNothing();
});

# ---- CPUoverheat ----

const HOT = "kernel: CPU4: Package temperature above threshold, cpu clock throttled (total events = 118)";

test("CPUoverheat: no log, or a normal one",function() {
  CPUoverheat();
  logLines("kernel: CPU4: Package temperature/speed normal");
  logLines(HOT,"docker.log");
  CPUoverheat();
  reportsNothing();
});
test("CPUoverheat: also from a log that was rotated",function() {
  logLines("kernel: ok");
  logLines([HOT,HOT],"syslog.1");
  CPUoverheat();
  reports("warning: CPU Overheating");
});
test("CPUoverheat: is reported once",function() {
  logLines(HOT);
  logLines(HOT,"syslog.1");
  CPUoverheat();
  reports("warning: CPU Overheating");
});

# ---- noCPUscaling (scan.php does not run it) ----

test("noCPUscaling: only without a scaling driver",function() {
  Server::command("cpufreq-info -d",["intel_pstate"]);
  noCPUscaling();
  reportsNothing();
  Server::command("cpufreq-info -d",[""]);
  noCPUscaling();
  reports("other: CPU possibly will not throttle down frequency at idle");
});
