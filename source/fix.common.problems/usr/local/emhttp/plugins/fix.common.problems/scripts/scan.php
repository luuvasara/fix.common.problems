#!/usr/bin/php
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
$docroot = $docroot ?? $_SERVER['DOCUMENT_ROOT'] ?: '/usr/local/emhttp';
ini_set("memory_limit","512M"); # the decoded application feed no longer fits in the default 256M


require_once("/usr/local/emhttp/plugins/fix.common.problems/include/paths.php");
require_once("/usr/local/emhttp/plugins/fix.common.problems/include/helpers.php");
require_once("/usr/local/emhttp/plugins/dynamix.docker.manager/include/DockerClient.php");
require_once("/usr/local/emhttp/plugins/fix.common.problems/include/tests.php");

exec("mkdir -p ".$fixPaths['tempFiles']);

# Only one scan at a time.  The lock ends with this process, however it ends ("e": the commands it starts do not inherit the lock)

$scanLock = fopen($fixPaths['scanLock'],"ce");
if ( $scanLock && ! flock($scanLock,LOCK_EX|LOCK_NB) ) {
	exit(($argv[1] ?? "") == "1" ? 75 : 0);  # 75 tells the page (fixExec.php) that another scan is running
}

file_put_contents($fixPaths['scanRunning'],getmypid());

# Record that this scan started.  The page lists results only after the same record says the scan also finished

$previousScan = readJsonFile($fixPaths['scanStatus']);
$scanStatus = array("pid"=>getmypid(),"started"=>time());
writeJsonFile($fixPaths['scanStatus'],$scanStatus);

libxml_use_internal_errors(true);

##################################################################################################################
#                                                                                                                #
# Global variables.  All test functions are standalone, but for ease of use, the following globals are available #
#                                                                                                                #
##################################################################################################################

logger("Fix Common Problems Version ".exec("/usr/local/emhttp/plugins/dynamix.plugin.manager/scripts/plugin version /var/log/plugins/fix.common.problems.plg"));
if ( ($argv[1] ?? "") == "troubleshoot" ) {
	$troubleshooting = true;
} else {
	$disableNotifications = ($argv[1] ?? "");
}

$fromDiagnostics = false;
if ($disableNotifications == "diagnostics") {
	$fromDiagnostics = true;
	$disableNotification = "";
}

$autoUpdateOverride              = is_file("/boot/config/plugins/fix.common.problems/autoupdate-warning");
$developerMode                   = is_file("/boot/config/plugins/fix.common.problems/developer");
$communityApplicationsInstalled  = is_file("/var/log/plugins/community.applications.plg");
$dockerRunning                   = is_dir("/var/lib/docker/tmp");
$unRaidVersion                   = unRaidVersion();


# The network checks read these as $eth0, $eth1, ...
foreach ( @my_parse_ini_file("/var/local/emhttp/network.ini",true) ?: [] as $nic => $nicSettings ) {
	if ( preg_match('/^eth\d$/',$nic) ) $GLOBALS[$nic] = $nicSettings;
}

$fixSettings = readJsonFile($fixPaths['settings']);
$ignoreList = readJsonFile($fixPaths['ignoreList']);

if ( ! ($fixSettings['notifications'] ?? "") ) { $fixSettings['notifications'] = "all"; }
if ( ! ($fixSettings['disableSpinUp'] ?? "") ) { $fixSettings['disableSpinUp'] = "true"; }
if ( ! is_numeric($fixSettings['hacksPerDay'] ?? "") ) { $fixSettings['hacksPerDay'] = 10; }
if ( ! ($fixSettings['logIgnored'] ?? "") ) { $fixSettings['logIgnored'] = "yes"; }
if ( ! ($fixSettings['dockerContainerCheck'] ?? "") ) { $fixSettings['dockerContainerCheck'] = "true"; }
$fixSettings = array_merge($fixSettings,fillLimits($fixSettings));

if ( isset($previousScan['started']) && ! isset($previousScan['finished']) ) {
	logger("Fix Common Problems: The previous scan did not finish");
}

# download updated appfeed if necessary

publish("fixscan",json_encode(array("test"=>"Downloading Support Files"),JSON_UNESCAPED_SLASHES));

# Only the timestamp of the cached feed is kept here.  The decoded feed is large, and every test that needs it reads the file itself
if ( is_file($fixPaths['templates']) ) {
	$updatedTime = readJsonFile($fixPaths['templates'])['last_updated_timestamp'] ?? null;
	$tempFile = randomFile("/tmp/fix.common.problems");
	download_url($fixPaths['application-feed-last-updated'],$tempFile);
	$newList = readJsonFile($tempFile);
	@unlink($tempFile);
	$downloadFeed = ( ($newList['last_updated_timestamp'] ?? INF) != $updatedTime );
} else {
	$downloadFeed = true;
}

# A download replaces the cached feed only when it holds an application list, so a failed download leaves the last good feed for the tests
if ( $downloadFeed ) {
	$tempFile = $fixPaths['templates'].".new";  # always the same name: what a killed scan leaves behind is overwritten by the next download
	download_url($fixPaths['application-feed'],$tempFile);
	if ( empty(readJsonFile($tempFile)['applist']) || ! @rename($tempFile,$fixPaths['templates']) ) {
		@unlink($tempFile);
	}
}

@unlink($fixPaths['moderation']);
download_url($fixPaths['moderationURL'],$fixPaths['moderation']);

unset($templates); # large, and every test that needs the feed reads the file itself


# start main

