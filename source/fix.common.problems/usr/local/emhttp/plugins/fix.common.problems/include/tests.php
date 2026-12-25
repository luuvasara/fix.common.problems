<?PHP
########################################
#                                      #
# Fix Common Problems                  #
# Copyright 2020-2026, Lime Technology #
# Copyright 2015-2026, Andrew Zawadzki #
#                                      #
# Licenced under GPLv2                 #
#                                      #
########################################

/*

With the exception of the following global variables, all functions / tests should be 100% self contained and not
have any dependencies from another test

$fixPaths                       - various static local / remote paths
$fixSettings                    - the user defined settings for this plugin
$autoUpdateOverride             - set if auto-update errors should generate a warning instead
$developerMode                  - a flag to signal certain tests to not run when the user is a developer of various items for Unraid (so that they are not bugged)
$communityApplicationsInstalled - True if CA is installed
$dockerRunning                  - True if docker is running
$ignoreList                     - List of errors which are currently ignored (can be safely ignored unless there's a very valid reason to not actually run the test if its ignored, as ignored items will not generate a notification)
$shareList                      - List of Unraid's user shares
$unRaidVersion                  - Currently installed version of Unraid
*/

###########################
# Check for array started #fmce
###########################

# NOTE: This sets the global variables $shareList so it needs to be run first of all the tests

if ( is_dir("/mnt/user") ) {
  $shareList = array_diff(scandir("/mnt/user"),array(".",".."));
} else {
  $shareList = array();
}
$unRaidVars = my_parse_ini_file($fixPaths['var.ini']);

function isArrayStarted() {
  global $shareList,$unRaidVars, $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  if ( $unRaidVars['mdState'] != "STARTED" ) {
    addOther("Array is not started","Most (but not all) tests require the array to be started in order to run.  There may be more errors / warnings than what is listed here");
  }
}

#############################################################
# Check for implied array only but files / folders on cache #
#############################################################

function impliedArrayFilesOnCache() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVars;

  # Without an array every share is on a pool.  The share settings page uses the same limit
  if ( is_numeric($unRaidVars['SYS_ARRAY_SLOTS'] ?? "") && $unRaidVars['SYS_ARRAY_SLOTS'] <= 2 ) return;

  # What Unraid itself uses for each share, also for one that was never saved and so has no .cfg file
  $shareStates = @parse_ini_file($fixPaths['shares.ini'],true) ?: [];

  foreach ($shareList as $share) {
    if ( startsWith($share,".") ) { continue; }
    if ( in_array($shareStates[$share]['useCache'] ?? "",["only","prefer","yes"],true) ) { continue; }
    if ( ! is_file("/boot/config/shares/$share.cfg") ) {
      if ( is_dir("/mnt/cache/$share") ) {
        $shareURL = str_replace(" ","+",$share);
        addWarning("Share <b>$share</b> is an implied <em>array-only</em> share, but files / folders exist on the cache","Set <b><em>Use Cache</em></b> appropriately, then rerun this analysis. ".addLinkButton("$share Settings","/Shares/Share?name=$shareURL"),"https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098680");
      }
    }
  }
}

############################################################
# Check for cache only share, but files / folders on array #
############################################################

function cacheOnlyFilesOnArray() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  foreach ($shareList as $share) {
    if ( startsWith($share,".") ) { continue; }
    if ( is_file("/boot/config/shares/$share.cfg") ) {
      $shareCfg = my_parse_ini_file("/boot/config/shares/$share.cfg");
      if ( ($shareCfg['shareUseCache'] ?? "") == "only" ) {
        if (is_dir("/mnt/user0/$share") ) {
          $contents = array_diff(scandir("/mnt/user0/$share"),array(".",".."));
          if ( ! empty($contents) ) {
            $shareURL = str_replace(" ","+",$share);
            addWarning("Share <b>$share</b> set to <em>cache-only</em>, but files / folders exist on the array","You should change the shares settings appropriately ".addLinkButton("$share Settings","/Shares/Share?name=$shareURL")." or use the dolphin / krusader docker applications to move the offending files accordingly.  Note that there are some valid use cases for a set up like this.  In particular: <a href='https://forums.unraid.net/topic/39097-video-demo-managing-game-libraries-with-unraid-user-shares/#comment-381697' target='_blank'>THIS</a>","https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098683");
          }
        }
      }
    }
  }
}

######################################
# Look for files on wrong cache pool #
######################################
function wrongCachePoolFiles() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  if ( version_compare($unRaidVersion,"6.9.2","<") ) return;
  $disks = my_parse_ini_file($fixPaths['disks.ini'],true);
  foreach ($disks as $disk) {
    if ( $disk['type'] == "Cache" && $disk['status'] !== "DISK_NP")
      $pools[] = $disk['name'];
  }
  if ( ! isset($pools) ) return;

  if ( version_compare($unRaidVersion,"6.10.0-rc2",">") ) {
    $msg = "Either adjust which pool this share should be using or manually move the files with Dynamix File Manager";
  } else {
    $msg = "You will either have to manually move the files at the command prompt, or seek assistance on the forums";
  }

  foreach ( $shareList as $share) {
    $shareCfg = my_parse_ini_file("/boot/config/shares/$share.cfg");
    if ( ! $shareCfg ) continue;
    if ( $shareCfg['shareUseCache'] == "only" || $shareCfg['shareUseCache'] == "prefer" || $shareCfg['shareUseCache'] == "yes" ) {
      $sharePool = $shareCfg['shareCachePool'] ?? "cache";
      $sharePools = [$sharePool];
      # Since Unraid 7.0 the secondary storage can be a pool too. "only" means there is no secondary storage.
      if ( $shareCfg['shareUseCache'] != "only" && ! empty($shareCfg['shareCachePool2']) ) {
        $sharePools[] = $shareCfg['shareCachePool2'];
      }
      foreach ( $sharePools as $configuredPool ) {
        if ( is_dir("/mnt/$configuredPool") ) continue;
        addWarning("Share <b>$share</b> references non existent pool <b>$configuredPool</b>","If you have renamed a pool this will have to be adjusted in the share's settings".addLinkButton("Share Settings","/Shares/Share?name=$share"),"https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098686");
      }
      if ( !is_dir("/mnt/$sharePool") ) continue;
      foreach ( $pools as $pool ) {
        if ( in_array($pool,$sharePools,true) ) {
          continue;
        }
        if ( is_dir("/mnt/$pool/$share") ) {
          addWarning("Share <b>$share</b> set to use pool <b>$sharePool</b>, but files / folders exist on the $pool pool",$msg,"https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098686");
        }
      }
    }
  }
}

#######################################################
# Check for don't use cache, but files on cache drive #
#######################################################

function arrayOnlyFilesOnCache() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  foreach ($shareList as $share) {
    if ( startsWith($share,".") ) { continue; }
    if ( is_file("/boot/config/shares/$share.cfg") ) {
      $shareCfg = my_parse_ini_file("/boot/config/shares/$share.cfg");
      if ( ($shareCfg['shareUseCache'] ?? "") == "no" ) {
        if ( is_dir("/mnt/cache/$share") ) {
          $contents = array_diff(scandir("/mnt/cache/$share"),array(".",".."));
          if ( ! empty($contents) ) {
            $shareURL = str_replace(" ","+",$share);
            addWarning("Share <b>$share</b> set to <em>not use the cache</em>, but files / folders exist on the cache drive","You should change the shares settings appropriately ".addLinkButton("$share Settings","/Shares/Share?name=$shareURL")."or use the dolphin / krusader docker applications to move the offending files accordingly.","https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098688");
          }
        }
      }
    }
  }
}

##############################################
# Check for Dynamix to perform plugin checks #
##############################################

function pluginUpdateCheck() {
  global $fixPaths, $communityPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;


  if ( is_file("/boot/config/plugins/ca.update.applications/plugin_update.cron") ) { return; }

  if ( ! is_file("/boot/config/plugins/dynamix/plugin-check.cron") ) {
    if ( $autoUpdateOverride ) {
      $func = "addWarning";
    } else {
      $func = "addWarning";
    }
    $func("<b>Plugin Update Check</b> not enabled","Highly recommended to have dynamix check for plugin updates (including for the webUI".addLinkButton("Notification Settings","/Settings/Notifications"),"https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098690");
  }
}

#####################################################
# Check for Dynamix to perform docker update checks #
#####################################################

function dockerUpdateCheck() {
  global $fixPaths, $communityPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  if ( version_compare($unRaidVersion,"6.7.4","<") ) return;

  if ( is_file("/boot/config/plugins/ca.update.applications/docker_update.cron") ) { return; }

  if ( $dockerRunning ) {
    if ( ! is_file("/boot/config/plugins/dynamix/docker-update.cron") ) {
      addWarning("<b>Docker Update Check</b> not enabled","Recommended to enable update checks for docker applications".addLinkButton("Notification Settings","/Settings/Notifications"),"https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098691");
    }
  }
}

###############################################
# Check for CA to auto update certain plugins #
###############################################

function autoUpdateCheck() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;
  global $communityPaths;

  if ( $communityApplicationsInstalled ) {
    $autoUpdateSettings = readJsonFile($communityPaths['autoUpdateSettings']);
    if ( ! $autoUpdateSettings) {
      $autoUpdateSettings['community.applications.plg'] = "true";
      $autoUpdateSettings['fix.common.problems.plg'] = "true";
    }
    if ( ($autoUpdateSettings['Global'] ?? "") != "true" ) {
      if ( ($autoUpdateSettings['fix.common.problems.plg'] ?? "") != "true" ) {
        if ( $autoUpdateOverride ) {
          $func = "addWarning";
        } else {
          $func = "addWarning";
        }
        $func("This plugin <b>(Fix Common Problems)</b> not set to auto update",addLinkButton("Auto Update Settings","/Settings/AutoUpdate")."Recommended to enable auto updates for this plugin to enable further problem solving / fixes","https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098693");
      }
    }
  }
}

#############################################################
# Check for shares spelled the same but with different case #
#############################################################

function sameShareDifferentCase() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  foreach ( $shareList as $share ) {
    $dupShareList = array_diff(scandir("/mnt/user/"),array(".","..",$share));
    foreach ($dupShareList as $dup) {
      if ( strtolower($share) === strtolower($dup) ) {
        addError("Same share ($share) exists in a different case","This will confuse SMB shares.  Manual intervention required.  Use the dolphin / krusader docker app to combine the shares into one unified spelling","https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098695");
        break;
      }
    }
  }
}

################################################
# Check for communication to the outside world #
################################################

function outsideCommunication() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  if ( ! @file_get_contents($fixPaths['moderation']) || ! strlen(@file_get_contents($fixPaths['moderation'])) ) {
    addError("Unable to communicate with GitHub.com","Reset your modem / router or try again later, or set your ".addLinkButton("DNS Settings","/Settings/NetworkSettings")." to 8.8.8.8 and 8.8.4.4  Also make sure that you have a Gateway address set up (Your Routers IP address).  Additionally, this may also mean that GitHub is currently down.  This error means that you may not be able to update your OS or plugins","https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098696");
  }
}

###############################################################
# Check for inability to write to drives, flash, docker image #
###############################################################

function writeToDriveTest() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  $availableDrives = array_diff(scandir("/mnt/"),array(".","..","user","user0","addons","disks","remotes","RecycleBin","rootshare"));
  $disksIni = my_parse_ini_file($fixPaths['disks.ini'],true);
  $disksPresent = array_keys(array_filter($disksIni, function($k) {
    return ($k['status'] !== "DISK_NP" && $k['name'] !== "parity" && $k['name'] !== "parity2");
  }));
  $cachePools = array_keys(array_filter($disksIni, function($k) {
    return ! preg_match("/disk\d(\d|$)|(parity|parity2|disks|remotes|addons|flash|diskP|diskQ)/",$k['name']);
  }));

  $spunDown = "";
  foreach ($availableDrives as $drive) {
    if ( $fixSettings['disableSpinUp'] == "true" ) {
      if ( isset($disksIni[$drive]) ) {
        if ( stripos($disksIni[$drive]['color'],"blink") || $disksIni[$drive]['spundown'] == "1" ) {
          $spunDown .= " $drive ";
          continue;
        }
      }
    }
    if ( is_file("/mnt/$drive") ) {
      addError("File $drive present within /mnt","Generally speaking, most times when files get created within /mnt it is a result of an improperly configured application.  This error may or may not cause issues for you","https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098777");
      continue;
    }
    if ( ! in_array($drive,$disksPresent ) && ! in_array($drive,$cachePools) ) {
      addError("Invalid folder $drive contained within /mnt","Generally speaking, most times when other folders get created within /mnt it is a result of an improperly configured application.  This error may or may not cause issues for you","https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098777");
      continue;
    }

    $filename = randomFile("/mnt/$drive");

    @file_put_contents_atomic($filename,"test");
    $result = @file_get_contents($filename);
    if ( $result != "test" ) {
      addError("Unable to write to $drive","Drive mounted read-only or completely full.  Begin Investigation Here: ".addLinkButton("Unraid Main","/Main"),"https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098699");
    }
    @unlink($filename);
  }



  if ( $dockerRunning ) {
    $filename = randomFile("/var/lib/docker/tmp");
    @file_put_contents_atomic($filename,"test");
    $result = @file_get_contents($filename);

    if ( $result != "test" ) {
      addError("Unable to write to <b>Docker Image</b>","Docker Image either full or corrupted.  Investigate Here: ".addLinkButton("Docker Settings","/Settings/DockerSettings"));
    }
    @unlink($filename);
  }
}

###############################################################################
# check for default docker appdata location to be cache or directly on a disk #
###############################################################################

function dockerImageOnDiskShare() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  if ( version_compare($unRaidVersion,"6.2.0-rc3",">=") || version_compare($unRaidVersion,"6.2",">=") ) { return; }

  if ( is_dir("/mnt/cache") ) {
    $dockerOptions = @my_parse_ini_file("/boot/config/docker.cfg");
    if ( startsWith($dockerOptions['DOCKER_APP_CONFIG_PATH'],"/mnt/user/") ) {
      addWarning("<b>docker appdata location</b> is stored within /mnt/user","Many (if not most) docker applications will have issues (weird results, not starting, etc) if their appdata is stored within a user share.  You should constrain the appdata share to a <b>single</b>disk or to the cache drive.  This is true even if the appdata share is a <em>Cache-Only</em> share.  Change the default here: ".addLinkButton("Docker Settings","/Settings/DockerSettings"));
    }
  }
}

####################################################################
# check for default docker appdata location to be cache only share #
####################################################################

function dockerAppdataCacheOnly() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  if ( is_dir("/mnt/cache") ) {
    $dockerOptions = @my_parse_ini_file("/boot/config/docker.cfg");
    if ( ! startsWith($dockerOptions['DOCKER_APP_CONFIG_PATH'],"/mnt/user/") ) {
      return;
    }
    $folders = explode("/",str_replace("/mnt/user/","",$dockerOptions['DOCKER_APP_CONFIG_PATH']));
    $sharename = $folders[0]; # get the actual sharename from the path;
    if ( is_file("/boot/config/shares/$sharename.cfg") ) {
      $shareSettings = my_parse_ini_file("/boot/config/shares/$sharename.cfg");
      if ( ! in_array($shareSettings['shareUseCache'] ?? "",["only","prefer"]) ) {
        addError("<b>Default docker appdata</b> location is not a cache-only share","If the appdata share is not set to be cache-only, then the mover program will cause your docker applications to become inoperable when it runs (6.1.x). Under 6.2+, this setting should not affect the operation of the application, but it will definitely impact significantly the performance of the application.  Fix it via ".addLinkButton("$sharename Settings","/Shares/Share?name=$sharename"),"https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098704");
      }
    }
  }
}

###########################
# look for disabled disks #
###########################

function disabledDisksPresent() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  $disks = my_parse_ini_file($fixPaths['disks.ini'],true);

  foreach ($disks as $disk) {
    if ( startsWith($disk['status'],'DISK_DSBL') ) {
      addError("<b>".$disk['name']." (".$disk['id'].")</b> is disabled","Begin Investigation Here: ".addLinkButton("Unraid Main","/Main"));
    }
  }
}

##########################
# look for missing disks #
##########################

function missingDisksPresent() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  $disks = my_parse_ini_file($fixPaths['disks.ini'],true);
  foreach ($disks as $disk) {
    if ( in_array($disk['status'],["DISK_NP","DISK_NP_DSBL","DISK_NP_MISSING"]) ) {
      $id = $disk['id'];
      # id is the device that is there now, idSb the one that belongs there.  A parity disk can also be DISK_NP_DSBL because it was removed on purpose
      if ( ! $id && ( $disk['status'] == "DISK_NP_MISSING" || ( $disk['status'] == "DISK_NP_DSBL" && ($disk['type'] ?? "") != "Parity" ) ) ) {
        $id = $disk['idSb'] ?? "";
      }
      if ( $id ) {
        addError("<b>".$disk['name']." (".$id.")</b> is missing","Unraid believes that your hard drive is not connected to any SATA port.  Begin Investigation Here: ".addLinkButton("Unraid Main","/Main")."  And also look at the ".addLinkButton("Diagnostics","/Tools/Diagnostics"));
      }
    }
  }
}

########################
# look for read errors #
########################

function readErrorsPresent() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  $disks = my_parse_ini_file($fixPaths['disks.ini'],true);
  foreach ($disks as $disk) {
    if ( $disk['numErrors'] ) {
      addError("<b>".$disk['name']." (".$disk['id'].")</b> has read errors","If the disk has not been disabled, then Unraid has successfully rewritten the contents of the offending sectors back to the hard drive.  It would be a good idea to look at the S.M.A.R.T. Attributes for the drive in questionBegin Investigation Here: ".addLinkButton($disk['name']." Settings","/Main/Device?name=".$disk['name']));
    }
  }
}

###############################
# look for file system errors #
###############################

function fileSystemErrors() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  $disks = my_parse_ini_file($fixPaths['disks.ini'],true);
  $vars = my_parse_ini_file($fixPaths['var.ini'],true);
  if ( $vars['mdState'] !== "STARTED" ) return;
  if ( $vars['sbClean'] !== "no" ) return;

  foreach ( $disks as $disk ) {
    if ( !isset($disk['fsStatus']) || !$disk['fsStatus'] || $disk['fsStatus'] == "-" ) continue;
    if ( strtolower($disk['fsStatus']) !== "mounted" ) {
      addError("<b>".$disk['name']." (".$disk['id'].")</b> has file system errors (".$disk['fsError'].")","If the disk if XFS / REISERFS, stop the array, restart the Array in Maintenance mode, and run the file system checks.  If the disk is BTRFS, then see <a href='https://forums.unraid.net/topic/46802-faq-for-unraid-v6/page/2/?tab=comments#comment-543490' target='_blank'>this post</a>.  <b>If the disk is listed as being unmountable, and it has data on it, whatever you do do not hit the format button.  Seek assistance <a href='https://forums.unraid.net/forum/55-general-support/' target='_blank'>HERE</a>");
    }
  }
}

###################################
# look for SSD's within the Array #
###################################

function SSDinArray() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  $disks = my_parse_ini_file($fixPaths['disks.ini'],true);
  foreach ( $disks as $disk ) {
    if ( $disk['rotational'] == "0" ) {
      if ( startsWith($disk['name'],"disk") ) {
        addWarning("<b>".$disk['name']." (".$disk['id'].")</b> is an SSD.","SSDs are not currently supported within the array, and their background garbage collection *may* impact your ability to rebuild a disk");
      }
    }
  }
}

###################################
# look for plugins not up to date #
###################################

function pluginsUpToDate() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;
  global $communityPaths, $unRaidVersion;

  $autoUpdateSettings = readJsonFile($communityPaths['autoUpdateSettings']);
  if ( ($autoUpdateSettings['Global'] ?? "") != "true" ) {
    $installedPlugins = array_diff(scandir("/var/log/plugins"),array(".",".."));
    foreach ($installedPlugins as $Plugin) {
      if ( $Plugin == "community.applications.plg" ) {
        continue;
      }
      if ( ($autoUpdateSettings[$Plugin] ?? "") != "true" ) {
        if ( is_file("/var/log/plugins/$Plugin") ) {
          if ( strtolower(pathinfo($Plugin, PATHINFO_EXTENSION)) == "plg" ) {
            if ( checkPluginUpdate($Plugin) ) {
              if ( $Plugin == "fix.common.problems.plg" ) {
                addWarning("Plugin <b>$Plugin</b> is not up to date","Upgrade the plugin here: ".addLinkButton("Plugins","/Plugins"));
              } else {
                if ( $Plugin == "unRAIDServer.plg" ) {
                  $uptodateVersion = pluginVersion("/tmp/plugins/$Plugin");
                  addWarning("<b>Unraid OS</b> not up to date","You are currently running <b>".unRaidVersion()."</b> and the latest version is <b>$uptodateVersion</b>.  It is recommended to upgrade here: ".addLinkButton("UpdateOS","/Tools/Update"));
                } else {
                  addWarning("Plugin <b>$Plugin</b> is not up to date","Upgrade the plugin here: ".addLinkButton("Plugins","/Plugins"));
                }
              }
            }
          }
        }
      }
    }
  }
}


##########################################
# Check if docker containers not updated #
##########################################

function dockerUpToDate() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  if ( version_compare($unRaidVersion,"6.7.4","<") ) return;

  if ( $dockerRunning ) {
    $DockerClient = new DockerClient();
    $info = $DockerClient->getDockerContainers();
    $updateStatus = readJsonFile($fixPaths['dockerUpdateStatus']);

    foreach ($info as $docker) {
      if ( ($updateStatus[$docker['Image']]['status'] ?? null) == 'false' ) {
        addWarning("Docker Application <b>".$docker['Name']."</b> has an update available for it","Install the updates here: ".addLinkButton("Docker","/Docker"));
      }
    }
  }
}

##################################################################################
# Check for docker applications whose image can no longer be pulled from its    #
# registry (removed or made private). Unraid's own update check only shows      #
# "not available" for these, the same as for a network problem.                #
##################################################################################

