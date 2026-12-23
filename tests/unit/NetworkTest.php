<?php
# ipaddr() of the webgui (Wrappers.php) reads the address from the "ip" command: a string, or an array of IPv4 and IPv6
function ipaddr($ethX='eth0',$prot=4) { return $GLOBALS['addresses'][$ethX] ?? ""; }

require PLUGIN."/include/helpers.php";
require PLUGIN."/include/tests.php";

# One section of network.ini
function nic($settings=[]) {
  return $settings + ["DHCP_KEEPRESOLV"=>"no","DNS_SERVER1"=>"192.168.1.1","DNS_SERVER2"=>"","DHCP6_KEEPRESOLV"=>"no","BONDING"=>"no","BONDNAME"=>"","BONDNICS"=>"",
    "BONDING_MODE"=>"1","BONDING_MIIMON"=>"100","BRIDGING"=>"yes","BRNAME"=>"br0","BRNICS"=>"","BRSTP"=>"0","BRFD"=>"0","DESCRIPTION:0"=>"","PROTOCOL:0"=>"ipv4",
    "USE_DHCP:0"=>"yes","IPADDR:0"=>"","NETMASK:0"=>"","GATEWAY:0"=>"","METRIC:0"=>"","USE_DHCP6:0"=>"","IPADDR6:0"=>"","NETMASK6:0"=>"","MTU"=>"","TYPE"=>"access"];
}
function address($ip,$mask="255.255.255.0") { return ["IPADDR:0"=>$ip,"NETMASK:0"=>$mask]; }

# The interfaces, in network.ini and as the global variables $eth0, $eth1, ... that scan.php makes of it.  They are up, see port()
function port($name,$state="up") { Server::file("/sys/class/net/$name/operstate","$state\n"); }
function nics($nics) {
  foreach ( $nics as $name => &$nic ) if ( ($nic["BRNICS"] ?? "") === "" ) $nic["BRNICS"] = $name;   # a bridge has its own port
  unset($nic);
  for ( $i = 0; $i < 10; $i++ ) unset($GLOBALS["eth$i"]);
  Server::ini("/var/local/emhttp/network.ini",$nics);
  foreach ( $nics as $name => $nic ) { $GLOBALS[$name] = $nic; port($name); }
}

test("getNics: lists the interfaces that are configured",function() {
  nics(["eth0"=>nic(),"eth3"=>nic(),"eth9"=>nic()]);
  same(["eth0","eth3","eth9"],getNics());
  nics([]);
  same([],getNics());
});

test("getNics: a port that is shut down, or a card that is no longer there",function() {
  nics(["eth0"=>nic(),"eth1"=>nic(),"eth2"=>nic(),"eth3"=>nic(),"eth4"=>nic()]);
  port("eth1","down");
  unlink("/sys/class/net/eth2/operstate"); rmdir("/sys/class/net/eth2");
  port("eth3","unknown");
  port("br4","down");
  same(["eth0","eth3"],getNics());
});
test("checkSameNetwork: a port that is shut down keeps its address in the settings",function() {
  nics(["eth0"=>nic(address("192.168.1.10")),"eth1"=>nic(address("192.168.1.11"))]);
  port("eth1","down");
  checkSameNetwork();
  reportsNothing();
  port("eth1");
  checkSameNetwork();
  reports("error: Multiple NICs on the same IPv4 network");
});
test("checkSameNetwork: members of one bond or bridge, whichever has the list",function() {
  foreach ( ["BONDING"=>"BONDNICS","BRIDGING"=>"BRNICS"] as $setting => $list ) foreach ( ["eth0","eth1"] as $owner ) foreach ( ["yes","no"] as $on ) {
    $nics = ["eth0"=>nic(["BRNICS"=>""] + address("192.168.1.10")),"eth1"=>nic(["BRNICS"=>""] + address("192.168.1.11"))];
    $nics[$owner][$setting] = $on;
    $nics[$owner][$list] = "eth0,eth1";
    nics($nics);
    $GLOBALS['errors'] = [];
    checkSameNetwork();
    if ( $on == "yes" ) reportsNothing(); else reports("error: Multiple NICs on the same IPv4 network");   # the list is kept when it is switched off
  }
});

