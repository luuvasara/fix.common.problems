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

require_once("/usr/local/emhttp/plugins/dynamix/include/Wrappers.php");
require_once("/usr/local/emhttp/plugins/fix.common.problems/include/paths.php");
require_once("/usr/local/emhttp/plugins/dynamix.plugin.manager/include/PluginHelpers.php");


if ( ! function_exists("file_put_contents_atomic") ) {
  function file_put_contents_atomic($filename, $data, $flags = 0, $context = null) {
    if (file_put_contents($filename."~", $data, $flags, $context) === strlen($data)) {
    return rename($filename."~",$filename,$context) ? strlen($data) : false;  
    }
    exec("logger ".escapeshellarg("Failed to write $filename"));
    @unlink($filename."~", $context);
    return false;
  }
}
####################################################################################################
#                                                                                                  #
# 2 Functions because unRaid includes comments in .cfg files starting with # in violation of PHP 7 #
#                                                                                                  #
####################################################################################################

if ( ! function_exists("my_parse_ini_file") ) {
  function my_parse_ini_file($file,$mode=false,$scanner_mode=INI_SCANNER_NORMAL) {
    if ( ! $file ) {
      return false;
    }
    return parse_ini_string(preg_replace('/^#.*\\n/m', "", @file_get_contents($file)),$mode,$scanner_mode);
  }
}
if ( ! function_exists("my_parse_ini_string") ) {
  function my_parse_ini_string($string, $mode=false,$scanner_mode=INI_SCANNER_NORMAL) {
    return parse_ini_string(preg_replace('/^#.*\\n/m', "", $string),$mode,$scanner_mode);
  }
}

###########################################################################
# The key of a description on the ignore list: its text as the browser    #
# shows it, without tags and with &amp; or &#39; as & or '                #
###########################################################################

function ignoreKey($description) {
  $key = html_entity_decode(strip_tags($description),ENT_QUOTES|ENT_HTML5,"UTF-8");
  # bytes that are not valid UTF-8 are replaced the same way as in the saved files
  return json_decode(json_encode($key,JSON_INVALID_UTF8_SUBSTITUTE));
}

function isIgnored($description) {
  global $ignoreList;

  return isset($ignoreList[ignoreKey($description)]);
}

###########################################################################
# The limits of the checks for file systems that fill up, in percent. A   #
# limit that was never saved, or is no whole number from 1 to 100, gets   #
# its default                                                             #
###########################################################################

function fillLimits($settings) {
  $limits = ["varLogWarning"=>50,"varLogError"=>80,"dockerWarning"=>80,"dockerError"=>90,"rootfsWarning"=>75,"rootfsError"=>90];
  foreach ( $limits as $name => $default ) {
    $limit = filter_var($settings[$name] ?? "",FILTER_VALIDATE_INT,["options"=>["min_range"=>1,"max_range"=>100]]);
    $limits[$name] = $limit === false ? $default : $limit;
  }
  return $limits;
}

###########################################################################
# Text as a JavaScript string, safe inside an HTML attribute (onclick)    #
###########################################################################

function jsArg($text) {
  return htmlspecialchars(json_encode((string)$text,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE),ENT_QUOTES);
}

###########################################################################
# HTML of a warning for the page. Names of shares, files, containers and  #
# so on are part of it as they are, so only the tags that the plugin      #
# itself uses stay tags, in exactly the form it writes them. Every other  #
# < is shown as text.                                                     #
# $links:   also allow links to web sites                                 #
# $buttons: also allow the buttons made by addLinkButton(), addButton()   #
#           and applyFixButton()                                          #
# Text from the application feed can imitate a button, so it goes through #
# feedHTML() before it becomes part of a warning.                         #
###########################################################################

function safeHTML($html,$links=true,$buttons=true) {
  static $basic = null, $button = null, $link = null;

  if ( ! $basic ) {
    # in a title addError() and the like have changed every ' to &#39;, also in a tag
    $basic = '~^(?:</?(?:b|i|em|strong|h2|font|br)>|<font (?:color=(\'|&#39;)#?[a-zA-Z0-9]+\1|size=(\'|&#39;)[0-9]\2)>)$~D';
    $link = '~^<a href=([\'"]?)(https?://[^\s\'"<>]+)\1(?: target=([\'"]?)_blank\3)?>$~Di';
    # a string made by jsArg() that starts with $start
    $string = function($start) {
      return preg_quote(substr(jsArg($start),0,-strlen("&quot;")),"~").'(?:[^\'"<>&\\\\]|\\\\u[0-9a-fA-F]{4}|\\\\[\\\\/bfnrt])*&quot;';
    };
    $button = '~^<input type=\'button\' (?:'.
      'value=\'[^\'"<>]*\' onclick=\'window\.location\.href='.$string("/FixProblems/").'\''.
      '|id=\'[0-9]+\' value=\'Acknowledge Error\' onclick=\'acknowledge[a-zA-Z]+\(this\.id\);\''.
      '|id=\'apply_fix\' value=\'Apply Fix\' onclick=\'openBox\('.$string("/plugins/fix.common.problems/scripts/applyFix.php?cmd=templateURL&template=").',&quot;Docker Application Template URL Fix&quot;,490,430\);\''.
      ')>$~D';
  }
  return preg_replace_callback('~<[^<>]*>|<~',function($match) use ($links,$buttons,$basic,$button,$link) {
    $tag = $match[0];
    if ( preg_match($basic,$tag) ) return str_replace("&#39;","'",$tag);
    if ( $links && $tag === "</a>" ) return $tag;
    if ( $buttons && preg_match($button,$tag) ) return $tag;
    if ( $links && preg_match($link,$tag,$url) ) return "<a href='{$url[2]}' target='_blank'>";
    if ( $links && $tag === "<a href='' target='_blank'>" ) return "<a>";      # an app without a support link
    return "&lt;".substr($tag,1);
  },(string)$html);
}

# text from the application feed or the moderation file: links can stay, buttons not
function feedHTML($text) {
  return safeHTML(is_array($text) ? "" : $text,true,false);
}

# a name or an address, shown exactly as it is
function textHTML($text) {
  return htmlspecialchars(is_array($text) ? "" : (string)$text,ENT_QUOTES|ENT_SUBSTITUTE);
}

#############################
#                           #
# Adds an error to the list #
#                           #
#############################