function dockerImageUnavailable() {
  global $fixPaths, $dockerRunning;

  if ( ! $dockerRunning ) return;

  $DockerClient = new DockerClient();
  $info = $DockerClient->getDockerContainers();
  $updateStatus = readJsonFile($fixPaths['dockerUpdateStatus']);

  # only what Unraid's update check could not answer: status undef, or no remote digest.  Without a local digest the image was
  # never pulled (built on this server), and an image pinned by digest is not updated anyway
  $ask = [];
  foreach ($info as $docker) {
    $status = $updateStatus[$docker['Image']] ?? null;
    if ( ! is_array($status) || empty($status['local']) || strpos($docker['Image'],"@") !== false ) continue;
    if ( ($status['status'] ?? "") == "undef" || ($status['remote'] ?? null) === null ) $ask[$docker['Name']] = $docker['Image'];
  }
  if ( ! $ask ) return;

  # The template address tells an app from Apps: an image built on this server can have a local digest too, and has none
  $templateURLs = [];
  foreach ($ask as $name => $image) {
    $userTemplate = "{$fixPaths['dockerTemplates']}/my-$name.xml";
    $xml = is_file($userTemplate) ? @simplexml_load_file($userTemplate) : false;
    $url = $xml ? trim((string)$xml->TemplateURL) : "";
    if ( $url && strtolower($url) != "false" ) $templateURLs[$name] = $url;
  }
  $ask = array_intersect_key($ask,$templateURLs);
  if ( ! $ask ) return;

  $cacheFile = $fixPaths['tempFiles']."/registry-state.json";
  $get = fcpRegistryLimit("fcpRegistryGet",15);
  $states = fcpImageStates(array_values($ask),$cacheFile,$get);
  if ( ! in_array("unavailable",$states) ) return;
  $templates = readJsonFile($fixPaths['templates']);
  $allApps = is_array($templates['applist'] ?? null) ? $templates['applist'] : [];

  foreach ($ask as $name => $image) {
    if ( ($states[$image] ?? "") != "unavailable" ) continue;
    $registry = fcpImageRef($image)[0];
    $newImage = fcpMovedImage($allApps,$templateURLs[$name],$image);
    if ( $newImage && fcpImageStates([$newImage],$cacheFile,$get)[$newImage] != "ok" ) $newImage = "";

    $action = "Docker Application <b>$name</b>: its image <b>".htmlspecialchars($image)."</b> can't be pulled from $registry any more. The registry refuses it, as it does for an image that was removed or made private, so Unraid can't update it and a reinstall would fail. ";
    if ( $newImage )
      $action .= "Community Applications lists this app with the image <b>".htmlspecialchars($newImage)."</b>, which can be pulled: Docker tab, Edit, set Repository to it, then Apply. Check the app's support thread first if you are not sure. ".addLinkButton("Docker","/Docker");
    else
      $action .= "Check the app's support thread or project page for where the image is published now, then change Repository on the Docker tab (Edit, Apply). ".addLinkButton("Docker","/Docker");
    addWarning("Docker Application <b>$name</b>: image can't be pulled any more",$action);
  }
}

######################################################################
# Check for docker application's config folders pointed at /mnt/user #
######################################################################

function dockerConfigUserShare() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  if ( version_compare($unRaidVersion,"6.2.0-rc3",">=") || version_compare($unRaidVersion,"6.2",">=") ) { return; }


  if ( $dockerRunning ) {
    $DockerClient = new DockerClient();
    $info = $DockerClient->getDockerContainers();

    foreach ($info as $docker) {
      $appData = findAppData($docker['Volumes']);
      if ( startsWith($appData,"/mnt/user") ) {
        addWarning("<b>".$docker['Name']."</b> docker application has its /config folder set to <b>$appData</b>","Many (if not most docker applications) will not function correctly if their appData folder is set to a user share.  Ideally, they should be set to a disk share.  Either /mnt/cache/... or /mnt/diskX/...  Fix it here: ".addLinkButton("Docker Settings","/Docker"));
      }
    }
  }
}

#################################
# Check for /var/log filling up #
#################################

function varLogFilled() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;
  global $troubleshooting;

  unset($output);
  exec("df /var/log",$output);
  $statusLine = preg_replace('!\s+!', ' ', $output[1]);
  $status = explode(" ",$statusLine);
  $used = str_replace("%","",$status[4]);

  if ( $troubleshooting ) {
    logger("Fix Common Problems: /var/log currently $used % full");
  }

  if ( $used > 80 ) {
    addError("<b>/var/log</b> is getting full (currently $used % used)","Either your server has an extremely long uptime, or your syslog could be potentially being spammed with error messages.  A reboot of your server will at least temporarily solve this problem, but ideally you should seek assistance in the forums and post your ".addLinkButton("Diagnostics","/Tools/Diagnostics"),"https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098706");
  } else {
    if ( $used > 50 ) {
      addWarning("<b>/var/log</b> is getting full (currently $used % used)","Either your server has an extremely long uptime, or your syslog could be potentially being spammed with error messages.  A reboot of your server will at least temporarily solve this problem, but ideally you should seek assistance in the forums and post your ".addLinkButton("Diagnostics","/Tools/Diagnostics"),"https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098706");
    }
  }
}

#######################################
# Check for docker image getting full #
#######################################

function dockerImageFull() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  unset($output);
  if ( $dockerRunning ) {
    exec("df /var/lib/docker",$output);
    $statusLine = preg_replace('!\s+!', ' ', $output[1]);
    $status = explode(" ",$statusLine);
    $used = str_replace("%","",$status[4]);

    if ( $used > 90 ) {
      addError("<b>Docker image</b> file is getting full (currently $used % used)","You should either increase the available image size to the docker image here ".addLinkButton("Docker Settings","/Settings/DockerSettings")."or investigate the possibility of docker applications storing completed downloads / incomplete downloads / etc within the actual docker image here: ".addLinkButton("Docker","/Docker"),"https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098699");
    } else {
      if ( $used > 80 ) {
        addWarning("<b>Docker image</b> file is getting full (currently $used % used)","You should either increase the available image size to the docker image here ".addLinkButton("Docker Settings","/Settings/DockerSettings")."or investigate the possibility of docker applications storing completed downloads / incomplete downloads / etc within the actual docker image here: ".addLinkButton("Docker","/Docker"),"https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098699");
      }
    }
  }
}

#################################
# Check for rootfs getting full #
#################################

function rootfsFull() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;
  global $troubleshooting;

  unset($output);
  if ( is_dir("/") ) {
    exec("df /",$output);
    $statusLine = preg_replace('!\s+!', ' ', $output[1]);
    $status = explode(" ",$statusLine);
    $used = str_replace("%","",$status[4]);

    if ( $troubleshooting ) {
      logger("Fix Common Problems: rootfs (/) currently $used % full");
    }

    if ( $used > 90 ) {
      addError("<b>Rootfs</b> file is getting full (currently $used % used)","Possibly an application is storing excessive amount of data in /tmp.  Seek assistance on the forums and post your ".addLinkButton("Diagnostics","/Tools/Diagnostics"),"https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098710");
    } else {
      if ( $used > 75 ) {
        addWarning("<b>Rootfs</b> file is getting full (currently $used % used)","Possibly an application is storing excessive amount of data in /tmp.  Seek assistance on the forums and post your ".addLinkButton("Diagnostics","/Tools/Diagnostics"),"https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098710");
      }
    }
  }
}


#####################################
# Check for scheduled parity checks #
#####################################

function scheduledParityChecks() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  $mode = @my_parse_ini_file("/boot/config/plugins/dynamix/dynamix.cfg",true)['parity']['mode'] ?? null;
  if ( $mode === null ) {   # the schedule was never saved, so the default of the webgui counts
    $parity = array_filter(my_parse_ini_file($fixPaths['disks.ini'],true) ?: [],function($disk) {
      return ($disk['type'] ?? "") == "Parity" && strpos($disk['status'] ?? "","DISK_NP") !== 0;
    });
    if ( $parity ) $mode = @my_parse_ini_file("/usr/local/emhttp/plugins/dynamix/default.cfg",true)['parity']['mode'] ?? null;
  }
  if ( $mode === "0" ) {
    addWarning("Scheduled <b>Parity Checks</b> are not enabled","It is highly recommended to schedule parity checks for your system (most users choose monthly).  This is so that you know if Unraid has the ability to rebuild a failed drive if it needs to.  Set the schedule here: ".addLinkButton("Scheduler","/Settings/Scheduler"));
  }
}

################################################################
# Check for shares having both included and excluded disks set #
################################################################

function shareIncludeExcludeSet() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  foreach ($shareList as $share) {
    if ( is_file("/boot/config/shares/$share.cfg") ) {
      $shareCfg = my_parse_ini_file("/boot/config/shares/$share.cfg");
      if ( ($shareCfg['shareInclude'] ?? "") && ($shareCfg['shareExclude'] ?? "") ) {
        $shareURL = str_replace(" ","+",$share);
        addWarning("Share <b>$share</b> is set for both included (".$shareCfg['shareInclude'].") and excluded (".$shareCfg['shareExclude'].") disks","While if you're careful this isn't a problem, there is absolutely no reason ever to specify BOTH included and excluded disks.  It is far easier and safer to only set either the included list or the excluded list.  Fix it here: ".addLinkButton("$share Settings","/Shares/Share?name=$shareURL"),"https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098712");
      }
    }
  }
  # Check for global share settings having both included and exluded disks set

  if ( is_file("/boot/config/share.cfg") ) {
    $shareCfg = my_parse_ini_file("/boot/config/share.cfg");
    if ( ! empty($shareCfg['shareUserInclude']) && ! empty($shareCfg['shareUserExclude']) ) {
      addWarning("<b>Global Share Settings</b> is set for both included (".$shareCfg['shareUserInclude'].") and excluded (".$shareCfg['shareUserExclude'].") disks","While if you're careful this isn't a problem, there is absolutely no reason ever to specify BOTH included and excluded disks.  It is far easier and safer to only set either the included list or the excluded list.  Fix it here: ".addLinkButton("Global Share Settings","/Settings/ShareSettings"),"https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098712");
    }
  }
}

#########################################################################
# Check for shares having duplicated disks within included and excluded #
#########################################################################

function shareIncludeExcludeSameDisk() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  foreach ($shareList as $share) {
    if ( is_file("/boot/config/shares/$share.cfg") ) {
      $shareCfg = my_parse_ini_file("/boot/config/shares/$share.cfg");
      if ( ! ($shareCfg['shareInclude'] ?? "") ) { continue; }
      if ( ! ($shareCfg['shareExclude'] ?? "") ) { continue; }
      $shareInclude = explode(",",$shareCfg['shareInclude']);
      $shareExclude = explode(",",$shareCfg['shareExclude']);
      foreach ($shareInclude as $included) {
        foreach ($shareExclude as $excluded) {
          if ( $included == $excluded ) {
            $shareURL = str_replace(" ","+",$share);
            addError("Share <b>$share</b> has the same disk ($included) set to be both included and excluded","The same disk cannot be both included and excluded.  There is also no reason to ever set both the included and excluded disks for a share.  Use one or the other.  Fix it here:".addLinkButton("$share Settings","/Shares/Share?name=$shareURL"),"https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098712");
          }
        }
      }
    }
  }

# Check for having duplicated disks within global share included / excluded

  if ( is_file("/boot/config/share.cfg") ) {
    $shareCfg = my_parse_ini_file("/boot/config/share.cfg");
    if ( ! empty($shareCfg['shareUserExclude']) && ! empty($shareCfg['shareUserInclude']) ) {
      $shareInclude = explode(",",$shareCfg['shareUserInclude']);
      $shareExclude = explode(",",$shareCfg['shareUserExclude']);
      foreach ($shareInclude as $included) {
        foreach ($shareExclude as $excluded) {
          if ( $included == $excluded ) {
            addError("Share <b>Global Share Settings</b> has the same disk ($included) set to be both included and excluded","The same disk cannot be both included and excluded.  There is also no reason to ever set both the included and excluded disks for a share.  Use one or the other.  Fix it here:".addLinkButton("Global Share Settings","/Settings/ShareSettings"),"https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098712");
          }
        }
      }
    }
  }
}

##############################################################################
# Check for UD assigned disks not being passed as slave to docker containers #
##############################################################################

function UDmountedSlaveMode() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  if ( $dockerRunning ) {
    if ( version_compare(unRaidVersion(),"6.2",">=") ) {
      $DockerClient = new DockerClient();
      $info = $DockerClient->getDockerContainers();
      foreach ($info as $docker) {
        if ( is_array($docker['Volumes']) ) {
          foreach ($docker['Volumes'] as $volume) {
            $volumePassed = explode(":",$volume);
            if ( startsWith($volumePassed[0]."/","/mnt/disks/") || startsWith($volumePassed[0],"/mnt/remotes") ) {
              $options = $volumePassed[2] ?? "";
              if ( stripos($options,"slave") === false && stripos($options,"shared") === false ) {
                addWarning("Docker application <b>".$docker['Name']."</b> has volumes being passed that are mounted by <em>Unassigned Devices</em>, but they are not mounted with the slave option","To help with a trouble free experience with this application, you need to pass any volumes mounted with Unassigned Devices using the slave option.  Fix it here: ".addLinkButton("Docker","/Docker"),"https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098717");
              }
            }
          }
        }
      }
    }
  }
}


#########################################
# Check for Unraid's ftp server running #
#########################################

function FTPrunning() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  unset($output);
  exec("cat /etc/inetd.conf | grep vsftpd",$output);
  foreach ($output as $line) {
    if ($line[0] != "#") {
      if ( is_file("/boot/config/vsftpd.user_list") ) {
        addWarning("unRaids built in <b>FTP server</b> is running","Opening up your Unraid server directly to the internet is an extremely bad idea. - You <b>will</b> get hacked.  If you require an FTP server running on your server, use one of the FTP docker applications instead.  They will be more secure than the built in one".addLinkButton("FTP Server Settings","/Settings/FTP")." If you are only using the built in FTP server locally on your network you can ignore this warning, but ensure that you have not forwarded any ports from your router to your server.  Note that there is a bug in Unraid 6.1.9 and 6.2b21 where if you disable the service, it will come back alive after a reboot.  This check is looking at whether you have users authenticated to use the ftp server");
      }
      break;
    } else {
      if ( is_file("/boot/config/vsftpd.user_list") ) {
        addWarning("unRaids built in <b>FTP server</b> is currently disabled, but users are defined","There is a &quot;feature&quot; within 6.1.9 and 6.2 beta 21 where after the server is reset, the FTP server will be automatically re-enabled regardless if you want it to be or not.  Remove the users here".addLinkButton("FTP Settings","/Settings/FTP"));
      }
    }
  }
}

########################################################
# Check for destination for Alert levels notifications #
########################################################

function checkNotifications() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  $dynamixSettings = my_parse_ini_file("/boot/config/plugins/dynamix/dynamix.cfg",true);

  if ( ($dynamixSettings['notify']['alert'] ?? "") == "0" ) {
    addWarning("No destination (browser / email / agents set for <b>Alert level notifications</b>","Without a destination set for alerts, you will not know if any issue requiring your immediate attention happens on your server.  Fix it here:".addLinkButton("Notification Settings","/Settings/Notifications"));
  }
# Check for destination for Warning level notifications

  if ( ($dynamixSettings['notify']['warning'] ?? "") == "0" ) {
   addWarning("No destination (browser / email / agents set for <b>Warning level notifications</b>","Without a destination set for alerts, you will not know if any issue requiring your attention happens on your server.  Fix it here:".addLinkButton("Notification Settings","/Settings/Notifications"));
  }

# Check for destination email address

  $notificationsSet = ($dynamixSettings['notify']['normal'] ?? 0) | ($dynamixSettings['notify']['warning'] ?? 0) | ($dynamixSettings['notify']['alert'] ?? 0);
  $emailSelected = ($notificationsSet & 2) == 2;

  if ( $emailSelected ) {
    if ( empty($dynamixSettings['ssmtp']['RcptTo']) || empty($dynamixSettings['ssmtp']['server']) ) {
      addWarning("<b>Email</b> selected as a notification destination, but not properly configured","Either deselect email as a destination for notifications or properly configure it here: ".addLinkButton("Notification Settings","/Settings/Notifications")."  Note That this test does NOT test to see if you can actually send mail or not");
    }
  }
}

###########################################
# Check for blacklisted plugins installed #
###########################################

function blacklistedPluginsInstalled() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  $caModeration = readJsonFile($fixPaths['moderation']);
  $templates = readJsonFile($fixPaths['templates']);
  if ( ! $caModeration ) {
    addOther("Could not check for <b>blacklisted</b> plugins","The download of the blacklist failed");
  }
  if ( $caModeration || $templates ) {
    $pluginList = array_diff(scandir("/var/log/plugins"),array(".",".."));
    foreach ($pluginList as $plugin) {
      if ( ! is_file("/var/log/plugins/$plugin") ) {
        continue;
      }
      $pluginPath = escapeshellarg("/var/log/plugins/$plugin");
      $installedURL = resolveCAProxyURL(exec("/usr/local/emhttp/plugins/dynamix.plugin.manager/scripts/plugin pluginURL $pluginPath"));
      $pluginURL = getRedirectedURL($installedURL);
      if ( isset($caModeration[$pluginURL]['Blacklist']) ) {
        addError("Blacklisted plugin <b>$plugin</b>","This plugin has been blacklisted and should no longer be used due to the following reason(s): <em><b>".feedHTML($caModeration[$pluginURL]['ModeratorComment'])."</b></em>  You should remove this plugin as its continued installation may cause adverse effects on your server.".addLinkButton("Plugins","/Plugins"));
      }
      if ( isset($caModeration[$pluginURL]['Deprecated']) ) {
        addWarning("Deprecated plugin <b>$plugin</b>","This plugin has been deprecated and should no longer be used due to the following reason(s): <em><b>".feedHTML($caModeration[$pluginURL]['ModeratorComment'])."</b></em>  While this plugin should still be functional, it is not recommended to continue to use it.".addLinkButton("Plugins","/Plugins"));
      }
      if ( isset($caModeration[$pluginURL]['Blacklist']) || isset($caModeration[$pluginURL]['Deprecated']) ) continue;
      # Flags set in the plugin's own template reach the application feed but not Moderation.json
      $status = caFeedStatus($templates,$pluginURL) ?? caFeedStatus($templates,$installedURL);
      if ( ! $status ) continue;
      $name = $status['Name'] ? "<b>{$status['Name']}</b>" : "This plugin";
      $reason = ($status['Reason'] && $status['Reason'] != "Deprecated application") ? "  Reason given: <em>".$status['Reason']."</em>" : "";
      $more = $status['Support'] ? " (More Information)" : "";
      if ( $status['Blacklist'] ) {
        addError("Blacklisted plugin <b>$plugin</b>","$name is blacklisted in Community Applications, so it can no longer be installed from there.$reason  You should remove it, as its continued installation may cause adverse effects on your server.".addLinkButton("Plugins","/Plugins"),$status['Support']);
      } elseif ( $status['Deprecated'] ) {
        addWarning("Deprecated plugin <b>$plugin</b>","$name is marked deprecated in Community Applications, by its author or by the moderators.$reason  It should still work for now, but Community Applications no longer offers it for new installs and it may stop working after a future Unraid update.  Check its support thread$more for a replacement or a maintained fork, then remove it here:".addLinkButton("Plugins","/Plugins"),$status['Support']);
      }
    }
  }
}


###################################################################################################################
# check for docker applications installed but with changed container ports from what the author specified         #
# concurrently check for docker applications running in a different network mode than what the template specifies #
###################################################################################################################

function dockerAppsChangedPorts() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;


  if ( $dockerRunning ) {
    $templates = readJsonFile($fixPaths['templates']);
    $dockerClient = new DockerClient();
    $info = $dockerClient->getDockerContainers();

    if ( is_array($templates['applist']) ) {
      $allApps = $templates['applist'];

      foreach ($info as $dockerInstalled) {
        $dockerImage = $dockerInstalled['Image'];
        if ( strtolower($dockerInstalled['NetworkMode']) != "host" && strtolower($dockerInstalled['NetworkMode']) != "bridge" ) {
          continue;
        }
        foreach ($allApps as $app) {
          $support = textHTML($app['Support'] ? $app['Support'] : $app['Forum']);
          if ( ($app['Repository'] === str_replace(":latest","",$dockerImage) ) || ($app['Repository'] === $dockerImage) ) {
            if ( ! $app['Networking']['Mode'] ) {   # Fix for some lsio templates
              $app['Networking']['Mode'] = $app['Network'];
            }
            if ( is_array($app['Networking']['Mode']) ) {
              $app['Networking']['Mode'] = "Indeterminate";
            }
            $mode = strtolower($app['Networking']['Mode']);
            if ( $mode != strtolower($dockerInstalled['NetworkMode']) ) {
              addError("Docker Application <b>".$dockerInstalled['Name']."</b> is currently set up to run in <b>".$dockerInstalled['NetworkMode']."</b> mode","The template for this application specifies that the application should run in ".textHTML($mode)." mode.  <a href='$support' target='_blank'>Application Support Thread</a>  ".addLinkButton("Docker","/Docker"));
            }
            if ( $mode == "host" ) { continue;}

            if ( ! @is_array($app['Networking']['Publish'][0]['Port']) ) { continue; }

            $allPorts = $app['Networking']['Publish'][0]['Port'];

            foreach ($allPorts as $port) {
              if ( ! $port['ContainerPort'] ) { continue; }
              $flag = false;
              foreach ($dockerInstalled['Ports'] as $containerPort) {
                if ( $containerPort['PrivatePort'] == $port['ContainerPort']) {
                  $flag = true;
                  break;
                }
              }
              if ( ! $flag ) {
                addError("Docker Application <b>".$dockerInstalled['Name'].", Container Port ".$port['ContainerPort']."</b> not found or changed on installed application","When changing ports on a docker container, you should only ever modify the HOST port, as the application in question will expect the container port to remain the same as what the template author dictated.  Fix this here: ".addLinkButton("Docker","/Docker")."<a href='$support' target='_blank'>Application Support Thread</a>");
              }
            }
          }
        }
      }
    } else {
      addOther("Could not perform <b>docker application port</b> tests","The download of the application feed failed.");
    }
  }
}

