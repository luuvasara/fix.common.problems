<?php
# Updates of plugins and containers, docker, notifications, and the other checks up to flashDriveFull
require PLUGIN."/include/helpers.php";
require PLUGIN."/include/tests.php";
require "/usr/local/emhttp/plugins/dynamix.docker.manager/include/DockerClient.php";

const DIGEST = "sha256:3b1a9b0a1f4b6c8f0a4b7e5a0c0d3d0f6a1c2e4b5d6f708192a3b4c5d6e7f809";

function autoUpdate($settings) { Server::json("/boot/config/plugins/ca.update.applications/AutoUpdateSettings.json",$settings); }
# [image => [status, local digest, remote digest]] as Unraid's update check saves it
function updateStatus($images) {
  $all = [];
  foreach ( $images as $image => [$status,$local,$remote] ) $all[$image] = ["local"=>$local,"remote"=>$remote,"status"=>$status];
  Server::json("/var/lib/docker/unraid-update-status.json",$all);
}
function dynamixCfg($sections) { Server::ini("/boot/config/plugins/dynamix/dynamix.cfg",$sections); }
function inetd(...$lines) { Server::file("/etc/inetd.conf","# See \"man 8 inetd\" for more information.\n".implode("\n",$lines)."\n"); }

# ---- outsideCommunication ----

test("outsideCommunication: an error when the moderation file is missing or empty",function() {
  outsideCommunication();
  reports("error: Unable to communicate with GitHub.com");
  $GLOBALS['errors'] = [];
  Server::file("/tmp/fix.common.problems/moderation.json","");
  outsideCommunication();
  reports("error: Unable to communicate with GitHub.com");
  $GLOBALS['errors'] = [];
  Server::moderation(["https://example.com/a.plg"=>["Deprecated"=>true]]);
  outsideCommunication();
  reportsNothing();
});

# ---- update checks that are switched off ----

test("pluginUpdateCheck: either Unraid's own check or the auto update plugin has to run",function() {
  pluginUpdateCheck();
  reports("warning: Plugin Update Check not enabled");
  foreach ( ["dynamix/plugin-check.cron","ca.update.applications/plugin_update.cron"] as $cron ) {
    $GLOBALS['warnings'] = [];
    Server::file("/boot/config/plugins/$cron","# Generated\n");
    pluginUpdateCheck();
    reportsNothing();
    unlink("/boot/config/plugins/$cron");
  }
});
test("dockerUpdateCheck: either Unraid's own check or the auto update plugin has to run",function() {
  $GLOBALS['dockerRunning'] = true;
  dockerUpdateCheck();
  reports("warning: Docker Update Check not enabled");
  foreach ( ["dynamix/docker-update.cron","ca.update.applications/docker_update.cron"] as $cron ) {
    $GLOBALS['warnings'] = [];
    Server::file("/boot/config/plugins/$cron","# Generated\n");
    dockerUpdateCheck();
    reportsNothing();
    unlink("/boot/config/plugins/$cron");
  }
});
test("dockerUpdateCheck: only when docker runs, and from Unraid 6.7.4",function() {
  dockerUpdateCheck();
  $GLOBALS['dockerRunning'] = true;
  $GLOBALS['unRaidVersion'] = "6.7.3";
  dockerUpdateCheck();
  reportsNothing();
  $GLOBALS['unRaidVersion'] = "6.7.4";
  dockerUpdateCheck();
  reports("warning: Docker Update Check not enabled");
});
test("autoUpdateCheck: this plugin has to be updated by itself or with all plugins",function() {
  $GLOBALS['communityApplicationsInstalled'] = true;
  autoUpdateCheck();     # nothing saved: the auto update plugin updates this one by default
  autoUpdate(["Global"=>"true"]);
  autoUpdateCheck();
  autoUpdate(["Global"=>"false","fix.common.problems.plg"=>"true"]);
  autoUpdateCheck();
  reportsNothing();
  foreach ( [["Global"=>"false","fix.common.problems.plg"=>"false"],["community.applications.plg"=>"true"]] as $settings ) {
    $GLOBALS['warnings'] = [];
    autoUpdate($settings);
    autoUpdateCheck();
    reports("warning: This plugin (Fix Common Problems) not set to auto update");
  }
});
test("autoUpdateCheck: nothing without Community Applications",function() {
  autoUpdate(["Global"=>"false"]);
  autoUpdateCheck();
  reportsNothing();
});

# ---- pluginsUpToDate ----