# ---- checkBonding ----

test("checkBonding: 802.3ad is fine when the switch answers",function() {
  nics(["eth0"=>nic(["BONDING"=>"yes","BONDING_MODE"=>"4"])]);
  $bond = function($mac) { Server::file("/proc/net/bonding/bond0","Bonding Mode: IEEE 802.3ad Dynamic link aggregation\n802.3ad info\n\tPartner Mac Address: $mac\n"); };
  $bond("d8:b3:70:12:34:56");
  checkBonding();
  reportsNothing();
  $bond("00:00:00:00:00:00");
  checkBonding();
  reports("warning: Complex bonding mode on eth0");
  $GLOBALS['eth0']['BONDING_MODE'] = "2"; $GLOBALS['warnings'] = [];
  $bond("d8:b3:70:12:34:56");
  checkBonding();
  reports("warning: Complex bonding mode on eth0");
});

test("checkBonding: modes that need no configuration of the switch",function() {
  foreach ( ["1","5","6"] as $mode ) {
    nics(["eth0"=>nic(["BONDING"=>"yes","BONDNAME"=>"bond0","BONDNICS"=>"eth0,eth1","BONDING_MODE"=>$mode])]);
    checkBonding();
  }
  reportsNothing();
});

test("checkBonding: modes that need a configured switch",function() {
  foreach ( ["eth0"=>"2","eth1"=>"3","eth2"=>"4"] as $name => $mode ) $nics[$name] = nic(["BONDING"=>"yes","BONDING_MODE"=>$mode]);
  nics($nics);
  checkBonding();
  reports("warning: Complex bonding mode on eth0","warning: Complex bonding mode on eth1","warning: Complex bonding mode on eth2");
});

test("checkBonding: balance-rr (mode 0) needs a configured switch",function() {
  forEachCase(["2","0"],function($mode) {
    nics(["eth0"=>nic(["BONDING"=>"yes","BONDING_MODE"=>$mode])]);
    checkBonding();
    reports("warning: Complex bonding mode on eth0");
  });
});

test("checkBonding: the mode does not matter while bonding is off",function() {
  nics(["eth0"=>nic(["BONDING"=>"no","BONDING_MODE"=>"4"])]);
  checkBonding();
  reportsNothing();
});

# ---- getNetwork4, checkSameNetwork ----

test("getNetwork4: the network of an address",function() {
  same("10.0.0.0",getNetwork4(nic(address("10.20.30.40","255.0.0.0"))));
  same("172.20.0.0",getNetwork4(nic(address("172.20.30.40","255.255.0.0"))));
  same("192.168.128.0",getNetwork4(nic(address("192.168.200.7","255.255.128.0"))));
  same("192.168.1.0",getNetwork4(nic(address("192.168.1.50"))));
  same("192.168.1.48",getNetwork4(nic(address("192.168.1.50","255.255.255.240"))));
  same("192.168.1.52",getNetwork4(nic(address("192.168.1.54","255.255.255.252"))));
});

test("getNetwork4: nothing without an address or netmask",function() {
  same(null,getNetwork4(nic()));
  same(null,getNetwork4(nic(["IPADDR:0"=>"192.168.1.50"])));
  same(null,getNetwork4(nic(["NETMASK:0"=>"255.255.255.0"])));
  same(null,getNetwork4([]));
});

# DHCP can give a netmask that the settings page does not offer
test("getNetwork4: a netmask from DHCP that the settings page does not offer",function() {
  same("172.16.0.0",getNetwork4(nic(address("172.20.1.5","255.240.0.0"))));
});

test("checkSameNetwork: two interfaces on one network",function() {
  nics(["eth0"=>nic(address("192.168.1.10")),"eth1"=>nic(address("192.168.1.11"))]);
  checkSameNetwork();
  reports("error: Multiple NICs on the same IPv4 network");
  contains("eth0 and eth1 both have IP addresses on the 192.168.1.0 network",suggestion("Multiple NICs"));
});

