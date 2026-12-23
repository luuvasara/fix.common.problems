<?php
require PLUGIN."/include/helpers.php";
require PLUGIN."/include/tests.php";

# runs a check on each of these Unraid versions, and claims what each run reports
function onVersions($check,$versions,...$expected) {
  foreach ( $versions as $version ) {
    foreach ( ["errors","warnings","otherWarnings"] as $list ) unset($GLOBALS[$list]);
    $GLOBALS['unRaidVersion'] = $version;
    $check();
    try { reports(...$expected); } catch (Exception $e) { throw new Exception("on $version: ".$e->getMessage()); }
  }
}
function installed(...$plugins) { foreach ( $plugins as $plugin ) Server::plugin("$plugin.plg"); }

# ---- flashSyslog ----

test("flashSyslog: the syslog is mirrored to the flash drive",function() {
  $before = "\$ModLoad imuxsock # provides support for local system logging\r\n#\$UDPServerRun 514\r\n";
  flashSyslog();
  Server::file("/boot/config/rsyslog.conf",$before."*.debug ?syslog\r\n");
  flashSyslog();
  reportsNothing();
  Server::file("/boot/config/rsyslog.conf",$before."\$template flash,\"/boot/logs/syslog\"\r\n*.debug ?flash\r\n");
  flashSyslog();
  reports("warning: Syslog mirrored to flash");
});

# ---- staleScrubBalanceSchedules ----

define("DYNAMIX","/boot/config/plugins/dynamix");
# a schedule file as the pages of the webgui write it
function schedule($file,$script,$target,$more="") {
  Server::file(DYNAMIX."/$file.cron","# Generated schedule:\n0 0 * * 0 /usr/local/emhttp/plugins/dynamix/scripts/$script start $target &> /dev/null\n$more\n");
}
function arrayState($state="STARTED") { Server::ini("/var/local/emhttp/var.ini",["mdState"=>$state]); }

test("staleScrubBalanceSchedules: the device is there with the right file system",function() {
  arrayState();
  Server::disks(["disk1"=>["fsType"=>"luks:btrfs"],"disk2"=>["fsType"=>"zfs"],"cache"=>["type"=>"Cache","fsType"=>"btrfs"],"tank"=>["type"=>"Cache","fsType"=>"luks:zfs"]]);
  schedule("scrub_disk1","btrfs_scrub","/mnt/disk1");
  schedule("scrub_disk2","zfs_scrub","disk2");
  schedule("balance_cache","btrfs_balance","/mnt/cache"," -dusage=50");
  schedule("scrub_tank","zfs_scrub","tank");
  staleScrubBalanceSchedules();
  reportsNothing();
});

test("staleScrubBalanceSchedules: the pool is gone, with one warning for both of its files",function() {
  arrayState();
  Server::disks(["disk1"=>[]]);
  schedule("scrub_fast","btrfs_scrub","/mnt/fast");
  schedule("balance_fast","btrfs_balance","/mnt/fast");
  staleScrubBalanceSchedules();
  reports("warning: Scrub / balance schedule for fast no longer matches a device");
  $text = html_entity_decode(suggestion("fast"),ENT_QUOTES);
  contains("the scrub and balance schedule in",$text);
  contains("the pool fast no longer exists",$text);
  contains("rm -f '".DYNAMIX."/scrub_fast.cron' '".DYNAMIX."/balance_fast.cron' && /usr/local/sbin/update_cron",$text);
});

test("staleScrubBalanceSchedules: the target counts, not the name of the file",function() {
  arrayState();
  Server::disks(["fast"=>["type"=>"Cache","fsType"=>"btrfs"]]);
  schedule("scrub_old","btrfs_scrub","/mnt/fast");
  schedule("scrub_fast","btrfs_scrub","/mnt/old");
  staleScrubBalanceSchedules();
  reports("warning: Scrub / balance schedule for old no longer matches");
  contains("scrub_fast.cron",suggestion("for old"));
});

