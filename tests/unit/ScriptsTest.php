<?php
# The other scripts of the plugin: the page that corrects a template, the schedule, Docker Safe New Perms and the extended test
Server::file("/usr/local/emhttp/webGui/include/Markdown.php","<?php\n");
function Markdown($text) { return "<md>$text</md>"; }
require PLUGIN."/include/helpers.php";

# ---- applyFix.php ----

function applyFix($get) { $GLOBALS['docroot'] = "/usr/local/emhttp"; Server::file("/usr/local/emhttp/webGui/include/Markdown.php","<?php\n"); $_GET = $get; return runScript("scripts/applyFix.php")[0]; }
$template = "/boot/config/plugins/dockerMan/templates-user/my-a.xml";

test("applyFix: replaces the address and nothing else",function() use ($template) {
  Server::file($template,"<Container><Name>a &amp; b</Name><TemplateURL>https://old</TemplateURL><Config Name=\"P\">8080</Config></Container>");
  contains("Fix applied successfully",applyFix(["cmd"=>"templateURL","template"=>$template,"url"=>"https://a.b/new one.xml"]));
  $xml = simplexml_load_file($template);
  same(["a & b","https://a.b/new%20one.xml","8080"],[(string)$xml->Name,(string)$xml->TemplateURL,(string)$xml->Config]);
});
knownBug("applyFix: an address with & is saved as it is",'a=1&amp;b=2',function() use ($template) {   # xml_encode() and SimpleXML both encode it: &amp;amp;
  Server::file($template,"<Container><TemplateURL>https://old</TemplateURL></Container>");
  applyFix(["cmd"=>"templateURL","template"=>$template,"url"=>"https://a.b/x?a=1&b=2"]);
  same("https://a.b/x?a=1&b=2",(string)simplexml_load_file($template)->TemplateURL);
});
test("applyFix: says what is missing, and shows input as text",function() use ($template) {
  foreach ( [["Missing template.",["cmd"=>"templateURL","template"=>"","url"=>"x"]],["Missing template URL.",["cmd"=>"templateURL","template"=>$template,"url"=>""]],
    ["Template not found: /boot/&lt;b&gt;",["cmd"=>"templateURL","template"=>"/boot/<b>","url"=>"x"]],["Invalid fix command: &lt;b&gt;",["cmd"=>"<b>"]]] as [$text,$get] ) {
    $html = applyFix($get); contains($text,$html); lacks("Fix applied",$html);
  }
});

# ---- applyFrequency.php ----

test("applyFrequency: one schedule at a time",function() {
  Server::file("/etc/cron.daily/fix.common.problems.sh"); Server::file("/etc/cron.weekly/fix.common.problems.sh");
  Server::json("/boot/config/plugins/fix.common.problems/settings.json",["frequency"=>"weekly"]);
  runScript("scripts/applyFrequency.php");
  same([false,false],[is_file("/etc/cron.daily/fix.common.problems.sh"),is_file("/etc/cron.weekly/fix.common.problems.sh")]);
  ok(ran("scripts/fix.common.problems.sh /etc/cron.weekly/fix.common.problems.sh"));
});
test("applyFrequency: disabled or never set removes it",function() {
  foreach ( [["frequency"=>"disabled"],[]] as $settings ) {
    Server::file("/etc/cron.hourly/fix.common.problems.sh"); Server::json("/boot/config/plugins/fix.common.problems/settings.json",$settings);
    runScript("scripts/applyFrequency.php"); same(false,is_file("/etc/cron.hourly/fix.common.problems.sh"));
  }
  same([],Server::$ran);
});

# ---- newperms.php and the page of it ----

