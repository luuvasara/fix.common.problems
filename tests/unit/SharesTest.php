<?php
# Shares, pools and the array
require PLUGIN."/include/helpers.php";
require PLUGIN."/include/tests.php";

function pools(...$names) {
  $disks = ["disk1"=>[]];
  foreach ( $names as $name ) { $disks[$name] = ["type"=>"Cache"]; Server::folder("/mnt/$name"); }
  Server::disks($disks);
}
function appdataPath($path) { Server::ini("/boot/config/docker.cfg",["DOCKER_ENABLED"=>"yes","DOCKER_APP_CONFIG_PATH"=>$path]); }
function globalShares($include,$exclude) { Server::ini("/boot/config/share.cfg",["shareUser"=>"e","shareUserInclude"=>$include,"shareUserExclude"=>$exclude]); }

# ---- isArrayStarted ----

test("isArrayStarted: nothing while the array runs",function() {
  isArrayStarted();
  reportsNothing();
});
test("isArrayStarted: a comment when the array is stopped",function() {
  $GLOBALS['unRaidVars'] = ["mdState"=>"STOPPED"];
  isArrayStarted();
  reports("other: Array is not started");
});

# ---- impliedArrayFilesOnCache ----

test("impliedArrayFilesOnCache: a share that was never saved, with files on the cache",function() {
  Server::share("my media",null,["cache"]);
  Server::share("other",null,["disk1"]);
  impliedArrayFilesOnCache();
  reports("warning: Share my media is an implied array-only share");
  contains("name=my+media",suggestion("my media"));
});
test("impliedArrayFilesOnCache: Unraid's own setting of the share decides",function() {
  $states = [];
  foreach ( ["only","prefer","yes","no"] as $use ) {
    Server::share("share-$use",null,["cache"]);
    $states["share-$use"] = ["name"=>"share-$use","useCache"=>$use];
  }
  Server::ini("/var/local/emhttp/shares.ini",$states);
  impliedArrayFilesOnCache();
  reports("warning: Share share-no is an implied");
});
test("impliedArrayFilesOnCache: a saved share and a hidden folder are not implied shares",function() {
  Server::share("saved",["shareUseCache"=>"no"],["cache"]);
  Server::share(".Recycle.Bin",null,["cache"]);
  impliedArrayFilesOnCache();
  reportsNothing();
});
test("impliedArrayFilesOnCache: only a server with an array has array-only shares",function() {
  Server::share("media",null,["cache"]);
  foreach ( ["0","2"] as $slots ) {
    $GLOBALS['unRaidVars']['SYS_ARRAY_SLOTS'] = $slots;
    impliedArrayFilesOnCache();
    reportsNothing();
  }
  $GLOBALS['unRaidVars']['SYS_ARRAY_SLOTS'] = "3";
  impliedArrayFilesOnCache();
  reports("warning: Share media is an implied");
});

# ---- cacheOnlyFilesOnArray ----

test("cacheOnlyFilesOnArray: only a cache-only share with files on the array",function() {
  Server::share("my apps",["shareUseCache"=>"only"],["cache","user0"]);
  foreach ( ["prefer","yes","no"] as $use ) Server::share("share-$use",["shareUseCache"=>$use],["user0"]);
  Server::share("clean",["shareUseCache"=>"only"],["cache"]);
  Server::share("unsaved",null,["user0"]);
  Server::share(".hidden",["shareUseCache"=>"only"],["user0"]);
  cacheOnlyFilesOnArray();
  reports("warning: Share my apps set to cache-only, but files / folders exist on the array");
  contains("name=my+apps",suggestion("my apps"));
});
test("cacheOnlyFilesOnArray: an empty folder on the array is fine",function() {
  Server::share("apps",["shareUseCache"=>"only"]);
  Server::folder("/mnt/user0/apps");
  cacheOnlyFilesOnArray();
  reportsNothing();
});

# ---- arrayOnlyFilesOnCache ----