test("checkSameNetwork: different networks, and an interface without an address",function() {
  nics(["eth0"=>nic(address("192.168.1.10")),"eth1"=>nic(address("192.168.2.10")),"eth2"=>nic(),"eth3"=>nic()]);
  checkSameNetwork();
  reportsNothing();
});

test("checkSameNetwork: members of one bond may share a network",function() {
  nics(["eth0"=>nic(address("192.168.1.10")),"eth1"=>nic(address("192.168.1.11") + ["BONDING"=>"yes","BONDNICS"=>"eth0,eth1"])]);
  checkSameNetwork();
  reportsNothing();
  nics(["eth0"=>nic(address("192.168.1.10")),"eth1"=>nic(address("192.168.1.11") + ["BONDING"=>"yes","BONDNICS"=>"eth1,eth2"])]);
  checkSameNetwork();
  reports("error: Multiple NICs on the same IPv4 network");
});

# ---- jumboFrames, eth0NoIP ----

test("jumboFrames: only an MTU above 1500",function() {
  nics(["eth0"=>nic(["MTU"=>"1500"]),"eth1"=>nic(["MTU"=>"1501"]),"eth2"=>nic(["MTU"=>"9000"]),"eth3"=>nic(),"eth4"=>nic(["MTU"=>"900"])]);
  jumboFrames();
  reports("warning: Jumbo Frames detected on eth1","warning: Jumbo Frames detected on eth2");
  contains("MTU of 9000",suggestion("eth2"));
});

test("eth0NoIP: eth0 has an IPv4 or an IPv6 address",function() {
  nics(["eth0"=>nic(address("192.168.1.10")),"eth1"=>nic(address("192.168.2.10"))]);
  eth0NoIP();
  nics(["eth0"=>nic(["IPADDR6:0"=>"fd00::10"]),"eth1"=>nic(address("192.168.2.10"))]);
  eth0NoIP();
  reportsNothing();
});

test("eth0NoIP: another interface has the address",function() {
  nics(["eth0"=>nic(),"eth1"=>nic(),"eth2"=>nic(address("192.168.1.10")),"eth3"=>nic(address("192.168.3.10"))]);
  eth0NoIP();
  reports("error: eth0 does not have a valid IP address");
  contains("but eth2 does",suggestion("eth0"));
});

test("eth0NoIP: another interface has only an IPv6 address",function() {
  nics(["eth0"=>nic(),"eth1"=>nic(["IPADDR6:0"=>"fd00::10"])]);
  eth0NoIP();
  reports("error: eth0 does not have a valid IP address");
});

test("eth0NoIP: no interface has an address",function() {
  nics(["eth0"=>nic(),"eth1"=>nic()]);
  eth0NoIP();
  reportsNothing();
});

# ---- testTLD ----

function tower($settings=[],$nics=null) {
  Server::ini("/var/local/emhttp/var.ini",$settings + ["NAME"=>"Tower","LOCAL_TLD"=>"local","USE_SSL"=>"no","mdState"=>"STARTED"]);
  nics($nics ?? ["eth0"=>nic(address("192.168.1.10"))]);
}
# a certificate below /boot/config/ssl/certs, and what openssl prints about it
function certificate($file,$names,$organization="") {
  Server::file("/boot/config/ssl/certs/$file","-----BEGIN CERTIFICATE-----\n");
  $file = preg_quote($file,"~");
  Server::command("~^openssl .*$file~",$names);
  Server::command("~^/usr/bin/openssl .*$file~",["subject=","    organizationName          = $organization","    organizationalUnitName    = Unraid","    commonName                = {$names[0]}"]);
}

test("testTLD: local needs no DNS entry",function() {
  foreach ( ["local","LOCAL"] as $tld ) { tower(["LOCAL_TLD"=>$tld]); testTLD(); }
  reportsNothing();
});

test("testTLD: blank",function() {
  tower(["LOCAL_TLD"=>""]);
  testTLD();
  reports("warning: Blank TLD");
});