test("staleScrubBalanceSchedules: the device has another file system now",function() {
  arrayState();
  Server::disks(["disk1"=>["fsType"=>"luks:xfs"],"fast"=>["type"=>"Cache","fsType"=>"btrfs"]]);
  schedule("scrub_disk1","btrfs_scrub","/mnt/disk1");
  schedule("scrub_fast","zfs_scrub","fast");
  staleScrubBalanceSchedules();
  reports("warning: schedule for disk1 no longer","warning: schedule for fast no longer");
  contains("disk1 is formatted xfs now, not btrfs",suggestion("disk1"));
  contains("the pool fast is formatted btrfs now, not zfs",suggestion("fast"));
});

test("staleScrubBalanceSchedules: a file system that is not known yet",function() {
  arrayState("STOPPED");
  Server::disks(["disk1"=>["fsType"=>"auto"],"disk2"=>["fsType"=>""]]);
  schedule("scrub_disk1","btrfs_scrub","/mnt/disk1");
  schedule("scrub_disk2","zfs_scrub","disk2");
  staleScrubBalanceSchedules();
  reportsNothing();
});

test("staleScrubBalanceSchedules: an array disk that is not assigned counts only while the array is started",function() {
  Server::disks(["disk1"=>[],"disk3"=>["status"=>"DISK_NP","fsType"=>""]]);
  schedule("scrub_disk3","btrfs_scrub","/mnt/disk3");
  arrayState("STOPPED");
  staleScrubBalanceSchedules();
  reportsNothing();
  arrayState();
  staleScrubBalanceSchedules();
  reports("warning: Scrub / balance schedule for disk3 no longer matches a device");
  contains("disk3 is not assigned to the array any more",suggestion("disk3"));
});

test("staleScrubBalanceSchedules: a pool that only its settings file knows",function() {
  arrayState("STOPPED");
  Server::disks(["disk1"=>[]]);
  Server::ini("/boot/config/pools/fast.cfg",["diskFsType"=>"luks:btrfs"]);
  Server::ini("/boot/config/pools/tank.cfg",["diskFsType"=>"zfs"]);
  schedule("scrub_fast","btrfs_scrub","/mnt/fast");
  schedule("scrub_tank","btrfs_scrub","/mnt/tank");
  staleScrubBalanceSchedules();
  reports("warning: schedule for tank no longer");
  contains("the pool tank is formatted zfs now, not btrfs",suggestion("tank"));
});

test("staleScrubBalanceSchedules: still mounted with the right file system",function() {
  arrayState();
  Server::disks(["disk1"=>[]]);
  Server::file("/proc/mounts","rootfs / rootfs rw 0 0\n/dev/sdx1 /mnt/extra btrfs rw,noatime 0 0\nbackup/data /mnt/backup/data zfs rw 0 0\n/dev/sdy1 /mnt/other xfs rw 0 0\n");
  schedule("scrub_extra","btrfs_scrub","/mnt/extra");
  schedule("scrub_backup","zfs_scrub","backup");
  schedule("scrub_other","btrfs_scrub","/mnt/other");
  staleScrubBalanceSchedules();
  reports("warning: schedule for other no longer");
});

test("staleScrubBalanceSchedules: a file with another job, or a path that is no device, is left alone",function() {
  arrayState();
  Server::disks(["disk1"=>[]]);
  schedule("scrub_gone","btrfs_scrub","/mnt/gone","0 1 * * * /boot/my-script.sh");
  schedule("scrub_folder","btrfs_scrub","/mnt/gone/folder");
  schedule("scrub_option","zfs_scrub","-s");
  Server::file(DYNAMIX."/scrub_empty.cron","# Generated schedule:\n\n");
  staleScrubBalanceSchedules();
  reportsNothing();
});

