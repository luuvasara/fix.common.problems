<?php
# Checks of cache, shares, disks and installed plugins
require PLUGIN."/include/helpers.php";
require PLUGIN."/include/tests.php";

# ---- cacheFloorTests (scan.php does not run it) ----

function cacheFloor($floor,$free=5e11,$size=1e12) {
  Server::ini("/var/local/emhttp/var.ini",["shareCacheFloor"=>$floor]);
  Server::folder("/mnt/cache");
  Server::$space["/mnt/cache"] = [$free,$size];
  cacheFloorTests();
}

test("cacheFloorTests: a floor below the free space, or none",function() {
  foreach ( ["2000000","","0","100gb","1tb"] as $floor ) cacheFloor($floor,1e12,2e12);
  reportsNothing();
});
test("cacheFloorTests: a number without a unit is in KiB",function() {
  cacheFloor("2000000",2048000000);
  reportsNothing();
  cacheFloor("2000000",2047999999);
  reports("warning: Cache Disk free space is less than the cache floor setting");
});
test("cacheFloorTests: the units",function() {
  foreach ( ["kb"=>1e3,"mb"=>1e6,"gb"=>1e9,"tb"=>1e12] as $unit => $bytes ) {
    unset($GLOBALS['warnings']);
    cacheFloor("3$unit",3*$bytes,1e13);
    reportsNothing();
    cacheFloor("3$unit",3*$bytes-1,1e13);
    reports("warning: Cache Disk free space is less than the cache floor setting");
  }
});
test("cacheFloorTests: a floor above the size of the cache",function() {
  cacheFloor("1tb",9e11,1e12);
  reports("warning: Cache Disk free space");
  unset($GLOBALS['warnings']);
  cacheFloor("2tb",9e11,1e12);
  reports("error: Cache Floor Size (calculated to 2000000000000 bytes) is larger than your cache drive");
});
test("cacheFloorTests: an unknown unit, also without a cache",function() {
  Server::ini("/var/local/emhttp/var.ini",["shareCacheFloor"=>"100XB"]);
  cacheFloorTests();
  reports("error: An improper suffix xb was use");
});
# the unit is made lower case, and then not found in "100GB" to be removed
knownBug("cacheFloorTests: a unit in capitals gives no PHP warning",'A non-numeric value encountered',function() {
  cacheFloor("100GB",2e11);
  reportsNothing();
});

# ---- sharePermission (scan.php does not run it) ----

test("sharePermission: only shares that are not 0777",function() {
  $GLOBALS['shareList'][] = "gone";
  Server::share("good"); Server::share("closed"); Server::share("sticky");
  chmod("/mnt/user/good",0777); chmod("/mnt/user/closed",0755); chmod("/mnt/user/sticky",01777);
  sharePermission();
  reports("warning: Share closed has non-standard permissions set","warning: Share sticky has non-standard permissions set");
  contains("<b>0755</b>",suggestion("closed"));
});

# ---- uncleanReboot (scan.php does not run it) ----

test("uncleanReboot: until it is acknowledged",function() {
  uncleanReboot();
  reportsNothing();
  Server::file("/tmp/fix.common.problems/resetCheckFlag");
  uncleanReboot();
  reports("error: unclean shutdown detected of your server");
  contains("acknowledgeUncleanReboot(",suggestion("unclean"));
});

# ---- cacheOnlyNoCache ----

test("cacheOnlyNoCache: a cache-only share without a cache drive, before pools existed",function() {
  $GLOBALS['unRaidVersion'] = "6.8.3";
  Server::share("new",null);
  Server::share("appdata",["shareUseCache"=>"only"]);
  Server::share("media",["shareUseCache"=>"yes"]);
  cacheOnlyNoCache();
  reports("error: Share appdata set to use cache only, but the cache drive is not present");
  contains("Share?name=appdata",suggestion("appdata"));
});
test("cacheOnlyNoCache: not with a cache drive, and not since pools exist",function() {
  Server::share("appdata",["shareUseCache"=>"only"]);
  foreach ( ["6.9.0","7.2.0"] as $GLOBALS['unRaidVersion'] ) cacheOnlyNoCache();
  $GLOBALS['unRaidVersion'] = "6.8.3";
  Server::folder("/mnt/cache");
  cacheOnlyNoCache();
  reportsNothing();
});