test("testTLD: characters and length",function() {
  $title = "warning: Invalid characters in TLD";
  tower(["LOCAL_TLD"=>"a"]);                testTLD(); reports($title);
  tower(["LOCAL_TLD"=>str_repeat("a",64)]); testTLD(); reports($title,$title);
  tower(["LOCAL_TLD"=>"my_home"]);          testTLD(); reports($title,$title,$title);
});

test("testTLD: every part of a longer name is checked",function() {
  $long = str_repeat(str_repeat("a",49).".",5);   # 250 characters
  foreach ( ["a.b","home.my_domain.com","home..com",".home","my home.com","home.".str_repeat("a",64).".com","{$long}com"] as $tld ) {
    $GLOBALS['warnings'] = [];
    tower(["LOCAL_TLD"=>$tld]);
    testTLD();
    reports("warning: Invalid characters in TLD");
  }
});
test("testTLD: the shortest and the longest name, one with a hyphen, and longer ones",function() {
  foreach ( ["io",str_repeat("a",63),"My-Home2.example.com","a.example.com","a.b.c.example.com","example.com."] as $tld ) {
    tower(["LOCAL_TLD"=>$tld]);
    Server::$dns["Tower.$tld"] = ["192.168.1.10"];
    testTLD();
  }
  reportsNothing();
});

test("testTLD: the DNS has no entry for the server",function() {
  tower(["LOCAL_TLD"=>"home.example.com"]);
  testTLD();
  reports("warning: Missing DNS entry for host");
  contains("Using DNS server 192.168.1.1, Unraid is unable to resolve 'Tower.home.example.com'",suggestion("Missing DNS"));
  contains("points to 192.168.1.10",suggestion("Missing DNS"));
});

test("testTLD: the DNS gives another address",function() {
  tower(["LOCAL_TLD"=>"home"]);
  Server::$dns["Tower.home"] = ["192.168.1.99"];
  testTLD();
  reports("warning: Wrong DNS entry for host");
  contains("resolves to 192.168.1.99",suggestion("Wrong DNS"));
});

test("testTLD: no DNS check while eth0 has no address",function() {
  tower(["LOCAL_TLD"=>"home"],["eth0"=>nic()]);
  testTLD();
  reportsNothing();
});

test("testTLD: a name with several addresses, in any order",function() {
  tower(["LOCAL_TLD"=>"lan"]);
  foreach ( [["192.168.1.10","192.168.2.10"],["192.168.2.10","192.168.1.10"]] as $answer ) { Server::$dns = ["Tower.lan"=>$answer]; testTLD(); }
  reportsNothing();
  Server::$dns = ["Tower.lan"=>["192.168.2.10","192.168.3.10"]];
  testTLD();
  reports("warning: Wrong DNS entry for host");
});
test("testTLD: nothing before 6.9.0",function() {
  tower(["LOCAL_TLD"=>""]);
  $GLOBALS['unRaidVersion'] = "6.8.3";
  testTLD();
  reportsNothing();
  $GLOBALS['unRaidVersion'] = "6.9.0";
  testTLD();
  reports("warning: Blank TLD");
});

test("testTLD: an unused certificate matters only before 6.10 and with SSL off",function() {
  certificate("certificate_bundle.pem",["*.0123abcd.myunraid.net"]);
  tower();
  testTLD();
  $GLOBALS['unRaidVersion'] = "6.9.2";
  tower(["USE_SSL"=>"auto"]);
  testTLD();
  reportsNothing();
  tower();
  testTLD();
  reports("warning: Unused Certificate");
});

test("testTLD: a certificate for the name of the server",function() {
  foreach ( [["tower.LOCAL"],["example.com","Tower.local"],["*.local"]] as $names ) {
    tower();
    certificate("Tower_unraid_bundle.pem",$names);
    testTLD();
  }
  reportsNothing();
});

test("testTLD: a certificate for another name",function() {
  tower();
  certificate("Tower_unraid_bundle.pem",["nas.example.com"]);
  testTLD();
  reports("warning: Invalid Certificate 1");
  contains("Your Tower_unraid_bundle.pem certificate is not valid for your system's hostname 'Tower.local'",suggestion("Invalid Certificate 1"));
});