test("staleScrubBalanceSchedules: the file system of disks.ini counts before the one of the pool's settings, unless it is auto",function() {
  arrayState("STOPPED");
  Server::disks(["fast"=>["type"=>"Cache","fsType"=>"btrfs"],"tank"=>["type"=>"Cache","fsType"=>"auto"]]);
  foreach ( ["fast","tank"] as $pool ) {
    Server::ini("/boot/config/pools/$pool.cfg",["diskFsType"=>"zfs"]);
    schedule("scrub_$pool","btrfs_scrub","/mnt/$pool");
  }
  staleScrubBalanceSchedules();
  reports("warning: schedule for tank no longer");
});
test("staleScrubBalanceSchedules: only array disks and pools can have a schedule",function() {
  arrayState();
  Server::disks(["disk1"=>[],"parity"=>["type"=>"Parity","fsType"=>""]]);
  schedule("scrub_parity","btrfs_scrub","/mnt/parity");
  staleScrubBalanceSchedules();
  reports("warning: schedule for parity no longer");
});
test("staleScrubBalanceSchedules: nothing to compare with",function() {
  schedule("scrub_gone","btrfs_scrub","/mnt/gone");
  staleScrubBalanceSchedules();
  reportsNothing();
});

# ---- plugins that belong together, versions of Unraid ----

test("unassignedDevicesPlus: only one of the two is installed",function() {
  unassignedDevicesPlus();
  installed("unassigned.devices","unassigned.devices-plus");
  unassignedDevicesPlus();
  reportsNothing();
  unlink("/var/log/plugins/unassigned.devices-plus.plg");
  unassignedDevicesPlus();
  reports("other: Unassigned Devices Plus not installed");
});

test("unassignedDevicesPlus: Plus without Unassigned Devices",function() {
  installed("unassigned.devices-plus");
  unassignedDevicesPlus();
  reports("other: Unassigned Devices Plus installed");
});

test("sysdream: versions with the vulnerability",function() {
  onVersions("sysdream",["6.5.3","6.8.1","7.2.0"]);
  onVersions("sysdream",["6.6.0","6.7.2","6.8.0-rc1","6.8.0"],"error: Vulnerable Unraid Version");
  installed("sysdream");
  onVersions("sysdream",["6.6.0","6.7.2"]);
  onVersions("sysdream",["6.8.0"],"error: Vulnerable Unraid Version");
});

test("dockerUpdatePatch: 6.11.0 up to 6.11.5 without the patch",function() {
  onVersions("dockerUpdatePatch",["6.10.3","6.12.0"]);
  onVersions("dockerUpdatePatch",["6.11.0","6.11.5"],"warning: Docker Update Patch not installed");
  installed("docker.patch");
  onVersions("dockerUpdatePatch",["6.11.0","6.11.5"]);
});

test("legacyMyServers: before 6.10.0",function() {
  onVersions("legacyMyServers",["6.9.2"]);
  installed("dynamix.unraid.net");
  onVersions("legacyMyServers",["6.10.0","7.2.0"]);
  onVersions("legacyMyServers",["6.9.2"],"error: MyServers installed on Legacy OS");
});

test("dockerPatch6812: only on 6.12.8 without the patch",function() {
  onVersions("dockerPatch6812",["6.12.6","6.12.9","7.2.0"]);
  onVersions("dockerPatch6812",["6.12.8"],"warning: Docker Patch Not Installed");
  installed("docker.patch2");
  onVersions("dockerPatch6812",["6.12.8"]);
});

test("unraidPatchInstalled: 6.10.0 up to 6.12.15",function() {
  onVersions("unraidPatchInstalled",["6.9.2","6.12.16","7.0.0"]);
  onVersions("unraidPatchInstalled",["6.10.0","6.12.15"],"error: Unraid Patch Plugin not installed");
  installed("unraid.patch");
  onVersions("unraidPatchInstalled",["6.12.15"],"error: Unraid Patch Not Accepted");
  Server::file("/boot/config/plugins/unraid.patch/accepted");
  onVersions("unraidPatchInstalled",["6.12.15"]);
});

