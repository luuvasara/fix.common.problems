<?PHP

###############################################################
#                                                             #
# Fix Common Problems copyright 2015-2026, Andrew Zawadzki    #
#                                                             #
###############################################################

require_once("/usr/local/emhttp/plugins/fix.common.problems/include/paths.php");
require_once("/usr/local/emhttp/plugins/fix.common.problems/include/helpers.php");

exec("mkdir -p /tmp/fix.common.problems");

function displayErrors() {
  global $fixPaths, $fixSettings, $autoUpdateOverride, $developerMode, $communityApplicationsInstalled, $dockerRunning, $ignoreList, $shareList;

  $allErrors = readJsonFile($fixPaths['errors']);
  $ignoreList = readJsonFile($fixPaths['ignoreList']);
    
  $errors = $allErrors['errors'];

  $o =  "<table class='tablesorter'>";
  $o .= "<thead><th width='25%'>Errors Found</th><th width='60%'>Suggested Fix</th><th></th></thead>";    
  if ( ! $errors ) {
    $o .=  "<tr><td><b>No errors found</b>";
  } else {
    foreach ($errors as $error) {
      $o .= "<tr><td>".safeHTML($error['error'],false,false)."</td><td>".safeHTML($error['suggestion'])."</td>";
      $o .= "<td><input type='button' id='".mt_rand()."' value='Ignore Error' onclick='ignoreError(".jsArg(ignoreKey($error['error'])).",&quot;error&quot;,this.id);'></td></tr>";
    }
  }
  $o .= "</table>";
  $o .= "<table class='tablesorter'>";
  $o .= "<thead><th width='25%'>Warnings Found</th><th width='60%'>Suggested Fix</th><th></th></thead>";
  $warnings = $allErrors['warnings'];
  if ( ! $warnings ) {
    $o .= "<tr><td><b>No Warnings found</b>";
  } else {
    foreach ($warnings as $warning) {
      $o .= "<tr><td>".safeHTML($warning['error'],false,false)."</td><td>".safeHTML($warning['suggestion'])."</td>";
      $o .= "<td><input type='button' id='".mt_rand()."' value='Ignore Warning' onclick='ignoreError(".jsArg(ignoreKey($warning['error'])).",&quot;warning&quot;,this.id);'></td></tr>";
    }
  }
  $o .= "</table>";
  $others = $allErrors['other'];
  if ( $others ) {
    $o .= "<table class='tablesorter'>";
    $o .= "<thead><th width='25%'>Other Comments</th><th width='60%'>Comments</th><th></thead>";
    foreach ($others as $other) {
      $o .= "<tr><td>".safeHTML($other['error'],false,false)."</td><td>".safeHTML($other['suggestion'])."</td>";      
      $o .= "<td><input type='button' id='".mt_rand()."' value='Ignore Comment' onclick='ignoreError(".jsArg(ignoreKey($other['error'])).",&quot;other comment&quot;,this.id);'></td></tr>";
    }
    $o .= "</table>";
  }
  $ignored = $allErrors['ignored'];
  if ( $ignored ) {
    $o .= "<table class='tablesorter'>";
    $o .= "<thead><th width='25%'>Ignored Errors & Warnings</th><th width='60%'>Suggested Fix</th><th></th></thead>";
    foreach ($ignored as $ignore) {
      $o .= "<tr><td>".safeHTML($ignore['error'],false,false)."</td><td>".safeHTML($ignore['suggestion'])."</td>";
      $o .= "<td><input type='button' id='".mt_rand()."' value='Monitor Warning / Error' onclick='readdError(".jsArg(ignoreKey($ignore['error'])).",this.id);';></td></tr>";
    }
    $o .= "</table>";
    $o .= "<center>";
    $o .= "<input type='button' value='Monitor All Ignored' onclick='readdAll();'>";
  }
  if ( $ignoreList ) {
    $o .= "<table class='tablesorter'>";
    $o .= "<thead><th width='85%'>All Ignored Errors & Warnings</th><th></th></thead>";
    $ignores = array_keys($ignoreList);
    foreach ($ignores as $ignore) {
      $o .= "<tr><td>".htmlspecialchars($ignore,ENT_QUOTES)."</td><td><input type='button' id='".mt_rand()."' value='Monitor Warning / Error' onclick='readdError(".jsArg($ignore).",this.id);'</td></tr>";
    }
    $o .= "</table>";
  }
	return $o;
}