test("arrayOnlyFilesOnCache: only an array-only share with files on the cache",function() {
  Server::share("my media",["shareUseCache"=>"no"],["cache","user0"]);
  foreach ( ["prefer","yes","only"] as $use ) Server::share("share-$use",["shareUseCache"=>$use],["cache"]);
  Server::share("clean",["shareUseCache"=>"no"],["user0"]);
  Server::share("unsaved",null,["cache"]);
  Server::share(".hidden",["shareUseCache"=>"no"],["cache"]);
  arrayOnlyFilesOnCache();
  reports("warning: Share my media set to not use the cache, but files / folders exist on the cache drive");
  contains("name=my+media",suggestion("my media"));
});
test("arrayOnlyFilesOnCache: an empty folder on the cache is fine",function() {
  Server::share("media",["shareUseCache"=>"no"]);
  Server::folder("/mnt/cache/media");
  arrayOnlyFilesOnCache();
  reportsNothing();
});
test("arrayOnlyFilesOnCache: the comment line of the settings file is not read as a setting",function() {
  Server::share("media",null,["cache"]);
  Server::file("/boot/config/shares/media.cfg","# Generated settings (don't edit):\r\nshareComment=\"\"\r\nshareUseCache=\"no\"\r\n");
  arrayOnlyFilesOnCache();
  reports("warning: Share media set to not use the cache");
});

# ---- wrongCachePoolFiles ----

test("wrongCachePoolFiles: files on a pool the share does not use",function() {
  pools("fast","bulk");
  foreach ( ["yes","prefer","only"] as $use ) Server::share("share-$use",["shareUseCache"=>$use,"shareCachePool"=>"fast"],["fast","bulk"]);
  wrongCachePoolFiles();
  reports("warning: Share share-yes set to use pool fast, but files / folders exist on the bulk pool",
    "warning: Share share-prefer set to use pool fast, but files / folders exist on the bulk pool",
    "warning: Share share-only set to use pool fast, but files / folders exist on the bulk pool");
});
test("wrongCachePoolFiles: nothing for files on the share's own pool, or for a share without a pool",function() {
  pools("fast","bulk");
  Server::share("media",["shareUseCache"=>"yes","shareCachePool"=>"fast"],["fast","disk1"]);
  Server::share("array",["shareUseCache"=>"no","shareCachePool"=>""],["bulk"]);
  Server::share("unsaved",null,["bulk"]);
  wrongCachePoolFiles();
  reportsNothing();
});
test("wrongCachePoolFiles: a share saved before pools had names uses the pool cache",function() {
  pools("cache","fast");
  Server::share("media",["shareUseCache"=>"yes"],["cache","fast"]);
  wrongCachePoolFiles();
  reports("warning: Share media set to use pool cache, but files / folders exist on the fast pool");
});
test("wrongCachePoolFiles: the secondary pool belongs to the share too",function() {
  pools("fast","bulk","third");
  Server::share("media",["shareUseCache"=>"yes","shareCachePool"=>"fast","shareCachePool2"=>"bulk"],["fast","bulk","third"]);
  wrongCachePoolFiles();
  reports("warning: Share media set to use pool fast, but files / folders exist on the third pool");
});
test("wrongCachePoolFiles: a secondary pool that is left in the settings does not count for a pool-only share",function() {
  pools("fast","bulk");
  Server::share("media",["shareUseCache"=>"only","shareCachePool"=>"fast","shareCachePool2"=>"bulk"],["bulk"]);
  Server::share("apps",["shareUseCache"=>"only","shareCachePool"=>"fast","shareCachePool2"=>"gone"],["fast"]);
  wrongCachePoolFiles();
  reports("warning: Share media set to use pool fast, but files / folders exist on the bulk pool");
});
test("wrongCachePoolFiles: a pool that does not exist, as primary or as secondary",function() {
  pools("fast");
  Server::share("media",["shareUseCache"=>"yes","shareCachePool"=>"old"],["fast"]);
  Server::share("apps",["shareUseCache"=>"prefer","shareCachePool"=>"fast","shareCachePool2"=>"older"],["fast"]);
  wrongCachePoolFiles();
  reports("warning: Share media references non existent pool old","warning: Share apps references non existent pool older");
});
test("wrongCachePoolFiles: array disks and pools without a device are not looked at",function() {
  pools("fast");
  Server::disks(["disk1"=>[],"fast"=>["type"=>"Cache"],"empty"=>["type"=>"Cache","status"=>"DISK_NP"]]);
  Server::share("media",["shareUseCache"=>"yes","shareCachePool"=>"fast"],["disk1","empty"]);
  wrongCachePoolFiles();
  reportsNothing();
});
test("wrongCachePoolFiles: nothing on a server without pools",function() {
  pools();
  Server::share("media",["shareUseCache"=>"yes","shareCachePool"=>"cache"],["disk1"]);
  wrongCachePoolFiles();
  reportsNothing();
});
test("wrongCachePoolFiles: from Unraid 6.9.2, and File Manager is suggested from 6.10",function() {
  pools("fast","bulk");
  Server::share("media",["shareUseCache"=>"yes","shareCachePool"=>"fast"],["bulk"]);
  $GLOBALS['unRaidVersion'] = "6.9.1";
  wrongCachePoolFiles();
  reportsNothing();
  $GLOBALS['unRaidVersion'] = "6.9.2";
  wrongCachePoolFiles();
  reports("warning: exist on the bulk pool");
  lacks("File Manager",suggestion("Share media"));
  $GLOBALS['warnings'] = [];
  $GLOBALS['unRaidVersion'] = "6.10.0";
  wrongCachePoolFiles();
  contains("Dynamix File Manager",suggestion("Share media"));
});