# ---- caNotifications ----

test("caNotifications: switched off in the settings of Community Applications",function() {
  Server::ini("/boot/config/plugins/community.applications/community.applications.cfg",["notifications"=>"no"]);
  caNotifications();
  reportsNothing();
  installed("community.applications");
  caNotifications();
  reports("other: Background notifications not enabled");
});

test("caNotifications: switched on",function() {
  Server::ini("/boot/config/plugins/community.applications/community.applications.cfg",["notifications"=>"yes"]);
  installed("community.applications");
  caNotifications();
  reportsNothing();
});

# current versions of Community Applications have no setting "notifications", so PHP reports an undefined array key at every scan
knownBug("caNotifications: Community Applications without that setting",'Undefined array key "notifications"',function() {
  Server::ini("/usr/local/emhttp/plugins/community.applications/default.cfg",["updateCheck"=>"yes","dev"=>"no"]);
  installed("community.applications");
  caNotifications();
  reportsNothing();
});

# ---- legacyVFIO, syslinuxRoot, oldStyleSSDTrim ----

test("legacyVFIO: devices that are held back in syslinux.cfg",function() {
  Server::file("/proc/cmdline","BOOT_IMAGE=/bzimage initrd=/bzroot iommu=pt\n");
  onVersions("legacyVFIO",["7.2.0"]);
  foreach ( ["vfio-pci.ids=8086:1533,10de:1c82","xen-pciback.hide=(03:00.0)"] as $option ) {
    Server::file("/proc/cmdline","BOOT_IMAGE=/bzimage $option initrd=/bzroot\n");
    onVersions("legacyVFIO",["6.8.3","6.9.0-rc1"]);
    onVersions("legacyVFIO",["6.9.0-rc2","7.2.0"],"warning: Legacy PCI Stubbing found");
  }
});

test("syslinuxRoot: a root parameter",function() {
  syslinuxRoot();
  $syslinux = "default menu.c32\nlabel Unraid OS\n  menu default\n  kernel /bzimage\n  append %sinitrd=/bzroot\nlabel Unraid OS GUI Mode\n  kernel /bzimage\n  append initrd=/bzroot,/bzroot-gui\n";
  Server::file("/boot/syslinux/syslinux.cfg",sprintf($syslinux,""));
  syslinuxRoot();
  reportsNothing();
  Server::file("/boot/syslinux/syslinux.cfg",sprintf($syslinux,"root=/dev/ram0 "));
  syslinuxRoot();
  reports("error: root kernel parameter in syslinux.cfg");
});

function trimSchedule($command) { Server::file(DYNAMIX."/ssd-trim.cron","# Generated TRIM schedule:\n0 3 * * 0 $command\n\n"); }

test("oldStyleSSDTrim: a schedule of the old plugin",function() {
  $script = "/usr/local/emhttp/plugins/dynamix/scripts/ssd_trim";
  Server::file($script);
  onVersions("oldStyleSSDTrim",["7.2.0"]);
  trimSchedule("$script cron|logger &> /dev/null");
  onVersions("oldStyleSSDTrim",["7.2.0"]);
  trimSchedule("/sbin/fstrim -a -v | logger &> /dev/null");
  onVersions("oldStyleSSDTrim",["6.11.5"]);
  onVersions("oldStyleSSDTrim",["6.12.0","7.2.0"],"error: Old version of SSD Trim Schedule");
  unlink($script);
  onVersions("oldStyleSSDTrim",["7.2.0"]);
});

test("oldStyleSSDTrim: a line that is switched off",function() {
  Server::file("/usr/local/emhttp/plugins/dynamix/scripts/ssd_trim");
  Server::file(DYNAMIX."/ssd-trim.cron"," # 0 3 * * 0 /sbin/fstrim -a -v\n");
  oldStyleSSDTrim();
  reportsNothing();
});