function addError($description,$action,$url="") {
  global $errors, $ignoreList, $ignored, $fixSettings;

  $originalDescription = $description;
  $description = str_replace("'","&#39;",$description);
  $newError['error'] = "<font color='#f17272'>$description</font>";
  $newError['suggestion'] = $action;
  if ( $url )
    $newError['suggestion'] .= "&nbsp;&nbsp;<a href='$url' target='_blank'>More Information</a>";
  
  if ( isIgnored($description) ) {
    $ignored[] = $newError;
    if ( $fixSettings['logIgnored'] == "yes" ) {
      logger("Fix Common Problems: Error: ".strip_tags($description),true);
    }
  } else {
    $errors[] = $newError;
    logger("Fix Common Problems: Error: ".strip_tags($description),false);
  }
}

#############################
#                           #
# Add a warning to the list #
#                           #
#############################

function addWarning($description,$action,$url="") {
  global $warnings, $ignoreList, $ignored, $fixSettings;
  
  $originalDescription = $description;
  $description = str_replace("'","&#39;",$description);
  $newWarning['error'] = "$description";
  $newWarning['suggestion'] = $action;
  if ( $url )
    $newWarning['suggestion'] .= "&nbsp;&nbsp;<a href='$url' target='_blank'>More Information</a>";
  
  if ( isIgnored($originalDescription) ) {
    $ignored[] = $newWarning;
    if ( $fixSettings['logIgnored'] == "yes" ) {
      logger("Fix Common Problems: Warning: ".strip_tags($description),true);
    }
  } else {
    $warnings[] = $newWarning;
    logger("Fix Common Problems: Warning: ".strip_tags($description),false);
  }
}

#####################################
#                                   #
# Adds an other comment to the list #
#                                   #
#####################################

function addOther($description,$action,$url="") {
  global $otherWarnings, $ignoreList, $ignored, $fixSettings;

  $originalDescription = $description;
  $description = str_replace("'","&#39;",$description);
  $newWarning['error'] = "$description";
  $newWarning['suggestion'] = $action;
  if ( $url )
    $newWarning['suggestion'] .= "&nbsp;&nbsp;<a href='$url' target='_blank'>More Information</a>";
  
  if ( isIgnored($originalDescription) ) {
    $ignored[] = $newWarning;
    if ( $fixSettings['logIgnored'] == "yes" ) {
      logger("Fix Common Problems: Other Warning: ".strip_tags($description),true);
    }
  } else {
    logger("Fix Common Problems: Other Warning: ".strip_tags($description));
    $otherWarnings[] = $newWarning;
  }
}

############################################
#                                          #
# Adds a button with a link attached to it #
#                                          #
############################################

function addLinkButton($buttonName,$link) {
  return "<input type='button' value='".htmlspecialchars($buttonName,ENT_QUOTES|ENT_SUBSTITUTE)."' onclick='window.location.href=".jsArg("/FixProblems/$link")."'>";
}

##############################################################
#                                                            #
# The button that corrects the template URL of a container   #
#                                                            #
##############################################################

function applyFixButton($template,$url) {
  $link = "/plugins/fix.common.problems/scripts/applyFix.php?cmd=templateURL&template=".rawurlencode((string)$template)."&url=".rawurlencode((string)$url);
  return "<input type='button' id='apply_fix' value='Apply Fix' onclick='openBox(".jsArg($link).",&quot;Docker Application Template URL Fix&quot;,490,430);'>";
}

########################################
#                                      #
# Adds a button with a javascript link #
#                                      #
########################################

function addButton($buttonName,$action) {
  $action = str_replace("'","&quot;",$action);
  $id = mt_rand();
  return "<input type='button' id='$id' value='$buttonName' onclick='$action'>";
}

###########################################################################
#                                                                         #
# Helper function to determine if a plugin has an update available or not #
#                                                                         #
###########################################################################

function checkPluginUpdate($filename) {
  global $unRaidVersion;
  $filename = basename($filename);
  $installedVersion = plugin("version","/var/log/plugins/$filename");
  if ( is_file("/tmp/plugins/$filename") ) {
    $upgradeVersion = plugin("version","/tmp/plugins/$filename");
  } else {
    $upgradeVersion = "0";
  }
  if ( $upgradeVersion != "0" ) {	

    $OSversion = plugin("min","/tmp/plugins/$filename") ?: $unRaidVersion;
    if ( version_compare($unRaidVersion,$OSversion,"<") ) {
      return false;
    }
  }
  # plugin versions are dates, also with a letter behind them; the one of Unraid has numbers such as 6.12.10
  $newer = $filename == "unRAIDServer.plg" ? $installedVersion && version_compare($installedVersion,$upgradeVersion,"<") : $installedVersion < $upgradeVersion;
  if ( $newer ) {
    $unRaid = plugin("unRAID","/tmp/plugins/$filename");
    if ( $unRaid === false || version_compare($unRaidVersion,$unRaid,">=") ) {
      return true;
    } else {
      return false;
    }
  }
  return false;
}

function pluginVersion($fullPath) {
  $version = exec("/usr/local/emhttp/plugins/dynamix.plugin.manager/scripts/plugin version $fullPath");
  return $version;
}

###################################################################################
#                                                                                 #
# returns a random file name                                                      #
#                                                                                 #
###################################################################################

function randomFile($basePath) {
  global $communityPaths;
  while (true) {
    $filename = $basePath."/".mt_rand().".tmp";
    if ( ! is_file($filename) ) {
      break;
    }
  }
  return $filename;
}

##################################################################
#                                                                #
# 2 Functions to avoid typing the same lines over and over again #
#                                                                #
##################################################################

function readJsonFile($filename) {
  return @json_decode(@file_get_contents($filename),true) ?: [];
}

##########################################################################
# The full application feed, with the settings (Config) of the docker    #
# templates.  The scan uses the small feed without them.  The full one   #
# is large, so it is only downloaded for a test that needs it, and again #
# when its timestamp is not the one of the small feed.                   #
##########################################################################

function fullApplicationFeed() {
  global $fixPaths;

  $current = readJsonFile($fixPaths['templates'])['last_updated_timestamp'] ?? null;
  $feed = readJsonFile($fixPaths['templatesFull']);
  if ( ! empty($feed['applist']) && ( ! $current || ($feed['last_updated_timestamp'] ?? null) == $current ) ) {
    return $feed;
  }
  unset($feed);
  $tempFile = $fixPaths['templatesFull'].".new";  # always the same name: what a killed scan leaves behind is overwritten by the next download
  download_url($fixPaths['application-feed-full'],$tempFile);
  $feed = readJsonFile($tempFile);
  if ( empty($feed['applist']) || ! @rename($tempFile,$fixPaths['templatesFull']) ) {
    @unlink($tempFile);
  }
  return $feed;
}