test("pluginsUpToDate: plugins with a newer version",function() {
  foreach ( ["old.plg"=>"2026.01.02","fix.common.problems.plg"=>"2026.02.01","same.plg"=>"2026.01.01","older.plg"=>"2025.12.31"] as $file => $new ) {
    Server::plugin($file);
    Server::plugin($file,["version"=>$new],"/tmp/plugins");
  }
  Server::plugin("notchecked.plg");
  pluginsUpToDate();
  reports("warning: Plugin old.plg is not up to date","warning: Plugin fix.common.problems.plg is not up to date");
});
test("pluginsUpToDate: a plugin that updates itself is left out",function() {
  foreach ( ["auto.plg","manual.plg","community.applications.plg"] as $file ) {
    Server::plugin($file);
    Server::plugin($file,["version"=>"2026.02.01"],"/tmp/plugins");
  }
  autoUpdate(["Global"=>"false","auto.plg"=>"true","manual.plg"=>"false"]);
  pluginsUpToDate();
  reports("warning: Plugin manual.plg is not up to date");
  $GLOBALS['warnings'] = [];
  autoUpdate(["Global"=>"true","manual.plg"=>"false"]);
  pluginsUpToDate();
  reportsNothing();
});
test("pluginsUpToDate: an update for a newer Unraid is not offered",function() {
  foreach ( ["min-ok.plg"=>["min"=>"7.2.0"],"min-newer.plg"=>["min"=>"7.2.1"],"old-ok.plg"=>["unRAID"=>"7.2.0"],"old-newer.plg"=>["unRAID"=>"7.3.0"]] as $file => $needs ) {
    Server::plugin($file);
    Server::plugin($file,["version"=>"2026.02.01"] + $needs,"/tmp/plugins");
  }
  pluginsUpToDate();
  reports("warning: Plugin min-ok.plg is not up to date","warning: Plugin old-ok.plg is not up to date");
});
test("pluginsUpToDate: a newer Unraid, with both versions",function() {
  Server::plugin("unRAIDServer.plg",["version"=>"7.2.0"]);
  Server::plugin("unRAIDServer.plg",["version"=>"7.2.1"],"/tmp/plugins");
  Server::command("scripts/plugin version /tmp/plugins/unRAIDServer.plg","7.2.1");
  pluginsUpToDate();
  reports("warning: Unraid OS not up to date");
  contains("running <b>7.2.0</b> and the latest version is <b>7.2.1</b>",suggestion("Unraid OS"));
});
test("pluginsUpToDate: other files and folders next to the plugins are not plugins",function() {
  Server::folder("/var/log/plugins/folder.plg");
  Server::file("/var/log/plugins/notes.txt","x");
  Server::plugin("folder.plg",["version"=>"2026.02.01"],"/tmp/plugins");
  Server::plugin("notes.txt",["version"=>"2026.02.01"],"/tmp/plugins");
  pluginsUpToDate();
  reportsNothing();
});
test("pluginsUpToDate: the final release is newer than its test version, and not the other way round",function() {
  foreach ( [["7.2.0-rc.1","7.2.0",1],["7.2.0","7.2.0-rc.1",0]] as [$installed,$new,$count] ) {
    $GLOBALS['unRaidVersion'] = $installed;
    $GLOBALS['warnings'] = [];
    Server::ini("/etc/unraid-version",["version"=>$installed]);
    Server::plugin("unRAIDServer.plg",["version"=>$installed]);
    Server::plugin("unRAIDServer.plg",["version"=>$new],"/tmp/plugins");
    pluginsUpToDate();
    same($count,count($GLOBALS['warnings']),"$installed, $new");
  }
});
test("pluginsUpToDate: an Unraid file that cannot be read is no update",function() {
  Server::file("/var/log/plugins/unRAIDServer.plg","broken");
  pluginsUpToDate();
  reportsNothing();
});
test("pluginsUpToDate: Unraid 6.12.10 is newer than 6.12.8",function() {
  $GLOBALS['unRaidVersion'] = "6.12.8";
  Server::ini("/etc/unraid-version",["version"=>"6.12.8"]);
  Server::plugin("unRAIDServer.plg",["version"=>"6.12.8"]);
  forEachCase(["6.12.9","6.12.10"],function($new) {
    Server::plugin("unRAIDServer.plg",["version"=>$new],"/tmp/plugins");
    pluginsUpToDate();
    reports("warning: Unraid OS not up to date");
  });
});

# ---- dockerUpToDate ----

test("dockerUpToDate: containers whose image has an update",function() {
  foreach ( ["old","current","unknown","unlisted"] as $name ) Server::container($name);
  updateStatus(["owner/old:latest"=>["false","sha256:a","sha256:b"],"owner/current:latest"=>["true","sha256:a","sha256:a"],"owner/unknown:latest"=>["undef","sha256:a",null]]);
  dockerUpToDate();
  reports("warning: Docker Application old has an update available for it");
});
test("dockerUpToDate: nothing when docker is off, before Unraid 6.7.4, or when Unraid never checked",function() {
  Server::container("old");
  dockerUpToDate();
  updateStatus(["owner/old:latest"=>["false","sha256:a","sha256:b"]]);
  $GLOBALS['dockerRunning'] = false;
  dockerUpToDate();
  $GLOBALS['dockerRunning'] = true;
  $GLOBALS['unRaidVersion'] = "6.7.3";
  dockerUpToDate();
  reportsNothing();
  $GLOBALS['unRaidVersion'] = "6.7.4";
  dockerUpToDate();
  reports("warning: Docker Application old has an update");
});

