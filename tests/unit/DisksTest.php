<?php
# Disks, the flash drive, and the file systems that can fill up
require PLUGIN."/include/helpers.php";
require PLUGIN."/include/tests.php";

# disks.ini with the fields that emhttp writes for every slot
function disksIni($disks) {
  $all = [];
  foreach ( $disks as $name => $disk ) $all[$name] = $disk + ["id"=>"WDC_WD80EFAX-$name","idSb"=>"WDC_WD80EFAX-$name","color"=>"green-on","spundown"=>"0","fsError"=>""];
  Server::disks($all);
}
# what "df $path" prints
function df($path,$percent) {
  Server::command('~^df '.$path.'$~',["Filesystem     1K-blocks   Used Available Use% Mounted on","tmpfs             131072  12345    118727  $percent% $path"]);
}
# a place in /mnt that is there but cannot be written to, also for root
function readOnlyDrive($drive) { Server::broken("/mnt/$drive"); }
function filesOn($folder) { return array_values(array_diff(scandir($folder),[".",".."])); }

# ---- writeToDriveTest ----

test("writeToDriveTest: drives that can be written to, and nothing is left on them",function() {
  disksIni(["parity"=>["type"=>"Parity"],"disk1"=>[],"cache"=>["type"=>"Cache"],"flash"=>["type"=>"Flash"]]);
  Server::folder("/mnt/disk1","/mnt/cache","/mnt/disks","/mnt/remotes","/mnt/addons","/mnt/rootshare","/mnt/RecycleBin","/var/lib/docker/tmp");
  $GLOBALS['dockerRunning'] = true;
  writeToDriveTest();
  reportsNothing();
  foreach ( ["/mnt/disk1","/mnt/cache","/var/lib/docker/tmp"] as $folder ) same([],filesOn($folder),$folder);
});
test("writeToDriveTest: a drive that cannot be written to",function() {
  disksIni(["disk1"=>[],"disk2"=>[],"cache"=>["type"=>"Cache"]]);
  Server::folder("/mnt/disk1");
  readOnlyDrive("disk2");
  readOnlyDrive("cache");
  writeToDriveTest();
  reports("error: Unable to write to disk2","error: Unable to write to cache");
});
test("writeToDriveTest: a drive that is spun down is only tested when the settings allow to spin it up",function() {
  disksIni(["disk1"=>["color"=>"green-blink"],"disk2"=>["spundown"=>"1"]]);
  readOnlyDrive("disk1");
  readOnlyDrive("disk2");
  writeToDriveTest();
  reportsNothing();
  $GLOBALS['fixSettings']['disableSpinUp'] = "false";
  writeToDriveTest();
  reports("error: Unable to write to disk1","error: Unable to write to disk2");
});
test("writeToDriveTest: files and folders in /mnt that are not drives",function() {
  disksIni(["parity"=>["type"=>"Parity"],"disk1"=>[],"disk2"=>["status"=>"DISK_NP","id"=>""]]);
  Server::folder("/mnt/disk1","/mnt/disk2","/mnt/parity","/mnt/plex");
  Server::file("/mnt/backup.log");
  writeToDriveTest();
  reports("error: File backup.log present within /mnt","error: Invalid folder disk2","error: Invalid folder parity","error: Invalid folder plex");
  same([],filesOn("/mnt/plex"));
});
test("writeToDriveTest: an emulated disk, and a pool without its first device, are still drives",function() {
  disksIni(["disk1"=>["status"=>"DISK_NP_DSBL","id"=>"","color"=>"red-off"],"fast"=>["type"=>"Cache","status"=>"DISK_NP","id"=>""],"fast2"=>["type"=>"Cache"]]);
  Server::folder("/mnt/disk1","/mnt/fast");
  writeToDriveTest();
  reportsNothing();
});
test("writeToDriveTest: a docker image that cannot be written to",function() {
  disksIni(["disk1"=>[]]);
  writeToDriveTest();
  reportsNothing();
  $GLOBALS['dockerRunning'] = true;
  writeToDriveTest();
  reports("error: Unable to write to Docker Image");
});