# ---- extraPackages (scan.php does not run it), authorizedKeysInGo, xmrig, rootPassword, reservedUserName ----

test("extraPackages: packages in /boot/extra",function() {
  extraPackages();
  Server::file("/boot/extra/readme.txt");
  extraPackages();
  reportsNothing();
  Server::file("/boot/extra/tool-1.0-x86_64-1.txz");
  extraPackages();
  reports("warning: Extra Packages Found");
});

function go($lines="") { Server::file("/boot/config/go","#!/bin/bash\n# Start the Management Utility\n/usr/local/sbin/emhttp\n$lines"); }

test("authorizedKeysInGo: keys that the go file sets up",function() {
  go(" # cp /boot/config/ssh/authorized_keys /root/.ssh/\n");
  onVersions("authorizedKeysInGo",["7.2.0"]);
  go("mkdir -p /root/.ssh\ncp /boot/config/ssh/authorized_keys /root/.ssh/\nchmod 600 /root/.ssh/authorized_keys\n");
  onVersions("authorizedKeysInGo",["6.8.3"]);
  onVersions("authorizedKeysInGo",["6.9.0","7.2.0"],"warning: Setting up of authorized keys possibly found in go file");
});

test("xmrig: nothing found",function() {
  go();
  xmrig();
  reportsNothing();
});

test("xmrig: started by the go file",function() {
  go("/boot/config/XMRig -c /boot/config/pool.json &\n");
  xmrig();
  reports("warning: Possible mining software being installed in go file");
});

test("xmrig: running",function() {
  go();
  Server::command("grep -i xmrig",["root     12345 99.0  1.2 2400000 200000 ?  Sl   10:00 500:00 /tmp/xmrig -o pool.example.com:3333"]);
  xmrig();
  reports("warning: Possible mining software running");
  ok(ran("/tmp/xmrig -o pool.example.com:3333"),"the process is in the syslog");
});

test("rootPassword: no password",function() {
  Server::command("passwd --status root",["root P 09/21/2026 0 99999 7 -1"]);
  rootPassword();
  reportsNothing();
  Server::command("passwd --status root",["root NP 09/21/2026 0 99999 7 -1"]);
  rootPassword();
  reports("error: No root password set");
});

test("reservedUserName: shares with a reserved name",function() {
  Server::share("media");
  Server::share("disks2");
  onVersions("reservedUserName",["7.2.0"]);
  foreach ( ["disk31","flash","parity2"] as $share ) Server::share($share);
  onVersions("reservedUserName",["6.8.3"]);
  onVersions("reservedUserName",["6.9.0"],"error: Reserved user share disk31","error: Reserved user share flash","error: Reserved user share parity2");
});

# ---- shareSpace69 ----

test("shareSpace69: a share with a space that has to move to a pool, on 6.9.2",function() {
  Server::folder("/mnt/cache");
  $prefer = ["shareUseCache"=>"prefer","shareCachePool"=>"cache"];
  Server::share("my files",$prefer);
  Server::share("media",$prefer);
  Server::share("other files",["shareUseCache"=>"yes","shareCachePool"=>"cache"]);
  Server::share("old files",["shareUseCache"=>"prefer","shareCachePool"=>"gone"]);
  Server::share("no settings",null);
  onVersions("shareSpace69",["6.9.1","6.10.0"]);
  onVersions("shareSpace69",["6.9.2"],"warning: Share my files set to prefer a cache pool, but will not move");
});

# ---- unknownPluginInstalled ----

# an installed plugin that comes from $url
function pluginFrom($file,$url) {
  foreach ( ["/var/log/plugins","/boot/config/plugins"] as $folder ) Server::plugin($file,["pluginURL"=>$url],$folder);
  Server::command("plugin pluginURL '/var/log/plugins/$file'",[$url]);
}
define("RAW","https://raw.githubusercontent.com/owner");