function writeJsonFile($filename,$jsonArray) {
  file_put_contents_atomic($filename,jsonFileText($jsonArray));
}

# A share or file name can hold bytes that are not valid UTF-8; without the substitution one of them leaves the whole file empty
function jsonFileText($jsonArray) {
  return json_encode($jsonArray, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
}

##############################################################
#                                                            #
# Searches an array of docker mappings (host:container path) #
# for a container mapping of /config and returns the host    #
# path                                                       #
#                                                            #
##############################################################

function findAppdata($volumes) {
  $path = false;
  $dockerOptions = @my_parse_ini_file("/boot/config/docker.cfg");
  $defaultShareName = basename($dockerOptions['DOCKER_APP_CONFIG_PATH']);
  $shareName = str_replace("/mnt/user/","",$defaultShareName);
  $shareName = str_replace("/mnt/cache/","",$defaultShareName);
  if ( ! is_file("/boot/config/shares/$shareName.cfg") ) { 
    $shareName = "****";
  }
  file_put_contents_atomic("/tmp/test",$defaultShareName);
  if ( is_array($volumes) ) {
    foreach ($volumes as $volume) {
      $temp = explode(":",$volume);
      $testPath = strtolower($temp[1]);
    
      if ( (startsWith($testPath,"/config")) || (startsWith($temp[0],"/mnt/user/$shareName")) || (startsWith($temp[0],"/mnt/cache/$shareName")) ) {
        $path = $temp[0];
        break;
      }
    }
  }
  return $path;
}

############################################
#                                          #
# Function to write a string to the syslog #
#                                          #
############################################

function logger($string,$ignored = false) {
  if ( $ignored ) {
    $string .= " ** Ignored";
  }
  $string = htmlspecialchars_decode($string, ENT_QUOTES); 
  shell_exec('logger -- '.escapeshellarg($string));
}

###########################################
#                                         #
# Function to send a dynamix notification #
#                                         #
###########################################

function notify($event,$subject,$description,$message,$type="normal") {
  $command = '/usr/local/emhttp/plugins/dynamix/scripts/notify -e '.escapeshellarg($event).' -s '.escapeshellarg($subject).' -d '.escapeshellarg($description).' -m '.escapeshellarg($message).' -i '.escapeshellarg($type).' -l "/Settings/FixProblems"';
  shell_exec($command);
}

#################################################################
#                                                               #
# Helper function to determine if $haystack begins with $needle #
#                                                               #
#################################################################

function startsWith($haystack, $needle) {
  return $needle === "" || strripos($haystack, $needle, -strlen($haystack)) !== FALSE;
}

###############################################
#                                             #
# Helper function to download a URL to a file #
#                                             #
###############################################

function download_url($url, $path = "", $bg = false, $timeout = 45) {
  $ch = curl_init();
  curl_setopt($ch,CURLOPT_URL,$url);
  curl_setopt($ch,CURLOPT_FRESH_CONNECT,true);
  curl_setopt($ch,CURLOPT_RETURNTRANSFER,true);
  curl_setopt($ch,CURLOPT_CONNECTTIMEOUT,$timeout);
  curl_setopt($ch,CURLOPT_TIMEOUT,$timeout);
  curl_setopt($ch,CURLOPT_ENCODING,"");
  curl_setopt($ch,CURLOPT_RETURNTRANSFER,true);
  curl_setopt($ch,CURLOPT_FOLLOWLOCATION, true);
  curl_setopt($ch,CURLOPT_FAILONERROR,true);
  
  if ( ! getenv("http_proxy") && is_file("/boot/config/plugins/community.applications/proxy.cfg") ) {
    $proxyCFG = parse_ini_file("/boot/config/plugins/community.applications/proxy.cfg");
    curl_setopt($ch, CURLOPT_PROXYPORT,intval($proxyCFG['port']));
    curl_setopt($ch, CURLOPT_HTTPPROXYTUNNEL,intval($proxyCFG['tunnel']));
    curl_setopt($ch, CURLOPT_PROXY,$proxyCFG['proxy']);
  }
  $out = curl_exec($ch);
  if ( ! $out ) {
    curl_setopt($ch,CURLOPT_ENCODING,"deflate");
    $out = curl_exec($ch);
  }
  curl_close($ch);
  if ( $path )
    file_put_contents($path,$out);

  return $out ?: false;
  }
##########################
#                        #
# returns unRaid version #
#                        #
##########################

function unRaidVersion() {
  $unRaidVersion = my_parse_ini_file("/etc/unraid-version");
  return $unRaidVersion['version'];
}

#################################################################
#                                                               #
# checks the Min/Max version of an app against unRaid's version #
# Returns: TRUE if it's valid to run, FALSE if not              #
#                                                               #
#################################################################

function versionCheck($template) {
  global $unRaidVersion;

  # an empty or broken version is no limit
  $minVer = is_scalar($template['MinVer'] ?? null) ? trim($template['MinVer']) : "";
  $maxVer = is_scalar($template['MaxVer'] ?? null) ? trim($template['MaxVer']) : "";
  if ( $minVer !== "" && ( version_compare($minVer,$unRaidVersion) > 0 ) ) { return false; }
  if ( $maxVer !== "" && ( version_compare($maxVer,$unRaidVersion) < 0 ) ) { return false; }
  return true;
}

###############################################
#                                             #
# Function to read a template XML to an array #
#                                             #
###############################################

function readXmlFile($xmlfile) {
  if ( ! is_file($xmlfile) ) { return false; }
  $doc = new DOMDocument();
  $doc->load($xmlfile);
  if ( ! $doc ) { return false; }
    $o['WebUI']       = $doc->getElementsByTagName( "WebUI" )->item(0)->nodeValue ?? null;

  $o['Path']        = $xmlfile;
  $o['Repository']  = stripslashes($doc->getElementsByTagName( "Repository" )->item(0)->nodeValue ?? "");
  $o['Author']      = preg_replace("#/.*#", "", $o['Repository']);
  $o['Name']        = stripslashes($doc->getElementsByTagName( "Name" )->item(0)->nodeValue ?? "");
  $o['DockerHubName'] = strtolower($o['Name']);
  $o['Beta']        = strtolower(stripslashes($doc->getElementsByTagName( "Beta" )->item(0)->nodeValue ?? ""));
  $o['Changes']     = $doc->getElementsByTagName( "Changes" )->item(0)->nodeValue ?? null;
  $o['Date']        = $doc->getElementsByTagName( "Date" ) ->item(0)->nodeValue ?? null;
  $o['Project']     = $doc->getElementsByTagName( "Project" ) ->item(0)->nodeValue ?? null;
  $o['SortAuthor']  = $o['Author'] ?? "";
  $o['SortName']    = $o['Name'] ?? "";
  $o['MinVer']      = $doc->getElementsByTagName( "MinVer" ) ->item(0)->nodeValue ?? null;
  $o['MaxVer']      = $doc->getElementsByTagName( "MaxVer" ) ->item(0)->nodeValue ?? null;
  $o['Overview']    = $doc->getElementsByTagName("Overview")->item(0)->nodeValue ?? null;
  if ( strlen($o['Overview'] ?? "") > 0 ) {
    $o['Description'] = stripslashes($doc->getElementsByTagName( "Overview" )->item(0)->nodeValue ?? "");
    $o['Description'] = preg_replace('#\[([^\]]*)\]#', '<$1>', $o['Description']);
  } else {
    $o['Description'] = $doc->getElementsByTagName( "Description" )->item(0)->nodeValue ?? "";
  }
  $o['Plugin']      = $doc->getElementsByTagName( "Plugin" ) ->item(0)->nodeValue ?? null;
  $o['PluginURL']   = $doc->getElementsByTagName( "PluginURL" ) ->item(0)->nodeValue ?? null;
  $o['PluginAuthor']= $doc->getElementsByTagName( "PluginAuthor" ) ->item(0)->nodeValue ?? null;

# support both spellings
  $o['Licence']     = $doc->getElementsByTagName( "License" ) ->item(0)->nodeValue  ?? null;
  $o['Licence']     = $doc->getElementsByTagName( "Licence" ) ->item(0)->nodeValue ?? null;
  $o['Category']    = $doc->getElementsByTagName ("Category" )->item(0)->nodeValue ?? null;

  if ( isset($o['Plugin']) ) {
    $o['Author']     = $o['PluginAuthor'];
    $o['Repository'] = $o['PluginURL'];
    $o['Category']   .= " Plugins: ";
    $o['SortAuthor'] = $o['Author'];
    $o['SortName']   = $o['Name'];
  }
  $o['Description'] = preg_replace('#\[([^\]]*)\]#', '<$1>', $o['Description']??"");
  $o['Overview']    = $doc->getElementsByTagName("Overview")->item(0)->nodeValue ?? null;

  $o['Announcement'] = $Repo['forum'] ??"";
  $o['Support']     = ($doc->getElementsByTagName( "Support" )->length ) ? $doc->getElementsByTagName( "Support" )->item(0)->nodeValue : ($Repo['forum'] ?? null);
  $o['Support']     = $o['Support'];
  $o['IconWeb']     = stripslashes($doc->getElementsByTagName( "Icon" )->item(0)->nodeValue ?? "");
  $o['TailscaleEnabled'] = $doc->getElementsByTagName("TailscaleEnabled")->item(0)->nodeValue ?? false;
  $o['Network'] = $doc->getElementsByTagName("Network")->item(0)->nodeValue ?? false;

 
  removeXMLtags($o);
  return $o;
}
function removeXMLtags(&$template) {
  foreach ($template as $key => &$element) {
    if ( is_array($element) ) {
        removeXMLtags($element);
    } else {
      $tempElement = htmlspecialchars_decode($element??"");
      $tempElement = str_replace("<br>","\n",$tempElement);
      if ( trim($tempElement) !== trim(strip_tags($tempElement)) ) {
        $tempElement = str_replace(["<",">"],["",""],$tempElement);
        $element = $tempElement;
      }
    }
  }
}
#########################################################
#                                                       #
# Returns an array of all of the appdata shares present #
#                                                       #
#########################################################

function getAppData() {
  $dockerRunning = is_dir("/var/lib/docker/tmp");
  $excludedShares = array();
  $allVolumes = array_diff(scandir("/mnt"),[".",".."]);

  if ( $dockerRunning ) {
    $DockerClient = new DockerClient();
    $info = $DockerClient->getDockerContainers();

    foreach ($info as $docker) {
      $appData = findAppData($docker['Volumes']);
      if ( ! $appData ) {
        continue;
      }
      foreach ($allVolumes as $volume) {
        $appData = str_replace("/mnt/$volume/","",$appData);
      }
      $pathinfo = explode("/",$appData);
      $excludedShares[$pathinfo[0]] = textHTML($pathinfo[0])."&nbsp;&nbsp&nbsp;(<i>Found as appdata location</i>)";
      
    }
  }  
  $dockerOptions = @my_parse_ini_file("/boot/config/docker.cfg");
  $sharename = $dockerOptions['DOCKER_APP_CONFIG_PATH'];
  file_put_contents("/tmp/blah",print_r($sharename,true));
  if ( $sharename ) {
    foreach ($allVolumes as $volume) {	
      $sharename = str_replace("/mnt/$volume/","",$sharename);
    }
    $pathinfo = explode("/",$sharename);
    $excludedShares[$pathinfo[0]] = textHTML($pathinfo[0])."&nbsp;&nbsp&nbsp;(<i>Default Appdata Storage Location</i>)";
    
  }
  $dockerFolder = ( ($dockerOptions['DOCKER_IMAGE_TYPE'] ?? false) == "folder" ) ? $dockerOptions['DOCKER_IMAGE_FILE'] : false;
  if ($dockerFolder) {
    foreach ($allVolumes as $volume) {	
      $dockerFolder = str_replace("/mnt/$volume/","",$dockerFolder);
    }
    $pathinfo = explode("/",$dockerFolder);
    $excludedShares[$pathinfo[0]] = textHTML($pathinfo[0])."&nbsp;&nbsp&nbsp;(<i>Docker Folder share</i>)";
  
  }
  
  if ( is_file("/boot/config/plugins/ca.backup/BackupOptions.json") ) {
    $backupOptions = readJsonFile("/boot/config/plugins/ca.backup/BackupOptions.json");
    $backupDestination = $backupOptions['destinationShare'];
    $backupShare = explode("/",$backupDestination);
    $excludedShares[$backupShare[0]] = textHTML($backupShare[0])."&nbsp;&nbsp&nbsp;(Community Applications Backup Appdata Destination)";
  }

  return $excludedShares;  
}

#############################################################
#                                                           #
# Helper function to return an array of directory contents. #
# Returns an empty array if the directory does not exist    #
#                                                           #
#############################################################

function dirContents($path) {
  $dirContents = @scandir($path);
  if ( ! $dirContents ) { $dirContents = array(); }
  return array_diff($dirContents,array(".",".."));
}

################################################
# Returns the actual URL after any redirection #
################################################
function getRedirectedURL($url) {
  $ch = curl_init();
  curl_setopt($ch, CURLOPT_URL, $url);
  curl_setopt($ch, CURLOPT_HEADER, true);
  curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
  curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
  curl_setopt($ch,CURLOPT_TIMEOUT,15);
  $a = curl_exec($ch);
  return curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
}

####################################################################
# Community Applications can serve some plugin artifacts through an  #
# edge cache/CDN at  https://<host>/cdn/https://<upstream>  (for     #
# reliability and to reduce load on the upstream origin).  Resolve   #
# such a URL back to its upstream target so an installed plugin      #
# still matches the application feed / moderation list.  Non-CDN     #
# URLs are returned unchanged.                                       #
####################################################################
function resolveCAProxyURL($url) {
  if ( ! is_string($url) || $url === "" ) {
    return $url;
  }
  # The upstream URL is kept verbatim after the /cdn/ prefix.
  if ( preg_match('#^https?://[^/]+/cdn/(https?://.+)$#i', $url, $matches) ) {
    return $matches[1];
  }
  return $url;
}

##########################################################################
# Deprecated / blacklisted state of an app in the application feed.      #
# The feed carries the flags that a template's own author sets           #
# (<Deprecated>, <Blacklist>, <DeprecatedMaxVer>) as well as the         #
# moderators' ones; Moderation.json only has the latter.                 #
# $key: the PluginURL of a plugin, or the image of a container (compared #
# with sameImage).  Several apps can have the same one: it only counts   #
# as deprecated or blacklisted when all of them are.  The top level      #
# "deprecated" and "blacklisted" maps (PluginURL or Repository =>        #
# reason) are used for what is not in the applist.                       #
# Returns ["Name","Support","Deprecated","Blacklist","Reason"], or null  #
# when the feed does not have it.                                        #
##########################################################################
function caFeedStatus($templates,$key,$plugin=true) {
  global $unRaidVersion;

  $key = trim((string)$key);
  if ( $key === "" || ! is_array($templates['applist'] ?? null) ) return null;

  # an image pinned by digest has no known tag: then every tag of it counts, and one entry has to be for the image without a tag
  $image = $plugin ? null : normalizeImage($key);
  $known = $plugin || $image['tag'] !== "";
  $matches = function($other,$exact=true) use ($key,$plugin,$image,&$known) {
    $other = trim((string)$other);
    if ( $plugin ) return $exact ? $other === $key : strcasecmp($other,$key) == 0;
    $same = sameImage($key,$other);
    if ( $image['tag'] !== "" ) return $same;
    $known = $known || $same;
    return $same || normalizeImage($other)['name'] === $image['name'];
  };
  $isSet = function($app,$flag) { return filter_var($app[$flag] ?? false,FILTER_VALIDATE_BOOLEAN); };

  $apps = $similar = [];
  foreach ($templates['applist'] as $app) {
    if ( ! is_array($app) || $plugin != isset($app['Plugin']) ) continue;
    $other = $plugin ? ($app['PluginURL'] ?? "") : ($app['Repository'] ?? "");
    if ( is_array($other) ) $other = $other[1] ?? "";      # PluginURL can be an array (see unknownPluginInstalled)
    if ( ! is_string($other) ) continue;
    if ( $matches($other) ) $apps[] = $app;
    elseif ( $plugin && $matches($other,false) ) $similar[] = $app;
  }
  $apps = $apps ?: $similar;      # an address that only differs in upper and lower case

  $why = ["deprecated"=>"","blacklisted"=>""];
  $inMap = ["deprecated"=>false,"blacklisted"=>false];
  foreach ($inMap as $map => $x) {
    if ( ! is_array($templates[$map] ?? null) ) continue;
    foreach ($templates[$map] as $other => $text) {
      if ( $matches($other) ) {
        $inMap[$map] = true;
        if ( is_string($text) ) $why[$map] = $text;
      }
    }
  }
  if ( ! $known ) return null;
  if ( $apps ) {
    $blacklist = $flagged = true;
    foreach ($apps as $app) {
      $maxVer = $app['DeprecatedMaxVer'] ?? "";
      $tooNew = is_string($maxVer) && $maxVer && $unRaidVersion && version_compare($unRaidVersion,$maxVer,">");
      if ( ! $isSet($app,'Blacklist') ) {
        $blacklist = false;
        if ( ! $isSet($app,'Deprecated') && ! $tooNew ) $flagged = false;
      }
    }
    $deprecated = $flagged && ! $blacklist;
  } else {
    if ( ! $inMap['deprecated'] && ! $inMap['blacklisted'] ) return null;
    $blacklist = $inMap['blacklisted'];
    $deprecated = ! $blacklist;
  }

  $reason = $why[$blacklist ? "blacklisted" : "deprecated"];
  $found = $apps[0] ?? [];
  if ( is_string($found['ModeratorComment'] ?? null) && $found['ModeratorComment'] ) $reason = $found['ModeratorComment'];

  # Feed text comes from template authors: return it as inert text, and the Support link only as http(s)
  $support = $found['Support'] ?? "";
  $support = ( is_string($support) && preg_match("#^https?://#i",trim($support)) ) ? htmlspecialchars(trim($support),ENT_QUOTES) : "";
  $name = is_string($found['Name'] ?? null) ? htmlspecialchars($found['Name'],ENT_QUOTES) : "";
  $reason = htmlspecialchars(trim(strip_tags($reason)),ENT_QUOTES);

  return ["Name"=>$name,"Support"=>$support,"Deprecated"=>$deprecated,"Blacklist"=>$blacklist,"Reason"=>$reason];
}

###############################################
# Search array for a particular key and value #
# returns the index number of the array       #
# return value === false if not found         #
###############################################
function searchArray($array,$key,$value) {
  $result = false;
  if (count($array) ) {
    for ($i = 0; $i <= max(array_keys($array)); $i++) {
      if ( !isset($array[$i][$key]) )
        continue;
      if ( $array[$i][$key] == $value ) {
        $result = $i;
        break;
      }
    }
  }
  return $result;
}

#######################################################################
# One container image can be written several ways.  Reduce it to the  #
# form Docker itself treats as the same image (as dockerMan does in   #
# DockerUtil::parseImageTag):                                         #
#   owncloud, library/owncloud and docker.io/library/owncloud are one #
#   no tag means :latest; a @sha256: digest is left out, and without  #
#   a tag next to it the tag is not known ("")                        #
#   the name is lower case (Docker only allows that), the tag is kept #
# Any other registry (ghcr.io/, lscr.io/, ...) stays part of the name #
# Returns ["name"=>"library/owncloud","tag"=>"latest",                #
#          "tagged"=>false]   (tagged: a tag was written)             #
#######################################################################
function normalizeImage($image) {
  static $cache = [];

  $image = is_string($image) ? trim($image) : "";
  if ( isset($cache[$image]) ) return $cache[$image];

  $ref = explode("@",$image)[0];
  $tag = "";
  $colon = strrpos($ref,":");
  if ( $colon !== false && $colon > (int)strrpos($ref,"/") ) {   # a colon before the last / is a registry port
    $tag = substr($ref,$colon+1);
    $ref = substr($ref,0,$colon);
  }
  $parts = explode("/",strtolower($ref));
  if ( count($parts) > 1 && in_array($parts[0],["docker.io","index.docker.io","registry-1.docker.io","registry.hub.docker.com"]) ) {
    array_shift($parts);
  }
  if ( count($parts) == 1 && $parts[0] !== "" ) {
    array_unshift($parts,"library");
  }
  $noTag = (strpos($image,"@") === false) ? "latest" : "";
  return $cache[$image] = ["name"=>implode("/",$parts),"tag"=>($tag === "") ? $noTag : $tag,"tagged"=>($tag !== "")];
}

###########################################################################
# true when the installed $image and a CA Repository entry are one image. #
# $anyTag: a Repository written without a tag matches every tag           #
###########################################################################
function sameImage($image,$repository,$anyTag=false) {
  $installed = normalizeImage($image);
  $template = normalizeImage($repository);
  if ( $installed['name'] === "" || $installed['name'] !== $template['name'] ) return false;
  if ( ! $template['tagged'] && ($anyTag || $installed['tag'] === "") ) return true;
  return $installed['tag'] === $template['tag'];
}

###########################################################################
# The moderation entry for an installed container image: an exact key     #
# from $keys (the last one found wins), else a key that is the same image #
# written another way.  Only entries that have $field, when it is given   #
###########################################################################
function moderationForImage($moderation,$image,$keys,$field="",$anyTag=false) {
  $usable = function($entry) use ($field) { return is_array($entry) && ($field === "" || isset($entry[$field])); };
  foreach ( array_reverse($keys) as $key ) {
    if ( $usable($moderation[$key] ?? null) ) return $moderation[$key];
  }
  foreach ( $moderation as $key => $entry ) {
    if ( $usable($entry) && sameImage($image,$key,$anyTag) ) return $entry;
  }
  return [];
}

###########################################################################
# The application feed entries for an installed container image written   #
# another way (sameImage).  A Repository without a tag matches every tag, #
# but only when no entry has the tag itself.                              #
###########################################################################
function templatesForImage($apps,$image) {
  if ( ! is_array($apps) ) return [];
  $anyTag = array_filter($apps,function($app) use ($image) {
    return isset($app['Repository']) && is_string($app['Repository']) && sameImage($image,$app['Repository'],true);
  });
  $sameTag = array_filter($anyTag,function($app) use ($image) { return sameImage($image,$app['Repository']); });
  return $sameTag ?: $anyTag;
}

if ( ! function_exists("curl_socket") ) {
  function curl_socket($socket, $url, $postdata = NULL) {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_UNIX_SOCKET_PATH, $socket);
    if ($postdata !== NULL) {
      curl_setopt($ch, CURLOPT_POST, 1);
      curl_setopt($ch, CURLOPT_POSTFIELDS, $postdata);
    }
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_exec($ch);
    curl_close($ch);
  }
}

