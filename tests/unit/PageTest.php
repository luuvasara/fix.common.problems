<?php
# The answers of include/fixExec.php to the settings page
function page($action,$post=[]) { unset($GLOBALS["results"],$GLOBALS["out"],$GLOBALS["output"],$GLOBALS["exitCode"]); $_POST = ["action"=>$action] + $post; return runScript("include/fixExec.php")[0]; }
page("");

$tmp = "/tmp/fix.common.problems";
$item = function($title,$text="Do this") { return ["error"=>$title,"suggestion"=>$text]; };

# the record of a scan that finished and left errors.json
function finishedScan($results) {
  global $fixPaths;
  writeJsonFile($fixPaths['errors'],$results + ["errors"=>null,"warnings"=>null,"other"=>null,"ignored"=>null]);
  Server::file($fixPaths['scanRunning'],"4321");
  writeJsonFile($fixPaths['scanStatus'],["pid"=>4321,"started"=>time()-60,"finished"=>time(),"result"=>md5_file($fixPaths['errors'])]);
}
function runningScan() {
  global $fixPaths;
  Server::file($fixPaths['scanRunning'],"4321");
  Server::file("/proc/4321/cmdline","/usr/bin/php\0/usr/local/emhttp/plugins/fix.common.problems/scripts/scan.php\0");
  writeJsonFile($fixPaths['scanStatus'],["pid"=>4321,"started"=>time()]);
}

# ---- scanState ----

test("scanState: none, running, current, unfinished",function() {
  global $fixPaths;
  same("none",scanState());
  runningScan(); same("running",scanState());
  unlink("/proc/4321/cmdline"); same("unfinished",scanState());
  finishedScan(["errors"=>null]); same("current",scanState());
});
test("scanState: another program with the same number is not a scan",function() { runningScan(); Server::file("/proc/4321/cmdline","/bin/bash\0"); same("unfinished",scanState()); });
test("scanState: a result that was changed afterwards does not count",function() { global $fixPaths; finishedScan(["errors"=>null]); Server::file($fixPaths['errors'],"{}"); same("unfinished",scanState()); });
test("scanState: a scan without a result file is current when nothing was found",function() {
  global $fixPaths;
  Server::file($fixPaths['scanRunning'],"4321"); writeJsonFile($fixPaths['scanStatus'],["pid"=>4321,"started"=>1,"finished"=>2,"result"=>""]);
  same("current",scanState());
});

# ---- the lists ----

test("displayErrors: every list with its button",function() use ($item) {
  finishedScan(["errors"=>[$item("E1")],"warnings"=>[$item("W1")],"other"=>[$item("O1")],"ignored"=>[$item("I1")]]);
  Server::json("/boot/config/plugins/fix.common.problems/ignoreList.json",["I1"=>"true"]);
  $html = page("displayErrors");
  foreach ( ["E1"=>"Ignore Error","W1"=>"Ignore Warning","O1"=>"Ignore Comment","I1"=>"Monitor Warning / Error"] as $title => $button ) ok(preg_match("~<tr><td>$title</td>.*?value='$button'~",$html),"$title: $button");
  contains("Monitor All Ignored",$html);
});
test("displayErrors: says so when there is nothing",function() {
  finishedScan(["errors"=>null,"warnings"=>null,"other"=>null,"ignored"=>null]);
  $html = page("displayErrors");
  contains("No errors found",$html); contains("No Warnings found",$html); lacks("Other Comments",$html); lacks("Ignored",$html);
});
test("displayErrors: a finding with HTML in a name is shown as text, and its key is the one that is ignored",function() use ($item) {
  $title = "Share <b><img src=x onerror=alert(1)>'s</b>";
  finishedScan(["errors"=>[$item($title,"See <script>x</script>".addLinkButton("Settings","/Shares/a"))]]);
  $html = page("displayErrors");
  lacks("<img",$html); lacks("<script",$html); contains("&lt;img src=x",$html); contains("value='Settings'",$html);
  ok(preg_match('/ignoreError\((&quot;.*?&quot;),&quot;error&quot;/',$html,$m));
  same(ignoreKey($title),json_decode(html_entity_decode($m[1],ENT_QUOTES)));
});
test("displayErrors: the title of an unfinished, running or missing scan",function() {
  contains("No Scan Yet",page("displayErrors"));
  runningScan(); contains("Scan In Progress",page("displayErrors")); contains("It started on Monday September 21st 2:13 PM",page("displayErrors"));
  unlink("/proc/4321/cmdline"); contains("Scan Not Completed",page("displayErrors"));
});

# ---- the actions ----