##############################################
# test for illegal characters in share names #
##############################################

function illegalShareName() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  foreach ($shareList as $share) {
    if ( strpos($share, '\\') !== false ) {
      addError("Share <b>$share</b> contains the \\ character which is an illegal character on Windows systems.","You may run into issues with Windows and/or other programs attempting to access this share.  You will most likely have to use the command prompt in order to rectify this error.  Ask for assistance on the Unraid forums");
    }
    if ( strpos($share,"/") !== false ) {
      addError("Share <b>$share</b> contains the / character which is an illegal character on Windows / Linux systems.","You may run into issues with Windows and/or other programs attempting to access this share.  You will most likely have to use the command prompt in order to rectify this error.  Ask for assistance on the Unraid forums.  You probably also have some disk corruption, as this folder should be impossible to create");
    }
    if ( strpos($share,":") !== false ) {
      addError("Share <b>$share</b> contains the : character which is an illegal character on Windows / MAC systems.","You will most likely have to use the command prompt in order to rectify this error.  Ask for assistance on the Unraid forums");
    }
    if ( strpos($share,"*") !== false ) {
      addError("Share <b>$share</b> contains the * character which is an illegal character on Windows systems.","You may also run into issues with non-Windows systems when using this character.  You will most likely have to use the command prompt in order to rectify this error.  Ask for assistance on the Unraid forums");
    }
    if ( strpos($share,"?") !== false ) {
      addError("Share <b>$share</b> contains the ? character which is an illegal character on Windows systems.","You may run into issues with Windows and/or other programs attempting to access this share.  You will most likely have to use the command prompt in order to rectify this error.  Ask for assistance on the Unraid forums");
    }
    if ( strpos($share,'"') !== false ) {
      addError("Share <b>$share</b> contains the \" character which is an illegal character on Windows systems.","You may run into issues with Windows and/or other programs attempting to access this share.  You will most likely have to use the command prompt in order to rectify this error.  Ask for assistance on the Unraid forums");
    }
    if ( strpos($share,"<") !== false ) {
      addError("Share <b>$share</b> contains the < character which is an illegal character on Windows systems.","You may run into issues with Windows and/or other programs attempting to access this share  You may also run into issues with non-Windows systems when using this character.  You will most likely have to use the command prompt in order to rectify this error.  Ask for assistance on the Unraid forums");
    }
    if ( strpos($share,">") !== false ) {
      addError("Share <b>$share</b> contains the > character which is an illegal character on Windows systems.","You may run into issues with Windows and/or other programs attempting to access this share.  You will most likely have to use the command prompt in order to rectify this error.  Ask for assistance on the Unraid forums");
    }
    if ( strpos($share,"|") !== false ) {
      addError("Share <b>$share</b> contains the | character which is an illegal character on Windows systems.","You may run into issues with Windows and/or other programs attempting to access this share.  You will most likely have to use the command prompt in order to rectify this error.  Ask for assistance on the Unraid forums");
    }
    if ( trim($share) == "" ) {
      addError("Share <b>\"$share\"</b> contains only spaces which is illegal Windows systems.","You may run into issues with Windows and/or other programs attempting to access this share/  You will most likely have to use the command prompt in order to rectify this error.  Ask for assistance on the Unraid forums");
    }
    if ( substr($share, -1) == "." ) {
      addError("Share <b>$share</b> ends with the . character which is an illegal character to end a file / folder name  on Windows systems.","You may run into issues with Windows and/or other programs attempting to access this share.  You will most likely have to use the command prompt in order to rectify this error.  Ask for assistance on the Unraid forums");
    }
  # control characters in file names are a standard part of OSX
  /*   if ( ! ctype_print($share) ) {
      addError("Share <b>$share</b> contains control character which should be illegal characters on any OS.","You may run into issues with programs attempting to access this share.  You will most likely have to use the command prompt in order to rectify this error.  Ask for assistance on the Unraid forums");
    } */
  }
}

#######################################################################
# check for HPA (addOther if on data drives, addError if parity disk) #
#######################################################################

function HPApresent() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  $disks = my_parse_ini_file($fixPaths['disks.ini'],true);

  foreach ($disks as $disk) {
    if ( ! $disk['device'] ) { continue; }
    if ( $disk['name'] == "flash" ) { continue; }
    if ( ! startsWith($disk['name'],"parity") ) { continue; }  # only test for parity disks

    if ( $fixSettings['disableSpinUp'] == "true" ) {
      if ( stripos($disk['color'],"blink") || $disk['spundown'] == "1") {
        continue;
      }
    }
    $deviceID = $disk['device'];
    $command = "/sbin/hdparm -N /dev/$deviceID 2>&1";
    unset($output);
    exec($command,$output);
    foreach ($output as $line) {
      if ( strpos($line,"bad/missing") ) { break; }
      if ( strpos($line,"questionable") ) { break; }
      if ( strpos($line,"incorrect") ) { break; }
      if ( strpos($line,"HPA is enabled") ) {
        if ( $disk['name'] == "parity" || $disk['name'] == "parity2" ) {
          $func = "addError";
        } else {
          $func = "addOther";
        }
        $func("Disk <b>".$disk['name']."</b> has an HPA partition enabled on it","If this is your parity disk, then you <b>must</b> remove the HPA partition, because its presence will impact the ability (<b>as in you may not be able to do it</b>) rebuild a disabled drive and/or expand your array.  It is not so important if this is present on a data/cache disk.  See assistance on unRaids forums for help with the commands to fix this issue.  <a href='http://lime-technology.com/wiki/index.php/UnRAID_Topical_Index#HPA' target='_blank'>Sample of forum posts</a>  This issue mainly affects hard drives that are currently installed in, or have been in a system with a Gigabyte motherboard");
        break;
      }
    }
  }
}

####################################
# Check for flash drive filling up #
####################################

function flashDriveFull() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  $flashFree = disk_free_space("/boot");
  $flashAvail = disk_total_space("/boot");

  $percentage = ($flashFree / $flashAvail) * 100;

  if ( $percentage < 10 ) {
    addWarning("<b>Flash Drive</b> is > 90% full","As very little information is stored on the flash drive in a properly configured system, you may have an improperly configured application which is storing an excessive amount of data onto the flash drive.  On a properly configured system with no extraneous files on the flash drive, it should only use at most 1G");
  }
}

#####################################################
# Check for improper entry into cacheFloor Settings #
#####################################################

function cacheFloorTests() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  $vars = my_parse_ini_file($fixPaths['var.ini']);
  $suffix = strtolower(preg_replace('/[0-9]+/', '', $vars['shareCacheFloor']));

  if ( ( $suffix!= "" ) && ($suffix != "kb") && ($suffix != "mb") && ($suffix != "gb") && ($suffix != "tb") ) {
    addError("An improper suffix <b>$suffix</b> was use in the cache floor settings","The only valid suffixes allowed are KB, MB, GB, TB.  Fix it here: ".addLinkButton("Global Share Settings","/Settings/ShareSettings"));
  }

# Check for cache drive exceeding its floor space ( and cache floor larger than cache drive )

  if ( is_dir("/mnt/cache") ) {
    $vars = my_parse_ini_file($fixPaths['var.ini']);
    $cacheFloor = $vars['shareCacheFloor'];

    $cacheFloorSuffix = strtolower(preg_replace('/[0-9]+/', '', $vars['shareCacheFloor']));
    $cacheFloor = str_replace($cacheFloorSuffix,"",$cacheFloor);
    $cacheFloor = $cacheFloor ? $cacheFloor : 0;
    switch ( $cacheFloorSuffix ) {
      case "":
        $multiplier = 1024;
        break;
      case "kb":
        $multiplier = 1000;
        break;
      case "mb":
        $multiplier = 1000000;
        break;
      case "gb":
        $multiplier = 1000000000;
        break;
      case "tb":
        $multiplier = 1000000000000;
        break;
      default:
        $multiplier = 1;
        break;
    }

    $cacheFloor = $cacheFloor * $multiplier;
    $cacheFree = disk_free_space("/mnt/cache");
    $cacheSize = disk_total_space("/mnt/cache");

    if ( $cacheFloor > $cacheSize ) {
      addError("<b>Cache Floor Size</b> (calculated to $cacheFloor bytes) is larger than your cache drive ($cacheSize bytes)","Change your cache floor settings here: ".addLinkButton("Global Share Settings","/Settings/ShareSettings"));
    } else {
      if ( $cacheFree < $cacheFloor ) {
        addWarning("<b>Cache Disk</b> free space is less than the cache floor setting","All writes to your cache enabled shares are being redirected to your array.  If this is a transient situation, you can ignore this, otherwise adjust your cache floor settings here:".addLinkButton("Global Share Settings","/Settings/ShareSettings")." or adjust the frequency of the mover running:".addLinkButton("Scheduler Settings","/Settings/Scheduler")." or purchase a larger cache drive");
      }
    }
  }
}

####################################################
# Check for standard permissions of 0777 on shares #
####################################################

function sharePermission() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  foreach ($shareList as $share) {
    if ( ! is_dir("/mnt/user/$share") ) { continue; }
    $sharePermission = substr(sprintf("%o",fileperms("/mnt/user/$share")),-4);

    if ( $sharePermission != "0777" ) {
      addWarning("Share <b>$share</b> has non-standard permissions set","The permission on the share is currently set to <b>$sharePermission</b> (standard permissions are <b>0777</b>).  You may have trouble accessing this share locally and/or over the network due to this issue.  You should run the ".addLinkButton("New Permissions","/Tools/DockerSafeNewPerms")."tool to fix this issue.  (Don't know what these numbers mean?  Look <a href='http://permissions-calculator.org/decode/' target='_blank'>HERE</a>  NOTE that if this is your appdata share then you will need to manually run the command to fix this.  Ask for assistance on the forums");
    }
  }
}

###############################
# Check for unclean shutdowns #
###############################

function uncleanReboot() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  if ( is_file($fixPaths['uncleanReboot']) ) {
    addError("<b>unclean shutdown</b> detected of your server",addButton("Acknowledge Error","acknowledgeUncleanReboot(this.id);")."Your server has performed an unclean shutdown.  You need to investigate adding a UPS (if this was due to a power failure) or if one is already present, properly setting up its settings".addLinkButton("UPS Settings","/Settings/UPSsettings")."  If this is a recurring issue (ie: random resets / crashes, etc) then you should run memtest from unRaids boot menu for <b>at least</b> one complete pass.  If there are no memory issues, then you might want to look at putting this plugin into <b>troubleshooting mode</b> before posting for support on the Unraid forums.  Note: if you do not acknowledge this error you will continually get this notification.");
  }
}

##################################
# Check for out of memory errors #
##################################

function outOfMemory() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  $output = exec("cat /var/log/syslog | grep -i 'Out of memory'");
  if ( is_file($fixPaths['OOMacknowledge']) ) {
    return;
  }
  if ($output) {
    addError("<b>Out Of Memory</b> errors detected on your server",addButton("Acknowledge Error","acknowledgeOOM(this.id);")."Your server has run out of memory, and processes (potentially required) are being killed off.  You should post your diagnostics and ask for assistance on the Unraid forums","https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098721");
  }
}

###############################
# Check for out of mce errors #
###############################

function mceCheck() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  $output = exec("cat /var/log/syslog | grep -i 'Machine check events logged'");
  if ( is_file($fixPaths['MCEacknowledge']) ) {
    return;
  }
  if ($output) {
    if ( exec("cat /var/log/syslog | grep -i 'failed to prefill DIMM database from DMI data'") )
      return;
    if ( is_file("/usr/sbin/mcelog") ) {
      addError("<b>Machine Check Events</b> detected on your server",addButton("Acknowledge Error","acknowledgeMCE(this.id);")."Your server has detected hardware errors.  The output of mcelog has been logged.  Post your diagnostics and ask for assistance on the Unraid forums","https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098725");
      $filename = randomFile("/tmp");
      exec("mcelog > $filename 2>&1",$mcelog);
      $mcelog = explode("\n",file_get_contents($filename));
      foreach ($mcelog as $line) {
        logger($line);
      }
    } else {
      addError("<b>Machine Check Events</b> detected on your server",addButton("Acknowledge Error","acknowledgeMCE(this.id);")."Your server has detected hardware errors.  You should install mcelog via the NerdPack plugin, post your diagnostics and ask for assistance on the Unraid forums.  The output of mcelog (if installed) has been logged","https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098725");
      logger("mcelog not installed");
    }
  }
}



##########################
# Check for hack attacks #
##########################

function checkForHack() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  $varLog = array_diff(scandir($fixPaths['syslogPath']),array(".",".."));

  foreach ($varLog as $syslog) {
    if ( startsWith($syslog,"syslog") ) {
      exec('cat '.$fixPaths['syslogPath'].'/'.$syslog.' | grep "Failed password for "',$output);
      exec('cat '.$fixPaths['syslogPath'].'/'.$syslog.' | grep "invalid password for "',$output);
    }
  }
  foreach ($output as $line) {
    $split = explode(" ",preg_replace('/\s+/',' ',$line));
    $month = $split[0];
    $day = $split[1];
    $errors[$month]['Month'] = $month;
    $errors[$month][$day]['Day'] = $day;
    $errors[$month][$day][] = $line;
  }
  if ( ! isset($errors) ) return;
  if ( ! is_array($errors) ) { return; }
  foreach ($errors as $errorMonth) {
    $currentMonth = $errorMonth['Month'];
    foreach ($errorMonth as $errorDay) {
      if ( is_array($errorDay) ) {
        $currentDay = $errorDay['Day'];
        $attempts = count($errorDay) - 1;   # without the Day entry
        if ( $attempts > $fixSettings['hacksPerDay'] ) {
          addError("<font size='3'>Possible <b>Hack Attempt</b> on $currentMonth $currentDay","On $currentMonth $currentDay there were <b>$attempts</b> invalid login attempts.  This could either be yourself attempting to login to your server (SSH / Telnet) with the wrong user or password, or <b>you could be actively be the victim of hack attacks</b>.  A common cause of this would be placing your server within your routers DMZ, or improperly forwarding ports.  <font color='red'><b><h2>This is a major issue and needs to be addressed IMMEDIATELY</h2></b>NOTE: Because this check is done against the logged entries in the syslog, the only way to clear it is to either increase the number of allowed invalid logins per day (if determined that it is not a hack attempt) or to reset your server.  It is not recommended under any circumstance to ignore this error","https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098729");
        }
      }
    }
  }
}

#####################################################
# Checks for moderation / blacklists on docker apps #
#####################################################

function checkForModeration() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  if ( ! $dockerRunning ) { return; }

  $moderation = readJsonFile($fixPaths['moderation']);
  if ( ! $moderation ) { return; }
  $templates = readJsonFile($fixPaths['templates']);

  $dockerClient = new DockerClient();
  $info = $dockerClient->getDockerContainers();

  foreach ( $info as $dockerApp ) {
    $image = $dockerApp['Image'];
    $Repository = preg_replace("/:latest$/","",$image);

    $comments = moderationForImage($moderation,$image,[$image,$Repository],"ModeratorComment");
    if ( empty($comments) ) {
      # Flags set in the app's own template (or by CA itself) reach the application feed but not Moderation.json
      $status = caFeedStatus($templates,$image,false);
      if ( $status && ($status['Blacklist'] || $status['Deprecated']) ) {
        $reason = ($status['Reason'] && $status['Reason'] != "Deprecated application") ? "  Reason given: <em>".$status['Reason']."</em>" : "";
        $what = $status['Blacklist'] ? "blacklisted" : "deprecated";
        $more = $status['Support'] ? " (More Information)" : "";
        addWarning("Docker application <b>".$dockerApp['Name']."</b> is $what in Community Applications","<b>".$dockerApp['Name']."</b> (".$dockerApp['Image'].") is marked $what in Community Applications, by its template author or by the moderators.$reason  It may still run, but Community Applications no longer offers it for new installs and it may stop receiving updates.  Check its support thread$more for a replacement.".addLinkButton("Docker","/Docker"),$status['Support']);
      }
      continue;
    }
    if ( isset($comments['Blacklist']) ) {
      addWarning("Docker application <b>".$dockerApp['Name']."</b> has moderator comments listed","<b>".$dockerApp['Name']."</b> (".$dockerApp['Image'].") has the following comments: ".feedHTML($comments['ModeratorComment'])."  Additionally, this application has been blacklisted from Community Applications for that reason.");
      continue;
    }
    if ( isset($comments['Deprecated']) ) {
      addWarning("Docker application <b>".$dockerApp['Name']."</b> has moderator comments listed","<b>".$dockerApp['Name']."</b> (".$dockerApp['Image'].") has the following comments: ".feedHTML($comments['ModeratorComment'])."  This application has been deprecated from Community Applications for that reason.  While still functional, it is no longer recommended to utilize it.");
    } else {
      addOther("Docker application <b>".$dockerApp['Name']."</b> has moderator comments listed","<b>".$dockerApp['Name']."</b> (".$dockerApp['Image'].") has the following comments: ".feedHTML($comments['ModeratorComment'])."");
    }
  }
}

###########################################################
# Checks for plugins listed in CA as being not compatible #
###########################################################

function pluginNotCompatible() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  $installedPlugins = array_diff(scandir("/var/log/plugins"),array(".",".."));
  $templates = readJsonFile($fixPaths['templates']);
  $moderation = readJsonFile($fixPaths['moderation']);

  $allApps = $templates['applist'] ?? null;
  if ( ! $allApps ) { return; }

  foreach ($installedPlugins as $plugin) {
    $minVer = "";
    $maxVer = "";
    $pluginPath = escapeshellarg("/var/log/plugins/$plugin");
    $pluginURL = getRedirectedURL(resolveCAProxyURL(exec("/usr/local/emhttp/plugins/dynamix.plugin.manager/scripts/plugin pluginURL $pluginPath")));

    foreach ( $allApps as $app ) {
      if ( isset($app['Plugin']) ) {
        if ( $app['PluginURL'] == $pluginURL ) {
          if ( is_array($moderation[$pluginURL] ?? null) ) {
            $app = array_merge($app,$moderation[$pluginURL]);
          }
          if ( ! versionCheck($app) ) {
            if ( isset($app['MinVer']) ) {
              $minVer = "Minimum OS Version: {$app['MinVer']}";
            }
            if ( isset($app['MaxVer']) ) {
              $maxVer = "Maximum OS Version: {$app['MaxVer']}";
            }

            $verMsg = $app['VerMessage'] ?? "The author (or moderators of Community Applications) of the plugin template (<b>$pluginURL</b>) has specified that this plugin is incompatible with your version of Unraid ($unRaidVersion).  You should uninstall the plugin here:";
            addWarning("<b>$plugin</b> Not Compatible with Unraid version $unRaidVersion",feedHTML($verMsg).addLinkButton("Plugins","/Plugins").feedHTML(" $minVer  $maxVer"),"https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098732");
          }
          break;
        }
      }
    }
  }
}

##########################################
# Check for differences in webUI entries #
##########################################

function checkWebUI() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  $templates = readJsonFile($fixPaths['templates']);
  if ( ! $templates ) { return; }
  if ( ! $dockerRunning ) { return; }
  $dockerClient = new DockerClient();
  $dockerTemplates = new DockerTemplates();
  $info = $dockerClient->getDockerContainers();
  $myTemplates = $dockerTemplates->getAllInfo();

  foreach ($info as $dockerApp) {
    foreach ($templates['applist'] as $template) {
      $image = $dockerApp['Image'];
      $Repository = explode(":",$image);

      if ( ( $image == $template['Repository'] ) || ( $Repository[0] == $template['Repository'] ) ) {
        $userTemplate = readXmlFile($myTemplates[$dockerApp['Name']]['template']);
        $templateWebUI = trim($userTemplate['WebUI']);
        if ( is_array($template['WebUI']) ) {
          $defaultUI = $templateWebUI;   # IE: no UI was specified
        } else {
          $defaultUI = $template['WebUI'];
        }
        $defaultUI = trim($defaultUI);
        $defaultUI     = str_replace("&amp;","&",$defaultUI);
        $templateWebUI = str_replace("&amp;","&",$templateWebUI);
        if ( htmlspecialchars($templateWebUI) != htmlspecialchars($defaultUI) ) {
          addWarning("Docker application <b>".$dockerApp['Name']."</b> does not have the same webUI interface as what the template author specified","The webUI the author specified is ".textHTML($defaultUI)." and the webUI you are using is ".textHTML($templateWebUI).".  If you are specifying an absolute port (IE: <b>PORT:xxxx</b> is missing from your specified webUI address, then you will have issues should you ever have to change the host port on the docker applications settings.  In the same vein, specifying an absolute IP address in the webUI will cause issues should your servers IP address ever change.  Note that the PORT:xxxx refers to the <b>Containers</b> port, not the host port.  There may however be perfectly valid reasons to change the default webUI entry on the application.  You can fix this problem here:".addLinkButton("Docker","/Docker"));
        }
        break;
      }
    }
  }
}

###################################################
# Check for cache only shares, but no cache drive #
###################################################

function cacheOnlyNoCache() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  if ( version_compare($unRaidVersion,"6.9.0-beta1",">") ) return;

  if ( is_dir("/mnt/cache") ) { return; }
  foreach ($shareList as $share) {
    if ( ! is_file("/boot/config/shares/$share.cfg") ) {
      continue;
    }
    $shareCfg = my_parse_ini_file("/boot/config/shares/$share.cfg");
    if ( $shareCfg['shareUseCache'] == "only" ){
      addError("Share <b>$share</b> set to use cache only, but the cache drive is not present","Setting a share to be cache-only, but without a cache drive present can have unpredictable results at best, and in some cases can prevent proper operation of any application attempting to use that share.  Fix it here:".addLinkButton("$share Settings","/Shares/Share?name=$share")."  Alternatively, depending upon your version of Unraid, you may have to manually delete this file: <b>/config/shares/$share.cfg</b> from the flash drive to fix this issue");
    }
  }
}