if ( ! function_exists("publish") ) {
  function publish($endpoint, $message){
    global $fromDiagnostics;
  
    if ( $fromDiagnostics ) {
      $msg = json_decode($message,true);
      if ($msg) 
        $message = "Fix Common Problems Scan: ".$msg['test'];
      write($message);
    }	else
      curl_socket("/var/run/nginx.socket", "http://localhost/pub/$endpoint?buffer_length=1", $message);
  }
}

###############################################
# add ipaddr function from Unraid 6.10        #
###############################################
if (!function_exists('ipaddr')) { 
  function ipaddr($ethX='eth0') {
    global $$ethX;
    switch ($$ethX['PROTOCOL:0']) {
    case 'ipv4':
    return $$ethX['IPADDR:0'];
    case 'ipv6':
    return $$ethX['IPADDR6:0'];
    case 'ipv4+ipv6':
    return [$$ethX['IPADDR:0'],$$ethX['IPADDR6:0']];
    default:
    return $$ethX['IPADDR:0'];
    }
  }
}
##########################################
# Certificate functions below from Larry #
##########################################

#######################
# Polyfill from PHP 8 #
#######################
if (!function_exists('str_ends_with')) {
  function str_ends_with($str, $end) {
    return (@substr_compare($str, $end, -strlen($end))==0);
  }
}