test("testTLD: a self-signed certificate of Unraid is not judged",function() {
  tower();
  certificate("Tower_unraid_bundle.pem",["OldName.local"],"Self-signed");
  testTLD();
  reportsNothing();
});

test("testTLD: certificate_bundle.pem is only for myunraid.net",function() {
  tower();
  certificate("certificate_bundle.pem",["www.example.com"]);
  testTLD();
  reports("warning: Invalid Certificate 2");
  contains("should be renamed to 'Tower_unraid_bundle.pem'",suggestion("Invalid Certificate 2"));
});

test("testTLD: an unraid.net certificate is out of date",function() {
  tower();
  certificate("certificate_bundle.pem",["0123456789abcdef.unraid.net"]);
  testTLD();
  reports("warning: Legacy certificate detected");
});

# ---- testDockerOptsIp ----

function dockerOptions($options,$addresses) {
  Server::ini("/boot/config/docker.cfg",["DOCKER_ENABLED"=>"yes","DOCKER_OPTS"=>$options]);
  $GLOBALS['addresses'] = $addresses;
  foreach ( $addresses as $name => $address ) Server::folder("/sys/class/net/$name");
}

test("testDockerOptsIp: no options, or options without --ip",function() {
  testDockerOptsIp();
  dockerOptions("",["eth0"=>"192.168.1.10"]);
  testDockerOptsIp();
  dockerOptions("--storage-driver=btrfs",["eth0"=>"192.168.1.10"]);
  testDockerOptsIp();
  reportsNothing();
});

test("testDockerOptsIp: the address of the server",function() {
  dockerOptions("--storage-driver=btrfs --ip=192.168.1.10",["eth0"=>"192.168.1.10"]);
  testDockerOptsIp();
  dockerOptions("--ip=192.168.1.10",["eth0"=>["192.168.1.10","fd00::10"]]);
  testDockerOptsIp();
  reportsNothing();
});

test("testDockerOptsIp: an old address",function() {
  dockerOptions("--ip=192.168.1.5 --log-level=error",["eth0"=>"192.168.1.10"]);
  testDockerOptsIp();
  reports("warning: Docker Opts IP issue");
  contains("references IP 192.168.1.5, it should probably reference 192.168.1.10",suggestion("Docker Opts IP"));
});

# with bridging or bonding on, the address belongs to br0 or bond0, and not to eth0
test("testDockerOptsIp: the address of the server while bridging is on",function() {
  nics(["eth0"=>nic(address("192.168.1.10") + ["BRIDGING"=>"yes"])]);
  dockerOptions("--ip=192.168.1.10",["br0"=>"192.168.1.10"]);
  testDockerOptsIp();
  reportsNothing();
});

test("testDockerOptsIp: an address of another server, also with bridging",function() {
  dockerOptions("--ip=192.168.1.99",["br0"=>"192.168.1.10","eth0"=>""]);
  testDockerOptsIp();
  reports("warning: Docker Opts IP issue");
  contains("192.168.1.10",suggestion("Docker Opts"));
});
test("testDockerOptsIp: the address of another interface of this server",function() {
  dockerOptions("--ip=192.168.2.10",["br0"=>"192.168.1.10"]);
  Server::command("ip -4 -br addr show scope global",["br0              UP             192.168.1.10/24 ","br1              UP             192.168.2.10/24 "]);
  testDockerOptsIp();
  reportsNothing();
  dockerOptions("--ip=192.168.2.1",["br0"=>"192.168.1.10"]);
  testDockerOptsIp();
  reports("warning: Docker Opts IP issue");
});
test("testDockerOptsIp: nothing to compare with",function() {
  dockerOptions("--ip=192.168.1.99",[]);
  testDockerOptsIp();
  reportsNothing();
});

# ---- checkRealtek (scan.php does not run it) ----