if ( $troubleshooting ?? false) {
	varLogFilled();
	rootfsFull();
} else {
	$tests = array("HPApresent",
	"checkServerDate",
	"eth0NoIP",
	"isArrayStarted",
	"impliedArrayFilesOnCache",
	"cacheOnlyFilesOnArray",
	"arrayOnlyFilesOnCache",
	"pluginUpdateCheck",
	"dockerUpdateCheck",
	"autoUpdateCheck",
	"sameShareDifferentCase",
	"outsideCommunication",
/*	"dockerImageOnDiskShare", Doesn't run > 6.2 */
	"dockerAppdataCacheOnly",
	"disabledDisksPresent",
	"missingDisksPresent",
	"readErrorsPresent",
	"fileSystemErrors",
/*	"SSDinArray", Not necessary per JorgeB */
	"pluginsUpToDate",
	"dockerUpToDate",
	"dockerImageUnavailable",
	"dockerConfigUserShare",
	"varLogFilled",
	"dockerImageFull",
	"rootfsFull",
	"scheduledParityChecks",
	"shareIncludeExcludeSet",
	"shareIncludeExcludeSameDisk",
	"UDmountedSlaveMode",
	"shutdownTimeoutFit",
	"checkNotifications",
	"blacklistedPluginsInstalled",
	"illegalShareName",
	"writeToDriveTest",
	"flashDriveFull",
	/* "cacheFloorTests", */
	"checkForHack",
	"checkForModeration",
	"templateRequiredFields",
	"pluginNotCompatible",
	"cacheOnlyNoCache",
	"shareNameSameAsDiskName",
	"extraParamInRepository",
	"outOfMemory",
	"mceCheck",
	"inotifyExhausted",
	"reiserCache",
	"SSDcacheNoTrim",
//	"templateURLMissing",
	"marvelControllerTest",
	"breadTest",
	"lessThan2G",
	"checkDockerCompatible",
	"CPUoverheat",
	"atomC2000AVR54",
	"statsButNoPreclear",
	"moverLogging",
	"phpWarnings",
	"invalidIncludedDisk",
	"CPUSet",
	"isolatedCPUdockerCollision",
	"testXML",
	"writeCacheDisabled",
	"updatePluginSupport",
	"flashSyslog",
	"staleScrubBalanceSchedules",
	"sysdream",
	"legacyVFIO",
	"checkBonding",
	"checkSameNetwork",
	"jumboFrames",
	"aspmNotDisabled",
//	"extraPackages",
	"authorizedKeysInGo",
	"reservedUserName",
	"rootPassword",
	"xmrig",
	"shareSpace69",
	"testTLD",
	"unknownPluginInstalled",
	"testDockerOptsIp",
	"wrongCachePoolFiles",
	"nocowMismatch",
	"corruptFlash",
	"dockerUpdatePatch",
	"macvlan",
	"legacyMyServers",
//	"checkRealtek",
	"macvlanfix",
	"dockerPatch6812",
	"networkContainerGone",
	"oldStyleSSDTrim",
	"syslinuxRoot",
	"unraidPatchInstalled",
	"TSHostMode",
	"amdResetReason"
	);
    if ( $fixSettings['dockerContainerCheck'] == "false" ) {
        $tests = array_diff($tests,['dockerUpToDate']);
    }
	$currentTest = 0;
	foreach ($tests as $test) {
		if ( $disableNotifications ) {
			$currentTest++;
			publish("fixscan",json_encode(array("test"=> intval($currentTest / count($tests) * 100)."% $test"),JSON_UNESCAPED_SLASHES));
		}
		$test();
	}
}

if ( ($ignored ?? false) && ( $fixSettings['logIgnored'] != "yes") ) {
	logger("Fix Common Problems: Ignored errors / warnings / other comments found, but not logged per user settings");
}


if ( ! isset($errors) && ! isset($warnings) && ! isset($otherWarnings) && ! isset($ignored) ) {
	@unlink($fixPaths['errors']);
} else {
	$allErrors['errors'] = $errors ?? null;
	$allErrors['warnings'] = $warnings ?? null;
	$allErrors['other'] = $otherWarnings ?? null;
	$allErrors['ignored'] = $ignored ?? null;

	writeJsonFile($fixPaths['errors'],$allErrors);
	$message = "";
	if ( isset($errors) ) {
		foreach ($errors as $error) {
			$message .= "* **".strip_tags($error['error'])."** \n";
		}
	}
	if ( isset($warnings) ) {
		foreach ($warnings as $warning) {
			$message .= "* ".strip_tags($warning['error'])." \n";
		}
	}
	$unRaidSettings = parse_ini_file("/usr/local/emhttp/state/var.ini");
	if ( ! $disableNotifications ) {
		if ( isset($errors) ) {
			if ( $fixSettings['notifications'] != "disabled" ) {
				notify("Fix Common Problems - {$unRaidSettings['NAME']}","Errors have been found with your server ({$unRaidSettings['NAME']}).","Investigate at Settings / User Utilities / Fix Common Problems",$message,"alert");
			}
		} else {
			if ( isset($warnings) ) {
				if ( ! in_array($fixSettings['notifications'],["errors","disabled"]) ) {
					notify("Fix Common Problems - {$unRaidSettings['NAME']}","Warnings have been found with your server.({$unRaidSettings['NAME']})","Investigate at Settings / User Utilities / Fix Common Problems",$message,"warning");
				}
			}
		}
	}
}

# Last step: record that the scan finished, and which result it left.  A result that is not on disk as this scan found it leaves the scan unfinished

$result = is_file($fixPaths['errors']) ? md5_file($fixPaths['errors']) : "";
if ( $result === (isset($allErrors) ? md5(jsonFileText($allErrors)) : "") ) {
	$scanStatus['finished'] = time();
	$scanStatus['result'] = $result;
	writeJsonFile($fixPaths['scanStatus'],$scanStatus);
} else {
	logger("Fix Common Problems: The scan result could not be saved");
}
?>