function permissionShares($settings) {
  Server::disks(["disk1"=>[],"cache"=>["type"=>"Cache"],"disk2"=>[]]);
  foreach ( ["disk1/media","disk1/appdata","disk1/keep","cache/media","cache/a <b>"] as $folder ) Server::folder("/mnt/$folder");
  Server::ini("/boot/config/docker.cfg",["DOCKER_APP_CONFIG_PATH"=>"/mnt/user/appdata/"]);
  Server::json("/boot/config/plugins/fix.common.problems/settings.json",$settings);
}
test("newperms: every folder except the excluded shares",function() {
  permissionShares(["excludedPerms"=>"keep,other"]);
  [$text] = runScript("scripts/newperms.php");
  $done = array_values(array_filter(Server::$ran,function($c) { return strpos($c,"webGui/scripts/newperms") !== false; }));
  same(["'/mnt/disk1/media'","'/mnt/cache/a <b>'","'/mnt/cache/media'"],array_map(function($c) { return explode("newperms ",$c)[1]; },$done));
  contains("a &lt;b>",$text); lacks("<b>",$text); contains("Finished!",$text);
});
knownBug("newperms: leaves files next to the shares alone",'file.txt was changed',function() {   # is_file() gets the path with quotes around it, so it never is one
  permissionShares(["excludedPerms"=>""]); Server::file("/mnt/disk1/file.txt","x");
  runScript("scripts/newperms.php"); ok(! ran("file.txt"),"file.txt was changed");
});
test("newpermissions: lists what is excluded and why",function() {
  permissionShares(["excludedPerms"=>"keep,<i>x</i>"]); $_POST = ["action"=>"showExcluded"];
  [$html] = runScript("include/newpermissions.php");
  contains("appdata&nbsp;",$html); contains("Default Appdata Storage Location",$html); contains("<b>keep&nbsp;",$html); contains("&lt;i&gt;x",$html);
});
test("newpermissions: says so when nothing is",function() {
  Server::ini("/boot/config/docker.cfg",["DOCKER_APP_CONFIG_PATH"=>""]); Server::json("/boot/config/plugins/fix.common.problems/settings.json",["excludedPerms"=>""]);
  $_POST = ["action"=>"showExcluded"]; contains("No shares will be excluded",runScript("include/newpermissions.php")[0]);
});

# ---- extendedTest.php ----

# This script reads keys of its lists without checking them, which only gives lines in the PHP log.  They are left out here
function extendedTest($settings=["excludedPerms"=>""]) {
  foreach ( ["errors","totalDir","totalFile","excludedDirectory","disks"] as $name ) unset($GLOBALS[$name]);
  if ( ! is_file("/boot/config/docker.cfg") ) Server::ini("/boot/config/docker.cfg",["DOCKER_APP_CONFIG_PATH"=>"","DOCKER_IMAGE_FILE"=>"/mnt/user/system/docker.img"]);
  if ( ! is_file("/var/local/emhttp/disks.ini") ) Server::disks(["disk1"=>[],"disk2"=>[]]);
  Server::json("/boot/config/plugins/fix.common.problems/settings.json",$settings);
  runScript("scripts/extendedTest.php");
  Server::$phpErrors = array_filter(Server::$phpErrors,function($text) { return ! preg_match('/^(Undefined (array key|variable|global variable)|Trying to access array offset)/',$text); });
  return str_replace(["&nbsp;","<br>"],[" ","\n"],(string)@file_get_contents("/tmp/fix.common.problems/extendedLog"));
}
function shareFile($path,$mode=0666) { Server::file("/mnt/user/$path","x"); chmod("/mnt/user/$path",$mode); for ( $f = dirname("/mnt/user/$path"); $f != "/mnt/user"; $f = dirname($f) ) chmod($f,0777); }

