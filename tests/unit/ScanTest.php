<?php
# scripts/scan.php as a whole, on a server where nothing is wrong and with one thing wrong at a time
require PLUGIN."/include/helpers.php";
require PLUGIN."/include/tests.php";

$errorsFile = "/tmp/fix.common.problems/errors.json"; $statusFile = "/tmp/fix.common.problems/scanStatus.json";

# Only the checks of this scan's own list run for real; here they are replaced, because they have their own tests
function scan($arguments=[],$checks="",$settings=[]) {
  global $fixPaths;
  if ( $settings !== null ) Server::json($fixPaths['settings'],$settings);
  Server::ini("/usr/local/emhttp/state/var.ini",["NAME"=>"Tower"]);
  Server::command("scripts/plugin version","2026.12.22");
  foreach ( ["errors","warnings","otherWarnings","ignored","allErrors","message","troubleshooting","disableNotifications","previousScan","scanStatus","fixSettings"] as $name ) unset($GLOBALS[$name]);
  $path = PLUGIN."/scripts/scan.php";
  $source = file_get_contents($path);
  $source = preg_replace('/\$tests = array\(.*?\n\t\);/s','$tests = ["scanCheck"];',$source,1,$count);
  same(1,$count,"the list of checks was not found");
  $GLOBALS['scanCheck'] = $checks;
  Server::file("/tmp/scan-under-test.php",$source);
  return runScript("/tmp/scan-under-test.php",$arguments)[1];
}
function scanCheck() { $run = $GLOBALS['scanCheck']; if ( $run ) $run(); }

$feedURL = "https://raw.githubusercontent.com/Squidly271/AppFeed/master/applicationFeed-small.json";
$lastURL = "https://raw.githubusercontent.com/Squidly271/AppFeed/master/applicationFeed-lastUpdated.json";