################################################
# Check for sharenames the same as a disk name #
################################################

function shareNameSameAsDiskName() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  $disks = my_parse_ini_file($fixPaths['disks.ini'],true);

  foreach ($disks as $disk) {
    if ( $disk['name'] == "parity" ) { continue; }
    if ( is_dir("/mnt/user/".$disk['name']) ) {
      addError("Share <b>".$disk['name']."</b> is identically named to a <b>disk share</b>","While there *may be* (doubtful) valid use cases for having a share named identically to a disk share, this is only going to cause some confusion as if disk shares are enabled, then you will have duplicated share names, and possibly if disk shares are not enabled, then you might not be able to gain access to the share.  This is usually caused by moving the contents of one disk to another (XFS Conversion?) and an improperly placed <b>slash</b>.  The solution is to move the contents of the user share named ".$disk['name']." to be placed within a validly named share.  Ask for assistance on the forums for guidance on doing this.","https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098739");
    }
  }
}

#############################################
# Check for no CPU scaling driver installed #
#############################################

function noCPUscaling() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  $output = exec("cpufreq-info -d");
  $output = trim($output);

  if ( ! $output ) {
    addOther("CPU possibly will not throttle down frequency at idle","Your CPU is running constantly at 100% and will not throttle down when its idle (to save heat / power).  This is because there is currently no CPU Scaling Driver Installed.  Seek assistance on the Unraid forums with this issue");
  }
}

#################################################################################
# Check for extra parameters within Repository (deprecated way of doing things) #
#################################################################################

function extraParamInRepository() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  if ( ! $dockerRunning ) { return; }

  $dockerTemplates = new DockerTemplates();
  $info = $dockerTemplates->getAllInfo();
  foreach ($info as $container) {
    if ( is_file($container['template'] ?? "") ) {
      $xmlTemplate = readXmlFile($container['template']);

      $repository = trim($xmlTemplate['Repository']);
      if ( strpos($repository," ") ) {
        addWarning("Docker application <b>".$xmlTemplate['Name']."</b> appears to have extra parameters contained within its <b>Repository</b> entry","Adding extra parameters by including them in the repository (eg: --cpuset-cpus) is deprecated, and may impact the ability of dockerMan to correctly manage your application (eg: unable to update, etc).  The proper way to add extra parameters is through the <b>Extra Parameters</b> section when you edit the container (you will have to hit Advanced Settings)  Fix this here: ".addLinkButton("Edit ".$xmlTemplate['Name'],"/Docker/UpdateContainer?xmlTemplate=edit:".$container['template']));
      }
    }
  }
}

#################################################################
# Checks for NerdPack installing inotifytools on Unraid 6.3RC6+ #
#################################################################
function inotifyToolsNerdPack() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  if ( version_compare($unRaidVersion,"6.3.0-rc6", "<") ) {
    return;
  }
  $nerdPackCFG = @parse_ini_file("/boot/config/plugins/NerdPack/NerdPack.cfg");
  if ( ! $nerdPackCFG ) {
    return;
  }
  $cfgEntries = array_keys($nerdPackCFG);

  foreach ($cfgEntries as $cfg) {
    if ( ! startsWith($cfg,"inotify-tools") ) {
      continue;
    }
    if ( $nerdPackCFG[$cfg] == "yes" ) {
      addWarning("inotify-tools set to install","inotify-tools is set to be installed by the NerdPack plugin.  This package is now included in Unraid 6.3RC6+, and NerdPack should be set to not install it.  Fix this here: ".addLinkButton("NerdPack Settings","/Settings/NerdPack"));
    }
  }
}

#######################################
# Check for exhausted inotify watches #
#######################################
function inotifyExhausted() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  if ( ! is_file("/usr/bin/inotifywatch") ) {
    return;
  }

  $filename = randomFile("/tmp");
  file_put_contents_atomic($filename,"doesn't matter");

  $inotifyResult = passthru("inotifywatch $filename -t 1 > /dev/null 2>&1",$returnValue);
  if ( $returnValue ) {
    addWarning("Possibly out of inotify watches","Many plugins (dynamix File Integrity, File Activity, Ransomware Protection and others utilize inotify watches to run.  Your system is returning an error when attempting to watch a file.  You may need to increase the maximum number of watches available (usually can be set within the plugins settings");
  }
  @unlink($filename);
}

############################
# Check for macvlan traces #
############################
function macvlan() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  if (version_compare($unRaidVersion,"6.12.0",">"))
      return;

  exec("cat /var/log/syslog | grep -i 'Modules linked in:'",$out);
  if ($out) {
    foreach ($out as $output) {
      if (strpos($output,"macvlan") ) {
        addError("macvlan call traces found","For the most stable system, you should switch the network driver in Settings - Docker (With the service stopped) from macvlan to instead be ipvlan","https://forums.unraid.net/topic/120220-fix-common-problems-more-information/page/2/#comment-1243020");
        break;
      }
    }
  }
}
################################
# Check for IRQ x nobody cared #
################################
function nobodyCared() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  exec("cat /var/log/syslog | grep -i -o 'irq .* nobody cared'",$out);
  if ( $out ) {
    foreach ($out as $output) {
      addWarning("$output found on your server","You should post your diagnostics and seek assistance from the forums before deciding to ignore this error.  The interrupts in use have been logged to assist in diagnosis");
    }
    exec("cat /proc/interrupts",$interrupts);
    logger("Interrupts listed as being in use:");
    foreach($interrupts as $line) {
      logger($line);
    }
  }
}
############################################################
# Check for devices whose driver could not switch off ASPM #
############################################################
function aspmNotDisabled() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  # Only kernel lines count, and only a driver name and a PCI address of exactly this shape are taken from them
  $stamp = '\S+ +\d+ [0-9:]+ \S+';
  $pci = '[0-9a-f]{4,8}:[0-9a-f]{2}:[0-9a-f]{2}\.[0-7]';
  $devices = array();
  $linkDown = array();
  foreach ( (glob($fixPaths['syslogPath']."/syslog*") ?: array()) as $syslog ) {
    $file = @fopen($syslog,"r");
    if ( ! $file ) { continue; }
    while ( ($line = fgets($file,8192)) !== false ) {
      if ( strpos($line,"can't disable ASPM; OS doesn't have ASPM control") !== false ) {
        if ( preg_match("~^$stamp kernel: ([A-Za-z0-9_-]{1,32}) ($pci): can't disable ASPM; OS doesn't have ASPM control\s*$~",$line,$match) ) {
          # "pci" is the bus, not a driver: a kernel quirk asked, before a driver was loaded
          if ( $match[1] != "pci" ) { $devices[$match[2]] = $match[1]; }
        }
      } elseif ( strpos($line,"Link is Down") !== false ) {
        if ( preg_match("~^$stamp kernel: [A-Za-z0-9_-]{1,32} ($pci) .*Link is Down\s*$~",$line,$match) ) {
          $linkDown[$match[1]] = ($linkDown[$match[1]] ?? 0) + 1;
        }
      }
    }
    fclose($file);
  }
  ksort($devices);
  foreach ($devices as $address => $driver) {
    # r8169 keeps ASPM off in the chip itself when Linux does not control it, so what the link shows says nothing there.
    if ( $driver == "r8169" ) { continue; }
    # The kernel logs the line whatever the current setting is, so only a device that has ASPM enabled right now is reported.
    # A device that is gone, or whose setting cannot be read, is not reported.
    if ( ! is_dir("/sys/bus/pci/devices/$address") ) { continue; }
    $lspci = array();
    exec("lspci -D -vv -s ".escapeshellarg($address)." 2>/dev/null",$lspci);
    if ( ! preg_match('~^\s+LnkCtl:\s+ASPM (L0s L1|L0s|L1) Enabled;~m',implode("\n",$lspci),$match) ) { continue; }

    $drops = $linkDown[$address] ?? 0;
    $title = "The $driver driver could not switch off ASPM for device $address";
    $text = "The driver of this device asked Linux to switch off ASPM (a PCIe power saving state), or some of its states, which a driver does when that is known to cause trouble with its device.  Linux could not do it, because it does not control ASPM on this system (the system firmware keeps control, or the server was booted with pcie_aspm=off).  ASPM {$match[1]} is enabled for this device right now, set by the BIOS, or by a plugin or script; the log does not say which states the driver wanted off.  ";
    if ( $drops ) {
      $text .= "The system log shows the network link of this device going down <b>$drops</b> time".($drops > 1 ? "s" : "").", which also happens when a cable is unplugged, a switch restarts or the network is restarted.  ";
    }
    addOther($title,$text."If the device misbehaves (for a network card: dropped connections or slow transfers), disable ASPM for it in the BIOS setup, or in the plugin or script that enables it.  If it works without problems, this can be ignored.");
  }
}
############################################
# Check for reiserfs formatted cache drive #
############################################
function reiserCache() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  $disks = parse_ini_file("/var/local/emhttp/disks.ini",true);

  if ( isset($disks['cache']['fsType']) ) {
    if ( in_array($disks['cache']['fsType'],["reiserfs","luks:reiserfs"]) && ( ! $disks['cache']['rotational'] ) ) {
      addWarning("SSD Cache Drive formatted as reiserFS","You have an SSD cache drive which has been formatted as reiserFS.  ReiserFS does not support trim, so you will encounter performance issues.  You should convert the cache drives format to XFS (or to BTRFS if you are planning a future cache-pool)");
    }
  }
  if ( version_compare($unRaidVersion,"6.11.0-rc1",">") ) {
    foreach ($disks as $disk) {
      if ( isset($disk['fsType']) && in_array($disk['fsType'],["reiserfs","luks:reiserfs"]) ) {
      addError("ResierFS on {$disk['name']} {$disk['fsType']}","ReiserFS is deprecated, and will be removed from the Linux Kernel in 2025.  Highly recommended to convert to XFS to prevent data loss in future releases of the OS","https://wiki.unraid.net/index.php/File_System_Conversion");
      }
    }
  }
}

################################################
# Check for SSD Cache, but not SSD trim plugin #
################################################
function SSDcacheNoTrim() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  if ( version_compare($unRaidVersion,"6.11.0-rc3") > 0 ) {
    return;
  }
  $disks = parse_ini_file("/var/local/emhttp/disks.ini",true);
  if ( version_compare($unRaidVersion,"6.9.0","<") ) {
    if ( ! is_array($disks['cache']) ) { return; }
    if ( (! $disks['cache']['rotational']) && (! is_file("/var/log/plugins/dynamix.ssd.trim.plg")) && ( $disks['cache']['status'] != "DISK_NP") ) {
      addWarning("Dynamix SSD Trim Plugin Not installed","Your cache drive is an SSD Drive, but you do not have the Dynamix SSD Trim plugin installed.  Your performance will suffer.  Install the plugin via the Apps Tab (Community Applications)");
    }
  } else {
    foreach ( $disks as $disk ) {
      if ( $disk['type'] !== "Cache" ) continue;
      if ( $disk['rotational'] ) continue;
      if ( ! $disk['fsType'] ) continue;
      if ( strpos($disk['fsType'],"btrfs") !== false ) continue;
      if ( $disk['status'] != "DISK_OK" ) continue;
      if ( is_file("/var/log/plugins/dynamix.ssd.trim.plg") )
        continue;
      addWarning("Dynamix SSD Trim Plugin Not installed","Your cache drive is an SSD Drive, but you do not have the Dynamix SSD Trim plugin installed.  Your performance will suffer.  Install the plugin via the Apps Tab (Community Applications)");
      break;
    }
  }
}

##################################
# Check for missing template URL #
##################################
function templateURLMissing() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  function my_xml_decode($string) {
    return strval(html_entity_decode($string, ENT_XML1, 'UTF-8'));
  }

  if ( $dockerRunning ) {
    $templates = readJsonFile($fixPaths['templates']);
    $dockerClient = new DockerClient();
    $dockerTemplates = new DockerTemplates();
    $info = $dockerClient->getDockerContainers();
    $myTemplates = $dockerTemplates->getAllInfo();

    if ( is_array($templates['applist'] ?? null) ) {
      $allApps = $templates['applist'];

      foreach ($info as $dockerInstalled) {
        $dockerImage = $dockerInstalled['Image'];
        foreach ($allApps as $app) {
          if (empty($app['TemplateURL'])) { continue; }
          if ( ($app['Repository'] === str_replace(":latest","",$dockerImage) ) || ($app['Repository'] === $dockerImage) ) {
            $name = $dockerInstalled['Name'];
            $xmlfile = $myTemplates[$name]['template'];
            if ( ! is_file($xmlfile) ) continue;
            $template = simplexml_load_file($xmlfile);
            $template_url = my_xml_decode($template->TemplateURL);
            $warning = null;
            if (empty($template_url)) {
              $warning = "Template URL for docker application <b>".$dockerInstalled['Name']."</b> is missing.";
            }
            else if ($template_url !== $app['TemplateURL']) {
              $warning = "Template URL for docker application <b>".$dockerInstalled['Name']."</b> is not the as what the template author specified.";
            }
            if (!empty($warning)) {
              addWarning($warning,  "The template URL the author specified is ".textHTML($app['TemplateURL']).". The template can be updated automatically with the correct URL. ".applyFixButton($xmlfile,$app['TemplateURL']));
            }
          }
        }
      }
    } else {
      addOther("Could not perform <b>docker application port</b> tests","The download of the application feed failed.");
    }
  }
}

##########################################################################################
# Check for docker applications whose current template has required fields with no      #
# default that the saved template does not have                                          #
##########################################################################################

function templateRequiredFields() {
  global $fixPaths, $dockerRunning;

  if ( ! $dockerRunning ) { return; }
  $dockerClient = new DockerClient();
  $dockerTemplates = new DockerTemplates();
  $myTemplates = $dockerTemplates->getAllInfo();
  # the containers that can be compared; without any, the large feed is not needed
  $myContainers = [];
  foreach ($dockerClient->getDockerContainers() as $container) {
    $name = $container['Name'];
    # the saved template Docker Manager uses for this container; none when something else made it (compose, docker run)
    $templateFile = $myTemplates[$name]['template'] ?? "";
    if ( ! $templateFile || ! is_file($templateFile) ) { continue; }
    $xml = @simplexml_load_file($templateFile);
    if ( ! $xml ) { continue; }
    # a version 2 template (what Docker Manager saves) without Config lines has no fields; an old version 1 template is not compared
    if ( ! isset($xml->Config) && (string)$xml['version'] != "2" ) { continue; }
    $url = trim((string)$xml->TemplateURL);
    if ( ! $url || strtolower($url) == "false" ) { continue; }
    $myContainers[$name] = $xml;
  }
  if ( ! $myContainers ) { return; }
  $feed = fullApplicationFeed();
  if ( ! is_array($feed['applist'] ?? null) ) { return; }

  # raw GitHub address without scheme variants or branch, so master and main match
  $urlKey = function($url) {
    $url = preg_replace('~^https?://raw\.github(usercontent)?\.com/~i','https://raw.githubusercontent.com/',trim($url));
    $url = preg_replace('~^https?://github\.com/([^/]+)/([^/]+)/(raw|blob)/~i','https://raw.githubusercontent.com/$1/$2/',$url);
    $url = str_replace("/refs/heads/","/",$url);
    if ( preg_match('~^https://raw\.githubusercontent\.com/([^/]+)/([^/]+)/[^/]+/(.+)$~i',$url,$m) ) {
      return strtolower("$m[1]/$m[2]/$m[3]");
    }
    return strtolower($url);
  };
  # image without tag, digest or Docker Hub prefix
  $repoKey = function($repo) {
    $repo = preg_replace('~(@.*|:[^/]+)$~','',strtolower(trim($repo)));
    return preg_replace('~^((docker\.io|index\.docker\.io|registry\.hub\.docker\.com)/)?(library/)?~','',$repo);
  };
  # a field is identified by its type and target (port also by protocol); a field turned off counts as its real type
  $fields = function($configs) {
    $out = [];
    foreach ($configs as $a) {
      $type = strtolower(trim($a['Type'] ?? ""));
      $disabled = (strpos($type,"disabled:") === 0) || (stripos(trim($a['Name'] ?? ""),"disabled:") === 0);
      if ( strpos($type,"disabled:") === 0 ) { $type = substr($type,9); }
      $target = trim($a['Target'] ?? "");
      if ( $type == "path" && strlen($target) > 1 ) { $target = rtrim($target,"/"); }
      $key = ($type == "port") ? "port:$target/".(strtolower(trim($a['Mode'] ?? "")) ?: "tcp") : "$type:$target";
      $out[$key] = ['type'=>$type,'target'=>$target,'name'=>strtolower(trim($a['Name'] ?? "")),'disabled'=>$disabled,
                    'required'=>strtolower($a['Required'] ?? "") == "true",'noDefault'=>trim($a['Default'] ?? "") === "" && trim($a['value'] ?? "") === ""];
    }
    return $out;
  };

  # the same image moved to another registry (Docker Hub to ghcr.io or lscr.io, for example)
  $baseKey = function($repo) use ($repoKey) {
    return preg_replace('~^(ghcr\.io|lscr\.io|quay\.io|gcr\.io|public\.ecr\.aws)/~','',$repoKey($repo));
  };

  $apps = [];
  $byUrl = [];
  foreach ($feed['applist'] as $app) {
    if ( ! is_array($app) || ! empty($app['Plugin']) || ! is_string($app['Repository'] ?? null) || empty($app['Config']) ) { continue; }
    $i = count($apps);
    $apps[] = $app;
    foreach (['TemplateURL','caTemplateURL'] as $k) {
      if ( ! is_string($app[$k] ?? null) || ! $app[$k] ) { continue; }
      $key = $urlKey($app[$k]);
      if ( ! in_array($i,$byUrl[$key] ?? [],true) ) { $byUrl[$key][] = $i; }  # both addresses of one app count once
    }
  }

  foreach ($myContainers as $name => $xml) {
    $image = $baseKey((string)$xml->Repository);
    $url = trim((string)$xml->TemplateURL);

    # match by template address, and the image has to be the same (it may have moved to another registry);
    # no match, or several and nothing to tell them apart, means nothing is compared
    $found = $byUrl[$urlKey($url)] ?? [];
    $found = array_values(array_filter($found,function($i) use ($apps,$baseKey,$image) { return $baseKey($apps[$i]['Repository']) == $image; }));
    if ( count($found) > 1 ) {
      $support = trim((string)$xml->Support);
      $project = trim((string)$xml->Project);
      $found = array_values(array_filter($found,function($i) use ($apps,$support,$project) {
        return ($support && ($apps[$i]['Support'] ?? "") == $support) || ($project && ($apps[$i]['Project'] ?? "") == $project);
      }));
    }
    if ( count($found) != 1 ) { continue; }

    $configs = $apps[$found[0]]['Config'];
    if ( isset($configs['@attributes']) ) { $configs = [$configs]; }
    $currentConfigs = [];
    foreach ($configs as $config) {
      if ( ! is_array($config) || ! is_array($config['@attributes'] ?? null) ) { continue; }
      # the feed has the value next to the attributes; templates often set the default only there
      $value = $config['value'] ?? "";
      $currentConfigs[] = $config['@attributes'] + ['value'=>is_scalar($value) ? (string)$value : ""];
    }
    $current = $fields($currentConfigs);
    $savedConfigs = [];
    foreach ($xml->Config as $config) {
      $savedConfigs[] = array_map('strval',iterator_to_array($config->attributes()));
    }
    $saved = $fields($savedConfigs);
    $extra = (string)$xml->ExtraParams;
    # port mappings do nothing on the host's or another container's network
    $noPorts = preg_match('/^((host|none)$|container:)/i',trim((string)$xml->Network)) || preg_match('/--(net|network)(=|\s+)[\'"]?((host|none)([\'"\s]|$)|container:)/',$extra);
    # set through Extra Parameters instead of a field
    $inExtra = function($field) use ($extra) {
      $target = preg_quote($field['target'],"~");
      if ( $field['type'] == "variable" ) { return preg_match('~--env-file|(^|\s)(-e|--env)(=|\s*)["\']?'.$target.'(=|["\'\s]|$)~',$extra); }
      if ( $field['type'] == "path" ) { return preg_match('~(:|target=|dst=|destination=)'.$target.'/?(["\':,\s]|$)~',$extra); }
      return preg_match('~(^|\s)(-p|--publish)(=|\s*)["\']?(\S*:)?'.$target.'(/|["\'\s]|$)~',$extra);
    };

    $missing = [];
    foreach ($current as $key => $field) {
      if ( ! $field['required'] || ! $field['noDefault'] || $field['disabled'] || isset($saved[$key]) ) { continue; }
      if ( $field['target'] === "" || ! in_array($field['type'],['path','port','variable']) ) { continue; }
      if ( ($noPorts && $field['type'] == "port") || $inExtra($field) ) { continue; }
      # a path or port with the same name at another target is the user's own choice
      if ( $field['type'] != "variable" && $field['name'] ) {
        foreach ($saved as $savedKey => $savedField) {
          if ( ! isset($current[$savedKey]) && $savedField['type'] == $field['type'] && $savedField['name'] == $field['name'] ) { continue 2; }
        }
      }
      $missing[] = ucfirst($field['type'])." <b>".htmlspecialchars($field['target'])."</b> (required, no default)";
    }
    if ( $missing ) {
      addOther("Docker application <b>$name</b> is missing settings that its template now asks for","The current template for <b>$name</b> has: ".implode(", ",$missing).". This is not an error by itself: your container may provide the same thing another way, and nothing has been changed. If the application needs it, edit the container and add the field with the target shown.");
    }
  }
}