test("unknownPluginInstalled: a plugin that the feed does not have",function() {
  Server::feed([["Name"=>"App","Repository"=>"owner/app"],["Name"=>"Known","Plugin"=>"true","PluginURL"=>RAW."/known/main/known.plg"]]);
  pluginFrom("known.plg",RAW."/known/main/known.plg");
  pluginFrom("mine.plg",RAW."/mine/main/mine.plg");
  unknownPluginInstalled();
  reports("warning: The plugin mine.plg is not known to Community Applications");
});

test("unknownPluginInstalled: other ways to write the address",function() {
  Server::feed([["Plugin"=>"true","PluginURL"=>RAW."/Known/main/known.plg"],["Plugin"=>"true","PluginURL"=>["x",RAW."/two/main/two.plg"]]]);
  pluginFrom("known.plg",RAW."/known/main/known.plg");
  pluginFrom("two.plg","https://ca.example.com/cdn/".RAW."/two/main/two.plg");
  unknownPluginInstalled();
  reportsNothing();
});

test("unknownPluginInstalled: what comes with Unraid, and plugins that are not on the flash drive",function() {
  Server::feed([["Plugin"=>"true","PluginURL"=>RAW."/known/main/known.plg"]]);
  foreach ( ["fix.common.problems","dynamix","unRAIDServer","community.applications"] as $name ) pluginFrom("$name.plg",RAW."/x/$name.plg");
  installed("memory.only");
  unknownPluginInstalled();
  reportsNothing();
});

test("unknownPluginInstalled: not for a developer",function() {
  Server::feed([["Plugin"=>"true","PluginURL"=>RAW."/known/main/known.plg"]]);
  pluginFrom("mine.plg",RAW."/mine/main/mine.plg");
  $GLOBALS['developerMode'] = true;
  unknownPluginInstalled();
  reportsNothing();
});

test("unknownPluginInstalled: the feed could not be downloaded",function() {
  unknownPluginInstalled();
  reports("other: Could not perform unknown plugins installed checks");
  Server::$phpErrors = [];    # the known bug below
});

# without a feed the list is empty and has no "applist"
knownBug("unknownPluginInstalled: no PHP warning without the feed",'Undefined array key "applist"',function() {
  unknownPluginInstalled();
  reports("other: Could not perform unknown plugins installed checks");
});

# ---- nocowMismatch ----

function cowShare($name,$cow,$flags="---------------C------") {
  Server::share($name,$cow === null ? [] : ["shareCOW"=>$cow],["fast"]);
  Server::command("lsattr -d '/mnt/fast/$name'",["$flags /mnt/fast/$name"]);
}
function btrfsPool($pool=[]) { Server::disks(["disk1"=>[],"fast"=>$pool + ["type"=>"Cache","fsType"=>"btrfs","color"=>"green-on","spundown"=>"0"]]); }

test("nocowMismatch: a folder with the attribute in a Copy-on-Write share",function() {
  btrfsPool();
  cowShare("photos","auto");
  cowShare("isos",null);
  cowShare("domains","no");
  cowShare("media","auto","----------------------");
  nocowMismatch();
  reports("warning: Share photos is set to use Copy-on-Write","warning: Share isos is set to use Copy-on-Write");
  contains("find '/mnt/fast/photos' -xdev -type d -exec chattr -C {} +",html_entity_decode(suggestion("photos"),ENT_QUOTES));
});

test("nocowMismatch: shares.ini goes before the settings file",function() {
  btrfsPool();
  cowShare("one","auto");
  cowShare("two","no");
  Server::ini("/var/local/emhttp/shares.ini",["one"=>["name"=>"one","cow"=>"no"],"two"=>["name"=>"two","cow"=>"auto"]]);
  nocowMismatch();
  reports("warning: Share two is set to use Copy-on-Write");
});