# ---- dockerImageUnavailable ----

const TEMPLATE_URL = "https://raw.githubusercontent.com/owner/templates/master/app.xml";

# a container from ghcr.io that Unraid's update check got no answer for
function unanswered($name="app",$template=["TemplateURL"=>TEMPLATE_URL],$status=["undef",DIGEST,null],$image=null) {
  $image = $image ?? "ghcr.io/owner/$name:latest";
  Server::container($name,["Image"=>$image],$template);
  Server::$dns["ghcr.io"] = ["140.82.121.34"];
  updateStatus([$image=>$status]);
}
# ghcr.io sends to its token service, which refuses an image that is gone and a private one the same way
function ghcrRefuses($name="app",$code=403,$body='{"errors":[{"code":"DENIED","message":"requested access to the resource is denied"}]}') {
  Server::$urls["https://ghcr.io/v2/owner/$name/manifests/latest"] = [401,["www-authenticate"=>"Bearer realm=\"https://ghcr.io/token\",service=\"ghcr.io\",scope=\"repository:owner/$name:pull\""],
    '{"errors":[{"code":"UNAUTHORIZED","message":"authentication required"}]}'];
  Server::$urls["https://ghcr.io/token?service=ghcr.io&scope=repository%3Aowner%2F$name%3Apull"] = [$code,[],$body];
}

test("dockerImageUnavailable: an image that the registry refuses",function() {
  unanswered();
  ghcrRefuses();
  dockerImageUnavailable();
  reports("warning: Docker Application app: image can't be pulled any more");
  contains("can't be pulled from ghcr.io any more",suggestion("app"));
  contains("support thread or project page",suggestion("app"));
});
test("dockerImageUnavailable: an image without a remote digest is asked for too",function() {
  unanswered("app",["TemplateURL"=>TEMPLATE_URL],["true",DIGEST,null]);
  ghcrRefuses();
  dockerImageUnavailable();
  reports("warning: Docker Application app: image can't be pulled any more");
});
test("dockerImageUnavailable: an image that can be pulled, and a registry with a problem of its own",function() {
  unanswered();
  Server::$urls["https://ghcr.io/v2/owner/app/manifests/latest"] = "{}";
  dockerImageUnavailable();
  unlink("/tmp/fix.common.problems/registry-state.json");
  ghcrRefuses("app",429,"");
  dockerImageUnavailable();
  Server::$urls = [];
  dockerImageUnavailable();
  reportsNothing();
});
test("dockerImageUnavailable: the registry is only asked for apps that Unraid got no answer for",function() {
  $app = ["TemplateURL"=>TEMPLATE_URL];
  $cases = [
    "docker is off"=>["app",$app,["undef",DIGEST,null]],
    "up to date"=>["app",$app,["true",DIGEST,DIGEST]],
    "built here"=>["app",$app,["undef",null,null]],
    "pinned by digest"=>["app",$app,["undef",DIGEST,null],"ghcr.io/owner/app@".DIGEST],
    "no template"=>["app",null,["undef",DIGEST,null]],
    "own template"=>["app",["TemplateURL"=>""],["undef",DIGEST,null]],
    "template address false"=>["app",["TemplateURL"=>"False"],["undef",DIGEST,null]],
  ];
  foreach ( $cases as $case => $arguments ) {
    Server::reset();
    unanswered(...$arguments);
    ghcrRefuses();
    if ( $case == "docker is off" ) $GLOBALS['dockerRunning'] = false;
    dockerImageUnavailable();
    same([],Server::$fetched,$case);
    reportsNothing();
  }
});
test("dockerImageUnavailable: only the containers of the refused image are listed",function() {
  unanswered("good");
  unanswered("bad");
  updateStatus(["ghcr.io/owner/good:latest"=>["undef",DIGEST,null],"ghcr.io/owner/bad:latest"=>["undef",DIGEST,null]]);
  Server::$urls["https://ghcr.io/v2/owner/good/manifests/latest"] = "{}";
  ghcrRefuses("bad");
  dockerImageUnavailable();
  reports("warning: Docker Application bad: image can't be pulled any more");
});
test("dockerImageUnavailable: the image that Community Applications has for the app now",function() {
  unanswered();
  ghcrRefuses();
  Server::feed([["Name"=>"App","Repository"=>"ghcr.io/newowner/app","TemplateURL"=>TEMPLATE_URL]]);
  Server::$urls["https://ghcr.io/v2/newowner/app/manifests/latest"] = "{}";
  dockerImageUnavailable();
  reports("warning: Docker Application app: image can't be pulled any more");
  contains("lists this app with the image <b>ghcr.io/newowner/app:latest</b>",suggestion("app"));
});
test("dockerImageUnavailable: a new image that cannot be pulled either is not suggested",function() {
  unanswered();
  ghcrRefuses();
  Server::feed([["Name"=>"App","Repository"=>"ghcr.io/newowner/app","TemplateURL"=>TEMPLATE_URL]]);
  dockerImageUnavailable();
  reports("warning: Docker Application app: image can't be pulled any more");
  lacks("newowner",suggestion("app"));
});