test("scan: gives the results with the number of the request, twice",function() use ($item) {
  Server::command("scan.php 1",function() use ($item) { finishedScan(["errors"=>[$item("E1")]]); return [[],0]; });
  $answer = json_decode(page("scan",["id"=>"77"]),true);
  same(77,$answer['id']); contains("E1",$answer['errors']);
  same($answer,json_decode(end(Server::$fetched),true));
});
test("scan: another scan is running, or this one broke off",function() {
  Server::command("scan.php 1",[],75); contains("Scan In Progress",json_decode(page("scan"),true)['errors']);
  Server::command("scan.php 1",["PHP Fatal error"],255); contains("Scan Not Completed",json_decode(page("scan"),true)['errors']);
});
test("scan: old results are not listed when the scan broke off",function() use ($item) {
  finishedScan(["errors"=>[$item("OLD")]]);
  Server::command("scan.php 1",[],137);
  lacks("OLD",json_decode(page("scan"),true)['errors']);
});
test("apply: saves the settings and applies the schedule",function() {
  $sent = ["frequency"=>"daily","notifications"=>"errors","disableSpinUp"=>"false","hacksPerDay"=>"5","logIgnored"=>"no","dockerContainerCheck"=>"false","excludedPerms"=>"a%20b,c"];
  page("apply",$sent);
  same(["excludedPerms"=>"a b,c"] + $sent + fillLimits([]),array_merge(["excludedPerms"=>""],readJsonFile("/boot/config/plugins/fix.common.problems/settings.json")));
  ok(ran("scripts/applyFrequency.php"));
});
test("apply: saves the limits of the file systems that fill up, and the default for one that is no percentage",function() {
  $sent = ["varLogWarning"=>"60","varLogError"=>"","dockerWarning"=>"96","dockerError"=>"98","rootfsWarning"=>"x","rootfsError"=>"101"];
  page("apply",$sent);
  same(["varLogWarning"=>60,"varLogError"=>80,"dockerWarning"=>96,"dockerError"=>98,"rootfsWarning"=>75,"rootfsError"=>90],array_intersect_key(readJsonFile("/boot/config/plugins/fix.common.problems/settings.json"),$sent));
});
test("ignoreError and readdError: add and remove one, readdAll removes all",function() {
  $file = "/boot/config/plugins/fix.common.problems/ignoreList.json";
  page("ignoreError",["error"=>"Share a's"]); page("ignoreError",["error"=>"b"]);
  same(["Share a's"=>"true","b"=>"true"],readJsonFile($file));
  page("readdError",["error"=>"Share a's"]); same(["b"=>"true"],readJsonFile($file));
  page("readdAll"); same(false,is_file($file)); page("readdAll");
});
test("the acknowledge buttons leave or remove their flag",function() use ($tmp) {
  foreach ( ["acknowledgeOOM"=>"OOMFlag","acknowledgeTrace"=>"CallTraceFlag","acknowledgeMCE"=>"mceFlag"] as $action => $flag ) { page($action); ok(is_file("$tmp/$flag"),$flag); }
  Server::file("$tmp/resetCheckFlag"); page("acknowledgeUncleanReboot"); same(false,is_file("$tmp/resetCheckFlag"));
});
test("getTimeStamp: a * asks for a new scan",function() use ($tmp) {
  same("*Monday September 21st  2:13 PM",page("getTimeStamp"));
  finishedScan(["errors"=>null]); touch("$tmp/errors.json",time()-3599); clearstatcache();
  same("Monday September 21st  1:13 PM",page("getTimeStamp"));
  touch("$tmp/errors.json",time()-3600); clearstatcache();
  same("*",page("getTimeStamp")[0]); same(false,is_file("$tmp/errors.json"));
});
test("checkExtendedStatus: whether the test runs and there is something to see",function() use ($tmp) {
  contains("Not Running",page("checkExtendedStatus")); contains("$('#extendedLog').prop('disabled',true)",page("checkExtendedStatus"));
  Server::file("$tmp/extendedStatus","x"); contains("$('#extendedLog').prop('disabled',false)",page("checkExtendedStatus"));
  Server::file("$tmp/extendedPID","1"); contains("Extended Test Running",page("checkExtendedStatus"));
});
test("runExtended and troubleshoot: start their script",function() use ($tmp) {
  page("runExtended"); ok(ran("scripts/startExtended.sh"));
  page("troubleshoot"); ok(ran("scripts/starttail.sh")); ok(is_file("$tmp/troubleshoot"));
});
test("every action does only its own part",function() {
  $files = function() { $all = []; foreach ( ["/tmp/fix.common.problems","/boot/config/plugins/fix.common.problems"] as $f ) foreach ( dirContents($f) as $n ) $all[] = $n; sort($all); return $all; };
  foreach ( ["acknowledgeOOM"=>[["OOMFlag"],[],""],"acknowledgeTrace"=>[["CallTraceFlag"],[],""],"acknowledgeMCE"=>[["mceFlag"],[],""],"ignoreError"=>[["ignoreList.json"],[],""],"readdError"=>[["ignoreList.json"],[],""],
    "acknowledgeUncleanReboot"=>[[],[],""],"readdAll"=>[[],[],""],"apply"=>[["settings.json"],["applyFrequency.php"],""],"troubleshoot"=>[["troubleshoot"],["starttail.sh"],""],"runExtended"=>[[],["startExtended.sh"],""],"displayErrors"=>[[],[],"<table"],"checkExtendedStatus"=>[[],[],"Not Running"]] as $action => [$left,$commands,$text] ) {
    Server::reset();
    $html = page($action,["error"=>"x"]);
    same($left,$files(),$action);
    same($commands,array_values(array_map("basename",array_filter(Server::$ran,function($c) { return strpos($c,"mkdir") !== 0; }))),$action);
    same($text,substr($html,0,strlen($text)),$action); if ( $text === "" ) same("",$html,$action);
  }
});
test("displayErrors: not when another scan starts while the list is made",function() use ($item) {
  finishedScan(["errors"=>[$item("E1")]]);
  Server::command("scan.php 1",function() { runningScan(); return [[],0]; });
  $html = json_decode(page("scan"),true)['errors']; lacks("E1",$html); contains("Scan In Progress",$html);
});