function devices($pci,$usb=[]) {
  Server::command("lspci",array_merge(["00:00.0 Host bridge [0600]: Intel Corporation Device [8086:a700] (rev 01)"],$pci));
  Server::command("lsusb",array_merge(["Bus 001 Device 001: ID 1d6b:0002 Linux Foundation 2.0 root hub"],$usb));
}
define("R8125","03:00.0 Ethernet controller [0200]: Realtek Semiconductor Co., Ltd. RTL8125 2.5GbE Controller [10ec:8125] (rev 05)");
define("R8168","04:00.0 Ethernet controller [0200]: Realtek Semiconductor Co., Ltd. RTL8111/8168/8411 PCI Express Gigabit Ethernet Controller [10ec:8168] (rev 15)");
define("R8156","Bus 002 Device 003: ID 0bda:8156 Realtek Semiconductor Corp. USB 10/100/1G/2.5G LAN");

test("checkRealtek: one warning for each driver",function() {
  devices([R8125,str_replace("03:","05:",R8125),R8168],[R8156]);
  checkRealtek();
  reports("warning: Realtek R8125 NIC found","warning: Realtek R8152 USB NIC found","warning: Realtek R8168 NIC found");
});

test("checkRealtek: the driver plugin is installed",function() {
  devices([R8125,R8168],[R8156]);
  foreach ( ["r8125","r8152","r8168"] as $driver ) Server::file("/boot/config/plugins/unraid-$driver.plg");
  checkRealtek();
  reportsNothing();
});

test("checkRealtek: another network card, and a version before 6.12.0",function() {
  devices(["02:00.0 Ethernet controller [0200]: Intel Corporation Ethernet Controller I225-V [8086:15f3] (rev 03)"]);
  checkRealtek();
  devices([R8125]);
  $GLOBALS['unRaidVersion'] = "6.11.5";
  checkRealtek();
  reportsNothing();
  $GLOBALS['unRaidVersion'] = "6.12.0";
  checkRealtek();
  reports("warning: Realtek R8125 NIC found");
});

# ---- macvlanfix ----

test("macvlanfix: only on 6.12.4 up to 6.12.10",function() {
  Server::command("docker network ls --filter driver=macvlan",["br0"]);
  foreach ( ["6.12.3","6.12.11","7.2.0"] as $version ) { $GLOBALS['unRaidVersion'] = $version; macvlanfix(); }
  reportsNothing();
  foreach ( ["6.12.4","6.12.10"] as $version ) { $GLOBALS['unRaidVersion'] = $version; macvlanfix(); }
  reports("error: Macvlan and Bridging found","error: Macvlan and Bridging found");
});

test("macvlanfix: no macvlan on br0, or a second interface for it",function() {
  $GLOBALS['unRaidVersion'] = "6.12.8";
  foreach ( [[],["br1"],["br0.20"],["br0","eth1"]] as $networks ) {
    Server::command("docker network ls --filter driver=macvlan",$networks);
    macvlanfix();
  }
  reportsNothing();
});

# ---- networkContainerGone ----

define("VPN_OLD",str_repeat("a1",32));
define("VPN_NEW",str_repeat("b2",32));
define("APP",str_repeat("c3",32));

# the container "app" (and "vpn" unless its id is null), and what docker answers about the network container that app wants
function networkOf($mode,$vpn=VPN_NEW,$state="running",$template=["Network"=>"container:vpn"],$answer="Error response from daemon: No such container: ".VPN_OLD) {
  Server::$containers = [];
  Server::container("app",["Id"=>substr(APP,0,12)],$template);
  Server::command("docker ps -a --no-trunc",array_merge([APP." app"],$vpn ? ["$vpn vpn"] : []));
  Server::command("docker inspect --format='{{.Name}} {{.State.Status}}",array_merge(["/app $state $mode"],$vpn ? ["/vpn running bridge"] : []));
  Server::command("docker container inspect",[$answer],1);
}

test("networkContainerGone: the network container was made again",function() {
  networkOf("container:".VPN_OLD);
  networkContainerGone();
  reports("warning: Docker application app has lost its network");
  $text = suggestion("app has lost");
  contains("still shows as running",$text);
  contains("<b>vpn</b> was recreated",$text);
  contains("edit:/boot/config/plugins/dockerMan/templates-user/my-app.xml",stripslashes($text));
  ok(ran("docker container inspect --format='{{.Id}}' '".VPN_OLD."'"),"asks docker for the old id");
});