# ---- dockerConfigUserShare ----

test("dockerConfigUserShare: /config in a user share, before Unraid 6.2",function() {
  Server::ini("/boot/config/docker.cfg",["DOCKER_APP_CONFIG_PATH"=>"/mnt/user/appdata/"]);
  Server::container("plex",["Volumes"=>["/mnt/user/media:/media:rw","/mnt/user/appdata/plex:/config:rw"]]);
  Server::container("sonarr",["Volumes"=>["/mnt/user/media:/media:rw","/mnt/cache/appdata/sonarr:/config:rw"]]);
  Server::container("none",["Volumes"=>null]);
  dockerConfigUserShare();
  $GLOBALS['unRaidVersion'] = "6.2.0";
  dockerConfigUserShare();
  $GLOBALS['unRaidVersion'] = "6.1.9";
  $GLOBALS['dockerRunning'] = false;
  dockerConfigUserShare();
  reportsNothing();
  $GLOBALS['dockerRunning'] = true;
  dockerConfigUserShare();
  reports("warning: plex docker application has its /config folder set to /mnt/user/appdata/plex");
});

# ---- UDmountedSlaveMode ----

test("UDmountedSlaveMode: a disk or remote share of Unassigned Devices without slave or shared",function() {
  Server::container("disk",["Volumes"=>["/mnt/user/media:/media:rw","/mnt/disks/usb:/usb:rw"]]);
  Server::container("remote",["Volumes"=>["/mnt/remotes/nas:/nas:ro"]]);
  Server::container("slave",["Volumes"=>["/mnt/disks/usb:/usb:rw,slave","/mnt/remotes/nas:/nas:ro,rslave"]]);
  Server::container("shared",["Volumes"=>["/mnt/disks/usb:/usb:rw,shared"]]);
  Server::container("array",["Volumes"=>["/mnt/disk1/media:/media:rw"]]);
  Server::container("none",["Volumes"=>null]);
  UDmountedSlaveMode();
  reports("warning: Docker application disk has volumes being passed that are mounted by Unassigned Devices","warning: Docker application remote has volumes");
});
test("UDmountedSlaveMode: nothing when docker is off, or before Unraid 6.2",function() {
  Server::container("disk",["Volumes"=>["/mnt/disks/usb:/usb:rw"]]);
  Server::ini("/etc/unraid-version",["version"=>"6.1.9"]);
  UDmountedSlaveMode();
  Server::ini("/etc/unraid-version",["version"=>"7.2.0"]);
  $GLOBALS['dockerRunning'] = false;
  UDmountedSlaveMode();
  reportsNothing();
});
test("UDmountedSlaveMode: slave as the only option is slave mode",function() {
  Server::container("disk",["Volumes"=>["/mnt/disks/usb:/usb:slave"]]);
  UDmountedSlaveMode();
  reportsNothing();
});
# "docker run -v /mnt/disks/usb:/usb" has no third part
test("UDmountedSlaveMode: no PHP warning for a volume without options",function() {
  Server::container("disk",["Volumes"=>["/mnt/disks/usb:/usb"]]);
  UDmountedSlaveMode();
  reports("warning: Docker application disk has volumes");
});
test("UDmountedSlaveMode: the folder with all disks of Unassigned Devices",function() {
  forEachCase(["/mnt/disks/usb","/mnt/disks"],function($path) {
    Server::$containers = [];
    Server::container("disk",["Volumes"=>["$path:/disks:rw"]]);
    UDmountedSlaveMode();
    reports("warning: Docker application disk has volumes");
  });
});

# ---- dockerRootShareWrite ----