test("extendedTest: nothing wrong",function() {
  shareFile("media/a/film.mkv");
  $log = extendedTest(); contains("No problems found",$log); ok(ran("No faults found")); same(false,is_file("/tmp/fix.common.problems/extendedPID"));
});
test("extendedTest: permissions that keep users out",function() {
  shareFile("media/open.txt",0666); shareFile("media/closed.txt",0600);
  $log = extendedTest(); contains("/mnt/user/media/closed.txt  nobody/users (99/100)  0600",$log); lacks("open.txt",$log); contains("Files Scanned: 2",$log); ok(ran("Errors Found"));
});
test("extendedTest: names that differ only in case",function() {
  Server::folder("/mnt/user/media/x"); 
  if ( is_dir("/mnt/user/media/X") ) skip("needs a file system that tells x and X apart");
  Server::folder("/mnt/user/media/X"); foreach ( ["media","media/x","media/X"] as $f ) chmod("/mnt/user/$f",0777);
  contains("only differing by the 'case'",extendedTest());
});
test("extendedTest: one file on two disks",function() {
  shareFile("media/a.txt"); Server::file("/mnt/disk1/media/a.txt"); shareFile("media/b.txt"); Server::file("/mnt/disk1/media/b.txt"); Server::file("/mnt/disk2/media/b.txt");
  $log = extendedTest(); contains("/mnt/user/media/b.txt   disk1 disk2",$log); lacks("a.txt",$log);
});
test("extendedTest: characters and spaces that Windows does not allow",function() {
  shareFile("media/a:b.txt"); shareFile("media/end. "); shareFile("media/dot."); shareFile("media/good.txt");
  $log = extendedTest(); contains("illegal characters",$log); contains("a:b.txt",$log); contains("dot.",$log); contains("whitespace",$log); lacks("good.txt",$log);
});
test("extendedTest: excluded shares are not looked at",function() {
  shareFile("keep/bad:name",0600); shareFile("media/ok.txt");
  $log = extendedTest(["excludedPerms"=>"keep"]); contains("/mnt/user/keep",$log); lacks("bad:name",$log); contains("No problems found",$log);
});
test("extendedTest: a name with HTML in it is text in the log",function() {
  shareFile("media/a<img src=x>.txt");
  extendedTest(); $log = file_get_contents("/tmp/fix.common.problems/extendedLog"); lacks("<img",$log); contains("&lt;img&nbsp;src=x&gt;",$log);
});
test("extendedTest: needs user shares",function() { rmdir("/mnt/user"); contains("User shares must be enabled",extendedTest()); });
test("illegalCharacter: each character that Windows does not allow",function() {
  if ( ! function_exists("illegalCharacter") ) extendedTest();
  Server::$phpErrors = [];
  foreach ( ["a\\b","a/b","a:b","a*b","a?b","a\"b","a<b","a>b","a|b"," ","a."] as $name ) same(true,illegalCharacter($name),$name);
  foreach ( ["a",".a","a b","a'b","é&;"] as $name ) same(false,illegalCharacter($name),$name);
});
knownBug("illegalCharacter: also as the first character",'got      false',function() {   # strpos() gives 0 there, and 0 != false is not true
  if ( ! function_exists("illegalCharacter") ) extendedTest();
  Server::$phpErrors = [];
  same(true,illegalCharacter("?a"));
});
test("showExtendedLog: the log cannot run anything",function() {
  Server::file("/tmp/fix.common.problems/extendedLog","<tt>x</tt>");
  [$text] = runScript("scripts/showExtendedLog.php");
  same("<tt>x</tt>",$text); same(["Content-Security-Policy: sandbox; default-src 'none'"],Server::$headers);
});
test("extendedTest: the group and everyone each need access",function() {
  shareFile("media/group.txt",0606); shareFile("media/everyone.txt",0660);
  $log = extendedTest(); contains("group.txt  nobody/users (99/100)  0606",$log); contains("everyone.txt  nobody/users (99/100)  0660",$log);
});
test("applyFix: an unknown command changes nothing",function() use ($template) {
  Server::file($template,"<Container><TemplateURL>https://old</TemplateURL></Container>");
  applyFix(["cmd"=>"other","template"=>$template,"url"=>"https://new"]); contains("https://old",file_get_contents($template));
  lacks("Invalid fix command",applyFix(["cmd"=>"templateURL","template"=>$template,"url"=>"https://new"]));
});
test("newperms: a disk that is not mounted is left out",function() {
  permissionShares(["excludedPerms"=>""]);
  runScript("scripts/newperms.php"); ok(! ran("/mnt/disk2")); same([],Server::$phpErrors);
});