test("scan: nothing found leaves no result, and a record that it finished",function() use ($errorsFile,$statusFile) {
  Server::file($errorsFile,"old");
  same(0,scan());
  same(false,is_file($errorsFile));
  $status = readJsonFile($statusFile);
  same([time(),time(),""],[$status['started'],$status['finished'],$status['result']]);
  same((string)$status['pid'],file_get_contents("/tmp/fix.common.problems/scanRunning"));
  ok(! ran("scripts/notify"));
});
test("scan: saves what was found, and the record fits the result",function() use ($errorsFile,$statusFile) {
  scan([],function() { addError("E","x"); addWarning("W","x"); addOther("O","x"); });
  $all = readJsonFile($errorsFile);
  same([1,1,1,null],[count($all['errors']),count($all['warnings']),count($all['other']),$all['ignored']]);
  same(md5_file($errorsFile),readJsonFile($statusFile)['result']);
});
test("scan: errors send an alert, warnings a warning",function() {
  scan([],function() { addError("E <b>x</b>","y"); addWarning("W","y"); });
  $sent = array_values(array_filter(Server::$ran,function($c) { return strpos($c,"scripts/notify") !== false; }));
  same(1,count($sent)); contains("-i 'alert'",$sent[0]); contains("* **E x**",$sent[0]); contains("* W",$sent[0]); contains("Tower",$sent[0]);
  Server::$ran = [];
  scan([],function() { addWarning("W","y"); }); ok(ran("-i 'warning'"));
  Server::$ran = [];
  scan([],function() { addOther("O","y"); }); ok(! ran("scripts/notify"),"other comments send nothing");
});
test("scan: errors only, or a scan from the page, sends no warnings",function() {
  scan([],function() { addWarning("W","y"); },["notifications"=>"errors"]); ok(! ran("scripts/notify"));
  scan(["1"],function() { addError("E","y"); }); ok(! ran("scripts/notify"));
});
test("scan: no alert when notifications are disabled",function() { scan([],function() { addError("E","y"); },["notifications"=>"disabled"]); ok(! ran("scripts/notify")); });
test("scan: no warning either when notifications are disabled",function() {
  scan([],function() { addWarning("W","y"); },["notifications"=>"disabled"]);
  ok(! ran("scripts/notify"),"a notification was sent");
});
test("scan: an ignored finding is on the ignored list and sends nothing",function() use ($errorsFile) {
  Server::json("/boot/config/plugins/fix.common.problems/ignoreList.json",["W"=>"true"]);
  scan([],function() { addWarning("W","y"); });
  same(1,count(readJsonFile($errorsFile)['ignored'])); ok(! ran("scripts/notify")); ok(ran("** Ignored"));
});
test("scan: says in the log that ignored ones are left out",function() {
  Server::json("/boot/config/plugins/fix.common.problems/ignoreList.json",["W"=>"true"]);
  scan([],function() { addWarning("W","y"); },["logIgnored"=>"no"]);
  ok(ran("not logged per user settings")); ok(! ran("Warning: W"));
});
test("scan: settings that were never saved get their defaults",function() {
  scan([],"",[]);
  same(["all","true",10,"yes","true"],array_map(function($k) { return $GLOBALS['fixSettings'][$k]; },["notifications","disableSpinUp","hacksPerDay","logIgnored","dockerContainerCheck"]));
});
test("scan: limits that were never saved get their defaults, saved ones stay",function() {
  foreach ( [[[],50,80],[["varLogWarning"=>70,"dockerWarning"=>"95"],70,95],[["varLogWarning"=>0,"dockerWarning"=>"1e1"],50,80]] as [$saved,$varLog,$docker] ) {
    scan([],"",$saved);
    same([$varLog,80,$docker,90,75,90],array_map(function($k) { return $GLOBALS['fixSettings'][$k]; },["varLogWarning","varLogError","dockerWarning","dockerError","rootfsWarning","rootfsError"]));
  }
});
test("scan: a login limit that is empty or no number is 10",function() { foreach ( ["","x",null] as $limit ) { scan([],"",["hacksPerDay"=>$limit]); same(10,$GLOBALS['fixSettings']['hacksPerDay']); } });
test("scan: a login limit of 0 stays 0",function() { scan([],"",["hacksPerDay"=>"0"]); same("0",$GLOBALS['fixSettings']['hacksPerDay']); });
test("scan: the state of the server for the checks",function() {
  Server::ini("/etc/unraid-version",["version"=>"7.1.0"]); Server::folder("/var/lib/docker/tmp"); Server::file("/var/log/plugins/community.applications.plg"); Server::file("/boot/config/plugins/fix.common.problems/developer");
  scan();
  same(["7.1.0",true,true,true,false],[$GLOBALS['unRaidVersion'],$GLOBALS['dockerRunning'],$GLOBALS['communityApplicationsInstalled'],$GLOBALS['developerMode'],$GLOBALS['autoUpdateOverride']]);
});
test("scan: a previous scan that broke off is in the log",function() use ($statusFile) {
  Server::json($statusFile,["pid"=>1,"started"=>5]); scan(); ok(ran("previous scan did not finish"));
  Server::$ran = []; scan(); ok(! ran("previous scan did not finish"));
});
test("scan: only one at a time",function() {
  $lock = fopen("/tmp/fix.common.problems/scanLock","c"); flock($lock,LOCK_EX);
  $ran = false; $check = function() use (&$ran) { $ran = true; };
  same(75,scan(["1"],$check)); same(0,scan([],$check)); same(false,$ran);
  fclose($lock); same(0,scan(["1"],$check)); same(true,$ran);
});
test("scan: the log does not mention ignored ones when there are none, or when they are logged",function() {
  scan([],"",["logIgnored"=>"no"]); ok(! ran("not logged per user settings"));
  Server::json("/boot/config/plugins/fix.common.problems/ignoreList.json",["W"=>"true"]);
  scan([],function() { addWarning("W","y"); },["logIgnored"=>"yes"]); ok(! ran("not logged per user settings"));
});
# checkBonding, checkSameNetwork, jumboFrames and testTLD need $eth0, $eth1, ..., which scan.php makes from network.ini
function networkScan($known,$check) {
  $nics = ["eth0"=>["BONDING"=>"no","PROTOCOL:0"=>"ipv4","IPADDR:0"=>"192.168.1.10","NETMASK:0"=>"255.255.255.0","DNS_SERVER1"=>"192.168.1.1"]];
  Server::ini("/var/local/emhttp/network.ini",$nics);
  Server::ini("/var/local/emhttp/var.ini",["NAME"=>"Tower","LOCAL_TLD"=>"home","USE_SSL"=>"no","mdState"=>"STARTED"]);
  Server::file("/sys/class/net/eth0/operstate","up\n");
  unset($GLOBALS['eth0']);
  if ( $known ) $GLOBALS['eth0'] = $nics['eth0'];
  scan([],$check);
}
test("scan: the checks see the network interfaces",function() {
  forEachCase(["the variables are set","a scan"],function($case) {
    $found = null;
    networkScan($case != "a scan",function() use (&$found) { $found = getNics(); });
    same(["eth0"],$found);
  });
});
test("scan: testTLD checks the DNS entry",function() {
  forEachCase(["the variables are set","a scan"],function($case) {
    networkScan($case != "a scan","testTLD");
    reports("warning: Missing DNS entry for host");
  });
});
test("scan: tells the page how far it is",function() { scan(["1"]); ok(in_array('{"test":"100% scanCheck"}',Server::$fetched,true)); Server::$fetched = []; scan(); ok(! in_array('{"test":"100% scanCheck"}',Server::$fetched,true)); });
test("scan: the feed is downloaded when there is none or a newer one",function() use ($feedURL,$lastURL) {
  Server::$urls[$feedURL] = json_encode(["last_updated_timestamp"=>7,"applist"=>[["Name"=>"new"]]]);
  $name = function() { return readJsonFile("/tmp/fix.common.problems/templates.json")['applist'][0]['Name'] ?? null; };
  scan(); same("new",$name());
  Server::feed([["Name"=>"old"]],["last_updated_timestamp"=>7]);
  Server::$urls[$lastURL] = json_encode(["last_updated_timestamp"=>7]); scan(); same("old",$name(),"the same time");
  Server::$urls[$lastURL] = json_encode(["last_updated_timestamp"=>8]); scan(); same("new",$name(),"a newer one");
});
test("scan: a failed or broken download leaves the last good feed",function() use ($feedURL,$lastURL) {
  Server::$urls[$lastURL] = json_encode(["last_updated_timestamp"=>8]);
  foreach ( [false,"<html>","{\"applist\":[]}"] as $body ) {
    Server::feed([["Name"=>"old"]],["last_updated_timestamp"=>7]); Server::$urls[$feedURL] = $body; scan();
    same("old",readJsonFile("/tmp/fix.common.problems/templates.json")['applist'][0]['Name']); same(false,is_file("/tmp/fix.common.problems/templates.json.new"));
  }
});
test("scan: no PHP warning when the time of the feed cannot be downloaded",function() {
  Server::feed([["Name"=>"old"]],["last_updated_timestamp"=>7]); scan();
});
test("scan: the moderation file is always new",function() {
  $url = $GLOBALS['fixPaths']['moderationURL'];
  Server::moderation(["old"=>1]); Server::$urls[$url] = '{"new":1}'; scan(); same(["new"=>1],readJsonFile("/tmp/fix.common.problems/moderation.json"));
});
test("scan: every check in its list exists, and none is there twice",function() {
  $source = file_get_contents(PLUGIN."/scripts/scan.php");
  ok(preg_match('/\$tests = (array\(.*?\n\t\));/s',$source,$m));
  $checks = eval("return ".$m[1].";");
  ok(count($checks) > 80);
  same([],array_values(array_filter($checks,function($name) { return ! function_exists($name); })));
  same(count($checks),count(array_unique($checks)));
});