# ---- the state of the disks ----

test("disabledDisksPresent, missingDisksPresent, readErrorsPresent: healthy disks and empty slots",function() {
  disksIni(["parity"=>["type"=>"Parity"],"disk1"=>[],"disk2"=>["status"=>"DISK_NP","id"=>"","idSb"=>"","device"=>""],"disk3"=>["status"=>"DISK_NEW"],"flash"=>["type"=>"Flash"]]);
  disabledDisksPresent();
  missingDisksPresent();
  readErrorsPresent();
  reportsNothing();
});
test("disabledDisksPresent: a disabled disk, and its replacement before the rebuild",function() {
  disksIni(["parity"=>["type"=>"Parity","status"=>"DISK_DSBL"],"disk1"=>["status"=>"DISK_DSBL_NEW"],"disk2"=>[],"disk3"=>["status"=>"DISK_INVALID"]]);
  disabledDisksPresent();
  reports("error: parity (WDC_WD80EFAX-parity) is disabled","error: disk1 (WDC_WD80EFAX-disk1) is disabled");
});
test("missingDisksPresent: a slot that has a disk but no device",function() {
  disksIni(["disk1"=>["status"=>"DISK_NP"],"disk2"=>["status"=>"DISK_NP_DSBL"],"disk3"=>["status"=>"DISK_DSBL"],"disk4"=>[]]);
  missingDisksPresent();
  reports("error: disk1 (WDC_WD80EFAX-disk1) is missing","error: disk2 (WDC_WD80EFAX-disk2) is missing");
});
# id is the device that is there now, so it is empty for a missing disk; the webgui takes the name of the missing one from idSb
test("missingDisksPresent: a missing disk that is emulated",function() {
  forEachCase(["WDC_WD80EFAX-disk1",""],function($id) {
    disksIni(["disk1"=>["status"=>"DISK_NP_DSBL","id"=>$id,"device"=>""]]);
    missingDisksPresent();
    reports("error: disk1 (WDC_WD80EFAX-disk1) is missing");
  });
});
test("missingDisksPresent: a missing disk while the array is stopped",function() {
  forEachCase([["DISK_NP","WDC_WD80EFAX-disk1"],["DISK_NP_MISSING",""]],function($disk) {
    disksIni(["disk1"=>["status"=>$disk[0],"id"=>$disk[1],"device"=>""]]);
    missingDisksPresent();
    reports("error: disk1 (WDC_WD80EFAX-disk1) is missing");
  });
});
test("readErrorsPresent: one read error is enough",function() {
  disksIni(["parity"=>["type"=>"Parity","numErrors"=>"1"],"disk1"=>["numErrors"=>"128"],"disk2"=>[]]);
  readErrorsPresent();
  reports("error: parity (WDC_WD80EFAX-parity) has read errors","error: disk1 (WDC_WD80EFAX-disk1) has read errors");
  contains("name=disk1",suggestion("disk1"));
});

test("fileSystemErrors: a disk that could not be mounted",function() {
  Server::ini("/var/local/emhttp/var.ini",["mdState"=>"STARTED","sbClean"=>"no"]);
  disksIni(["parity"=>["type"=>"Parity","fsStatus"=>"-"],"disk1"=>[],"disk2"=>["fsStatus"=>"Unmountable: Unsupported or no file system","fsError"=>"Unsupported or no file system"],
    "disk3"=>["fsStatus"=>""],"flash"=>["type"=>"Flash"]]);
  fileSystemErrors();
  reports("error: disk2 (WDC_WD80EFAX-disk2) has file system errors (Unsupported or no file system)");
});
test("fileSystemErrors: only while the array is started and in use",function() {
  disksIni(["disk1"=>["fsStatus"=>"Unmountable"]]);
  foreach ( [["STOPPED","no"],["STARTED","yes"]] as [$state,$clean] ) {
    Server::ini("/var/local/emhttp/var.ini",["mdState"=>$state,"sbClean"=>$clean]);
    fileSystemErrors();
  }
  reportsNothing();
});