##########################################################
# Returns array of all valid CNs for a given certificate #
##########################################################
function getCertCns($certfile, $hostname = null) {
  if (!file_exists($certfile)) return false;
  // Unraid supports subjectAltNames as of 6.10.3
  // logic from rc.nginx, read commonName and all subjectAltName's
  $cns = null;
  exec(
    "openssl x509 -noout -subject -nameopt multiline -in " . escapeshellarg($certfile) . "| sed -n 's/ *commonName *= //p';" .
    "openssl x509 -noout -ext subjectAltName -in " . escapeshellarg($certfile) . " | grep -Eo 'DNS:[a-zA-Z 0-9.*-]*' | sed 's/DNS://g'",
    $cns
  );
  $cns = array_unique($cns);
  foreach ($cns as &$cn) {
    if ($hostname && !str_ends_with($cn,'.myunraid.net')) $cn = str_replace('*', $hostname, $cn); # support custom wildcard certs
  }
  return $cns;
}

##################################################
# Checks whether cert is valid for expected_host #
##################################################
function checkCertCn($certfile, $hostname, $expected_host) {
  if (!file_exists($certfile)) return false;
  $cns = getCertCns($certfile, $hostname);
  foreach ($cns as $cn) {
    if (strtolower($cn) === strtolower($expected_host)) return true;
  }
  return false;
}