# ---- sameShareDifferentCase ----

# Only one of the two folders is made: the disk of a Mac cannot hold both
test("sameShareDifferentCase: two shares that only differ in case",function() {
  Server::folder("/mnt/user/media","/mnt/user/other");
  $GLOBALS['shareList'] = ["Media","other"];
  sameShareDifferentCase();
  reports("error: Same share (Media) exists in a different case");
});
test("sameShareDifferentCase: different names are fine",function() {
  Server::share("media");
  Server::share("media2");
  Server::share("medi");
  sameShareDifferentCase();
  reportsNothing();
});

# ---- dockerAppdataCacheOnly ----

test("dockerAppdataCacheOnly: the appdata share has to stay on the cache",function() {
  Server::folder("/mnt/cache");
  appdataPath("/mnt/user/appdata/");
  foreach ( ["only"=>false,"prefer"=>false,"yes"=>true,"no"=>true] as $use => $wrong ) {
    $GLOBALS['errors'] = [];
    Server::share("appdata",["shareUseCache"=>$use]);
    dockerAppdataCacheOnly();
    $wrong ? reports("error: Default docker appdata location is not a cache-only share") : reportsNothing();
  }
});
test("dockerAppdataCacheOnly: the share is the first folder of the path",function() {
  Server::folder("/mnt/cache");
  appdataPath("/mnt/user/docker/appdata/");
  Server::share("docker",["shareUseCache"=>"yes"]);
  Server::share("appdata",["shareUseCache"=>"only"]);
  dockerAppdataCacheOnly();
  reports("error: Default docker appdata location is not a cache-only share");
  contains("name=docker",suggestion("Default docker appdata"));
});
test("dockerAppdataCacheOnly: nothing without a cache, for a path on a disk, no path, or a share that was never saved",function() {
  Server::share("appdata",["shareUseCache"=>"no"]);
  appdataPath("/mnt/user/appdata/");
  dockerAppdataCacheOnly();
  Server::folder("/mnt/cache");
  foreach ( ["/mnt/cache/appdata/","","/mnt/user/unsaved/"] as $path ) {
    appdataPath($path);
    dockerAppdataCacheOnly();
  }
  reportsNothing();
});

# ---- shareIncludeExcludeSet, shareIncludeExcludeSameDisk ----

