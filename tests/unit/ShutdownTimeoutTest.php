<?php
require PLUGIN."/include/helpers.php";
require PLUGIN."/include/tests.php";

# the lines of the stop scripts that the check looks for
define("RC_DOCKER",[
  "6.12.0"=>"docker stop \$(docker ps -q) &>/dev/null",
  "6.12.5"=>"docker stop --time=\${DOCKER_TIMEOUT:-10} \$(docker ps -q) &>/dev/null",
  "7.0.0"=>"CONTAINERS=\$(docker ps --format '{{.Names}}|{{.Labels}}' | grep \"net.unraid.docker.managed=\" | cut -d'|' -f1)\ndocker stop --time=\${DOCKER_TIMEOUT:-10} \$CONTAINERS &>/dev/null"]);
define("RC_LIBVIRT",[
  "6.12.0"=>"[[ -f /boot/config/domain.cfg ]] && . /boot/config/domain.cfg\nTIMEOUT=\${TIMEOUT:-60}",
  "7.0.0"=>"TIMEOUT=\${TIMEOUT:-60}\n[[ -f /boot/config/domain.cfg ]] && . /boot/config/domain.cfg"]);
define("TOO_SHORT","warning: Shutdown time-out may be too short for the containers and VMs");

function shutdownTimeout($seconds) { Server::ini("/var/local/emhttp/var.ini",["NAME"=>"Tower","mdState"=>"STARTED","shutdownTimeout"=>$seconds]); }

# $containers: name => [state, made by Unraid, own stop time-out ("" for none)].  $timeout: DOCKER_TIMEOUT, null for no such line
function docker($containers,$timeout=null,$script="7.0.0") {
  $GLOBALS['dockerRunning'] = true;
  Server::file("/etc/rc.d/rc.docker","#!/bin/bash\n".RC_DOCKER[$script]."\n");
  Server::ini("/boot/config/docker.cfg",["DOCKER_ENABLED"=>"yes"] + ($timeout === null ? [] : ["DOCKER_TIMEOUT"=>$timeout]));
  $lines = [];
  foreach ( $containers as $name => [$state,$managed] ) $lines[] = "$name|$state|".($managed ? "maintainer=me,net.unraid.docker.managed=dockerman" : "com.docker.compose.project=stack");
  Server::command("docker ps -a --format",$lines);
  Server::command("docker inspect",function($command) use ($containers) {
    $lines = [];
    foreach ( $containers as $name => $container ) if ( strpos($command,"'$name'") !== false ) $lines[] = "/$name|".($container[2] ?? "<nil>");
    return [$lines,0];
  });
}
function running($number,$managed=true) {
  $all = [];
  for ( $i = 1; $i <= $number; $i++ ) $all["app$i"] = ["running",$managed,"<nil>"];
  return $all;
}

# the VMs by state, and /boot/config/domain.cfg
function vms($vms,$settings=[],$script="7.0.0") {
  Server::file("/var/run/libvirt/libvirtd.pid","4321\n");
  Server::file("/etc/rc.d/rc.libvirt","#!/bin/bash\n".RC_LIBVIRT[$script]."\n");
  Server::ini("/boot/config/domain.cfg",$settings + ["SERVICE"=>"enable","HOSTSHUTDOWN"=>"shutdown"]);
  $names = function($names) { return array_merge($names,[""]); };
  Server::command("virsh list --state-running --name",$names($vms['running'] ?? []));
  Server::command("virsh list --state-paused --name",$names($vms['paused'] ?? []));
  Server::command("virsh list --all --autostart --name",$names($vms['autostart'] ?? []));
  $asleep = $vms['asleep'] ?? [];
  Server::command("virsh list --state-other",array_merge([" Id   Name   State","-----------------------------"],array_map(function($vm) { return " 3    $vm    pmsuspended"; },$asleep),[""]));
  Server::command("virsh list --state-other --name",$names($asleep));
}

# the shortest time-out for which nothing is reported
function needs($seconds) {
  unset($GLOBALS['warnings']);
  shutdownTimeout($seconds);
  shutdownTimeoutFit();
  reportsNothing();
  shutdownTimeout($seconds - 1);
  shutdownTimeoutFit();
  reports(TOO_SHORT);
  contains("= <b>$seconds s</b>",suggestion("too short"));
}

test("shutdownTimeoutFit: nothing runs",function() {
  shutdownTimeout("1");
  shutdownTimeoutFit();
  docker([]);
  vms([]);
  shutdownTimeoutFit();
  reportsNothing();
});

test("shutdownTimeoutFit: nothing before 6.12.0",function() {
  docker(running(1),"200");
  shutdownTimeout("90");
  $GLOBALS['unRaidVersion'] = "6.11.5";
  shutdownTimeoutFit();
  reportsNothing();
  $GLOBALS['unRaidVersion'] = "6.12.0";
  shutdownTimeoutFit();
  reports(TOO_SHORT);
});