################################################
# Checks whether cert is for unraid.net domain #
################################################
function isUnraidLegacyCert($certfile) {
  if (!file_exists($certfile)) return false;
  $cns = getCertCns($certfile);
  foreach ($cns as $cn) {
    if (str_ends_with($cn,'.unraid.net')) return true;
  }
  return false;
}

##################################################
# Checks whether cert is for myunraid.net domain #
##################################################
function isUnraidWildcardCert($certfile) {
  if (!file_exists($certfile)) return false;
  $cns = getCertCns($certfile);
  foreach ($cns as $cn) {
    if (str_ends_with($cn,'.myunraid.net')) return true;
  }
  return false;
}

#################################################
# Checks whether cert was self-signed by Unraid #
#################################################
function isUnraidSelfSignedCert($certfile) {
  if (!file_exists($certfile)) return false;
  $data = null;
  exec("/usr/bin/openssl x509 -noout -subject -nameopt multiline -in ".escapeshellarg($certfile), $data);
  $data = implode("\n", $data);
  if (strpos($data, "Self-signed") !== false) return true;
  return false;
}

function write(...$messages){
  $com = curl_init();
  curl_setopt_array($com,[
    CURLOPT_URL => 'http://localhost/pub/diagnostics?buffer_length=1',
    CURLOPT_UNIX_SOCKET_PATH => '/var/run/nginx.socket',
    CURLOPT_POST => 1,
    CURLOPT_RETURNTRANSFER => true
  ]);
  foreach ($messages as $message) {
    curl_setopt($com, CURLOPT_POSTFIELDS, $message);
    curl_exec($com);
  }
  curl_close($com);
  }