test("shareIncludeExcludeSet: a share with both lists",function() {
  Server::share("my media",["shareInclude"=>"disk1,disk2","shareExclude"=>"disk3"]);
  Server::share("included",["shareInclude"=>"disk1"]);
  Server::share("excluded",["shareExclude"=>"disk1"]);
  Server::share("neither");
  Server::share("unsaved",null);
  shareIncludeExcludeSet();
  reports("warning: Share my media is set for both included (disk1,disk2) and excluded (disk3) disks");
  contains("name=my+media",suggestion("my media"));
});
test("shareIncludeExcludeSet: the global settings with both lists",function() {
  foreach ( [["disk1",""],["","disk1"],["",""]] as [$include,$exclude] ) {
    globalShares($include,$exclude);
    shareIncludeExcludeSet();
    reportsNothing();
  }
  globalShares("disk1","disk2");
  shareIncludeExcludeSet();
  reports("warning: Global Share Settings is set for both included (disk1) and excluded (disk2) disks");
});
test("shareIncludeExcludeSameDisk: every disk that is in both lists of a share",function() {
  Server::share("media",["shareInclude"=>"disk1,disk2,disk3","shareExclude"=>"disk3,disk4,disk1"]);
  Server::share("different",["shareInclude"=>"disk1","shareExclude"=>"disk10"]);
  Server::share("included",["shareInclude"=>"disk1"]);
  Server::share("excluded",["shareExclude"=>"disk1"]);
  Server::share("unsaved",null);
  shareIncludeExcludeSameDisk();
  reports("error: Share media has the same disk (disk1) set","error: Share media has the same disk (disk3) set");
});
test("shareIncludeExcludeSameDisk: a disk in both lists of the global settings",function() {
  Server::share("media");
  foreach ( [["disk1",""],["","disk1"],["disk1","disk2"]] as [$include,$exclude] ) {
    globalShares($include,$exclude);
    shareIncludeExcludeSameDisk();
    reportsNothing();
  }
  globalShares("disk1,disk2","disk2");
  shareIncludeExcludeSameDisk();
  reports("error: Share Global Share Settings has the same disk (disk2) set");
});
# The global part uses $share of the loop before it, which does not exist when there are no shares
knownBug("shareIncludeExcludeSameDisk: the global settings are checked without PHP warnings while the array is stopped",'Undefined variable $share',function() {
  globalShares("disk1,disk2","disk2");
  shareIncludeExcludeSameDisk();
  reports("error: Share Global Share Settings has the same disk (disk2) set");
});

# ---- a settings file that a crash left empty ----

# These functions read shareUseCache without looking whether it is there
foreach ( ["cacheOnlyFilesOnArray","arrayOnlyFilesOnCache"] as $check ) {
  knownBug("$check: no PHP warning for an empty share settings file",'Undefined array key "shareUseCache"',function() use ($check) {
    Server::share("media",null,["disk1"]);
    Server::file("/boot/config/shares/media.cfg");
    $check();
    reportsNothing();
  });
}
knownBug("dockerAppdataCacheOnly: no PHP warning for an empty share settings file",'Undefined array key "shareUseCache"',function() {
  Server::folder("/mnt/cache");
  appdataPath("/mnt/user/appdata/");
  Server::share("appdata",null);
  Server::file("/boot/config/shares/appdata.cfg");
  dockerAppdataCacheOnly();
  reports("error: Default docker appdata location is not a cache-only share");
});
# The same with shareUserInclude and shareUserExclude
foreach ( ["shareIncludeExcludeSet","shareIncludeExcludeSameDisk"] as $check ) {
  knownBug("$check: no PHP warning for empty global share settings",'Undefined array key "shareUser',function() use ($check) {
    Server::file("/boot/config/share.cfg");
    $check();
    reportsNothing();
  });
}
test("wrongCachePoolFiles, shareIncludeExcludeSet, shareIncludeExcludeSameDisk: an empty share settings file is skipped",function() {
  pools("fast");
  Server::share("media",null,["fast"]);
  Server::file("/boot/config/shares/media.cfg");
  wrongCachePoolFiles();
  shareIncludeExcludeSet();
  shareIncludeExcludeSameDisk();
  reportsNothing();
});

# ---- illegalShareName ----

test("illegalShareName: each character that Windows does not allow",function() {
  foreach ( ['\\',"/",":","*","?",'"',"<",">","|"] as $character ) {
    $GLOBALS['errors'] = [];
    $GLOBALS['shareList'] = ["a{$character}b"];
    illegalShareName();
    same(1,count($GLOBALS['errors']),"errors for $character");
    contains("contains the $character character",html_entity_decode($GLOBALS['errors'][0]['error']));
  }
});
test("illegalShareName: a name of spaces, and a dot at the end",function() {
  $GLOBALS['shareList'] = ["  ","media."];
  illegalShareName();
  reports("error: contains only spaces","error: Share media. ends with the . character");
});
test("illegalShareName: usual names are fine",function() {
  $GLOBALS['shareList'] = ["media","My Files (2024)","a.b","it's","Ünïcode",".hidden","-_&#%"];
  illegalShareName();
  reportsNothing();
});
# strpos() gives 0 for the first character, and the comparison with false takes that as not found
knownBug("illegalShareName: an illegal character at the start of the name",'with "?media"',function() {
  forEachCase(["my?media","?media"],function($name) {
    $GLOBALS['shareList'] = [$name];
    illegalShareName();
    reports("error: Share $name contains the ? character");
  });
});