# scan.php does not run this one
test("SSDinArray: an SSD as array disk, not as parity or in a pool",function() {
  disksIni(["parity"=>["type"=>"Parity","rotational"=>"0"],"disk1"=>["rotational"=>"0"],"disk2"=>["rotational"=>"1"],"cache"=>["type"=>"Cache","rotational"=>"0"]]);
  SSDinArray();
  reports("warning: disk1 (WDC_WD80EFAX-disk1) is an SSD");
});

# ---- file systems that fill up ----

foreach ( [["varLogFilled","/var/log","/var/log is getting full",50,80],["dockerImageFull","/var/lib/docker","Docker image file is getting full",80,90],["rootfsFull","/","Rootfs file is getting full",75,90]] as [$check,$path,$title,$warning,$error] ) {
  test("$check: a warning above $warning %, an error above $error %",function() use ($check,$path,$title,$warning,$error) {
    $GLOBALS['dockerRunning'] = true;
    foreach ( [1=>null,$warning=>null,$warning+1=>"warning",$error=>"warning",$error+1=>"error",100=>"error"] as $used => $kind ) {
      $GLOBALS['warnings'] = $GLOBALS['errors'] = [];
      df($path,$used);
      $check();
      $kind ? reports("$kind: $title (currently $used % used)") : reportsNothing();
    }
  });
}
foreach ( [["varLogFilled","/var/log","/var/log is getting full","varLog"],["dockerImageFull","/var/lib/docker","Docker image file is getting full","docker"],["rootfsFull","/","Rootfs file is getting full","rootfs"]] as [$check,$path,$title,$name] ) {
  test("$check: the limits of the settings, higher or lower than the default",function() use ($check,$path,$title,$name) {
    $GLOBALS['dockerRunning'] = true;
    foreach ( [[96,98,95,null],[96,98,96,null],[96,98,97,"warning"],[96,98,98,"warning"],[96,98,99,"error"],[10,20,10,null],[10,20,11,"warning"],[10,20,21,"error"],[100,100,100,null]] as [$warning,$error,$used,$kind] ) {
      $GLOBALS['warnings'] = $GLOBALS['errors'] = [];
      # the other limits stay at 1, so a check that reads the wrong one fails
      $GLOBALS['fixSettings'] = ["{$name}Warning"=>$warning,"{$name}Error"=>$error] + array_fill_keys(array_keys(fillLimits([])),1) + $GLOBALS['fixSettings'];
      df($path,$used);
      $check();
      $kind ? reports("$kind: $title (currently $used % used)") : reportsNothing();
    }
  });
}
test("dockerImageFull: nothing while docker does not run",function() {
  df("/var/lib/docker",99);
  dockerImageFull();
  reportsNothing();
});
test("varLogFilled, rootfsFull: troubleshooting mode logs the use each time",function() {
  df("/var/log",12);
  df("/",34);
  varLogFilled();
  rootfsFull();
  ok( ! ran("logger"),"logged without troubleshooting mode");
  $GLOBALS['troubleshooting'] = true;
  varLogFilled();
  rootfsFull();
  unset($GLOBALS['troubleshooting']);
  ok(ran("/var/log currently 12 % full"),"/var/log is not logged");
  ok(ran("rootfs (/) currently 34 % full"),"rootfs is not logged");
  reportsNothing();
});

test("flashDriveFull: a warning above 90 %",function() {
  Server::$space["/boot"] = [3.2e9,32e9];
  flashDriveFull();
  reportsNothing();
  Server::$space["/boot"] = [3.1e9,32e9];
  flashDriveFull();
  reports("warning: Flash Drive is > 90% full");
});