# A running container: [host path => writable], the user it is set to, and the user of each process as "docker top" prints it
function rootContainer($name,$mounts,$user="",$uids=["0"],$topCode=0) {
  $GLOBALS['dockerRunning'] = true;
  Server::$ran = [];
  $binds = [];
  foreach ( $mounts as $source => $writable ) $binds[] = ["Type"=>"bind","Source"=>$source,"Destination"=>"/data","RW"=>$writable];
  Server::command("docker ps -q",["0123456789ab"]);
  Server::command("docker inspect",[json_encode("/$name")."|".json_encode($user)."|".json_encode($binds)]);
  $lines = ["EUID                PID"];
  foreach ( $uids as $key => $uid ) $lines[] = str_pad($uid,20).(4000 + $key);
  Server::command("docker top '$name'",$topCode ? [] : $lines,$topCode);
}
function pools(...$names) { Server::disks(["disk1"=>[]] + array_fill_keys($names,["type"=>"Cache"])); }

test("dockerRootShareWrite: every process is root, and a user share can be written to",function() {
  pools("cache");
  forEachCase(["/mnt/user/data/downloads","/mnt/user0/data","/mnt/disk1/data","/mnt/cache/data","/mnt/user","/mnt/user/","/mnt/user0"],function($path) {
    rootContainer("app",[$path=>true],"",["0","0"]);
    dockerRootShareWrite();
    reports("warning: Docker application app runs as root and can write to user shares");
    contains("<b>$path</b>",suggestion("app runs as root"));
  });
});

test("dockerRootShareWrite: root as the configured user is root too",function() {
  forEachCase(["0","root","0:0","root:root"],function($user) {
    rootContainer("app",["/mnt/user/data"=>true],$user);
    dockerRootShareWrite();
    reports("warning: Docker application app runs as root");
  });
});

test("dockerRootShareWrite: a container that is set to another user is left alone, and its processes are not asked for",function() {
  forEachCase(["99:100","99","nobody","1000:0"],function($user) {
    rootContainer("app",["/mnt/user/data"=>true],$user);
    dockerRootShareWrite();
    reportsNothing();
    ok(ran("docker inspect") && ! ran("docker top"),"docker top should not run");
  });
});

test("dockerRootShareWrite: one process that is not root is enough to leave it alone",function() {
  forEachCase([["0","99"],["99","0"],["0","0","101"],["99"]],function($uids) {
    rootContainer("app",["/mnt/user/data"=>true],"",$uids);
    dockerRootShareWrite();
    reportsNothing();
    ok(ran("docker top"),"docker top should run");
  });
});

test("dockerRootShareWrite: appdata, system and paths outside the user shares do not count",function() {
  pools("cache","cache2");
  $paths = ["/tmp","/mnt/disks/usb","/mnt/remotes/nas","/mnt/other/data"];
  foreach ( ["user","user0","disk1","cache","cache2"] as $root ) array_push($paths,"/mnt/$root/appdata","/mnt/$root/appdata/app","/mnt/$root/system");
  forEachCase($paths,function($path) {
    rootContainer("app",[$path=>true]);
    dockerRootShareWrite();
    reportsNothing();
  });
});

test("dockerRootShareWrite: only the paths that count are named",function() {
  rootContainer("app",["/mnt/user0/appdata/app"=>true,"/mnt/user/films"=>false,"/mnt/user/data"=>true]);
  dockerRootShareWrite();
  reports("warning: Docker application app runs as root");
  contains("write access to <b>/mnt/user/data</b>.",suggestion("app runs as root"));
});

test("dockerRootShareWrite: the appdata share has the name from the docker settings",function() {
  Server::ini("/boot/config/docker.cfg",["DOCKER_APP_CONFIG_PATH"=>"/mnt/user/apps/"]);
  rootContainer("app",["/mnt/user0/apps/app"=>true]);
  dockerRootShareWrite();
  reportsNothing();
  rootContainer("app",["/mnt/user/appdata"=>true]);
  dockerRootShareWrite();
  reports("warning: Docker application app runs as root");
});

test("dockerRootShareWrite: nothing for a share that is mounted read only",function() {
  rootContainer("app",["/mnt/user/data"=>false]);
  dockerRootShareWrite();
  reportsNothing();
});

test("dockerRootShareWrite: nothing when the processes cannot be read",function() {
  forEachCase([1,124],function($code) {
    rootContainer("app",["/mnt/user/data"=>true],"",["0"],$code);
    dockerRootShareWrite();
    reportsNothing();
    ok(ran("docker top"),"docker top should run");
  });
});

test("dockerRootShareWrite: nothing is asked when docker is off, and nothing reported without containers",function() {
  rootContainer("app",["/mnt/user/data"=>true]);
  $GLOBALS['dockerRunning'] = false;
  dockerRootShareWrite();
  reportsNothing();
  same([],Server::$ran);
  $GLOBALS['dockerRunning'] = true;
  Server::command("docker ps -q",[]);
  dockerRootShareWrite();
  reportsNothing();
  ok(! ran("docker inspect"),"docker inspect should not run");
});