function marvelControllerTest() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  exec("lspci -k",$testResults);
  foreach ($testResults as $line) {
    if (strpos($line,"Kernel driver in use: mvsas") ) {
      addWarning("Marvel Hard Drive Controller Installed","It appears that your server has a Marvel based hard drive controller installed within it.  <b>Some</b> users with Marvel based controllers exhibit random drives dropping offline, recurring parity errors during checks etc.  This tends to be exacberated if VT-D / IOMMU is enabled in the BIOS.  Generally, LSI based controllers would be preferred over Marvel based controllers because of these issues.  <strong>Note that these issues are out of Limetechs hands</strong>.  Depending upon the exact combination of hardware present in your server, you may not have any problems whatsoever.  <strong><em>If you have no problems, then this warning can be safely ignored</em></strong>, but future versions of Unraid (and later Kernel versions) may (or may not) present you with the previously mentioned issues.");
      break;
    }
  }
}

function breadTest() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  if ( is_file("/boot/config/plugins/flash.remount.plg") )
    return;

  # the name when it was mounted, and the one it has now: a drive that dropped offline can come back with another name
  $flash = preg_match('~^/dev/(\S+?)1 /boot ~m',(string)@file_get_contents("/proc/mounts"),$boot) ? [$boot[1]] : [];
  foreach ( @my_parse_ini_file($fixPaths['disks.ini'],true) ?: [] as $disk ) {
    if ( ($disk['type'] ?? "") == "Flash" && ($disk['device'] ?? "") ) $flash[] = $disk['device'];
  }
  $flash = implode("|",array_map("preg_quote",$flash ?: ["sda"]));
  $foundFlag = false;
  $syslogs = dirContents("/var/log");
  foreach ($syslogs as $syslog) {
    if ( startsWith($syslog,"syslog") ) {
      foreach (logline($syslog) as $logline) {
        if ( strpos($logline,"Directory bread") ) {
          if ( preg_match("~\(($flash)1\)~",$logline) ) {
            addError("Directory Bread Errors found","Directory Bread errors have been found.  This usually means (assuming that your flash drive didn't physically come disconnected) that your flash drive has dropped offline.  The most common solution to this is to try a different USB controller for your flash drive (USB2<-->USB3)","https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098743");
            $foundFlag = true;
            break;
          }
        }
      }
    }
    if ( $foundFlag ) {
      break;
    }
  }
}

function logline($filename) {
  $file = fopen("/var/log/$filename","r");
  if ( ! $file ) {
    die("$filename does not exist or cannot be opened");
  }
  while (($line = fgets($file)) !== false) {
    yield $line;
  }
  fclose($file);
}



function lessThan2G() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  $file = trim(str_replace("MemTotal:","",exec("cat /proc/meminfo | grep MemTotal:")));
  $raw = explode(" ",$file);

  if ($raw[0] < 1500000 ) {
    addWarning("Less than 2GB Memory Installed","Your system currently has {$raw[0]} {$raw[1]} memory installed.  For a trouble-free experience with Unraid, the functional minimum for a basic NAS server is 2GB of memory.  You should add more memory");
  }
}

##############################################################################
# Intel Atom C2000 of a stepping affected by erratum AVR54                  #
##############################################################################
function atomC2000AVR54() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  # Family 6, model 77 (4Dh) is the Atom C2000 (Avoton / Rangeley); the model name confirms it
  $cpuinfo = @file_get_contents($fixPaths['cpuinfo']);
  if ( ! $cpuinfo ) { return; }
  if ( ! preg_match("/^cpu family\s*:\s*6\s*$/m",$cpuinfo) || ! preg_match("/^model\s*:\s*77\s*$/m",$cpuinfo) ) { return; }
  if ( ! preg_match("/^model name\s*:.*Atom\(TM\) CPU\s+(C2\d{3})/m",$cpuinfo,$cpu) ) { return; }

  # Only the processor's own host bridge tells the stepping: in a VM, 00:00.0 is an emulated chipset with a revision of its own
  $bridge = $fixPaths['socBridge'];
  $vendor = trim((string)@file_get_contents("$bridge/vendor"));
  $device = trim((string)@file_get_contents("$bridge/device"));
  if ( strcasecmp($vendor,"0x8086") || ! preg_match("/^0x1f0[0-9a-f]$/i",$device) ) { return; }

  # The CPUID is 406D8 for both B0 and C0, so the stepping comes from the PCI revision ID of
  # device 00:00.0 (Intel 329460, Table 8): 2 = B0, 3 = C0. Intel lists AVR54 for B0 only, fixed in C0.
  if ( strcasecmp(trim((string)@file_get_contents("$bridge/revision")),"0x02") ) { return; }

  addWarning("<b>Intel Atom C2000</b> processor ({$cpu[1]}) is an early stepping affected by erratum AVR54",
    "Intel lists erratum AVR54 for the B0 stepping of this processor family, fixed in C0: the LPC clock outputs may stop working, and when that happens the system will no longer boot. ".
    "This server reports stepping <b>B0</b> (PCI revision 0x02 of device 00:00.0). ".
    "You may have nothing to fix: the board maker may already have corrected this board, and software cannot see that. Ask the board or NAS vendor whether yours has the correction. ".
    "If it does, ignore this warning. If it does not, or you cannot find out, keep your backups current and consider a replacement. ".
    "Source: Intel Atom C2000 Product Family Specification Update, document 329460, erratum AVR54.",
    "https://www.intel.com/content/dam/www/public/us/en/documents/specification-updates/atom-c2000-family-spec-update.pdf");
}

function checkDockerCompatible() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  if ( ! $dockerRunning ) { return; }

  $moderation = readJsonFile($fixPaths['moderation']);
  if ( ! is_array($moderation) ) { return; }
  $templates = readJsonFile($fixPaths['templates']);
  $allApps = $templates['applist'] ?? null;
  if ( ! is_array($allApps) ) { return; }

  $dockerClient = new DockerClient();
  $info = $dockerClient->getDockerContainers();

  foreach ( $info as $dockerApp ) {
    $image = $dockerApp['Image'];
    $Repository = explode(":",$image);
    $index = searchArray($allApps,"Repository",$Repository[0]);
    # several templates can use one image: warn only when none of them fits this version of Unraid
    $candidates = ( $index === false ) ? templatesForImage($allApps,$image) : [$allApps[$index]];
    # an official image (nginx, redis) belongs to no single app, so the limits of one app's template say nothing about it
    $official = strpos(normalizeImage($image)['name'],"library/") === 0;
    $template = null;
    foreach ( $candidates as $candidate ) {
      if ( $official ) { unset($candidate['MinVer'],$candidate['MaxVer']); }
      $candidate = array_merge($candidate,moderationForImage($moderation,$image,[$candidate['Repository'],$Repository[0]],"",true));
      if ( versionCheck($candidate) ) { continue 2; }
      $template = $template ?? $candidate;
    }
    if ( $template ) {
      $verMsg = "";
      if ( $template['MinVer'] ?? "" ) {
        $verMsg = "Minimum OS Version: Unraid v{$template['MinVer']} ";
      }
      if ( $template['MaxVer'] ?? "" ) {
        $verMsg .= "Maximum OS Version: Unraid v{$template['MaxVer']}";
      }
      addWarning("{$template['Name']} ({$template['Repository']}) Incompatible",feedHTML("{$template['Name']} has been flagged as being incompatible with your version of Unraid.  $verMsg"));
    }
  }
}

function CPUoverheat() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  $syslogs = glob("/var/log/syslog*");
  foreach ( $syslogs as $syslog ) {
    if (exec("cat $syslog | grep 'Package temperature above threshold'") ) {
      addWarning("CPU Overheating","Your CPU is overheating and has been throttled down (This may however be a transient occurance).  You may need to clean your filters and/or increase your cooling capacity.  Investigate here: ".addLinkButton("SYSLOG","Tools/Syslog"));
      break;
    }
  }
}

function statsButNoPreclear() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  if ( is_file("/var/log/plugins/statistics.sender.plg") && ( ! is_file("/var/log/plugins/preclear.disk.plg") ) ) {
    addWarning("Statistics installed","The statistics plugin is installed, but the preclear disk plugin is not installed.  There is no reason to have statistics installed but not Preclear.  It is recommended to uninstall statistics here: ".addLinkButton("Plugins","/Plugins"));
  }
}

function moverLogging() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  $pools = array_filter(@my_parse_ini_file($fixPaths['disks.ini'],true) ?: [],function($disk) {
    return ($disk['type'] ?? "") == "Cache" && ($disk['status'] ?? "") != "DISK_NP";
  });
  if ( ! $pools && ! is_dir("/mnt/cache") ) { return; }

  $iniFile = @parse_ini_file("/boot/config/share.cfg",true);
  if ( strtolower(($iniFile['shareMoverLogging'] ?? "")) == "yes" ) {
    addOther("Mover logging is enabled","It is generally recommended to disable mover logging as unless there are problems with the moving, it performs no useful function and merely fills up the syslog and makes other issues harder to diagnose.   Disable it here: ".addLinkButton("Scheduler","/Settings/Scheduler")."  (Go To Mover Settings)");
  }
}


function phpWarnings() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList,$unRaidVersion;

  if ( ! is_file("/var/log/plugins/tips.and.tweaks.plg") ) { return; }
  $tweaks = @parse_ini_file("/boot/config/plugins/tips.and.tweaks/tips.and.tweaks.cfg");
  if ( ($tweaks['PHP_WARNINGS'] ?? "") == "yes" ) {
    addOther("PHP Warnings are enabled","While this is not an error per se, if you are not a plugin developer, there is generally zero reason to enable this option, and under certain circumstances it can do nothing but spam your log with PHP warnings.  Fix it here: ".addLinkButton("Tips And Tweaks Settings","/Settings/TipsAndTweaks")."  (Go to Tweaks)");
  }
}

function invalidIncludedDisk() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList,$unRaidVersion;

  if ( ! is_dir("/mnt/user") ) { return; }

  foreach ($shareList as $share) {
    $shareCfg = my_parse_ini_file("/boot/config/shares/$share.cfg");
    $includedDisks = explode(",",$shareCfg['shareInclude'] ?? "");
    foreach ($includedDisks as $disk) {
      if ( ! is_dir("/mnt/$disk") ) {
        addError("Share <b>$share</b> has $disk set in its included disk settings","$disk is not defined / installed in the array.  This will cause errors when writing to the array.  Fix it here: ".addLinkButton("$share Settings","/Shares/Share?name=$share")."  NOTE:  Because of how the UI works, $disk will not appear in on this page.  You will need to make a change (any change), then revert the change and hit apply to fix this issue");
      }
    }
  }
}

function CPUSet() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList,$unRaidVersion;

  if ( ! $dockerRunning ) { return; }
  if ( ! version_compare($unRaidVersion,"6.5.3",">") ) { return; }

  $dockerTemplates = new DockerTemplates();
  $info = $dockerTemplates->getAllInfo();

  $userTemplates = glob("/boot/config/plugins/dockerMan/templates-user/*.xml");
  foreach ($userTemplates as $template) {
    $xml = @simplexml_load_file($template);
    if ( ! $xml ) continue;
    $Name = (string)$xml->Name;
    if ( ! isset($info[$Name]) ) continue;
    if (strlen($xml->CPUset) && strpos($xml->ExtraParams,"cpuset-cpus")) {
      addError("Docker Application $Name has duplicated entries for CPU pinning","Under Unraid version 6.6+, CPU pinning for docker applications via the extra parameters has been deprecated.  On this template, you have CPU pinning (--cpuset-cpus) contained in the extraparameters section of the template, and have also checked off one or more CPUs to pin the container to via the UI.  You should edit the container via the ".addLinkButton("Docker Tab","/Docker")." and remove the pinning from the extra parameters field");
    }
    if (strpos($xml->ExtraParams,"cpuset-cpus")) {
      addWarning("Docker Application $Name has CPU cores pinned via the extra parameters (--cpuset-cpus)","Under Unraid version 6.6+, CPU pinning for docker applications should be handled via the CPU Pinning section.  Fix it here: ".addLinkButton("Docker Tab","/Docker")." and remove the CPU pinning from the extra parameters section.  Note that if you DO NOT fix this, then you will NOT be able to change CPU pinning for the application via the GUI");
  }	}
}

function isolatedCPUdockerCollision() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList,$unRaidVersion;

  if ( ! $dockerRunning ) { return; }
  if ( ! version_compare($unRaidVersion,"6.5.3",">") ) { return; }

  $cmdLine = explode(" ",trim(file_get_contents("/proc/cmdline")));
#	$cmdLine = explode(" ","BOOT_IMAGE=/bzimage pcie_acs_override=downstream isolcpus=1,3 initrd=/bzroot,/bzroot-gui");


  foreach ($cmdLine as $option) {
    if (strpos($option,"isolcpus") !== false ) {
      $isolatedCPUs = explode("=",$option)[1];
    }
  }
  # "1,3-5" => [1,3,4,5]
  $cpuList = function($text) {
    $cpus = [];
    foreach (explode(",",$text) as $part) {
      if ( preg_match('/^(\d+)-(\d+)$/',trim($part),$range) ) {
        for ( $j = (int)$range[1]; $j <= (int)$range[2]; $j++ ) $cpus[] = $j;
      } elseif ( ctype_digit(trim($part)) ) {
        $cpus[] = (int)$part;
      }
    }
    return array_unique($cpus);
  };
  $isolated = $cpuList($isolatedCPUs ?? "");

  $dockerTemplates = new DockerTemplates();
  $info = $dockerTemplates->getAllInfo();

  foreach ($info as $name=>$container) {
    if ( count(array_intersect($cpuList($container['cpuset'] ?? ""),$isolated)) > 1 ) {
      addError("Docker Application $name has multiple CPUs pinned to isolated CPUs","Unless you know exactly what you are doing, pinning a docker application to multiple isolated CPUs will only allow the application to execute on a single isolated core ".addLinkButton("CPU Set","/Settings/CPUset")." and adjust either the Isolated CPUs or the applications CPU pinning");
    }
  }
}

function testXML() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList,$unRaidVersion;

  require_once("/usr/local/emhttp/plugins/fix.common.problems/include/xmlHelpers.php");

  foreach ( ["/boot/config/plugins/dockerMan/templates","/boot/config/plugins/dockerMan/templates-user"] as $directory) {
    $contents = glob("$directory/*.xml");
    foreach ($contents as $xmlfile) {
      $xml = file_get_contents($xmlfile);
      $o = TypeConverter::xmlToArray($xml,TypeConverter::XML_GROUP);
      if ( ! $o ) {
        addError("$xmlfile corrupted","A corrupted xml file will wind up having Unraid display numerous php errors in various tabs on the UI.  You will need to delete or edit and fix the file manually","https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098745");
      }
    }
  }
}

function writeCacheDisabled() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList,$unRaidVersion;

  $disksIni = my_parse_ini_file($fixPaths['disks.ini'],true);
  foreach ($disksIni as $drive) {
    if ( $fixSettings['disableSpinUp'] == "true" ) {
      if ( stripos($drive['color'],"blink") || $drive['spundown'] == "1") {
        continue;
      }
    }
    if ( ! $drive['device'] || ($drive['status'] == "DISK_NP") ) {
      continue;
    }
    if ( $drive['name'] == "flash" ) {
      continue;
    }

    $writeCache = exec("/usr/sbin/hdparm -W /dev/{$drive['device']} | grep 'write-caching' 2>/dev/null");

    if (stripos($writeCache,"off")) {
      addWarning("Write Cache is disabled on {$drive['name']}","You may experience slow read/writes to {$drive['name']}.  Write Cache should be enabled for better results.  Read this post ( <a href='https://forums.unraid.net/topic/46802-faq-for-unraid-v6/page/2/?tab=comments#comment-755621'>https://forums.unraid.net/topic/46802-faq-for-unraid-v6/page/2/?tab=comments#comment-755621</a> for more information.  NOTE: If this drive is connected to your server via USB, then this test and the fix may or may not work / be accurate as USB support for smartctl and hdparm is hit and miss");
    }
  }
}

function updatePluginSupport() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList,$unRaidVersion;

  $raw_templates = readJsonFile($fixPaths['templates']);
  $templates = $raw_templates['applist'] ?? null;
  if ( ! is_array($templates) ) { return; }
  $plugins = glob("/boot/config/plugins/*.plg");
  foreach ($plugins as $plugin) {
    $pluginURL = resolveCAProxyURL(plugin("pluginURL",$plugin));
    $pluginEntry = searchArray($templates,"PluginURL",$pluginURL);
    if ( $pluginEntry === false ) {
      $pluginEntry = searchArray($templates,"PluginURL",str_replace("https://raw.github.com/","https://raw.githubusercontent.com/",$pluginURL));
    }
    if ( $pluginEntry !== false && $templates[$pluginEntry]['PluginURL']) {
      $xml = simplexml_load_file($plugin);
      if ( ! $templates[$pluginEntry]['Support'] ) {
        continue;
      }
      if ( @plugin("support",$plugin) !== $templates[$pluginEntry]['Support'] ) {
        // remove existing support attribute if it exists
        if ( @plugin("support",$plugin) ) {
          $existing_support = $xml->xpath("//PLUGIN/@support");
          foreach ($existing_support as $node) {
            unset($node[0]);
          }
        }
        $xml->addAttribute("support",$templates[$pluginEntry]['Support']);
        $dom = new DOMDocument('1.0');
        $dom->preserveWhiteSpace = false;
        $dom->formatOutput = true;
        $dom->loadXML($xml->asXML());
        file_put_contents_atomic($plugin, $dom->saveXML());
        addOther("<b>".plugin("name",$plugin)."</b> Support Updated","The support thread has been updated to ".textHTML($templates[$pluginEntry]['Support']));
      }
    }
  }
}

function flashSyslog() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList,$unRaidVersion;

  $rsyslogCFG = @file_get_contents("/boot/config/rsyslog.conf");
  if ( strpos($rsyslogCFG,"/boot/logs/syslog") ) {
    addWarning("<b>Syslog mirrored to flash</b>","The syslog is currently mirrored to the flashdrive.  This option should only be used for troubleshooting, and extended use of this option may fill up your flash drive, increase the number of writes to it etc.  It should be disabled if you are not actively troubleshooting an issue with your server.  Change this here: ".addLinkButton("Syslog Server","/SyslogSettings"));
  }
}

###################################################################
# Check for scrub / balance schedules of a pool or disk that is gone #
###################################################################
# The Scrub and Balance schedule forms of a btrfs (zfs) device write /boot/config/plugins/dynamix/{scrub,balance}_<name>.cron
# and nothing removes that file when the pool is removed or renamed or the disk is reformatted to another file system: the
# form is no longer shown, and the job still runs, fails and logs nothing (the scripts send all output to /dev/null).
# The target is read from the command in the file, not from the file name (the name was fixed when the file was written and
# says nothing about what the command runs now), and compared with Unraid's own configuration (disks.ini and /boot/config/pools), never with what is mounted, so a
# stopped array does not make a valid schedule look stale. An encrypted file system is "luks:btrfs" there.
function staleScrubBalanceSchedules() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList,$unRaidVersion;

  $cronFiles = array_merge(glob("/boot/config/plugins/dynamix/scrub_*.cron") ?: [],glob("/boot/config/plugins/dynamix/balance_*.cron") ?: []);
  if ( ! $cronFiles ) return;
  $disks = my_parse_ini_file($fixPaths['disks.ini'],true);
  if ( ! is_array($disks) || ! $disks ) return;   # no configuration to compare with: report nothing

  $vars = my_parse_ini_file($fixPaths['var.ini']);
  $started = ($vars['mdState'] ?? "") == "STARTED";
  $known = [];   # name => file system as configured ("" while not known yet), only for devices that exist
  foreach ( $disks as $disk ) {
    $name = $disk['name'] ?? "";
    $type = $disk['type'] ?? "";
    if ( $name === "" || ! in_array($type,["Data","Cache","Boot"]) ) continue;
    if ( $type == "Data" && ($disk['status'] ?? "") == "DISK_NP" ) {   # slot without a disk
      if ( $started ) continue;
      $known[$name] = "";   # array stopped: the disks may be in the middle of being assigned again
      continue;
    }
    $known[$name] = preg_replace("/^luks:/","",$disk['fsType'] ?? "");
  }
  foreach ( glob("/boot/config/pools/*.cfg") ?: [] as $poolCfg ) {
    $name = basename($poolCfg,".cfg");
    if ( isset($known[$name]) && $known[$name] !== "" && $known[$name] !== "auto" ) continue;   # disks.ini already says which file system
    $cfg = my_parse_ini_file($poolCfg);
    $known[$name] = preg_replace("/^luks:/","",$cfg['diskFsType'] ?? ($known[$name] ?? ""));
  }
  $mounts = @file("/proc/mounts",FILE_IGNORE_NEW_LINES) ?: [];

  $stale = [];
  foreach ( $cronFiles as $file ) {
    # Only a file in which every job is stale: the advice is to remove the whole file
    $active = 0;
    $inFile = [];
    foreach ( @file($file,FILE_IGNORE_NEW_LINES) ?: [] as $line ) {
      $line = trim($line);
      if ( $line === "" || $line[0] == "#" ) continue;
      $active++;
      if ( ! preg_match("#^.*/scripts/(btrfs_scrub|btrfs_balance|zfs_scrub)\s+start\s+(\S+)#",$line,$m) ) continue;
      $need = ($m[1] == "zfs_scrub") ? "zfs" : "btrfs";
      if ( $need == "zfs" ) {
        $target = $m[2];
        if ( ! preg_match("/^[A-Za-z][A-Za-z0-9_.:-]*$/",$target) ) continue;
      } else {
        if ( ! preg_match("#^/mnt/([^/]+)/?$#",$m[2],$t) ) continue;   # not an array disk or pool mount point: not ours to judge
        $target = $t[1];
      }
      $isDisk = (bool)preg_match("/^disk[0-9]+$/",$target);
      $mounted = false;   # still mounted with the right file system (a pool made outside Unraid's configuration)
      foreach ( $mounts as $mount ) {
        $f = explode(" ",$mount);
        if ( $need == "zfs" ? ((($f[0] ?? "") === $target || strpos($f[0] ?? "","$target/") === 0) && ($f[2] ?? "") == "zfs") : (($f[1] ?? "") === "/mnt/$target" && ($f[2] ?? "") == "btrfs") ) $mounted = true;
      }
      if ( $mounted ) continue;
      if ( ! isset($known[$target]) ) {
        $reason = $isDisk ? "$target is not assigned to the array any more" : "the pool $target no longer exists";
      } elseif ( $known[$target] !== "" && $known[$target] !== "auto" && $known[$target] !== $need ) {
        $reason = ($isDisk ? "$target" : "the pool $target")." is formatted ".$known[$target]." now, not $need";
      } else {
        continue;
      }
      $inFile[] = [$target,$reason,($m[1] == "btrfs_balance" ? "balance" : "scrub")];
    }
    if ( count($inFile) != $active ) continue;
    foreach ( $inFile as [$target,$reason,$job] ) {
      $stale[$target]['reason'] = $reason;
      $stale[$target]['files'][basename($file)] = $job;
    }
  }

  foreach ( $stale as $target => $info ) {
    $names = array_keys($info['files']);
    $list = implode(", ",array_map(function($n) { return "<b>".htmlspecialchars($n,ENT_QUOTES)."</b>"; },$names));
    $remove = "rm -f ".implode(" ",array_map(function($n) { return escapeshellarg("/boot/config/plugins/dynamix/$n"); },$names))." && /usr/local/sbin/update_cron";
    addWarning("Scrub / balance schedule for <b>".htmlspecialchars($target,ENT_QUOTES)."</b> no longer matches a device",
      "Unraid still runs the ".implode(" and ",array_unique(array_values($info['files'])))." schedule in $list for ".htmlspecialchars($target,ENT_QUOTES).", but ".htmlspecialchars($info['reason'],ENT_QUOTES).". ".
      "Each run fails and nothing is written to the log (the job's output goes to /dev/null), so nothing is scrubbed or balanced and nothing says so. ".
      "Unraid does not remove a schedule when a pool is removed or renamed or a disk is formatted again, and the device's page no longer shows it. ".
      "To remove it, run this at the command prompt: <b>".htmlspecialchars($remove,ENT_QUOTES)."</b>. ".
      "If the pool or disk is coming back with the same name and file system, ignore this warning; or create it again and set its Scrub / Balance schedule to Disabled, which removes the file. ".
      "If you remove the file and use the name again later, set the schedule again: its page can still show the old one."
    );
  }
}