test("nocowMismatch: only btrfs devices that are in order",function() {
  foreach ( [["fsType"=>"zfs"],["fsType"=>"xfs"],["status"=>"DISK_NP"]] as $pool ) {
    Server::$commands = $GLOBALS['shareList'] = [];
    btrfsPool($pool);
    cowShare("photos","auto");
    nocowMismatch();
  }
  reportsNothing();
  btrfsPool(["fsType"=>"luks:btrfs"]);
  nocowMismatch();
  reports("warning: Share photos is set to use Copy-on-Write");
});

test("nocowMismatch: a disk that is spun down is left asleep, unless the settings allow it",function() {
  cowShare("photos","auto");
  foreach ( [["color"=>"green-blink"],["spundown"=>"1"]] as $asleep ) { btrfsPool($asleep); nocowMismatch(); }
  reportsNothing();
  ok( ! ran("lsattr"),"the disk is not read");
  $GLOBALS['fixSettings']['disableSpinUp'] = "false";
  nocowMismatch();
  reports("warning: Share photos is set to use Copy-on-Write");
});

test("nocowMismatch: the attribute cannot be read, a hidden folder, and before 6.10.0",function() {
  btrfsPool();
  cowShare(".Trash-99","auto");
  nocowMismatch();
  cowShare("photos","auto");
  $GLOBALS['unRaidVersion'] = "6.9.2";
  nocowMismatch();
  $GLOBALS['unRaidVersion'] = "6.10.0";
  Server::command("lsattr -d '/mnt/fast/photos'",["---------------C------ /mnt/fast/photos"],1);
  nocowMismatch();
  reportsNothing();
});

# ---- corruptFlash ----

define("GARBAGE","\x01\x7f(\"=[{\xff\n)&^\x02");

test("corruptFlash: settings files that can be read",function() {
  go();
  Server::ini("/boot/config/ident.cfg",["NAME"=>"Tower"]);
  Server::ini("/boot/config/shares/media.cfg",["shareComment"=>""]);
  Server::file("/boot/config/docker.cfg","");
  Server::json("/boot/config/tool.cfg",["on"=>true]);
  Server::file("/boot/config/network-rules.cfg",GARBAGE);
  Server::file("/boot/config/smb-extra.conf",GARBAGE);
  Server::file("/boot/config/Pro.key",str_repeat("k",256));
  corruptFlash();
  reportsNothing();
});

test("corruptFlash: settings files that cannot be read",function() {
  go();
  $files = ["/boot/config/disk.cfg","/boot/config/shares/media.cfg","/boot/config/plugins/dynamix/monitor.ini"];
  foreach ( $files as $file ) Server::file($file,GARBAGE);
  corruptFlash();
  reports(...array_map(function($file) { return "error: $file corrupted"; },$files));
});

test("corruptFlash: a rootkit in the go file",function() {
  go("/lib64/ld-linux-x86-64.so.2 /boot/config/unraider\n");
  corruptFlash();
  reports("error: Possible rootkit or malware detected");
});

# the check looks for /boot/config.key, and the key files are /boot/config/*.key
knownBug("corruptFlash: a key file that is too large",'with "key"',function() {
  forEachCase(["go","key"],function($file) {
    go($file == "go" ? "/lib64/ld-linux-x86-64.so.2 /boot/config/unraider\n" : "");
    if ( $file == "key" ) Server::file("/boot/config/Pro.key",str_repeat("k",5000));
    corruptFlash();
    reports("error: Possible rootkit or malware detected");
  });
});

# ---- checkServerDate ----

test("checkServerDate: the clock is more than 30 days behind the version of the plugin",function() {
  checkServerDate();
  foreach ( ["2026.01.01","2026.09.21a","2026.10.21"] as $version ) {
    Server::plugin("fix.common.problems.plg",["version"=>$version]);
    checkServerDate();
  }
  reportsNothing();
  Server::plugin("fix.common.problems.plg",["version"=>"2026.10.22a"]);
  checkServerDate();
  reports("error: Date And Time Incorrect");
});