test("dockerRootShareWrite: PUID and PGID first, and --user with the way back",function() {
  rootContainer("app",["/mnt/user/data"=>true]);
  dockerRootShareWrite();
  $text = strip_tags(suggestion("app runs as root"));
  ok(strpos($text,"PUID and PGID") < strpos($text,"--user 99:100"),"PUID and PGID come first");
  contains("does not start or does not work, take --user 99:100 out again",$text);
  lacks("Edit the container here",$text);
  Server::$templates["app"] = "/boot/config/plugins/dockerMan/templates-user/my-app.xml";
  $GLOBALS['warnings'] = [];
  dockerRootShareWrite();
  contains("Edit the container here",strip_tags(suggestion("app runs as root")));
});

# ---- FTPrunning ----

test("FTPrunning: users are allowed to use the built in FTP server",function() {
  inetd();
  FTPrunning();
  inetd("ftp\tstream\ttcp\tnowait\troot\t/usr/sbin/tcpd\tvsftpd");
  FTPrunning();
  reportsNothing();
  Server::file("/boot/config/vsftpd.user_list","root\n");
  FTPrunning();
  reports("warning: unRaids built in FTP server is running");
});
test("FTPrunning: the FTP server is off, with and without users",function() {
  inetd("#ftp\tstream\ttcp\tnowait\troot\t/usr/sbin/tcpd\tvsftpd");
  FTPrunning();
  reportsNothing();
  Server::file("/boot/config/vsftpd.user_list","root\n");
  FTPrunning();
  reports("warning: unRaids built in FTP server is currently disabled, but users are defined");
});

# ---- checkNotifications ----

# 1: browser, 2: email, 4: agents
const MAIL = ["RcptTo"=>"me@example.com","server"=>"smtp.example.com"];

test("checkNotifications: alerts and warnings that go nowhere",function() {
  dynamixCfg(["notify"=>["normal"=>"0","warning"=>"1","alert"=>"0"]]);
  checkNotifications();
  reports("warning: set for Alert level notifications");
  $GLOBALS['warnings'] = [];
  dynamixCfg(["notify"=>["normal"=>"0","warning"=>"0","alert"=>"4"]]);
  checkNotifications();
  reports("warning: set for Warning level notifications");
});
test("checkNotifications: nothing for the defaults, or for browser and agents without email settings",function() {
  checkNotifications();
  dynamixCfg(["display"=>["theme"=>"white"]]);
  checkNotifications();
  dynamixCfg(["notify"=>["normal"=>"1","warning"=>"4","alert"=>"5"]]);
  checkNotifications();
  reportsNothing();
});
test("checkNotifications: email for any level needs an address and a mail server",function() {
  foreach ( ["normal","warning","alert"] as $level ) {
    foreach ( [[MAIL,false],[["RcptTo"=>""] + MAIL,true],[["server"=>""] + MAIL,true]] as [$mail,$wrong] ) {
      $GLOBALS['warnings'] = [];
      dynamixCfg(["notify"=>[$level=>"3"] + ["normal"=>"1","warning"=>"1","alert"=>"1"],"ssmtp"=>$mail]);
      checkNotifications();
      $wrong ? reports("warning: Email selected as a notification destination, but not properly configured") : reportsNothing();
    }
  }
});
# the [ssmtp] section is only there once the SMTP settings are saved
test("checkNotifications: no PHP warning when the SMTP settings were never saved",function() {
  dynamixCfg(["notify"=>["normal"=>"1","warning"=>"3","alert"=>"3"]]);
  checkNotifications();
  reports("warning: Email selected as a notification destination, but not properly configured");
});

# ---- blacklistedPluginsInstalled ----

# an installed plugin with the address that it is updated from
function pluginFrom($file,$url) {
  Server::plugin($file,["pluginURL"=>$url]);
  Server::command("scripts/plugin pluginURL '/var/log/plugins/$file'",$url);
}
const PLG = "https://raw.githubusercontent.com/owner/plugins/master";