test("shutdownTimeoutFit: 90 seconds when nothing is set",function() {
  shutdownTimeout("");
  docker(running(1),"90");
  shutdownTimeoutFit();
  Server::ini("/var/local/emhttp/var.ini",["NAME"=>"Tower"]);
  shutdownTimeoutFit();
  reportsNothing();
  docker(running(1),"91");
  shutdownTimeoutFit();
  reports(TOO_SHORT);
  contains("shutdown time-out (90 s)",suggestion("too short"));
});

test("shutdownTimeoutFit: 0 means no limit",function() {
  shutdownTimeout("0");
  docker(running(1),"600");
  shutdownTimeoutFit();
  reportsNothing();
});

test("shutdownTimeoutFit: a value that is not a number",function() {
  shutdownTimeout("<90>");
  shutdownTimeoutFit();
  reports("warning: Shutdown time-out is not a valid number");
  contains("<b>&lt;90&gt;</b>",suggestion("not a valid"));
  foreach ( ["-5","90 s","2x"] as $value ) {
    unset($GLOBALS['warnings']);
    shutdownTimeout($value);
    shutdownTimeoutFit();
    reports("warning: Shutdown time-out is not a valid number");
  }
});

test("shutdownTimeoutFit: other forms that the timeout command accepts are not judged",function() {
  docker(running(1),"600");
  foreach ( ["1.5",".5","2m","90s","1h","1e2"] as $value ) { shutdownTimeout($value); shutdownTimeoutFit(); }
  reportsNothing();
});

test("shutdownTimeoutFit: the advice adds 15 seconds and rounds up to 10",function() {
  shutdownTimeout("30");
  docker(running(1),"65");
  shutdownTimeoutFit();
  contains("to at least 80 s",suggestion("too short"));
  unset($GLOBALS['warnings']);
  docker(running(1),"66");
  shutdownTimeoutFit();
  contains("to at least 90 s",suggestion("too short"));
});

# ---- containers ----

test("shutdownTimeoutFit: containers are stopped together, 10 seconds unless set",function() {
  docker(running(3));
  needs(10);
  contains("3 containers stopped together: 10 s",suggestion("too short"));
  docker(running(1),"");
  needs(10);
  contains("1 container stopped together: 10 s",suggestion("too short"));
  docker(running(3),"45");
  needs(45);
});

test("shutdownTimeoutFit: nothing is known about docker without its stop script, or while it is off",function() {
  shutdownTimeout("5");
  docker(running(1),"600");
  Server::file("/etc/rc.d/rc.docker","");
  shutdownTimeoutFit();
  docker(running(1),"600");
  $GLOBALS['dockerRunning'] = false;
  shutdownTimeoutFit();
  reportsNothing();
});

test("shutdownTimeoutFit: paused containers count, stopped ones do not",function() {
  docker(["a"=>["paused",true],"b"=>["exited",true],"c"=>["created",true]],"40");
  needs(40);
  contains("1 container stopped together",suggestion("too short"));
  docker(["b"=>["exited",true]],"40");
  shutdownTimeout("5");
  unset($GLOBALS['warnings']);
  shutdownTimeoutFit();
  reportsNothing();
});

test("shutdownTimeoutFit: a stopped container with autostart counts, when it exists",function() {
  docker(["plex"=>["exited",true]],"40");
  Server::file("/var/lib/docker/unraid-autostart","plex 30\nremoved\n\n");
  needs(40);
  contains("1 container stopped together",suggestion("too short"));
});

test("shutdownTimeoutFit: the containers of others are stopped after those of Unraid, within 30 seconds",function() {
  docker(["app"=>["running",true],"stack"=>["running",false,"20"]],"40");
  needs(60);
  contains("1 container stopped together: 40 s + 1 container stopped when Docker exits: 20 s",suggestion("too short"));
  docker(["stack"=>["running",false,"120"],"other"=>["running",false,"5"]],"40");
  needs(30);
  docker(["stack"=>["running",false,"-1"]],"40");
  needs(30);
  docker(["stack"=>["running",false]],"40");
  needs(10);
});

test("shutdownTimeoutFit: autostart does not make a container of others one of Unraid",function() {
  docker(["stack"=>["running",false]],"40");
  Server::file("/var/lib/docker/unraid-autostart","stack\n");
  needs(10);
});

test("shutdownTimeoutFit: before 7.0 all containers are stopped the same way",function() {
  docker(["app"=>["running",true],"stack"=>["running",false,"20"]],"40","6.12.5");
  needs(40);
  contains("2 containers stopped together",suggestion("too short"));
});

test("shutdownTimeoutFit: before 6.12.5 the longest stop time-out of the containers counts",function() {
  docker(["a"=>["running",true,"25"],"b"=>["running",true,"70"],"c"=>["running",true]],"600","6.12.0");
  needs(70);
  docker(["c"=>["running",true]],"600","6.12.0");
  needs(10);
});