function unassignedDevicesPlus() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList,$unRaidVersion;

  if ( is_file("/var/log/plugins/unassigned.devices.plg") && ! is_file("/var/log/plugins/unassigned.devices-plus.plg") ) {
    addOther("Unassigned Devices <b>Plus</b> not installed","If you use unassigned devices to mount devices that are formatted with exFAT (ie: flash drives) or HSF+, then you also require UD+ to be installed (available within Apps).  If you only use UD to mount disks formatted as BTRFS, XFS, or network shares via SMB/NFS, then this is not required and this message can be safely ignored");
  }
  if ( ! is_file("/var/log/plugins/unassigned.devices.plg") && is_file("/var/log/plugins/unassigned.devices-plus.plg") ) {
    addOther("Unassigned Devices <b>Plus</b> installed","Unassigned Devices Plus is installed, but Unassigned Devices is not.  There is zero point in having Unassigned Devices Plus installed without having Unassigned Devices installed.  You should uninstall Unassigned Devices Plus or install Unassigned Devices");
  }
}

function sysdream() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList,$unRaidVersion;

  if ( version_compare($unRaidVersion,"6.7.2",">") && version_compare($unRaidVersion,"6.8.1","<") ) {
    addError("Vulnerable Unraid Version","You are currently running Unraid version $unRaidVersion.  This version is susceptible to a would be attacker being able to bypass the login credentials and potentially run inject code into your servers software.  You should upgrade your OS to 6.8.2+.  See <a href='https://forums.unraid.net/topic/88253-critical-security-vulnerabilies-discovered/' target='_blank'>HERE</a> for more details");
  }
  if ( version_compare($unRaidVersion,"6.6.0",">=") && version_compare($unRaidVersion,"6.7.2","<=") ) {
    if ( ! is_file("/var/log/plugins/sysdream.plg") ) {
      addError("Vulnerable Unraid Version","You are currently running Unraid version $unRaidVersion.  This version is susceptible to a would be attacker being able to bypass the login credentials and potentially run inject code into your servers software.  There is a plugin available within the Apps tab (sysdream) to mitigate this security vulnerabilty that should be installed.  See <a href='https://forums.unraid.net/topic/88253-critical-security-vulnerabilies-discovered/' target='_blank'>HERE</a> for more details");
    }
  }
}

function caNotifications() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList,$unRaidVersion;

  if ( is_file("/var/log/plugins/community.applications.plg") ) {
    $caNotify = parse_plugin_cfg("community.applications");
    if ( ($caNotify['notifications'] ?? "") == "no" ) {
      addOther("Background notifications not enabled","CA has background notifications to alert you if you have known malware installed on your server, or if your server is vulnerable to certain security issues, etc.  It is highly advised to enable this scanning via ".addLinkButton("CA Settings","/Apps/ca_settings"));
    }
  }
}

function legacyVFIO() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList,$unRaidVersion;

  if ( version_compare($unRaidVersion,"6.9.0-rc2","<") ) {
    return;
  }
  $found = false;
  $cmdline = explode(' ',trim(file_get_contents('/proc/cmdline')));
  foreach ($cmdline as $cmd) {
    if ((strpos($cmd,'vfio-pci.ids')!==false) || (strpos($cmd,'xen-pciback.hide')!==false)) {
      $found = true;
      break;
    }
  }
  if ($found) {
    addWarning("Legacy PCI Stubbing found","vfio-pci.ids or xen-pciback.hide found within syslinux.cfg.  For best results on Unraid 6.9+, it is recommended to remove those methods of isolating devices for use within a VM and instead utilize the options within Tools - System Devices.  See <a href='https://forums.unraid.net/topic/93781-guide-bind-devices-to-vfio-pci-for-easy-passthrough-to-vms/' target='_blank'>HERE</a> for more details");
  }
}

# network.ini keeps the settings of a port that is shut down or no longer there
function nicUp($number) {
  foreach (["br","bond","eth"] as $kind) {   # the outermost one has the address
    if ( is_dir("/sys/class/net/$kind$number") ) return trim(@file_get_contents("/sys/class/net/$kind$number/operstate")) != "down";
  }
  return false;
}

function getNics () {
  $eths = [];
  for ($i=0; $i<10; $i++) {
    $ethi="eth".$i; // $ethi is a string
    global $$ethi;
    $eth=$$ethi;    // $eth is an array
    if (!empty($eth) && nicUp($i)) {
      array_push($eths, $ethi);
    }
  }
  return $eths;
}

function checkBonding () {
  // bonding modes defined on Eth0.page
  // 0 = "balance-rr" (complex - requires configuration of network switch)
  // 1 = "active-backup" (simple - no special network switch configuration is required)
  // 2 = "balance-xor" (complex)
  // 3 = "broadcast" (complex)
  // 4 = "802.3ad" (complex)
  // 5 = "balance-tlb" (simple)
  // 6 = "balance-alb" (simple)
  // https://wiki.linuxfoundation.org/networking/bonding#switch_configuration
  $complexBond = [0,2,3,4];
  $eths = getNics();
  foreach ($eths as $ethi) {
    global $$ethi;
    $eth=$$ethi;
    if (($eth["BONDING"] ?? "") === "yes") {
      if (is_numeric($eth["BONDING_MODE"] ?? "") && in_array((int)$eth["BONDING_MODE"], $complexBond)) {
        # with 802.3ad the switch tells its address, unless it is not configured for it
        $bond = @file_get_contents("/proc/net/bonding/".str_replace("eth","bond",$ethi));
        if ( $eth["BONDING_MODE"] == 4 && preg_match('/Partner Mac Address: *(?!00:00:00:00:00:00)[0-9a-f:]{17}/i',(string)$bond) ) continue;
        addWarning("Complex bonding mode on $ethi","You have configured $ethi with a bonding mode that requires additional configuration on your network switch. If your switch is not configured to support this mode you should change $ethi to the default bonding mode of 'active-backup'. If your switch is properly configured you can ignore this warning. ".addLinkButton("Network Settings","/Settings/NetworkSettings"),"https://forums.unraid.net/topic/120220-fix-common-problems-more-information/page/2/?tab=comments#comment-1100015");
      }
    }
  }

}

function getNetwork4($eth) {
  $ip = ip2long($eth['IPADDR:0'] ?? "");
  $mask = ip2long($eth['NETMASK:0'] ?? "");
  return $ip && $mask ? long2ip($ip & $mask) : null;
}

function checkSameNetwork() {
  // https://www.ni.com/en-us/support/documentation/supplemental/11/best-practices-for-using-multiple-network-interfaces--nics--with.html#section--1358462000
  $networks4 = [];
  $eths = getNics();
  foreach ($eths as $ethi) {
    global $$ethi;
    $eth=$$ethi;
    $network4=getNetwork4($eth);
    if ($network4) {
      if ( isset($networks4[$network4]) ) {
        $othernic=$networks4[$network4];
        $members = function($nic) {   # the lists stay in the settings when bonding or bridging is switched off
          $nic = $GLOBALS[$nic];
          return array_merge(($nic["BONDING"] ?? "") == "yes" ? explode(",",$nic["BONDNICS"] ?? "") : [],
                             ($nic["BRIDGING"] ?? "") == "yes" ? explode(",",$nic["BRNICS"] ?? "") : []);
        };
        if (in_array($othernic,$members($ethi)) || in_array($ethi,$members($othernic))) {
          // both nics are part of the same bond or bridge, is probably ok
        } else {
          addError("Multiple NICs on the same IPv4 network","$othernic and $ethi both have IP addresses on the $network4 network. This is rarely a valid configuration. ".addLinkButton("Network Settings","/Settings/NetworkSettings"),"https://forums.unraid.net/topic/120220-fix-common-problems-more-information/page/2/?tab=comments#comment-1100014");
        }
      } else {
        $networks4[$network4]=$ethi;
      }
    }
  }
}

function extraPackages() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList,$unRaidVersion;

  if ( ! empty(glob("/boot/extra/*.txz")) ) {
    addWarning("Extra Packages Found","Extra packages being installed were found in /boot/extra.  It is not recommended to install any packages this way.");
  }
}

function authorizedKeysInGo() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList,$unRaidVersion;

  if ( version_compare($unRaidVersion,"6.9.0","<") ) return;
  $go = file("/boot/config/go");
  foreach ($go as $line) {
    if (startsWith(trim($line),"#")) continue;
    if (strpos($line,"authorized_keys") ) {
      addWarning("Setting up of authorized keys possibly found in go file","It is recommended to not set up authorized keys for you server via go, but rather like <a href='https://wiki.unraid.net/Manual/Release_Notes/Unraid_OS_6.9.0#SSH_Improvements' target='_blank'>THIS</a>");
      break;
    }
  }
}

function reservedUserName() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList,$unRaidVersion;

  if ( version_compare($unRaidVersion,"6.9.0","<") ) return;

  $reservedNames = ["parity","parity2","parity3","diskP","diskQ","diskR","disk","disks","flash","boot","user","user0","dev","disk0","disk1","disk2","disk3","disk4","disk5","disk6","disk7","disk8","disk9","disk10","disk11","disk12","disk13","disk14","disk15","disk16","disk17","disk18","disk19","disk20","disk21","disk22","disk23","disk24","disk25","disk26","disk27","disk28","disk29","disk30","disk31"];
  $flag = false;
  foreach ($reservedNames as $reservedName) {
    if ( is_dir("/mnt/user/$reservedName") ) {
      addError("Reserved user share {$reservedName}","You have a share named $reservedName.  Since 6.9.0, this is now a reserved name and cannot be used as a share.  You will need to rename this share at the command prompt for the system to work properly. See <a href='https://forums.unraid.net/topic/103966-solved-690-upgrade-user-shares-gone/?tab=comments#comment-960763' target='_blank'>HERE</a>","https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1098739");
    }
  }
}

function rootPassword() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList,$unRaidVersion;

  $passwordCheck = exec("passwd --status root");
  if ( strpos($passwordCheck,"NP") )
    addError("No root password set","It is very highly advised to have a password set for the root user.  Change it here ".addlinkButton("ROOT USER","/Users/UserEdit?name=root"));
}

function xmrig() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList,$unRaidVersion;

  if ( stripos(file_get_contents("/boot/config/go"),"xmrig") ) {
    addWarning("Possible mining software being installed in go file","Your go file (/boot/config/go) contains a reference to xmrig.  This may mean that your system has been compromised and is installing mining software on your server");
  }
  exec("ps -auxf | grep -v grep | grep -i xmrig",$output);
  if ( count($output) ) {
    foreach ($output as $line) {
      logger("FCP Debug Log: $line");
    }
    addWarning("Possible mining software running","xmrig is currently running in your server.  If you are purposely running mining software then this warning is safe to ignore.  If you are not then your system has been possibly compromised (or you have installed a random docker via CA's dockerHub search that contains mining software");
  }
}

function shareSpace69() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList,$unRaidVersion;

  if ( $unRaidVersion != "6.9.2" ) return;

  foreach ($shareList as $share) {
    if ( ! is_dir("/mnt/user/$share") ) continue;
    if ( ! strpos($share," ") ) continue;
    if ( ! is_file("/boot/config/shares/$share.cfg") ) continue;
    if ( ! strpos($share," ") ) continue;
    $sharecfg = parse_ini_file("/boot/config/shares/$share.cfg");
    if ( $sharecfg['shareUseCache'] == "prefer" && is_dir("/mnt/{$sharecfg['shareCachePool']}") ) {
      addWarning("Share <em>$share</em> set to prefer a cache pool, but will not move","Due to a current issue in Unraid 6.9.2, shares with spaces in them will never get moved to the cache pool.  Advised to rename the share without using a space");
    }
  }
}

function testTLD() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList,$unRaidVersion, $unRaidVars;

  if ( version_compare($unRaidVersion,"6.9.0","<") ) return;

  $unRaidVars = my_parse_ini_file($fixPaths['var.ini']);
  $expected_host = "{$unRaidVars['NAME']}".($unRaidVars['LOCAL_TLD'] ? ".{$unRaidVars['LOCAL_TLD']}" : '');

  $cert_path = "/boot/config/ssl/certs/";
  $https_1_cert = "{$unRaidVars['NAME']}_unraid_bundle.pem";
  $https_2_cert = 'certificate_bundle.pem';

  // if < 6.10 and USE_SSL is no and certificate_bundle.pem exists, recommend to delete certificate_bundle.pem before upgrading to 6.10
  if ( version_compare($unRaidVersion,"6.9.9","<") ) {
    if ($unRaidVars['USE_SSL']=="no" && file_exists($cert_path.$https_2_cert)) {
      addWarning("Unused Certificate","SSL is disabled, but an SSL certificate exists. To prevent unexpected port conflicts when upgrading to 6.10, we recommend that you delete the unused certificate. ","https://forums.unraid.net/topic/120220-fix-common-problems-more-information/page/2/#comment-1111311");
    }
  }

  // don't check certs that are self-signed by Unraid, they had issues in 6.9 and will automatically be regenerated in 6.10+
  if (file_exists($cert_path.$https_1_cert)) {
    if (!isUnraidSelfSignedCert($cert_path.$https_1_cert)) {
      // check whether the certificate is valid for the expected_host
      // this is primarily useful in Unraid 6.9, as a warning that the cert will be replaced when they upgrade to 6.10+
      if (!checkCertCn($cert_path.$https_1_cert, $unRaidVars['NAME'], $expected_host)) {
        addWarning("Invalid Certificate 1","Your {$https_1_cert} certificate is not valid for your system's hostname '{$expected_host}'. Either adjust the system name and local TLD to match the certificate, or get a certificate that matches your settings.","https://forums.unraid.net/topic/120220-fix-common-problems-more-information/page/2/?tab=comments#comment-1099982");
      }
    }
  }

  if (file_exists($cert_path.$https_2_cert)) {
    if (isUnraidLegacyCert($cert_path.$https_2_cert)) {
      // after 2024-JAN-01, unraid.net certificates will no longer be renewed
      addWarning("Legacy certificate detected","Your unraid.net certificate needs to be upgraded to a myunraid.net certificate ASAP.", "https://unraid.net/blog/ssl-certificate-update-2");
    } elseif (!isUnraidWildcardCert($cert_path.$https_2_cert)) {
      // in 6.10.? the https_2_cert can only be used for unraid.net or myunraid.net certificates. Flag any custom certs here.
      addWarning("Invalid Certificate 2","Your customized certificate '{$https_2_cert}' should be renamed to '{$https_1_cert}'. The {$https_2_cert} certificate is reserved for myunraid.net certificates.", "https://wiki.unraid.net/Manual/Security#Custom_Certificates");
    }
  }

  # every part between the dots can have 1 to 63 characters, the last one at least 2
  $validTLD = preg_match('/^([a-z0-9-]{1,63}\.)*[a-z0-9-]{2,63}\.?$/iD',trim($unRaidVars['LOCAL_TLD'])) && strlen($expected_host) <= 253;
  if ( !$unRaidVars['LOCAL_TLD'] )
    addWarning("Blank TLD","The TLD set within Settings - Management settings is blank.  This should be set to 'local' or an actual domain name.  (A blank entry is only valid if both NetBIOS and SMBv1 are both enabled.  Due to security issues, SMBv1 is deprecated and/or disabled in modern operating systems, including Windows)  Fix this here:  ".addLinkButton(" Management Settings","Settings/ManagementAccess"),"https://forums.unraid.net/topic/120220-fix-common-problems-more-information/?tab=comments#comment-1099981");
  elseif ( ! $validTLD )
    addWarning("Invalid characters in TLD","Invalid characters found in TLD, or it is too short or too long.  Only a-z, A-Z, 0-9 and - (hyphen) are allowed, with dots between the parts of a longer name.  Each part can have up to 63 characters, and the last part needs at least 2.  Fix it here:  ".addLinkButton("Management Settings","Settings/ManagementAccess"));
  elseif ( strtolower($unRaidVars['LOCAL_TLD']) != "local" ) {
    // when TLD is "local", mdns is used for name resolution
    // if TLD is something else, then ensure there is a DNS record that resolves correctly

    // do DNS lookup of servername.TLD
    $result = @dns_get_record($expected_host, DNS_A);
    $ip = ($result) ? $result[0]['ip'] : '';

    // determine local ipv4
    $ethX = 'eth0';
    global $$ethX;
    $internalip = $$ethX['IPADDR:0'] ?? "";
    if ($internalip) {
      $dnsserver = $$ethX['DNS_SERVER1'] ?? "";
      // warn if servername.TLD does not resolve correctly
      if (!$ip) {
        addWarning("Missing DNS entry for host", "Using DNS server {$dnsserver}, Unraid is unable to resolve '{$expected_host}'. If this url resolves for your client computers using a different DNS server, you can probably ignore this warning. Otherwise, you should set your TLD to 'local' or add a DNS entry for '{$expected_host}' that points to {$internalip}.  The local TLD can be adjusted here:   ".addLinkButton("Management Settings","Settings/ManagementAccess"),"https://forums.unraid.net/topic/120220-fix-common-problems-more-information/page/2/?tab=comments#comment-1099984");
      } elseif (! in_array($internalip,array_column($result,'ip'))) {
        addWarning("Wrong DNS entry for host", "Using DNS server {$dnsserver}, the DNS entry for '{$expected_host}' resolves to {$ip}. If this url resolves correctly for your client computers using a different DNS server, you can probably ignore this warning. Otherwise, you should ensure that it resolves to {$internalip}.","https://forums.unraid.net/topic/120220-fix-common-problems-more-information/page/2/?tab=comments#comment-1099984");
      }
    }
  }
}

##################################
# Check for non CA known plugins #
##################################

function unknownPluginInstalled() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  $templates = readJsonFile($fixPaths['templates']);
  if ( ! $developerMode ) {
    $pluginList = array_diff(scandir("/var/log/plugins"),array(".",".."));

    if ( is_array($templates['applist'] ?? null) ) {
      foreach ($templates['applist'] as $template) {
        if (isset($template['Plugin'])) {
          $allPlugins[] = $template;
        }
      }
      if ( ! $allPlugins ) { return; }
      foreach ($pluginList as $plugin) {
        if ( is_file("/boot/config/plugins/$plugin") && pathinfo($plugin,PATHINFO_EXTENSION) == "plg" ) {
          if ( ( $plugin == "fix.common.problems.plg") || ( $plugin == "dynamix.plg" ) || ($plugin == "unRAIDServer.plg") || ($plugin == "community.applications.plg") ) {
            continue;
          }
          $pluginPath = escapeshellarg("/var/log/plugins/$plugin");
          $pluginURL = resolveCAProxyURL(exec("/usr/local/emhttp/plugins/dynamix.plugin.manager/scripts/plugin pluginURL $pluginPath"));
          $flag = false;
          foreach ($allPlugins as $checkPlugin) {
            if ( is_array($checkPlugin['PluginURL']) ) {                  # due to coppit
              $checkPlugin['PluginURL'] = $checkPlugin['PluginURL'][1];
            }

            if ( strtolower($pluginURL) == strtolower($checkPlugin['PluginURL']) ) {
              $flag = true;
              break;
            }
          }
          if ( ! $flag ) {
            addWarning("The plugin <b>$plugin</b> is not known to Community Applications and is possibly incompatible with your server","As a <em>general</em> rule, if the plugin is not known to Community Applications, then it is not compatible with your server.  It is recommended to uninstall this plugin ".addLinkButton("Plugins","/Plugins"));
          }
        }
      }
    } else {
      addOther("Could not perform <b>unknown plugins</b> installed checks","The download of the application feed failed.");
    }
  }
}