test("blacklistedPluginsInstalled: what the moderation file says about the installed plugins",function() {
  foreach ( ["bad","old","good"] as $name ) pluginFrom("$name.plg",PLG."/$name.plg");
  Server::folder("/var/log/plugins/folder");
  Server::moderation([PLG."/bad.plg"=>["Blacklist"=>true,"ModeratorComment"=>"Steals <b>passwords</b>"],PLG."/old.plg"=>["Deprecated"=>true,"ModeratorComment"=>"Built in now"],
    PLG."/good.plg"=>["Video"=>"https://example.com"],PLG."/notinstalled.plg"=>["Blacklist"=>true,"ModeratorComment"=>"x"]]);
  blacklistedPluginsInstalled();
  reports("error: Blacklisted plugin bad.plg","warning: Deprecated plugin old.plg");
  contains("Steals <b>passwords</b>",suggestion("bad.plg"));
  contains("Built in now",suggestion("old.plg"));
  ok( ! ran("folder"),"a folder was taken for a plugin");
});
test("blacklistedPluginsInstalled: the address behind a redirect or the edge cache counts",function() {
  pluginFrom("moved.plg","https://github.com/owner/plugins/raw/master/moved.plg");
  pluginFrom("cached.plg","https://apps.example.com/cdn/".PLG."/cached.plg");
  Server::$urls["https://github.com/owner/plugins/raw/master/moved.plg"] = [200,["location"=>PLG."/moved.plg"],""];
  Server::moderation([PLG."/moved.plg"=>["Blacklist"=>true,"ModeratorComment"=>"x"],PLG."/cached.plg"=>["Blacklist"=>true,"ModeratorComment"=>"x"]]);
  blacklistedPluginsInstalled();
  reports("error: Blacklisted plugin moved.plg","error: Blacklisted plugin cached.plg");
});
test("blacklistedPluginsInstalled: flags that only the application feed has",function() {
  foreach ( ["bad","old","good"] as $name ) pluginFrom("$name.plg",PLG."/$name.plg");
  Server::moderation(["x"=>["Video"=>"y"]]);
  $app = function($name,$more=[]) { return $more + ["Plugin"=>true,"PluginURL"=>PLG."/$name.plg","Name"=>"The $name one","Support"=>"https://forums.unraid.net/topic/$name"]; };
  Server::feed([$app("bad",["Blacklist"=>true,"ModeratorComment"=>"Deletes files"]),$app("old",["Deprecated"=>true]),$app("good")]);
  blacklistedPluginsInstalled();
  reports("error: Blacklisted plugin bad.plg","warning: Deprecated plugin old.plg");
  contains("<b>The bad one</b> is blacklisted",suggestion("bad.plg"));
  contains("Reason given: <em>Deletes files</em>",suggestion("bad.plg"));
  contains("https://forums.unraid.net/topic/old",suggestion("old.plg"));
  lacks("Reason given",suggestion("old.plg"));
});
test("blacklistedPluginsInstalled: the feed has the address from before a redirect, and a reason that says nothing is left out",function() {
  $url = "https://github.com/owner/plugins/raw/master/old.plg";
  pluginFrom("old.plg",$url);
  Server::$urls[$url] = [200,["location"=>PLG."/old.plg"],""];
  Server::moderation(["x"=>["Video"=>"y"]]);
  Server::feed([["Plugin"=>true,"PluginURL"=>$url,"Name"=>"Old","Deprecated"=>true]],["deprecated"=>[$url=>"Deprecated application"]]);
  blacklistedPluginsInstalled();
  reports("warning: Deprecated plugin old.plg");
  lacks("Reason given",suggestion("old.plg"));
});
test("blacklistedPluginsInstalled: one entry when both the moderation file and the feed flag a plugin",function() {
  pluginFrom("bad.plg",PLG."/bad.plg");
  pluginFrom("old.plg",PLG."/old.plg");
  Server::moderation([PLG."/bad.plg"=>["Blacklist"=>true,"ModeratorComment"=>"x"],PLG."/old.plg"=>["Deprecated"=>true,"ModeratorComment"=>"x"]]);
  Server::feed([["Plugin"=>true,"PluginURL"=>PLG."/bad.plg","Name"=>"Bad","Blacklist"=>true],["Plugin"=>true,"PluginURL"=>PLG."/old.plg","Name"=>"Old","Deprecated"=>true]]);
  blacklistedPluginsInstalled();
  reports("error: Blacklisted plugin bad.plg","warning: Deprecated plugin old.plg");
});
test("blacklistedPluginsInstalled: the feed is still used when the moderation file could not be downloaded",function() {
  pluginFrom("bad.plg",PLG."/bad.plg");
  blacklistedPluginsInstalled();
  reports("other: Could not check for blacklisted plugins");
  same([],Server::$fetched);
  $GLOBALS['otherWarnings'] = [];
  Server::feed([["Plugin"=>true,"PluginURL"=>PLG."/bad.plg","Name"=>"Bad","Blacklist"=>true]]);
  blacklistedPluginsInstalled();
  reports("other: Could not check for blacklisted plugins","error: Blacklisted plugin bad.plg");
});

# ---- dockerAppsChangedPorts ----