#####################################################################################################
#                                                                                                   #
# Can an image still be pulled? Asked anonymously, the way `docker pull` asks a registry.           #
#   ok           the registry serves it (HTTP 200)                                                  #
#   unavailable  one of the big public registries itself says so, with no such tag (404                #
#                MANIFEST_UNKNOWN / NAME_UNKNOWN) or DENIED / UNAUTHORIZED, while no login for it is    #
#                stored in /root/.docker/config.json.                                                   #
#                A registry answers a removed image and a private one the same way.                 #
#   unknown      no answer, a timeout, 429, a server error, a redirect, a host that is not public,   #
#                a token service on another host than the registry's own, or a stored login         #
#                                                                                                   #
#####################################################################################################

# Docker's reading of an image reference: the first part is a registry when it has a dot or a colon or is
# "localhost", otherwise Docker Hub (library/ for a one-word name); no tag means latest; a @sha256 digest wins.
# Returns [registry, API host, path, reference] or false.
function fcpImageRef($image) {
  $image = trim((string)$image);
  if ( $image === "" || strlen($image) > 512 || preg_match('/[^A-Za-z0-9._\-\/:@]/',$image) ) return false;
  $ref = "latest";
  if ( ($at = strpos($image,"@")) !== false ) {
    $ref = substr($image,$at+1);
    $image = substr($image,0,$at);
    if ( ! preg_match('/^sha256:[a-f0-9]{64}$/',$ref) ) return false;
  }
  $parts = explode("/",$image);
  $host = "docker.io";
  if ( count($parts) > 1 && (strpbrk($parts[0],".:") !== false || $parts[0] == "localhost") ) $host = array_shift($parts);
  $last = array_pop($parts);
  if ( ($c = strrpos($last,":")) !== false ) {
    if ( $ref == "latest" ) $ref = substr($last,$c+1);
    $last = substr($last,0,$c);
  }
  $parts[] = $last;
  $host = strtolower($host);
  $parts = array_map("strtolower",$parts);
  if ( in_array($host,["docker.io","index.docker.io","registry-1.docker.io","registry.hub.docker.com"]) ) {
    $host = "docker.io";
    if ( count($parts) == 1 ) array_unshift($parts,"library");
  }
  $path = implode("/",$parts);
  if ( ! preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.\-]{0,127}$/',$ref) && strpos($ref,"sha256:") !== 0 ) return false;
  if ( ! preg_match('~^[a-z0-9]+(?:(?:[._]|__|-+|/)[a-z0-9]+)*$~',$path) ) return false;
  return [$host, $host == "docker.io" ? "registry-1.docker.io" : $host, $path, $ref];
}

# Registries with a stored login. A credential store or helper counts for every registry.
function fcpRegistryLogins($configFile="/root/.docker/config.json") {
  $cfg = readJsonFile($configFile);
  if ( ! empty($cfg['credsStore']) ) return ["*"];
  $out = [];
  foreach ( array_merge(array_keys((array)($cfg['auths'] ?? [])),array_keys((array)($cfg['credHelpers'] ?? []))) as $key ) {
    $host = explode("/",strtolower(preg_replace('~^https?://~i',"",(string)$key)))[0];
    if ( in_array($host,["index.docker.io","registry-1.docker.io","registry.hub.docker.com"]) ) $host = "docker.io";
    if ( $host ) $out[] = $host;
  }
  return $out;
}

# The token service a registry may send a client to: the registry itself or its known auth host. A realm on any
# other host is not followed, so a registry answer cannot make the server fetch another address.
function fcpRealmOK($api,$realm) {
  $allowed = ["registry-1.docker.io" => ["auth.docker.io"], "lscr.io" => ["ghcr.io"], "ghcr.io" => ["ghcr.io"], "quay.io" => ["quay.io"]];
  $p = parse_url($realm);
  if ( ! is_array($p) || strtolower($p['scheme'] ?? "") != "https" || isset($p['user']) || isset($p['pass']) ) return false;
  $host = strtolower(($p['host'] ?? "").(isset($p['port']) ? ":".$p['port'] : ""));
  return $host !== "" && ($host == strtolower($api) || in_array($host,$allowed[strtolower($api)] ?? []));
}

# Public addresses of a host, or [] when it has none or any of them is private, loopback, link-local or reserved.
function fcpPublicIPs($host,$resolve=null) {
  $host = trim($host,"[]");
  $ips = filter_var($host,FILTER_VALIDATE_IP) ? [$host] : ($resolve ? $resolve($host) : (@gethostbynamel($host) ?: []));
  if ( ! $ips ) return [];
  # the filter flags leave out: carrier NAT (also Tailscale), protocol assignments, benchmarking, multicast
  $special = ["100.64.0.0/10","192.0.0.0/24","198.18.0.0/15","224.0.0.0/4"];
  foreach ($ips as $ip) {
    if ( ! filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) ) return [];
    if ( ($long = ip2long($ip)) === false ) continue;
    foreach ($special as $range) {
      [$net,$bits] = explode("/",$range);
      if ( ($long >> (32 - $bits)) === (ip2long($net) >> (32 - $bits)) ) return [];
    }
  }
  return array_values($ips);
}