# ---- shareNameSameAsDiskName ----

test("shareNameSameAsDiskName: a share with the name of a disk or pool",function() {
  Server::disks(["parity"=>["type"=>"Parity"],"disk1"=>[],"disk2"=>[],"cache"=>["type"=>"Cache"],"flash"=>["type"=>"Flash"]]);
  foreach ( ["parity","disk1","disk10","cache","media"] as $share ) Server::share($share);
  shareNameSameAsDiskName();
  reports("error: Share disk1 is identically named to a disk share","error: Share cache is identically named to a disk share");
});

# ---- inotifyToolsNerdPack (scan.php does not run it) ----

test("inotifyToolsNerdPack: set to install, since 6.3.0-rc6 has it",function() {
  $settings = ["iperf-3.1.3-x86_64-1"=>"yes","inotify-tools-3.14-x86_64-1"=>"yes"];
  inotifyToolsNerdPack();
  Server::ini("/boot/config/plugins/NerdPack/NerdPack.cfg",$settings);
  $GLOBALS['unRaidVersion'] = "6.3.0-rc5";
  inotifyToolsNerdPack();
  reportsNothing();
  $GLOBALS['unRaidVersion'] = "6.3.0-rc6";
  inotifyToolsNerdPack();
  reports("warning: inotify-tools set to install");
});
test("inotifyToolsNerdPack: other packages, or not set to install",function() {
  Server::ini("/boot/config/plugins/NerdPack/NerdPack.cfg",["iperf-3.1.3-x86_64-1"=>"yes","inotify-tools-3.14-x86_64-1"=>"no"]);
  inotifyToolsNerdPack();
  reportsNothing();
});

# ---- inotifyExhausted ----

test("inotifyExhausted: a file cannot be watched",function() {
  Server::file("/usr/bin/inotifywatch");
  Server::command("inotifywatch",[],1);
  inotifyExhausted();
  reports("warning: Possibly out of inotify watches");
  same([],glob("/tmp/*.tmp"),"files left in /tmp");
});
test("inotifyExhausted: watching works, or the program is not there",function() {
  Server::command("inotifywatch",[],127);
  inotifyExhausted();
  Server::file("/usr/bin/inotifywatch");
  Server::command("inotifywatch",[],0);
  inotifyExhausted();
  reportsNothing();
  ok(ran("inotifywatch /tmp/"),"nothing was watched");
});

# ---- reiserCache ----

test("reiserCache: an SSD cache with ReiserFS",function() {
  $GLOBALS['unRaidVersion'] = "6.10.3";
  $cache = ["type"=>"Cache","fsType"=>"reiserfs"];
  Server::disks(["disk1"=>["fsType"=>"reiserfs"],"cache"=>["rotational"=>"1"] + $cache]);
  reiserCache();
  Server::disks(["cache"=>["rotational"=>"0","fsType"=>"xfs"] + $cache]);
  reiserCache();
  Server::disks(["disk1"=>[]]);
  reiserCache();
  reportsNothing();
  Server::disks(["cache"=>["rotational"=>"0"] + $cache]);
  reiserCache();
  reports("warning: SSD Cache Drive formatted as reiserFS");
});
test("reiserCache: any disk with ReiserFS since 6.11",function() {
  Server::disks(["parity"=>["type"=>"Parity","fsType"=>""],"disk1"=>["fsType"=>"reiserfs"],"disk2"=>["fsType"=>"xfs"],"disk3"=>["fsType"=>"reiserfs"]]);
  foreach ( ["6.11.0","7.2.0"] as $GLOBALS['unRaidVersion'] ) {
    unset($GLOBALS['errors']);
    reiserCache();
    reports("error: on disk1 reiserfs","error: on disk3 reiserfs");
  }
});
# only "reiserfs" is compared; an encrypted disk has "luks:reiserfs"
knownBug("reiserCache: an encrypted disk with ReiserFS",'with "luks:reiserfs"',function() {
  forEachCase(["reiserfs","luks:reiserfs"],function($type) {
    Server::disks(["disk1"=>["fsType"=>$type]]);
    reiserCache();
    reports("error: on disk1");
  });
});

# ---- SSDcacheNoTrim ----