# What is known about the last scan, from the record scan.php writes when it starts and again as its last step:
#   current    - it finished, and the result on disk is the one it left
#   running    - a scan is running now
#   none       - no scan has left any trace since boot
#   unfinished - everything else
function scanState() {
  global $fixPaths;

  $pid = trim(@file_get_contents($fixPaths['scanRunning']) ?: "");
  if ( ctype_digit($pid) && strpos(@file_get_contents("/proc/$pid/cmdline") ?: "","scan.php") !== false ) {
    return "running";
  }
  # read only now: a scan that ended a moment ago has written its record
  $status = readJsonFile($fixPaths['scanStatus']);
  $result = is_file($fixPaths['errors']) ? md5_file($fixPaths['errors']) : "";

  if ( isset($status['finished'],$status['result']) && is_int($status['pid'] ?? null) && (string)$status['pid'] === $pid && $status['result'] === $result ) {
    return "current";
  }
  if ( ! is_file($fixPaths['scanStatus']) && ! is_file($fixPaths['scanRunning']) && ! is_file($fixPaths['errors']) ) {
    return "none";
  }
  return "unfinished";
}

# The errors and warnings of the last scan, but only when that scan is known to have finished.
# $exitCode is the exit code of a scan that was just run from the page; 75 means it did not start, because another scan is running
function scanResults($exitCode = null) {
  global $fixPaths;

  if ( $exitCode === 75 ) {
    $state = "running";
  } else {
    $state = $exitCode ? "unfinished" : scanState();
  }
  if ( $state == "current" ) {
    $record = @file_get_contents($fixPaths['scanStatus']);
    $o = displayErrors();
    # list it only when the record and the result are still the same after the list was built: another scan may have started meanwhile
    $state = scanState();
    if ( $state == "current" && $record === @file_get_contents($fixPaths['scanStatus']) ) {
      return $o;
    }
    if ( $state != "running" ) {
      $state = "unfinished";
    }
  }
  $status = readJsonFile($fixPaths['scanStatus']);
  $started = "";
  if ( is_int($status['started'] ?? null) && ! isset($status['finished']) ) {
    $started = "  It started on ".htmlspecialchars(date("l F dS g:i A",$status['started'])).".";
  }
  if ( $state == "running" ) {
    $title = "Scan In Progress";
    $text = "<b>A scan is in progress.</b>$started  Press Rescan after it has finished to list what it found.";
  } elseif ( $state == "none" && $exitCode === null ) {
    $title = "No Scan Yet";
    $text = "<b>No scan has run yet since the server started.</b>  Press Rescan to scan now.";
  } else {
    $title = "Scan Not Completed";
    $text = "<b>The last scan did not finish</b>, so no errors or warnings can be listed.$started  /var/log/phplog may show why.  Press Rescan to try again.";
  }
  return "<table class='tablesorter'><thead><th>$title</th></thead><tr><td>$text</td></tr></table>";
}