# One HTTPS GET to a public address: [status, headers (lower case names), body]; status 0 when there was no answer or
# the host is not public. Redirects are not followed, and curl connects to the address that was checked.
function fcpRegistryGet($url,$headers=[]) {
  $u = parse_url($url);
  if ( ! is_array($u) || strtolower($u['scheme'] ?? "") != "https" || empty($u['host']) ) return [0,[],""];
  $ips = fcpPublicIPs($u['host']);
  if ( ! $ips ) return [0,[],""];
  $head = [];
  $ch = curl_init($url);
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_RESOLVE => [trim($u['host'],"[]").":".($u['port'] ?? 443).":".$ips[0]],
    CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 5, CURLOPT_USERAGENT => "fix.common.problems",
    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_HTTPHEADER => $headers,
    CURLOPT_HEADERFUNCTION => function($c,$line) use (&$head) {
      if ( ($p = strpos($line,":")) !== false ) $head[strtolower(trim(substr($line,0,$p)))] = trim(substr($line,$p+1));
      return strlen($line);
    }]);
  $body = curl_exec($ch);
  $code = (int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
  return [$body === false ? 0 : $code, $head, is_string($body) ? substr($body,0,65536) : ""];
}

# $get with a limit on the whole: a host that did not answer once is not asked again, and nothing is asked after $seconds.
function fcpRegistryLimit($get,$seconds) {
  $end = microtime(true) + $seconds;
  $down = [];
  return function($url,$headers=[]) use ($get,$end,&$down) {
    $host = strtolower((string)parse_url($url,PHP_URL_HOST));
    if ( isset($down[$host]) || microtime(true) > $end ) return [0,[],""];
    $answer = $get($url,$headers);
    if ( ! $answer[0] ) $down[$host] = true;
    return $answer;
  };
}

# The state of one image. $get exists for the tests.
function fcpImageState($image,$logins,$get="fcpRegistryGet") {
  $ref = fcpImageRef($image);
  if ( ! $ref ) return "unknown";
  [$host,$api,$path,$tag] = $ref;
  $login = in_array("*",$logins) || in_array($host,$logins);
  # A refusal has to come from the registry (a web filter answers 403 too), and from a public one: another registry that
  # wants a login can simply be a private one, and can answer 404 for what it does not show.
  $refused = function($code,$body) use ($host,$login) {
    if ( $login || ! in_array($host,["docker.io","ghcr.io","lscr.io","quay.io"]) ) return false;
    if ( $code == 404 ) return (bool)preg_match('/"code"\s*:\s*"(MANIFEST_UNKNOWN|NAME_UNKNOWN)"/',$body);
    return ($code == 401 || $code == 403) && preg_match('/"code"\s*:\s*"(DENIED|UNAUTHORIZED)"/',$body);
  };
  $accept = "Accept: application/vnd.oci.image.index.v1+json, application/vnd.docker.distribution.manifest.list.v2+json, application/vnd.docker.distribution.manifest.v2+json, application/vnd.oci.image.manifest.v1+json";
  $url = "https://$api/v2/$path/manifests/$tag";
  [$code,$head,$body] = $get($url,[$accept]);
  if ( $code == 401 && preg_match('/^bearer\s+(.*)$/i',$head['www-authenticate'] ?? "",$m) ) {
    preg_match_all('/(\w+)="([^"]*)"/',$m[1],$kv,PREG_SET_ORDER);
    $p = [];
    foreach ($kv as $x) $p[strtolower($x[1])] = $x[2];
    $realm = $p['realm'] ?? "";
    if ( preg_match('/[\s"\'<>]/',$realm) || ! fcpRealmOK($api,$realm) ) return "unknown";
    $query = http_build_query(array_filter(["service" => $p['service'] ?? "","scope" => "repository:$path:pull"],"strlen"));
    [$tcode,,$tbody] = $get($realm.(strpos($realm,"?") === false ? "?" : "&").$query,[]);
    if ( $tcode == 401 || $tcode == 403 ) return $refused($tcode,$tbody) ? "unavailable" : "unknown";
    $token = @json_decode($tbody,true);
    $token = is_array($token) ? (string)($token['token'] ?? $token['access_token'] ?? "") : "";
    if ( $tcode != 200 || $token === "" || preg_match('/[^\x21-\x7E]/',$token) ) return "unknown";
    [$code,$head,$body] = $get($url,[$accept,"Authorization: Bearer $token"]);
  }
  if ( $code == 200 ) return "ok";
  return $refused($code,$body) ? "unavailable" : "unknown";
}

# States of several images. Only "ok" is kept, for 6 hours in $cacheFile: a warning has to go away as soon as its cause does.
# $get and $now exist for the tests.
function fcpImageStates($images,$cacheFile,$get="fcpRegistryGet",$now=null) {
  $now = $now ?? time();
  $store = array_filter((array)readJsonFile($cacheFile),function($at) use ($now) { return is_int($at) && $at <= $now && $now - $at < 21600; });
  $out = [];
  $logins = fcpRegistryLogins();
  foreach ( array_unique($images) as $image ) {
    $out[$image] = isset($store[$image]) ? "ok" : fcpImageState($image,$logins,$get);
    if ( $out[$image] == "ok" ) $store[$image] = $store[$image] ?? $now;
  }
  writeJsonFile($cacheFile,$store);
  return $out;
}

# A template address, with the branches master and main as one. Other branches can hold another version of the app.
function fcpTemplateURLKey($url) {
  $url = str_replace("/refs/heads/","/",strtolower(trim((string)$url)));
  return preg_replace('~^https?://raw\.github(?:usercontent)?\.com/([^/]+)/([^/]+)/(?:main|master)/~','$1/$2/',$url);
}

# Where Community Applications has the app of this template address now, when that is another image: with the tag that is
# installed, or "" when the feed has no such app, only a deprecated or blacklisted one, or more than one answer.
function fcpMovedImage($apps,$templateURL,$image) {
  $ref = fcpImageRef($image);
  $templateURL = fcpTemplateURLKey($templateURL);
  if ( ! $ref || $templateURL === "" ) return "";
  $found = [];
  foreach ($apps as $app) {
    if ( ! is_array($app) || ! is_string($app['TemplateURL'] ?? null) || ! is_string($app['Repository'] ?? null) ) continue;
    if ( fcpTemplateURLKey($app['TemplateURL']) !== $templateURL ) continue;
    if ( ! empty($app['Deprecated']) || ! empty($app['Blacklist']) ) return "";
    $new = fcpImageRef($app['Repository']);
    if ( ! $new ) return "";
    $found[($new[0] == "docker.io" ? "" : $new[0]."/").preg_replace('~^library/~',"",$new[2])] = [$new[0],$new[2]];
  }
  if ( count($found) != 1 || reset($found) == [$ref[0],$ref[2]] ) return "";
  return key($found).":".$ref[3];
}

?>