<?
########################################
#                                      #
# Fix Common Problems                  #
# Copyright 2020-2026, Lime Technology #
# Copyright 2015-2026, Andrew Zawadzki #
#                                      #
# Licenced under GPLv2                 #
#                                      #
########################################

$communityPaths['autoUpdateSettings']   = "/boot/config/plugins/ca.update.applications/AutoUpdateSettings.json";
$communityPaths['dockerUpdateSettings'] = "/boot/config/plugins/ca.update.applications/DockerUpdateSettings.json";

$fixPaths['dockerUpdateStatus']         = "/var/lib/docker/unraid-update-status.json";
$fixPaths['tempFiles']                  = "/tmp/fix.common.problems";
$fixPaths['flashPath']                  = "/boot/config/plugins/fix.common.problems";
$fixPaths['errors']                     = $fixPaths['tempFiles']."/errors.json";
$fixPaths['disks.ini']                  = "/var/local/emhttp/disks.ini";
#$fixPaths['disks.ini']                 = "/tmp/GitHub/disks.ini";                   # ONLY REMOVE COMMENT FOR TESTING
$fixPaths['syslogPath']                 = "/var/log";
#$fixPaths['syslogPath']                 = "/tmp/GitHub";                  # ONLY REMOVE COMMENT FOR TESTING
$fixPaths['settings']                   = $fixPaths['flashPath']."/settings.json";
$fixPaths['moderation']                 = $fixPaths['tempFiles']."/moderation.json";          /* json file that has all of the moderation */
$fixPaths['moderationURL']              = "https://raw.githubusercontent.com/Squidly271/Community-Applications-Moderators/master/Moderation.json";
$fixPaths['application-feed']           = "https://raw.githubusercontent.com/Squidly271/AppFeed/master/applicationFeed-small.json";
$fixPaths['templates']                  = $fixPaths['tempFiles']."/templates.json";
$fixPaths['application-feed-full']      = "https://raw.githubusercontent.com/Squidly271/AppFeed/master/applicationFeed.json";  /* the same feed with the settings (Config) of each docker template */
$fixPaths['templatesFull']              = $fixPaths['tempFiles']."/templatesFull.json";
$fixPaths['var.ini']                    = "/var/local/emhttp/var.ini";
$fixPaths['shares.ini']                 = "/var/local/emhttp/shares.ini";
$fixPaths['ignoreList']                 = $fixPaths['flashPath']."/ignoreList.json";
$fixPaths['uncleanReboot']              = $fixPaths['tempFiles']."/resetCheckFlag";
$fixPaths['uncleanRebootFlag']          = $fixPaths['flashPath']."/resetCheckFlag";
$fixPaths['application-feed-last-updated'] = "https://raw.githubusercontent.com/Squidly271/AppFeed/master/applicationFeed-lastUpdated.json";
$fixPaths['troubleshoot']               = $fixPaths['tempFiles']."/troubleshoot";
$fixPaths['extendedStatus']             = $fixPaths['tempFiles']."/extendedStatus";
$fixPaths['extendedPID']                = $fixPaths['tempFiles']."/extendedPID";
$fixPaths['extendedLog']                = $fixPaths['tempFiles']."/extendedLog";
$fixPaths['OOMacknowledge']             = $fixPaths['tempFiles']."/OOMFlag";
$fixPaths['Traceacknowledge']           = $fixPaths['tempFiles']."/CallTraceFlag";
$fixPaths['MCEacknowledge']             = $fixPaths['tempFiles']."/mceFlag";
$fixPaths['docker.cfg']                 = "/boot/config/docker.cfg";
$fixPaths['dockerTemplates']           = "/boot/config/plugins/dockerMan/templates-user";
$fixPaths['scanRunning']                = $fixPaths['tempFiles']."/scanRunning";
$fixPaths['scanLock']                   = $fixPaths['tempFiles']."/scanLock";                /* locked for as long as a scan runs */
$fixPaths['scanStatus']                 = $fixPaths['tempFiles']."/scanStatus.json";         /* written when a scan starts and again as its last step */
$fixPaths['cpuinfo']                    = "/proc/cpuinfo";
#$fixPaths['cpuinfo']                   = "/tmp/GitHub/cpuinfo";                  # ONLY REMOVE COMMENT FOR TESTING
$fixPaths['socBridge']                  = "/sys/bus/pci/devices/0000:00:00.0";
#$fixPaths['socBridge']                 = "/tmp/GitHub/socBridge";                # ONLY REMOVE COMMENT FOR TESTING
?>