test("networkContainerGone: the network container is gone",function() {
  networkOf("container:".VPN_OLD,null,"exited",["Network"=>"bridge","ExtraParams"=>"--cap-add=NET_ADMIN --net=container:vpn"]);
  networkContainerGone();
  reports("warning: Docker application app has lost its network");
  contains("It will not start until it is rebuilt",suggestion("app has lost"));
  contains("There is no container named <b>vpn</b> any more",suggestion("app has lost"));
});

test("networkContainerGone: the name in Extra Parameters",function() {
  foreach ( ["--net=container:vpn","--network container:vpn","--network='container:vpn'"] as $i => $extra ) {
    unset($GLOBALS['warnings']);
    networkOf("container:".VPN_OLD,VPN_NEW,"paused",["Network"=>"none","ExtraParams"=>$extra]);
    networkContainerGone();
    contains("<b>vpn</b> was recreated",suggestion("app has lost"),$extra);
    contains("still shows as running",suggestion("app has lost"),$extra);
  }
});

test("networkContainerGone: the network container is there",function() {
  foreach ( ["container:".VPN_NEW,"container:vpn","bridge","host","br0"] as $mode ) { networkOf($mode); networkContainerGone(); }
  reportsNothing();
});

test("networkContainerGone: only when docker says that there is no such container",function() {
  networkOf("container:".VPN_OLD,VPN_NEW,"running",["Network"=>"container:vpn"],"Cannot connect to the Docker daemon at unix:///var/run/docker.sock. Is the docker daemon running?");
  networkContainerGone();
  networkOf("container:".VPN_OLD,VPN_NEW,"running",["Network"=>"container:vpn"],VPN_OLD);
  networkContainerGone();
  reportsNothing();
});

test("networkContainerGone: not for a container without a template",function() {
  networkOf("container:".VPN_OLD,VPN_NEW,"running",null);
  networkContainerGone();
  reportsNothing();
});

test("networkContainerGone: nothing when the list of containers is not complete, or docker is off",function() {
  networkOf("container:".VPN_OLD);
  Server::command("docker ps -a --no-trunc",[APP." app"],124);
  networkContainerGone();
  Server::command("docker ps -a --no-trunc",[]);
  networkContainerGone();
  networkOf("container:".VPN_OLD);
  $GLOBALS['dockerRunning'] = false;
  networkContainerGone();
  reportsNothing();
});

# ---- TSHostMode ----

# a container with a template as the webgui saves it.  $tailscale: the text of TailscaleEnabled, null for none
function tailscale($name,$network,$tailscale) {
  Server::container($name,["NetworkMode"=>$network],["Registry"=>"","Network"=>$network,"MyIP"=>"","Shell"=>"sh","Privileged"=>"false","Support"=>"","Project"=>"","Overview"=>"An app",
    "Category"=>"","WebUI"=>"","TemplateURL"=>"","Icon"=>"","ExtraParams"=>"","PostArgs"=>""] + ($tailscale === null ? [] : ["TailscaleEnabled"=>$tailscale]));
  Server::$templateInfo[$name] = ["running"=>true,"template"=>Server::$templates[$name]];
}

test("TSHostMode: Tailscale in a container on the host network",function() {
  tailscale("safe","bridge","true");
  tailscale("plain","host",null);
  tailscale("risky","host","true");
  Server::$templateInfo["compose"] = ["running"=>true,"template"=>null];
  TSHostMode();
  reports("error: Docker application risky has TailScale integration enabled and has a network type of host");
  contains("my-risky.xml",suggestion("risky"));
});

test("TSHostMode: nothing while docker is off",function() {
  tailscale("risky","host","true");
  $GLOBALS['dockerRunning'] = false;
  TSHostMode();
  reportsNothing();
});

test("TSHostMode: Tailscale is off when TailscaleEnabled is false",function() {
  tailscale("app","host","false");
  TSHostMode();
  reportsNothing();
});