# scan.php does not run this one.  The feed of today has no Networking for most apps, so the entries here are of the old form
function portApp($mode,$ports,$more=[]) {
  return $more + ["Name"=>"App","Repository"=>"owner/app","Support"=>"https://forums.unraid.net/topic/1","Network"=>$mode,
    "Networking"=>["Mode"=>$mode,"Publish"=>[["Port"=>array_map(function($port) { return ["HostPort"=>$port,"ContainerPort"=>$port,"Protocol"=>"tcp"]; },$ports)]]]];
}
function port($private,$public) { return ["IP"=>"172.17.0.2","PrivatePort"=>$private,"PublicPort"=>$public,"NAT"=>true,"Type"=>"tcp"]; }

test("dockerAppsChangedPorts: a container port of the template that is not there",function() {
  Server::container("app",["Ports"=>["80"=>port("80","8080"),"9999"=>port("9999","443")]]);
  Server::container("other",["Ports"=>[]]);
  Server::feed([portApp("bridge",["80","443",""])]);
  dockerAppsChangedPorts();
  reports("error: Docker Application app, Container Port 443 not found or changed on installed application");
});
test("dockerAppsChangedPorts: another network mode than the template",function() {
  Server::container("app",["NetworkMode"=>"bridge"]);
  Server::container("tagged",["Image"=>"owner/tagged:latest","NetworkMode"=>"host"]);
  Server::feed([portApp("host",["80"]),portApp("bridge",[],["Repository"=>"owner/tagged:latest"])]);
  dockerAppsChangedPorts();
  reports("error: Docker Application app is currently set up to run in bridge mode","error: Docker Application tagged is currently set up to run in host mode");
});
test("dockerAppsChangedPorts: the mode is in Network when Networking has none, and custom networks are left out",function() {
  Server::container("app",["NetworkMode"=>"host"]);
  Server::container("custom",["Image"=>"owner/app","NetworkMode"=>"br0"]);
  Server::feed([portApp("host",[],["Networking"=>["Mode"=>""]])]);
  dockerAppsChangedPorts();
  reportsNothing();
});
test("dockerAppsChangedPorts: a comment without the application feed, nothing without docker",function() {
  dockerAppsChangedPorts();
  reportsNothing();
  $GLOBALS['dockerRunning'] = true;
  Server::json("/tmp/fix.common.problems/templates.json",["applist"=>null]);
  dockerAppsChangedPorts();
  reports("other: Could not perform docker application port tests");
});

# ---- HPApresent ----

function hdparm($device,$line) { Server::command("/sbin/hdparm -N /dev/$device 2>&1",["","/dev/$device:"," $line"]); }
function parity($disks) {
  $all = [];
  foreach ( $disks as $name => $disk ) $all[$name] = $disk + ["type"=>"Parity","color"=>"green-on","spundown"=>"0"];
  Server::disks($all);
}
const HPA_ON = "max sectors   = 3907027055/3907029168, HPA is enabled";

test("HPApresent: a parity disk with an HPA",function() {
  parity(["parity"=>["device"=>"sdb"],"parity2"=>["device"=>"sdc"]]);
  hdparm("sdb",HPA_ON);
  hdparm("sdc",HPA_ON);
  HPApresent();
  reports("error: Disk parity has an HPA partition enabled","error: Disk parity2 has an HPA partition enabled");
});
test("HPApresent: no HPA, or a disk that does not tell",function() {
  parity(["parity"=>["device"=>"sdb"],"parity2"=>["device"=>"sdc"]]);
  hdparm("sdb","max sectors   = 3907029168/3907029168, HPA is disabled");
  foreach ( ["SG_IO: bad/missing sense data, sb[]:  70 00 05 00 00 00 00 0a"," the result is questionable"] as $problem ) {
    Server::command("/sbin/hdparm -N /dev/sdc 2>&1",["","/dev/sdc:",$problem," ".HPA_ON]);
    HPApresent();
  }
  reportsNothing();
});
test("HPApresent: only parity disks are asked, and not an empty slot",function() {
  parity(["parity"=>["device"=>""],"disk1"=>["device"=>"sdd","type"=>"Data"],"cache"=>["device"=>"sde","type"=>"Cache"],"flash"=>["device"=>"sda","type"=>"Flash"]]);
  Server::command("hdparm",[" ".HPA_ON]);
  HPApresent();
  reportsNothing();
  ok( ! ran("hdparm"),"hdparm was run");
});
test("HPApresent: a disk that is spun down stays so, unless the settings allow to spin it up",function() {
  parity(["parity"=>["device"=>"sdb","color"=>"green-blink"],"parity2"=>["device"=>"sdc","spundown"=>"1"]]);
  Server::command("hdparm",[" ".HPA_ON]);
  HPApresent();
  ok( ! ran("hdparm"),"hdparm was run");
  $GLOBALS['fixSettings']['disableSpinUp'] = "false";
  HPApresent();
  reports("error: Disk parity has an HPA","error: Disk parity2 has an HPA");
});