switch ($_POST['action']) {
  case 'acknowledgeOOM':
    file_put_contents($fixPaths['OOMacknowledge'],"OOM Errors Acknowledged");
    break;
  case 'acknowledgeTrace':
    file_put_contents($fixPaths['Traceacknowledge'],"Call Traces Acknowledged");
    break;
  case 'acknowledgeMCE':
    file_put_contents($fixPaths['MCEacknowledge'],"MCE Acknowledged");
    break;
  case 'scan':
    exec("/usr/local/emhttp/plugins/fix.common.problems/scripts/scan.php 1",$output,$exitCode);
    if ($output) {
			$out = "";
      foreach ($output as $line) {
        $out .= $line."<br>";
      }
    }
		ob_start();  # a PHP warning shown on the page would make the answer below unreadable
		$results['errors'] = scanResults($exitCode);
		ob_end_clean();
		# lets the page tell the answer to its own request from an older message still held in the channel
		$results['id'] = intval($_POST['id'] ?? 0);
		$results = json_encode($results,JSON_UNESCAPED_SLASHES);
		publish("fixscan",$results);
		# also as the answer to the request itself: the channel holds one message, and the progress of another scan can replace it
		echo $results;
    break;
  case 'apply':
    $settings['frequency'] =isset($_POST['frequency']) ? urldecode(($_POST['frequency'])) : "";
    $settings['notifications'] = isset($_POST['notifications']) ? urldecode(($_POST['notifications'])) : "";
    $settings['disableSpinUp'] = isset($_POST['disableSpinUp']) ? urldecode(($_POST['disableSpinUp'])) : "";
    $settings['hacksPerDay'] = isset($_POST['hacksPerDay']) ? urldecode(($_POST['hacksPerDay'])) : "";
    $settings['logIgnored'] = isset($_POST['logIgnored']) ? urldecode(($_POST['logIgnored'])) : "";
    $settings['dockerContainerCheck'] = isset($_POST['dockerContainerCheck']) ? urldecode(($_POST['dockerContainerCheck'])) : "";
    $settings['excludedPerms'] = isset($_POST['excludedPerms']) ? urldecode(($_POST['excludedPerms'])) : "";
    $settings = array_merge($settings,fillLimits($_POST));
    
    writeJsonFile($fixPaths['settings'],$settings);
    exec("/usr/local/emhttp/plugins/fix.common.problems/scripts/applyFrequency.php");
    break;
  case 'ignoreError':
    $ignore = $_POST['error'] ?? "";
    $ignoreList = readJsonFile($fixPaths['ignoreList']);
    $ignoreList[$ignore] = "true";
    writeJsonFile($fixPaths['ignoreList'],$ignoreList);
    break;
  case 'readdError':
    $ignore = $_POST['error'] ?? "";
    $ignoreList = readJsonFile($fixPaths['ignoreList']);
    unset($ignoreList[$ignore]);
    writeJsonFile($fixPaths['ignoreList'],$ignoreList);
    break;
  case 'readdAll':
    @unlink($fixPaths['ignoreList']);
    break;
  
  case 'acknowledgeUncleanReboot':
    @unlink("/tmp/fix.common.problems/resetCheckFlag");
    break;
    
  case 'troubleshoot':
    file_put_contents("/tmp/fix.common.problems/troubleshoot","troubleshooting mode");
    exec("/usr/local/emhttp/plugins/fix.common.problems/scripts/starttail.sh");
    break;
    
  case 'getTimeStamp':
    if ( is_file("/tmp/fix.common.problems/errors.json") && (time() - @filemtime("/tmp/fix.common.problems/errors.json") ) < 3600 && scanState() != "unfinished" ) {
      $errorTimeStamp = date("l F dS  g:i A",filemtime("/tmp/fix.common.problems/errors.json"));
      echo $errorTimeStamp;
    } else {
      @unlink("/tmp/fix.common.problems/errors.json");
      echo "*".date("l F dS  g:i A");
    }
    break;
  case 'displayErrors':
    echo scanResults();
    break;
  
  case 'checkExtendedStatus':
		sleep(1);
    $status = @file_get_contents($fixPaths['extendedStatus']);
    $running = is_file($fixPaths['extendedPID']);
    $o = "";
    if ( $running ) {
      $o .= "Extended Test Running<script>$('#extendedTest').prop('disabled',true);</script>";
      $o .= "<script>$('#extendedLog').prop('disabled',true);</script>";
    } else {
      $o .= "Not Running <script>$('#extendedTest').prop('disabled',false);</script>";
      if ( $status ) {
        $o .= "<script>$('#extendedLog').prop('disabled',false);</script>";
      } else {
        $o .= "<script>$('#extendedLog').prop('disabled',true);</script>";
      }
    }
    echo $o;
    break;
  case 'runExtended':
    exec("/usr/local/emhttp/plugins/fix.common.problems/scripts/startExtended.sh");
}
?>