test("shutdownTimeoutFit: a container without a stop limit, before 6.12.5",function() {
  docker(["a"=>["running",true,"25"],"b"=>["running",true,"-1"]],null,"6.12.0");
  shutdownTimeout("90");
  shutdownTimeoutFit();
  reports("warning: Container stop time-out is unlimited");
  contains("The container <b>b</b> has a negative stop time-out",suggestion("unlimited"));
});

test("shutdownTimeoutFit: a negative Docker stop time-out has no limit",function() {
  docker(running(2),"-1");
  shutdownTimeout("90");
  shutdownTimeoutFit();
  reports("warning: Container stop time-out is unlimited");
  contains("set to <b>-1</b>",suggestion("unlimited"));
  unset($GLOBALS['warnings']);
  docker([],"-1");
  shutdownTimeoutFit();
  reportsNothing();
});

test("shutdownTimeoutFit: with a Docker stop time-out that docker refuses, the containers stop when Docker exits",function() {
  docker(["app"=>["running",true,"25"]],"10s");
  needs(25);
  contains("1 container stopped when Docker exits: 25 s",suggestion("too short"));
});

test("shutdownTimeoutFit: docker does not answer in time",function() {
  docker(running(1),"40");
  Server::command("docker ps -a --format",["app1|running|net.unraid.docker.managed=dockerman"],124);
  needs(40);
  contains("Docker did not answer in time",suggestion("too short"));
  docker(["stack"=>["running",false,"25"]],"40");
  Server::command("docker inspect",[],124);
  needs(10);
  contains("Docker did not answer in time",suggestion("too short"));
  docker(running(1),"40");
  needs(40);
  lacks("did not answer",suggestion("too short"));
});

# ---- VMs ----

test("shutdownTimeoutFit: VMs that run, are paused or start with the array",function() {
  vms(["running"=>["Windows 11"],"paused"=>["Debian"],"autostart"=>["Windows 11","Home Assistant"]],["TIMEOUT"=>"50"]);
  needs(50);
  contains("3 VMs: VM shutdown time-out 50 s",suggestion("too short"));
  vms(["autostart"=>["Debian"]],["TIMEOUT"=>"50"]);
  needs(50);
  contains("1 VM: ",suggestion("too short"));
});

test("shutdownTimeoutFit: VMs do not count while the VM service is off",function() {
  vms(["running"=>["Debian"]],["TIMEOUT"=>"500"]);
  unlink("/var/run/libvirt/libvirtd.pid");
  shutdownTimeout("5");
  shutdownTimeoutFit();
  reportsNothing();
});

test("shutdownTimeoutFit: VM time-out that is not set, or empty",function() {
  vms(["running"=>["Debian"]]);
  needs(60);
  vms(["running"=>["Debian"]],["TIMEOUT"=>""],"6.12.0");
  needs(60);
  vms(["running"=>["Debian"]],["TIMEOUT"=>""],"7.0.0");
  unset($GLOBALS['warnings']);
  shutdownTimeout("1");
  shutdownTimeoutFit();
  reportsNothing();
});

test("shutdownTimeoutFit: hibernate is a stage of its own",function() {
  vms(["running"=>["Debian"]],["TIMEOUT"=>"50","HOSTSHUTDOWN"=>"hibernate"]);
  needs(100);
  contains("50 s x 2 stages (hibernate, shut down)",suggestion("too short"));
});

test("shutdownTimeoutFit: more than one sleeping VM takes a stage",function() {
  vms(["asleep"=>["Debian"],"autostart"=>["Debian"]],["TIMEOUT"=>"50"]);
  shutdownTimeout("1");
  shutdownTimeoutFit();
  reportsNothing();
  vms(["asleep"=>["Debian","Windows 11"]],["TIMEOUT"=>"50"]);
  needs(50);
  contains("2 VMs: ",suggestion("too short"));
  vms(["running"=>["Home Assistant"],"asleep"=>["Debian","Windows 11"]],["TIMEOUT"=>"50","HOSTSHUTDOWN"=>"hibernate"]);
  needs(150);
  contains("3 VMs: VM shutdown time-out 50 s x 3 stages (hibernate, shut down, stop sleeping VMs)",suggestion("too short"));
});

test("shutdownTimeoutFit: libvirt does not answer in time",function() {
  vms(["running"=>["Debian"]],["TIMEOUT"=>"50"]);
  Server::command("virsh list --state-paused --name",[],124);
  needs(50);
  contains("libvirt did not answer in time",suggestion("too short"));
});

test("shutdownTimeoutFit: VMs and containers are stopped one after the other",function() {
  vms(["running"=>["Debian"]],["TIMEOUT"=>"60"]);
  docker(running(2),"40");
  needs(100);
  contains("1 VM: VM shutdown time-out 60 s + 2 containers stopped together: 40 s = <b>100 s</b>",suggestion("too short"));
  contains("to at least 120 s",suggestion("too short"));
});