function testDockerOptsIp() {
  global $fixPaths;

  $dockerCfg = my_parse_ini_file($fixPaths['docker.cfg']);
  $matches = null;
  if ( ! ( $dockerCfg['DOCKER_OPTS'] ?? null ) )
    return;
  preg_match('/^.*--ip=(\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}).*$/', $dockerCfg['DOCKER_OPTS'], $matches);
  if ($matches && $matches[1]) {
    $dockerOptIp = $matches[1];
    $addresses = [];
    foreach (["br0","bond0","eth0"] as $ethX) {   # with bridging or bonding the address is not on eth0
      if ( $ethX != "eth0" && ! is_dir("/sys/class/net/$ethX") ) continue;
      $ip = @ipaddr($ethX);
      $addresses[] = is_array($ip) ? $ip[0] : $ip;
    }
    $addresses = array_values(array_filter($addresses));
    exec("ip -4 -br addr show scope global 2>/dev/null",$all);
    preg_match_all('~\s(\d+\.\d+\.\d+\.\d+)/~',implode("\n",$all),$others);
    if ($addresses && ! in_array($dockerOptIp,array_merge($addresses,$others[1]))) {
      $internalip = $addresses[0];
      addWarning("Docker Opts IP issue", "DOCKER_OPTS in /boot/config/docker.cfg references IP $dockerOptIp, it should probably reference $internalip instead (or completely remove the reference altogether).  This has to be done via a manual edit of the docker.cfg file on the flash drive");
    }
  }
}

##############################################################
# Check for share set to Copy-on-Write, but NOCOW folder (C) #
##############################################################
function nocowMismatch() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  if ( version_compare($unRaidVersion,"6.10.0","<") ) return;

  $disks = my_parse_ini_file($fixPaths['disks.ini'],true);
  foreach ( $disks as $disk ) {
    if ( ($disk['status'] ?? "") !== "DISK_OK" ) continue;
    if ( strpos($disk['fsType'] ?? "","btrfs") === false ) continue;
    # leave disks that are spun down asleep, as writeToDriveTest() does
    if ( ($fixSettings['disableSpinUp'] ?? "true") == "true" && ( stripos($disk['color'] ?? "","blink") || ($disk['spundown'] ?? "") == "1" ) ) continue;
    $btrfs[] = $disk['name'];
  }
  if ( ! isset($btrfs) ) return;

  # Effective share settings as emhttp has them.  A share without a .cfg file, or without a
  # shareCOW line in it, uses the default "auto" (Copy-on-Write), as on the share settings page.
  $shareStates = @parse_ini_file("/var/local/emhttp/shares.ini",true) ?: [];

  foreach ( $shareList as $share ) {
    if ( startsWith($share,".") ) continue;
    if ( isset($shareStates[$share]['cow']) ) {
      $cow = $shareStates[$share]['cow'];
    } else {
      $shareCfg = is_file("/boot/config/shares/$share.cfg") ? my_parse_ini_file("/boot/config/shares/$share.cfg") : [];
      $cow = $shareCfg['shareCOW'] ?? "auto";
    }
    if ( $cow == "no" ) continue;
    foreach ( $btrfs as $pool ) {
      $path = "/mnt/$pool/$share";
      if ( ! is_dir($path) ) continue;
      $attr = exec("lsattr -d ".escapeshellarg($path)." 2>/dev/null",$output,$exitCode);
      if ( $exitCode !== 0 ) continue;  # cannot read the attribute: nothing is reported
      $flags = explode(" ",$attr)[0];
      if ( strpos($flags,"C") !== false ) {
        $shareHTML = htmlspecialchars($share,ENT_QUOTES);
        $poolHTML = htmlspecialchars($pool,ENT_QUOTES);
        $command = htmlspecialchars("find ".escapeshellarg($path)." -xdev -type d -exec chattr -C {} +",ENT_QUOTES);
        addWarning("Share <b>$shareHTML</b> is set to use Copy-on-Write, but its folder on <b>$poolHTML</b> has the No Copy-on-Write (NOCOW) attribute","New files created in this folder will silently not have checksums and will not self-heal on a redundant pool.  The share setting only applies when the folder is first created, so it cannot be changed on the share's settings page.  If NOCOW was chosen on purpose, for example for VM disks or databases, ignore this warning.  Otherwise, to make new files use Copy-on-Write, stop anything using the share and run <b>$command</b> at the command prompt.  It changes the folders in the share, including any subfolder set to NOCOW on purpose, but not those inside a nested btrfs subvolume.  Files which already exist keep the NOCOW attribute until they are copied (not moved) to a new file.","https://forums.unraid.net/topic/123037-reconsider-btrfs-nocow-default-option-on-domains-share-due-to-irrecoverable-corruption-risks/");
      }
    }
  }
}

function corruptFlash() {
  global $fixPaths, $unRaidVersion, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  $paths = ["/boot/config","/boot/config/shares","/boot/config/plugins/dynamix"];
  $excluded = ["/boot/config/favorites.cfg","/boot/config/case-model.cfg","/boot/config/plugins/dynamix/case-model.cfg","/boot/config/network-rules.cfg","/boot/config/plugins/corefreq/corefreq.cfg","/boot/config/plugins/open-vm-tools/open-vm-tools.cfg","/boot/config/plugins/ca.turbo/settings.ini","/boot/config/plugins/prometheus_fritzbox_exporter/settings.cfg","/boot/config/plugins/iscsi-initiator/targets.cfg","/boot/config/old.network-rules.cfg","/boot/config/plugins/prometheus_node_exporter/settings.cfg","/boot/config/syslinux.cfg","/boot/config/editor.cfg"];
  $files = [];
  foreach ($paths as $path) {
    $files = array_merge($files,glob("$path/*.cfg"));
    $files = array_merge($files,glob("$path/*.ini"));
  }
  foreach ($files as $file) {
    if ( in_array($file,$excluded) ) continue;
    if ( !@parse_ini_file($file,true) ) {
      $test = @file_get_contents($file);
      if ( trim($test) && ! json_decode($test) ) {
        addError("$file corrupted","Your flash drive has possible corruption on $file.  Post your diagnostics in the forum for more assistance","https://forums.unraid.net/topic/120220-fix-common-problems-more-information/page/2/?tab=comments#comment-1100181");
      }
    }
  }

  $keys = glob("/boot/config.key");
  $go = file_get_contents("/boot/config/go");
  if ( strpos($go,"/lib64/ld-linux-x86-64.so.2 /boot/config/unraider") ) {
    addError("Possible rootkit or malware detected","Rootkits can introduce viruses / malware to your system.  Post your diagnostics in the forum for more assistance or <a href='https://unraid.net/contact' target='_blank'>contact support</a>");
    return;
  }

  foreach ($keys as $key) {
    if (filesize($key) > 256) {
      addError("Possible rootkit or malware detected","Rootkits can introduce viruses / malware to your system.  Post your diagnostics in the forum for more assistance or <a href='https://unraid.net/contact' target='_blank'>contact support</a>");
      break;
    }
  }
}

function jumboFrames() {
  $eths = getNics();
  foreach ($eths as $ethi) {
    global $$ethi;
    $eth=$$ethi;
    if (!empty($eth["MTU"]) && $eth["MTU"] > "1500") {
      addWarning("Jumbo Frames detected on $ethi","$ethi is configured with a non-standard MTU of {$eth['MTU']}, aka Jumbo Frames. It is highly recommended that you change the 'Desired MTU' back to the default of 1500. If you are confident the entire network is setup correctly you can ignore this warning. ".addLinkButton("Network Settings","/Settings/NetworkSettings"),"https://forums.unraid.net/topic/120220-fix-common-problems-more-information/page/2/#comment-1167702");
    }
  }
}

function eth0NoIP() {
  $eths = parse_ini_file("/var/local/emhttp/network.ini",true);

  foreach ( $eths as $eth => $config) {
     if ( $eth == "eth0" && (filter_var($config['IPADDR:0'],FILTER_VALIDATE_IP) || filter_var($config['IPADDR6:0'],FILTER_VALIDATE_IP)) )
      return;

    if ( $eth == "eth0" )
      continue;

    if ( filter_var($config['IPADDR:0'],FILTER_VALIDATE_IP) || filter_var($config['IPADDR6:0'],FILTER_VALIDATE_IP) ) {
      addError("eth0 does not have a valid IP address","eth0 does not have a valid IP address, but $eth does.  For the best experience, you should go to ".addLinkButton("Network Settings","/Settings/NetworkSettings")." and adjust the settings (Interface Rules) so that eth0 is your primary NIC","https://forums.unraid.net/topic/120220-fix-common-problems-more-information/page/2/#comment-1170361");
      break;
    }
  }
}

##############################################################################
# Shutdown time-out shorter than the time containers and VMs may need       #
##############################################################################
function shutdownTimeoutFit() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  # The stop scripts this models were checked from 6.12.0 on
  if ( version_compare($unRaidVersion,"6.12.0","<") ) { return; }

  $incomplete = [];

  # rc.local_shutdown: timeout ${shutdownTimeout:-90} around the whole array stop; 0 means no limit
  $unRaidVars = my_parse_ini_file($fixPaths['var.ini']);
  $shutdown = trim((string)($unRaidVars['shutdownTimeout'] ?? ""));
  if ( $shutdown === "" ) { $shutdown = "90"; }
  if ( ! ctype_digit($shutdown) ) {
    if ( preg_match("/^(\d+\.?\d*|\.\d+)(e[+-]?\d+)?[smhd]?$/i",$shutdown) ) { return; }   # fractions, exponents and units are valid too, not judged here
    addWarning("<b>Shutdown time-out</b> is not a valid number",
      "The shutdown time-out is set to <b>".htmlspecialchars($shutdown)."</b>. Unraid cannot use that, so every shutdown is forced at once, which leads to an unclean shutdown and a parity check. Set a number of seconds here: ".addLinkButton("Disk Settings","/Settings/DiskSettings"));
    return;
  }
  $shutdown = (int)$shutdown;
  if ( $shutdown === 0 ) { return; }
  $margin = 15;   # unmount, sync, daemons stopping: part of the advice, never the reason for the warning

  # Containers: running now (paused included), or set to autostart
  $dockerSec = 0;
  $dockerText = "";
  $rcDocker = (string)@file_get_contents("/etc/rc.d/rc.docker");
  if ( $dockerRunning && $rcDocker !== "" ) {
    # What the installed script does: since 6.12.5 the Docker stop time-out overrides each container's own, and since 7.0
    # it stops only the containers Unraid manages; the daemon stops the others when it exits, within 30 s
    $override = strpos($rcDocker,'--time=${DOCKER_TIMEOUT') !== false;
    $managedOnly = strpos($rcDocker,"net.unraid.docker.managed=") !== false;
    $managed = [];
    $others = [];
    $all = [];
    $lines = [];
    exec("timeout 20 docker ps -a --format '{{.Names}}|{{.State}}|{{.Labels}}' 2>/dev/null",$lines,$rc);
    if ( $rc ) { $incomplete[] = "Docker"; }
    foreach ( $lines as $line ) {
      $part = explode("|",$line,3);
      if ( count($part) < 3 ) { continue; }
      $all[$part[0]] = true;
      # rc.docker lists containers with docker ps, which includes paused ones
      if ( $part[1] != "running" && $part[1] != "paused" ) { continue; }
      # rc.docker greps the labels for "net.unraid.docker.managed=", so an empty value counts as managed
      if ( ! $managedOnly || strpos($part[2],"net.unraid.docker.managed=") !== false ) { $managed[$part[0]] = true; } else { $others[$part[0]] = true; }
    }
    foreach ( @file("/var/lib/docker/unraid-autostart",FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) ?: [] as $line ) {
      $name = strtok(trim($line)," ");
      if ( $name !== false && isset($all[$name]) && ! isset($others[$name]) ) { $managed[$name] = true; }
    }
    $stopTime = 10;
    $unlimited = "";
    if ( $override ) {
      $dockerCfg = @my_parse_ini_file("/boot/config/docker.cfg");
      $value = trim((string)($dockerCfg['DOCKER_TIMEOUT'] ?? ""));
      if ( ctype_digit($value) ) {
        $stopTime = (int)$value;
      } elseif ( preg_match("/^-\d+$/",$value) ) {
        $unlimited = "The Docker stop time-out is set to <b>$value</b>, which means no limit. Set a number of seconds on the Docker settings page: ".addLinkButton("Docker Settings","/Settings/DockerSettings");
      } elseif ( $value !== "" ) {
        $others += $managed;   # docker stop refuses the value, which leaves the containers to the daemon
        $managed = [];
      }
    }
    # Longest own stop time-out of these containers, one docker inspect for all of them.
    # Unset means Docker's default of 10 s; a negative value (-1 here) means no limit.
    $noLimit = "";
    $ownStop = function($names) use (&$incomplete,&$noLimit) {
      $longest = 0;
      $out = [];
      exec("timeout 20 docker inspect --format='{{.Name}}|{{.Config.StopTimeout}}' ".implode(" ",array_map("escapeshellarg",$names))." 2>/dev/null",$out,$rc);
      if ( $rc == 124 || ! $out ) { $incomplete[] = "Docker"; return 10; }
      foreach ( $out as $line ) {
        $own = trim(explode("|",$line,2)[1] ?? "");
        if ( ! is_numeric($own) ) { $own = 10; }
        if ( (int)$own < 0 ) { $noLimit = ltrim(explode("|",$line,2)[0],"/"); return -1; }
        $longest = max($longest,(int)$own);
      }
      return $longest;
    };
    $parts = [];
    if ( $managed ) {
      if ( ! $override ) {
        $stopTime = $ownStop(array_keys($managed));
        if ( $stopTime < 0 ) {
          $unlimited = "The container <b>".htmlspecialchars($noLimit)."</b> has a negative stop time-out of its own (--stop-timeout in Extra Parameters), which means no limit. Set a number of seconds there instead.";
        }
      }
      if ( $unlimited ) {
        addWarning("<b>Container stop time-out</b> is unlimited",
          "When the array stops, Unraid waits for the containers to stop. If one of them does not stop on its own, the shutdown time-out ($shutdown s) runs out and the shutdown is forced, which leads to an unclean shutdown and a parity check. $unlimited");
      } else {
        # all of them are stopped together
        $dockerSec += $stopTime;
        $parts[] = count($managed)." container".(count($managed) > 1 ? "s" : "")." stopped together: $stopTime s";
      }
    }
    if ( $others ) {
      $sec = $ownStop(array_keys($others));
      $sec = $sec < 0 ? 30 : min(30,$sec);
      $dockerSec += $sec;
      $parts[] = count($others)." container".(count($others) > 1 ? "s" : "")." stopped when Docker exits: $sec s";
    }
    $dockerText = implode(" + ",$parts);
  }

  # VMs: running now, paused, asleep, or set to autostart (stopped ones too)
  $vmSec = 0;
  $vmText = "";
  if ( is_file("/var/run/libvirt/libvirtd.pid") ) {
    $list = function($option) use (&$incomplete) {
      $out = [];
      exec("timeout 10 virsh list $option 2>/dev/null",$out,$rc);
      if ( $rc ) { $incomplete[] = "libvirt"; }
      return array_filter(array_map("trim",$out),"strlen");
    };
    $asleep = preg_grep("/pmsuspended/",$list("--state-other")) ? $list("--state-other --name") : [];
    $vms = array_diff(array_unique(array_merge($list("--state-running --name"),$list("--state-paused --name"),$list("--all --autostart --name"))),$asleep);
    if ( $vms || $asleep ) {
      # rc.libvirt stop_running_machines: all VMs are handled together, but each stage that has VMs in it can wait up to
      # TIMEOUT: hibernate (when set), shut down, then the ones that are asleep. After that they are forced off.
      $domainCfg = @my_parse_ini_file("/boot/config/domain.cfg");
      $rcLibvirt = (string)@file_get_contents("/etc/rc.d/rc.libvirt");
      # from 7.0 the default of 60 is set before domain.cfg is read, so an empty value there means no wait at all
      $emptyIsZero = strrpos($rcLibvirt,"domain.cfg") > strpos($rcLibvirt,'TIMEOUT=${TIMEOUT:-60}');
      $value = trim((string)($domainCfg['TIMEOUT'] ?? "60"));
      $vmTimeout = ( $value === "" && ! $emptyIsZero ) ? 60 : max(0,(int)$value);
      $stages = [];
      if ( $vms && ($domainCfg['HOSTSHUTDOWN'] ?? "") == "hibernate" ) { $stages[] = "hibernate"; }
      if ( $vms ) { $stages[] = "shut down"; }
      # the script stops the first sleeping VM at once; only with more of them does it wait
      if ( count($asleep) > 1 ) { $stages[] = "stop sleeping VMs"; }
      $vmSec = $vmTimeout * count($stages);
      $count = count($vms) + count($asleep);
      $vmText = "$count VM".($count > 1 ? "s" : "").": VM shutdown time-out ".($stages ? $vmTimeout : 0)." s".(count($stages) > 1 ? " x ".count($stages)." stages (".implode(", ",$stages).")" : "");
    }
  }

  $needed = $vmSec + $dockerSec;
  if ( $shutdown >= $needed ) { return; }

  $recommended = (int)ceil(($needed + $margin) / 10) * 10;
  addWarning("<b>Shutdown time-out</b> may be too short for the containers and VMs",
    "When the server shuts down, Unraid waits at most the shutdown time-out ($shutdown s) for the array to stop, then forces the shutdown, which leads to an unclean shutdown and a parity check. ".
    "Stopping the containers and VMs that are running or set to autostart can take ".implode(" + ",array_filter([$vmText,$dockerText]))." = <b>$needed s</b>. ".
    ($incomplete ? implode(" and ",array_unique($incomplete))." did not answer in time, so the real time can be longer. " : "").
    "Set the shutdown time-out to at least $recommended s, which leaves $margin s for unmounting. Change it here: ".addLinkButton("Disk Settings","/Settings/DiskSettings"));
}

function dockerUpdatePatch() {
  global $fixPaths, $unRaidVersion, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  if ( version_compare($unRaidVersion,"6.11.0",">=") && version_compare($unRaidVersion,"6.11.5","<=") && ! is_file("/var/log/plugins/docker.patch.plg") ) {
    addWarning("Docker Update Patch not installed","Due to changes at dockerHub, many installed docker applications will not properly return that an update is available.  You should install the docker update patch to alleviate this here ".addLinkButton("Docker Update Patch","/Apps?search=docker%20update%20patch%20squid"),"https://forums.unraid.net/topic/134016-fix-to-a-small-issue-with-updating-oci-docker-images/page/2/#comment-1220827");
  }
}

function legacyMyServers() {
  global $fixPaths, $unRaidVersion, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  if ( is_file("/var/log/plugins/dynamix.unraid.net.plg") && version_compare($unRaidVersion,"6.10.0","<") ) {
    addError("MyServers installed on Legacy OS","MyServers/Connect is incompatible with your OS version.  You need to either uninstall MyServers/Connect or upgrade the OS to continue to enjoy the benefits of MyServers/Connect");
  }
}

##############################################################################
# Container that uses the network of another container which no longer exists #
##############################################################################
function networkContainerGone() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  if ( ! $dockerRunning ) { return; }

  # Docker keeps the network container's ID in NetworkMode (container:<id>). When that container is
  # recreated (update, Apply) it gets a new ID, and the containers using its network are left with
  # only loopback until they are rebuilt.
  exec("timeout 20 docker ps -a --no-trunc --format='{{.ID}} {{.Names}}' 2>/dev/null",$rows,$exitCode);
  if ( $exitCode !== 0 ) { return; }   # a partial list would make existing containers look gone
  $known = [];
  foreach ( $rows as $row ) {
    [$id,$names] = array_pad(explode(" ",$row,2),2,"");
    $ids[] = $id;
    foreach ( array_merge([$id],explode(",",$names)) as $key ) { $known[$key] = true; }
  }
  if ( ! isset($ids) ) { return; }

  $DockerTemplates = new DockerTemplates();
  exec("timeout 20 docker inspect --format='{{.Name}} {{.State.Status}} {{.HostConfig.NetworkMode}}' ".implode(" ",array_map("escapeshellarg",$ids))." 2>/dev/null",$modes);
  foreach ( $modes as $row ) {
    [$name,$state,$mode] = array_pad(explode(" ",ltrim($row,"/"),3),3,"");
    if ( strncmp($mode,"container:",10) ) { continue; }
    $net = substr($mode,10);
    if ( $net === "" || isset($known[$net]) ) { continue; }
    # Only containers with a template: Unraid can rebuild those, the others were made outside of it (docker run, compose)
    $template = $DockerTemplates->getUserTemplate($name);
    if ( ! $template ) { continue; }
    # Ask Docker itself: only its answer that there is no such container counts, not a time-out or another error
    $answer = [];
    exec("timeout 10 docker container inspect --format='{{.Id}}' ".escapeshellarg($net)." 2>&1",$answer);
    if ( ! preg_grep("/no such container/i",$answer) ) { continue; }

    if ( $state == "running" || $state == "paused" ) {
      $now = "It still shows as running (and healthy, if it has a health check), but only loopback (lo) is left inside it, so it cannot reach anything over the network and cannot be reached.";
    } else {
      $now = "It will not start until it is rebuilt: Docker reports <em>joining network namespace of container: No such container</em>.";
    }

    # The name of the network container, as the template has it
    $xml = is_file($template) ? @simplexml_load_file($template) : false;
    $wanted = "";
    if ( $xml && preg_match("/^container:([A-Za-z0-9][A-Za-z0-9_.-]*)$/",trim((string)$xml->Network),$match) ) { $wanted = $match[1]; }
    elseif ( $xml && preg_match("/--net(?:work)?(?:=|\s+)[\"']?container:([A-Za-z0-9][A-Za-z0-9_.-]*)/",(string)$xml->ExtraParams,$match) ) { $wanted = $match[1]; }
    if ( $wanted !== "" && isset($known[$wanted]) ) {
      $fix = "<b>$wanted</b> was recreated, for example by an update, so it now has a new ID, and $name still points at the old one. This mostly happens after unattended updates. Open the Docker page and, if asked, confirm the rebuild, or edit $name and select Apply: ".addLinkButton("Docker","/Docker");
    } else {
      $fix = ($wanted !== "" ? "There is no container named <b>$wanted</b> any more. " : "")."Either restore or reinstall the network container under the same name first, then edit $name and select Apply, or edit $name and choose another network. Do this before you open the Docker page: while the network container is missing, Unraid can rebuild $name without any network. ";
    }
    addWarning("Docker application <b>$name</b> has lost its network: the container whose network it uses no longer exists",
      "$name uses the network of another container (Network Type <b>container:</b>, for example an app routed through a VPN container). $now ".$fix.
      addLinkButton("Edit $name","/Docker/UpdateContainer?xmlTemplate=edit:$template"));
  }
}