const NO_TRIM = "warning: Dynamix SSD Trim Plugin Not installed";
function ssdPool($changes=[]) { return $changes + ["type"=>"Cache","rotational"=>"0","fsType"=>"xfs"]; }

test("SSDcacheNoTrim: an SSD cache before 6.9",function() {
  $GLOBALS['unRaidVersion'] = "6.8.3";
  Server::disks(["cache"=>ssdPool()]);
  SSDcacheNoTrim();
  reports(NO_TRIM);
});
test("SSDcacheNoTrim: before 6.9 not for a hard drive, an empty slot, or with the plugin",function() {
  $GLOBALS['unRaidVersion'] = "6.8.3";
  Server::disks(["cache"=>ssdPool(["rotational"=>"1"])]);
  SSDcacheNoTrim();
  Server::disks(["cache"=>ssdPool(["rotational"=>"","device"=>"","fsType"=>"auto","status"=>"DISK_NP"])]);
  SSDcacheNoTrim();
  Server::disks(["cache"=>ssdPool()]);
  Server::plugin("dynamix.ssd.trim.plg");
  SSDcacheNoTrim();
  reportsNothing();
});
test("SSDcacheNoTrim: any SSD pool from 6.9 to 6.11.0-rc3, reported once",function() {
  Server::disks(["fast"=>ssdPool(),"vms"=>ssdPool()]);
  foreach ( ["6.9.0","6.10.3","6.11.0-rc3"] as $GLOBALS['unRaidVersion'] ) {
    unset($GLOBALS['warnings']);
    SSDcacheNoTrim();
    reports(NO_TRIM);
  }
});
test("SSDcacheNoTrim: Unraid does the trim itself since 6.11.0-rc4",function() {
  Server::disks(["fast"=>ssdPool()]);
  foreach ( ["6.11.0-rc4","6.11.0","7.2.0"] as $GLOBALS['unRaidVersion'] ) SSDcacheNoTrim();
  reportsNothing();
});
test("SSDcacheNoTrim: pools from 6.9 on that need no trim plugin",function() {
  $GLOBALS['unRaidVersion'] = "6.10.3";
  foreach ( [["type"=>"Data"],["rotational"=>"1"],["fsType"=>""],["fsType"=>"btrfs"],["fsType"=>"luks:btrfs"],["status"=>"DISK_NP"]] as $other ) {
    Server::disks(["fast"=>ssdPool($other)]);
    SSDcacheNoTrim();
    same([],found()['warning'],json_encode($other));
  }
  Server::disks(["fast"=>ssdPool()]);
  Server::plugin("dynamix.ssd.trim.plg");
  SSDcacheNoTrim();
  reportsNothing();
});

# ---- statsButNoPreclear ----

test("statsButNoPreclear: the statistics plugin without Preclear",function() {
  statsButNoPreclear();
  Server::plugin("preclear.disk.plg");
  statsButNoPreclear();
  Server::plugin("statistics.sender.plg");
  statsButNoPreclear();
  reportsNothing();
  unlink("/var/log/plugins/preclear.disk.plg");
  statsButNoPreclear();
  reports("warning: Statistics installed");
});

# ---- moverLogging ----

test("moverLogging: switched on",function() {
  Server::folder("/mnt/cache");
  foreach ( ["yes","Yes"] as $value ) {
    unset($GLOBALS['otherWarnings']);
    Server::ini("/boot/config/share.cfg",["shareMoverSchedule"=>"40 3 * * *","shareMoverLogging"=>$value]);
    moverLogging();
    reports("other: Mover logging is enabled");
  }
});
test("moverLogging: switched off, not set, or no pool to move from",function() {
  Server::folder("/mnt/cache");
  moverLogging();
  Server::ini("/boot/config/share.cfg",["shareMoverSchedule"=>"40 3 * * *"]);
  moverLogging();
  Server::ini("/boot/config/share.cfg",["shareMoverLogging"=>"no"]);
  moverLogging();
  rmdir("/mnt/cache");
  Server::ini("/boot/config/share.cfg",["shareMoverLogging"=>"yes"]);
  moverLogging();
  reportsNothing();
});
# the check stops when there is no /mnt/cache
knownBug("moverLogging: with a pool that is not named cache",'with "fast"',function() {
  Server::ini("/boot/config/share.cfg",["shareMoverLogging"=>"yes"]);
  forEachCase(["cache","fast"],function($pool) {
    Server::disks([$pool=>["type"=>"Cache"]]);
    Server::file("/boot/config/pools/$pool.cfg");
    Server::folder("/mnt/$pool");
    moverLogging();
    reports("other: Mover logging is enabled");
    rmdir("/mnt/$pool");
  });
});