# ---- amdResetReason ----

# a syslog with the line of the kernel; the grep of the check runs on it with the real tools
function resetReason($status,$file="syslog",$before="") {
  $line = $status === null ? "" : "Sep 21 14:10:02 Tower kernel: {$before}x86/amd: Previous system reset reason [$status]: text of the kernel\n";
  Server::file("/var/log/$file","Sep 21 14:10:01 Tower kernel: Linux version 6.18.1-Unraid\n{$line}Sep 21 14:10:03 Tower kernel: smp: Brought up 1 node, 16 CPUs\n");
  Server::command("Previous system reset reason",function($command) use ($file) {
    $path = "/var/log/$file";
    if ( strpos($command,"'$path'") === false ) return [[],0];
    return Server::shell($command);
  });
}
define("FAULT","warning: AMD processor reports that the last reset before this boot was caused by a fault");

test("amdResetReason: no such line, or no syslog",function() {
  amdResetReason();
  resetReason(null);
  amdResetReason();
  reportsNothing();
});

test("amdResetReason: a fault, with the advice for it",function() {
  $faults = ["0x00000001"=>["the thermal trip pin was tripped","processor cooler"],"0x00000200"=>["internal thermal limit","processor cooler"],
    "0x00800000"=>["an internal processor shutdown event occurred","update the BIOS"],"0x01000000"=>["failed-boot timer expired","A timer reset the system"],
    "0x02000000"=>["the hardware watchdog timer expired","A timer reset the system"],"0x08000800"=>["data fabric sync flood event","update the BIOS"],
    "0x20000000"=>["failed the warm reset handshake","update the BIOS"],"0x40000000"=>["a parity error occurred","update the BIOS"],
    "0x80000000"=>["a software sync flood event occurred","update the BIOS"]];
  $advices = ["processor cooler","update the BIOS","A timer reset the system"];
  foreach ( $faults as $status => [$fault,$advice] ) {
    unset($GLOBALS['warnings']);
    resetReason($status);
    amdResetReason();
    reports(FAULT);
    $text = suggestion("AMD processor");
    contains($fault,$text);
    contains("(reset status $status)",$text);
    foreach ( $advices as $one ) $one === $advice ? contains($one,$text,$status) : lacks($one,$text,$status);
  }
});

test("amdResetReason: two faults at once",function() {
  resetReason("0x0a000000");
  amdResetReason();
  contains("<b>the hardware watchdog timer expired</b>; <b>an uncorrected error caused a data fabric sync flood event</b>",suggestion("AMD processor"));
});

test("amdResetReason: a reset that someone asked for, also next to a fault",function() {
  foreach ( [1,2,4,16,17,18,19,20,21,22,26] as $bit ) {
    foreach ( [0,1 << 27] as $fault ) { resetReason(sprintf("0x%08x",(1 << $bit) | $fault)); amdResetReason(); }
  }
  reportsNothing();
});

test("amdResetReason: no bit, an unknown bit, and a register that could not be read",function() {
  foreach ( ["0x00000000","0x00000800","0xffffffff"] as $status ) { resetReason($status); amdResetReason(); }
  reportsNothing();
});

test("amdResetReason: the line is in an older syslog file, with the time of the kernel",function() {
  resetReason("0x08000800","syslog.1","[    0.482913] ");
  Server::file("/var/log/syslog","Sep 21 15:00:00 Tower crond[1200]: exit status 0\n");
  Server::folder("/var/log/syslog.d");
  amdResetReason();
  reports(FAULT);
});

test("amdResetReason: only files of the syslog are read",function() {
  resetReason("0x08000800","docker.log");
  amdResetReason();
  reportsNothing();
});