function checkServerDate() {
  $currentDate = strtotime(date("Y-m-d"));
  $caVersion = preg_replace("/[^0-9.]/","",plugin("version","/var/log/plugins/fix.common.problems.plg"));
  if ( ! $caVersion )
    return true;
  $caVersion = str_replace(".","-",$caVersion);
  $caVersion = strtotime($caVersion);

  if ( ($caVersion - $currentDate) > 2592000 ) # 30 Days
    addError("Date And Time Incorrect","The Date and Time on your server appears to be wrong.  This will directly impact being able to install any updates to the OS or applications, operation of the Apps tab and many other services on your server.  You should fix this here: ".addLinkButton("Date and Time","/Settings/DateTime"),"https://forums.unraid.net/topic/120220-fix-common-problems-more-information/page/2/#comment-1314425");
}

######################################
# Check for problematic Realtek NICs #
######################################
// removed from tests

function checkRealtek() {
global $fixPaths, $unRaidVersion, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  if ( version_compare($unRaidVersion,"6.12.0","<") ) return;

  exec('lspci -nn 2>/dev/null', $pciDevices);
  exec('lsusb 2>/dev/null', $usbDevices);

  $r8125 = [
    '10EC:5000',
    '10EC:8126',
    '10EC:3000',
    '10EC:8162',
    '10EC:8125'
  ];

  $r8152 = [
    '413C:B097',
    '0B05:1976',
    '2BAF:0012',
    '2357:0601',
    '0955:09FF',
    '13B1:0041',
    '17EF:A387',
    '17EF:A359',
    '17EF:8153',
    '17EF:721E',
    '17EF:7214',
    '17EF:720C',
    '17EF:720B',
    '17EF:720A',
    '17EF:7205',
    '17EF:3098',
    '17EF:3082',
    '17EF:3069',
    '17EF:3062',
    '17EF:3057',
    '17EF:3054',
    '17EF:3052',
    '17EF:304F',
    '04E8:A101',
    '04E8:0C5E',
    '04E8:0927',
    '04E8:07C6',
    '04E8:07AB',
    '0BDA:8156',
    '0BDA:8155',
    '0BDA:8153',
    '0BDA:8152',
    '0BDA:8053',
    '0BDA:8050'
  ];

  $r8168 = [
    '1186:4300',
    '1186:4B10',
    '10EC:2600',
    '10EC:2502',
    '10EC:8161',
    '10EC:8168'
  ];

  $r8125 = array_map('strtolower', $r8125);
  $r8152 = array_map('strtolower', $r8152);
  $r8168 = array_map('strtolower', $r8168);

  foreach ($pciDevices as $pciDevice) {
    if (preg_match("/([\da-fA-F]{4}):([\da-fA-F]{4})/", $pciDevice, $matches)) {
      $vendorId = $matches[1];
      $deviceId = $matches[2];
      $deviceToCheck = strtolower("$vendorId:$deviceId");

      if (in_array($deviceToCheck, $r8125)) {
        $r8125result[$deviceToCheck] = true;
      }
      if (in_array($deviceToCheck, $r8168)) {
        $r8168result[$deviceToCheck] = true;
      }
    }
  }

  foreach ($usbDevices as $usbDevice) {
    if (preg_match("/([\da-fA-F]{4}):([\da-fA-F]{4})/", $usbDevice, $matches)) {
      $vendorId = $matches[1];
      $deviceId = $matches[2];
      $deviceToCheck = strtolower("$vendorId:$deviceId");

      if (in_array($deviceToCheck, $r8152)) {
        $r8152result[$deviceToCheck] = true;
      }
    }
  }

  if (!empty($r8125result) && !file_exists('/boot/config/plugins/unraid-r8125.plg')) {
    addWarning("Realtek <b>R8125</b> NIC found","The default Realtek NIC driver is known to have issues, consider installing the driver plugin from Community Applications if you are having stability issues or trouble with networking. Search for: r8125 in Community Applications, install the plugin and reboot your server.","https://forums.unraid.net/topic/141349-plugin-realtek-r8125-r8168-and-r81526-drivers/");
  }
  if (!empty($r8152result) && !file_exists('/boot/config/plugins/unraid-r8152.plg')) {
    addWarning("Realtek <b>R8152</b> USB NIC found","The default Realtek NIC driver is known to have issues, consider installing the driver plugin from Community Applications if you are having stability issues or trouble with networking. Search for: r8152 in Community Applications, install the plugin and reboot your server.","https://forums.unraid.net/topic/141349-plugin-realtek-r8125-r8168-and-r81526-drivers/");
  }
  if (!empty($r8168result) && !file_exists('/boot/config/plugins/unraid-r8168.plg')) {
    addWarning("Realtek <b>R8168</b> NIC found","The default Realtek NIC driver is known to have issues, consider installing the driver plugin from Community Applications if you are having stability issues or trouble with networking. Search for: r8168 in Community Applications, install the plugin and reboot your server.","https://forums.unraid.net/topic/141349-plugin-realtek-r8125-r8168-and-r81526-drivers/");
  }
}

function macvlanfix() {
  global $fixPaths, $unRaidVersion, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  if ( version_compare($unRaidVersion,"6.12.4","<") ) return;
  if ( version_compare($unRaidVersion,"6.12.10",">") ) return;


  $macvlan = $nic2 = false;
  exec("docker network ls --filter driver=macvlan --format='{{.Name}}'", $names);

  foreach ($names as $name) {
  if ($name == 'br0') $macvlan = true;
  elseif (substr($name,0,3) == 'eth') $nic2 = true;
  }
  if ($macvlan && !$nic2) {
    addError("Macvlan and Bridging found","Macvlan and bridging has been found.  This might cause issues with stability on your server.","https://docs.unraid.net/unraid-os/release-notes/6.12.4/#fix-for-macvlan-call-traces");
  }
}

function dockerPatch6812() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList,$unRaidVersion;

  if ( $unRaidVersion == "6.12.8" && ! is_file("/var/log/plugins/docker.patch2.plg") ) {
    addWarning("Docker Patch Not Installed","Due to a change in the docker executable, docker run errors may result in certain circumstances resulting in orphaned containers when updating or installing.  Recommended to install the Docker Patch 6.12.8 from the Apps Tab","https://forums.unraid.net/topic/154107-plugin-docker-patch-6128/#comment-1371877");
  }
}

function oldStyleSSDTrim() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList,$unRaidVersion;

  if ( ! file_exists("/boot/config/plugins/dynamix/ssd-trim.cron") ) return;
  if ( ! file_exists("/usr/local/emhttp/plugins/dynamix/scripts/ssd_trim") ) return;

  if ( version_compare($unRaidVersion,"6.12.0","<") )
    return;
  $cron = file("/boot/config/plugins/dynamix/ssd-trim.cron");
  foreach ($cron as $line) {
    if (startsWith(trim($line),"#")) continue;
    if (strpos($line,"/sbin/fstrim ") ) {
      addError("Old version of SSD Trim Schedule","An incompatible schedule created originally with the Dynamix SSD Trim plugin found.  This will cause errors on your system.  You will need recreate your schedule for trimming your SSD.  Fix this here: ".addLinkButton("Scheduler","Settings/Scheduler")."  Note: Even if the displayed schedule appears to be correct, disabling the Trim Schedule and then re-enabling it should fix this issue");
    }
  }
}

function syslinuxRoot() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList,$unRaidVersion;

  $config = @file_get_contents("/boot/syslinux/syslinux.cfg");

  if ( strpos($config,"root=") ) {
    addError("root kernel parameter in syslinux.cfg","A kernel parameter (root=...) is present in your syslinux.cfg file (/syslinux/syslinux.cfg on the flash drive).  This option was previously needed for some users in order to boot Unraid.  It has not been required for a number of releases, and will prevent the OS from booting 7.0 if it is present.  You should edit your syslinux.cfg file and remove that option.  Fix this here: ".addLinkButton("Flash","/Settings/Flash"));
  }
}
function unraidPatchInstalled() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList,$unRaidVersion;

  if ( version_compare($unRaidVersion,"6.10.0","<") ) 
    return;

  if ( version_compare($unRaidVersion,"6.12.15",">") )
    return;
  
  if ( ! file_exists("/var/log/plugins/unraid.patch.plg") ) {
    addError("Unraid Patch Plugin not installed","The unraid patch plugin will help protect your server by keeping the OS up to date with the latest patches.  Install the plugin from here: ".addLinkButton("Apps","/Apps?search=unraid%20patch"),"https://forums.unraid.net/topic/185560-unraid-patch-plugin/");
    return;
  }
  if ( ! file_exists("/boot/config/plugins/unraid.patch/accepted") ) {
    addError("Unraid Patch Not Accepted","You must click ACCEPT on the popup.  Accept this here: ".addLinkButton("Unraid Patch","/Tools/unraidPatch"),"https://forums.unraid.net/topic/185560-unraid-patch-plugin/");
  }
}

function TSHostMode() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList,$unRaidVersion;

  if ( ! $dockerRunning ) { return; }

  $dockerTemplates = new DockerTemplates();
  $info = $dockerTemplates->getAllInfo();
  foreach ($info as $container) {
    if ( is_file($container['template'] ?? "") ) {
      $xmlTemplate = readXmlFile($container['template']);

      if ( $xmlTemplate['Network'] == "host"  &&  filter_var($xmlTemplate['TailscaleEnabled'] ?? false,FILTER_VALIDATE_BOOLEAN) ) {
        addError("Docker application <b>".$xmlTemplate['Name']."</b> has TailScale integration enabled and has a network type of host","This is a security issue, and could allow UNAUTHENTICATED ACCESS to your server's GUI and resources.  To secure your system, you should either switch the network type of this container to be bridge or disable tailscale integration for this particular container ".addLinkButton("Edit ".$xmlTemplate['Name'],"/Docker/UpdateContainer?xmlTemplate=edit:".$container['template']));
      }
    }
  }
}
##################################################################################
# Swap helpers for the two swap checks below.                                    #
##################################################################################

# Active swap areas from /proc/swaps: [ ['path'=>, 'type'=>'file'|'partition'|..., 'size'=>kB], ... ]
# The kernel writes a space, tab, newline or backslash in a path as an octal escape (\040), so decode it.
function fcpActiveSwaps() {
  $swaps = array();
  $lines = @file("/proc/swaps",FILE_IGNORE_NEW_LINES);
  if ( ! is_array($lines) ) return $swaps;
  array_shift($lines);  # header
  foreach ($lines as $line) {
    $f = preg_split("/\s+/",trim($line));
    if ( count($f) < 3 ) continue;
    $path = preg_replace_callback("/\\\\([0-7]{3})/",function($m){ return chr(octdec($m[1])); },$f[0]);
    $swaps[] = array("path"=>$path,"type"=>$f[1],"size"=>(int)$f[2]);
  }
  return $swaps;
}

# Would the mover move this path? Same rules as Swap Manager's mover_check (utils.sh, sognix/unraid-swap-manager),
# whose idea this is: a share with "Use cache" yes moves what is on its pool, and one with prefer moves what is on
# the array (or, with a secondary pool, on that pool). A hidden top-level folder such as /mnt/cache/.swap is not a share.
# Returns the share name when it would be moved, "" when not.
function fcpMoverMovesPath($path) {
  $parts = explode("/",$path);   # "", mnt, <pool or disk>, <share>, ...
  if ( count($parts) < 5 || $parts[1] != "mnt" || $parts[3] == "" || $parts[3][0] == "." ) return "";
  $root = $parts[2];
  $share = $parts[3];
  $cfgFile = "/boot/config/shares/$share.cfg";
  if ( ! is_file($cfgFile) ) return "";
  $cfg = @parse_ini_file($cfgFile);
  if ( ! is_array($cfg) ) return "";
  $use = $cfg['shareUseCache'] ?? "";
  $pool = $cfg['shareCachePool'] ?? "";
  $pool2 = $cfg['shareCachePool2'] ?? "";
  if ( $use == "yes" ) return ( $pool != "" && $root == $pool ) ? $share : "";
  if ( $use == "prefer" ) {
    if ( $pool2 != "" ) return ( $root == $pool2 ) ? $share : "";
    return ( preg_match("/^disk[0-9]+$/",$root) ) ? $share : "";
  }
  return "";
}

##################################################################################
# Check for an active swapfile that the mover would move away. Swap Manager and #
# similar plugins keep it out of the mover; a share setting changed later can   #
# make it movable again, and the mover then pulls the file from under swapon.   #
##################################################################################

function swapfileMovable() {
  foreach ( fcpActiveSwaps() as $swap ) {
    $file = "";
    if ( $swap['type'] == "file" ) {
      $file = $swap['path'];
    } elseif ( preg_match("#^/dev/(loop[0-9]+)$#",$swap['path'],$m) ) {
      # swap on a loop device: the file behind it is what the mover moves
      $backing = trim(@file_get_contents("/sys/block/{$m[1]}/loop/backing_file"));
      $file = preg_replace("/ \(deleted\)$/","",$backing);
    }
    if ( $file == "" ) continue;   # zram, partitions, logical volumes: not a file
    $share = fcpMoverMovesPath($file);
    if ( $share == "" ) continue;
    $parts = explode("/",$file);
    $hidden = "/mnt/{$parts[2]}/.swap";
    addError("Swap file <b>".htmlspecialchars($file)."</b> can be moved by the mover","Share <b>".htmlspecialchars($share)."</b> has a mover action that moves files in <b>/mnt/{$parts[2]}</b>, and the swap file is one of them. A file the mover moves while it is in use as swap can stall the server or lose the swap. Move the swap file to a hidden top-level folder, which the mover never touches (ex. <b>$hidden/swapfile</b>), or set the share to have no secondary storage. ".addLinkButton("$share Settings","/Shares/Share?name=".rawurlencode($share)));
  }
}

##################################################################################
# Check for swap together with docker containers that have a memory limit but   #
# unlimited swap, so the limit stops protecting the server: the container can   #
# grow into all of the swap. Read from the container's cgroup: memory.max is a  #
# number and memory.swap.max is "max". That stays true for containers created   #
# while dockerd could not apply swap limits (it stored MemorySwap -1, see       #
# moby/moby#51480), also after dockerd has been fixed, until they are recreated.#
# cgroup v1 (booted with unraidcgroup1) has no /sys/fs/cgroup/docker/<id>/      #
# memory.max, so nothing is ever found there and the check stays silent.        #
##################################################################################

function swapUnlimitedForContainers() {
  global $dockerRunning;

  if ( ! $dockerRunning ) return;
  $swaps = fcpActiveSwaps();
  if ( ! $swaps ) return;

  $out = (string)shell_exec("timeout 10 docker ps --no-trunc --format ".escapeshellarg("{{.ID}}|{{.Names}}")." 2>/dev/null");
  $gib = function($bytes) { return round($bytes / 1073741824, 1)." GiB"; };
  $swapTotal = 0;
  foreach ($swaps as $swap) $swapTotal += $swap['size'] * 1024;

  $names = array();
  foreach ( explode("\n",trim($out)) as $line ) {
    $f = explode("|",$line);
    if ( count($f) != 2 || ! preg_match("/^[0-9a-f]{64}$/",$f[0]) ) continue;
    $dir = "/sys/fs/cgroup/docker/{$f[0]}";
    $max = trim((string)@file_get_contents("$dir/memory.max"));
    $swapMax = trim((string)@file_get_contents("$dir/memory.swap.max"));
    if ( ! ctype_digit($max) || $swapMax !== "max" ) continue;
    $names[] = "<b>".htmlspecialchars($f[1])."</b> (memory limit ".$gib((int)$max).") can use all ".$gib($swapTotal)." of swap";
  }
  if ( ! $names ) return;

  # docker info only chooses the explanation
  $warnings = json_decode((string)shell_exec("timeout 10 docker info --format ".escapeshellarg("{{json .Warnings}}")." 2>/dev/null"),true);
  $noSupport = is_array($warnings) && preg_grep("/No swap limit support/i",$warnings);
  if ( $noSupport )
    $why = "Docker can't apply swap limits here (it reports <b>No swap limit support</b>, because dockerd runs in the root cgroup; see <a href='https://github.com/moby/moby/issues/51480' target='_blank'>moby/moby#51480</a> and <a href='https://github.com/unraid/webgui/pull/2865' target='_blank'>unraid/webgui#2865</a>), so <b>--memory-swap</b> is ignored too (ex. <b>--memory-swap=16g</b> is stored as unlimited). ";
  else
    $why = "These containers were created before swap limits worked, or with <b>--memory-swap -1</b>. Recreate the container (Docker tab, Apply in its template) to get Docker's default, or add <b>--memory-swap</b> if -1 was intended (ex. <b>--memory=16g --memory-swap=16g</b> keeps it out of swap). ";
  addWarning("Docker applications with a memory limit can use all of the swap","Swap is active, and these applications are not held to their memory limit: ".implode(", ",$names).". ".$why.addLinkButton("Docker","/Docker"),"https://docs.docker.com/engine/containers/resource_constraints/#--memory-swap-details");
}

##############################################################################
# AMD: the reset before this boot was caused by a hardware fault            #
##############################################################################
function amdResetReason() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList, $unRaidVersion;

  # On AMD Zen the kernel (6.16 and later, arch/x86/kernel/cpu/amd.c) reads the FCH S5 reset status at boot, clears it, and logs
  # one line per reason bit: "x86/amd: Previous system reset reason [0x08000800]: an uncorrected error caused a data fabric sync flood event"
  # /var/log is in RAM, so every syslog file there belongs to the current boot.
  $value = null;
  $varLog = @scandir($fixPaths['syslogPath']);
  if ( ! is_array($varLog) ) { return; }
  foreach ($varLog as $syslog) {
    if ( ! startsWith($syslog,"syslog") ) { continue; }
    $file = $fixPaths['syslogPath']."/".$syslog;
    if ( ! is_file($file) ) { continue; }
    $output = [];
    exec("grep -a -h -o -E 'kernel: (\[ *[0-9.]+\] )?x86/amd: Previous system reset reason \[0x[0-9a-fA-F]{1,8}\]' ".escapeshellarg($file)." 2>/dev/null | tail -n 1",$output);
    if ( $output && preg_match("/\[0x([0-9a-f]+)\]/i",end($output),$match) ) {
      $value = hexdec($match[1]);
    }
  }
  # all ones: the register could not be read (kernel 6.16 logs that value too)
  if ( $value === null || $value === 0xffffffff ) { return; }

  # A reset or power-off someone asked for (power button, reset button, reboot, ACPI, remote).  Some kernels and boards keep old
  # reason bits, so a fault next to one of these can be from an earlier reset: say nothing then
  foreach ([1,2,4,16,17,18,19,20,21,22,26] as $bit) {
    if ( $value & (1 << $bit) ) { return; }
  }

  # Bits that mean a fault
  $faults = [
    0  => ["thermal", "the thermal trip pin was tripped"],
    9  => ["thermal", "the processor's internal thermal limit was tripped"],
    23 => ["fault", "an internal processor shutdown event occurred"],
    24 => ["timer", "the system failed to boot before the failed-boot timer expired"],
    25 => ["timer", "the hardware watchdog timer expired"],
    27 => ["fault", "an uncorrected error caused a data fabric sync flood event"],
    29 => ["fault", "the FCH and MP1 failed the warm reset handshake"],
    30 => ["fault", "a parity error occurred"],
    31 => ["fault", "a software sync flood event occurred"],
  ];
  $found = [];
  $kinds = [];
  foreach ($faults as $bit => $fault) {
    if ( $value & (1 << $bit) ) {
      $found[] = $fault[1];
      $kinds[$fault[0]] = true;
    }
  }
  if ( ! $found ) { return; }

  $advice = "";
  if ( isset($kinds["thermal"]) ) {
    $advice .= "Check the processor cooler is seated and its fan runs, the case airflow, and dust. ";
  }
  if ( isset($kinds["timer"]) ) {
    $advice .= "A timer reset the system because it stopped responding. The cause can be software as well as hardware, so also think of what was running or had just been changed. ";
  }
  if ( isset($kinds["fault"]) ) {
    $advice .= "This does not say which part caused it: the processor or its memory controller, the RAM, the board's power delivery or the power supply. A Machine Check Events warning in this list, if there is one, can tell more. Common first steps: update the BIOS (it carries AMD's AGESA firmware) and load its defaults, run the RAM at its default speed (XMP/DOCP/EXPO off), set Power Supply Idle Control to Typical Current Idle, then run several passes of Memtest86+. If the resets continue, test one DIMM at a time, then the power supply. ";
  }
  addWarning("<b>AMD processor</b> reports that the last reset before this boot was caused by a fault",
    "At boot the processor reported why the system last reset: <b>".implode("</b>; <b>",$found)."</b> (reset status ".sprintf("0x%08x",$value)."). ".
    "It did not report a reboot, a shutdown or a button press. ".
    $advice.
    "If it happens again, send the syslog to a <a href='https://docs.unraid.net/go/syslog-server/' target='_blank'>remote syslog server</a>, so that the lines before the reset are kept. The message normally goes away after the next reboot.",
    "https://forums.unraid.net/topic/46802-faq-for-unraid-v6/page/2/#findComment-819173");
}
?>