# ---- phpWarnings ----

test("phpWarnings: switched on in Tips and Tweaks, while that is installed",function() {
  $settings = "/boot/config/plugins/tips.and.tweaks/tips.and.tweaks.cfg";
  Server::ini($settings,["PHP_WARNINGS"=>"yes"]);
  phpWarnings();
  Server::plugin("tips.and.tweaks.plg");
  foreach ( [["PHP_WARNINGS"=>"no"],["CPU_GOVERNOR"=>"powersave"]] as $other ) { Server::ini($settings,$other); phpWarnings(); }
  unlink($settings);
  phpWarnings();
  reportsNothing();
  Server::ini($settings,["PHP_WARNINGS"=>"yes"]);
  phpWarnings();
  reports("other: PHP Warnings are enabled");
});

# ---- invalidIncludedDisk ----

test("invalidIncludedDisk: each included disk that is not there",function() {
  Server::folder("/mnt/disk1","/mnt/disk2");
  Server::share("media",["shareInclude"=>"disk1,disk3,disk4"]);
  Server::share("photos",["shareInclude"=>"disk1,disk2"]);
  Server::share("all");
  Server::share("new",null);
  invalidIncludedDisk();
  reports("error: Share media has disk3 set in its included disk settings","error: Share media has disk4 set in its included disk settings");
  contains("Share?name=media",suggestion("disk3"));
});
test("invalidIncludedDisk: not while the array is stopped",function() {
  Server::share("media",["shareInclude"=>"disk3"]);
  rmdir("/mnt/user/media");
  rmdir("/mnt/user");
  invalidIncludedDisk();
  reportsNothing();
});

# ---- writeCacheDisabled ----

function drive($changes=[]) { return $changes + ["color"=>"green-on","spundown"=>"0"]; }
function writeCache($device,$state) { Server::command("hdparm -W /dev/$device ",[" write-caching =  $state"]); }

test("writeCacheDisabled: the drives that have it off",function() {
  Server::disks(["parity"=>drive(["device"=>"sdb","type"=>"Parity"]),"disk1"=>drive(["device"=>"sdc"]),"disk2"=>drive(["device"=>"sdd"]),"cache"=>drive(["device"=>"nvme0n1","type"=>"Cache"])]);
  writeCache("sdb","0 (off)"); writeCache("sdc","1 (on)"); writeCache("sdd","not supported");
  writeCacheDisabled();
  reports("warning: Write Cache is disabled on parity");
});
test("writeCacheDisabled: not for the flash drive and slots without a drive",function() {
  Server::disks(["flash"=>drive(["device"=>"sda","type"=>"Flash"]),"disk1"=>drive(["device"=>"","status"=>"DISK_NP_DSBL","color"=>"red-off"]),"disk2"=>drive(["device"=>"sdz","status"=>"DISK_NP","color"=>"grey-off"])]);
  Server::command("hdparm",[" write-caching =  0 (off)"]);
  writeCacheDisabled();
  reportsNothing();
});
test("writeCacheDisabled: a sleeping drive is only asked when the user allows that",function() {
  Server::disks(["disk1"=>drive(["device"=>"sdb","color"=>"green-blink"]),"disk2"=>drive(["device"=>"sdc","spundown"=>"1"])]);
  Server::command("hdparm",[" write-caching =  0 (off)"]);
  writeCacheDisabled();
  reportsNothing();
  ok(! ran("hdparm"),"a sleeping drive was asked");
  $GLOBALS['fixSettings']['disableSpinUp'] = "false";
  writeCacheDisabled();
  reports("warning: disabled on disk1","warning: disabled on disk2");
});

# ---- templateURLMissing: here and not in TemplatesTest.php, because PHP can run it only once per process ----

# 'applist' is read without a test whether it is there
knownBug("templateURLMissing: the application feed was not downloaded",'Undefined array key "applist"',function() {
  $GLOBALS['dockerRunning'] = true;
  templateURLMissing();
  reports("other: Could not perform");
});