# ---- settings ----

# scan.php does not run this one: it is for Unraid before 6.2
test("dockerImageOnDiskShare: appdata in a user share, before Unraid 6.2",function() {
  Server::ini("/boot/config/docker.cfg",["DOCKER_APP_CONFIG_PATH"=>"/mnt/user/appdata/"]);
  $GLOBALS['unRaidVersion'] = "6.1.9";
  dockerImageOnDiskShare();
  reportsNothing();
  Server::folder("/mnt/cache");
  $GLOBALS['unRaidVersion'] = "6.2.0";
  dockerImageOnDiskShare();
  reportsNothing();
  $GLOBALS['unRaidVersion'] = "6.1.9";
  dockerImageOnDiskShare();
  reports("warning: docker appdata location is stored within /mnt/user");
  $GLOBALS['warnings'] = [];
  Server::ini("/boot/config/docker.cfg",["DOCKER_APP_CONFIG_PATH"=>"/mnt/cache/appdata/"]);
  dockerImageOnDiskShare();
  reportsNothing();
});

test("scheduledParityChecks: a warning when the schedule is off",function() {
  Server::ini("/boot/config/plugins/dynamix/dynamix.cfg",["parity"=>["mode"=>"3","hour"=>"0 0"]]);
  scheduledParityChecks();
  reportsNothing();
  Server::ini("/boot/config/plugins/dynamix/dynamix.cfg",["parity"=>["mode"=>"0","hour"=>"0 0"]]);
  scheduledParityChecks();
  reports("warning: Scheduled Parity Checks are not enabled");
});
# mode is "0" in the default.cfg of the webgui, which counts until the scheduler page is saved
test("scheduledParityChecks: the schedule was never set",function() {
  Server::ini("/usr/local/emhttp/plugins/dynamix/default.cfg",["parity"=>["mode"=>"0","hour"=>"0 0"]]);
  foreach ( [null,["display"=>["theme"=>"white"]]] as $saved ) {
    if ( $saved ) Server::ini("/boot/config/plugins/dynamix/dynamix.cfg",$saved);
    $GLOBALS['warnings'] = [];
    disksIni(["parity"=>["type"=>"Parity"],"disk1"=>[]]);
    scheduledParityChecks();
    reports("warning: Scheduled Parity Checks are not enabled");
  }
});
test("scheduledParityChecks: a schedule that was never set does not matter without a parity disk",function() {
  Server::ini("/usr/local/emhttp/plugins/dynamix/default.cfg",["parity"=>["mode"=>"0"]]);
  scheduledParityChecks();
  disksIni(["parity"=>["type"=>"Parity","status"=>"DISK_NP_DSBL"],"parity2"=>["type"=>"Parity","status"=>"DISK_NP"],"disk1"=>[]]);
  scheduledParityChecks();
  reportsNothing();
});
test("missingDisksPresent: a parity disk that was removed on purpose",function() {
  disksIni(["parity"=>["type"=>"Parity","status"=>"DISK_NP_DSBL","id"=>"","idSb"=>"WDC_OLD"]]);
  missingDisksPresent();
  reportsNothing();
  disksIni(["parity"=>["type"=>"Parity","status"=>"DISK_NP_MISSING","id"=>"","idSb"=>"WDC_OLD"]]);
  missingDisksPresent();
  reports("error: parity (WDC_OLD) is missing");
});
test("missingDisksPresent: an empty slot is no missing disk",function() {
  disksIni(["disk1"=>["status"=>"DISK_NP","id"=>"","idSb"=>""],"disk2"=>["status"=>"DISK_NP","id"=>""],"disk3"=>["status"=>"DISK_NP_MISSING","id"=>"","idSb"=>""]]);
  missingDisksPresent();
  reportsNothing();
});
