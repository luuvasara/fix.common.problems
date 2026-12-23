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
require_once("/usr/local/emhttp/plugins/fix.common.problems/include/helpers.php");
require_once("/usr/local/emhttp/plugins/dynamix.docker.manager/include/DockerClient.php");
require_once("/usr/local/emhttp/plugins/fix.common.problems/include/paths.php");

$excludedShares = getAppData();
$settings = readJsonFile($fixPaths['settings']);
    
if ( $settings['excludedPerms'] ) {
  $exclude = explode(",",$settings['excludedPerms']);
  foreach ($exclude as $excluded) {
    $excludedShares[$excluded] = $excluded;
  }
}
$disks = my_parse_ini_file("/var/local/emhttp/disks.ini", true);

foreach ($disks as $disk) {
  if ( ! is_dir("/mnt/".$disk['name']) )
    continue;
  
  $folderlist = array_diff(scandir("/mnt/".$disk['name']),array(".",".."));
  
  foreach ($folderlist as $folder) {
    if ( $excludedShares[$folder] ?? false ) {
      continue;
    }
    $fullpath = escapeshellarg("/mnt/".$disk['name']."/$folder");
    if ( is_file("/mnt/".$disk['name']."/$folder") ) {
      continue; 
    }
    echo "Processing ".str_replace("<","&lt;",$fullpath)."\n";      # the log window shows HTML
    
    unset($output);
    exec("/usr/local/emhttp/webGui/scripts/newperms $fullpath");
  }
}
echo "\nFinished!\n"
?>
