<?php
require PLUGIN."/include/helpers.php";

# ---- files ----

test("my_parse_ini_file: leaves out lines that start with #",function() {
  Server::file("/boot/x.cfg","# it's a comment (with signs)\nA=\"1\"\n#B=\"2\"\nC=\"3 # 4\"\n");
  same(["A"=>"1","C"=>"3 # 4"],my_parse_ini_file("/boot/x.cfg"));
});
test("my_parse_ini_file: sections, a missing file and no file name",function() {
  Server::ini("/boot/x.ini",["disk1"=>["name"=>"disk1"]]);
  same(["disk1"=>["name"=>"disk1"]],my_parse_ini_file("/boot/x.ini",true));
  same([],my_parse_ini_file("/boot/none"));
  same(false,my_parse_ini_file(""));
});
test("my_parse_ini_string: leaves out comments",function() { same(["A"=>"1"],my_parse_ini_string("# (x\nA=1\n")); });

test("readJsonFile: gives an array for a missing, empty or broken file",function() {
  same([],readJsonFile("/boot/none"));
  foreach ( ["","{\"a\":","null","0"] as $text ) { Server::file("/boot/x.json",$text); same([],readJsonFile("/boot/x.json"),$text); }
});
test("writeJsonFile: what is written can be read again and no temporary file is left",function() {
  $data = ["Share <b>a</b>"=>"true","path"=>"/mnt/user/é"];
  writeJsonFile("/boot/x.json",$data);
  same($data,readJsonFile("/boot/x.json"));
  same(false,is_file("/boot/x.json~"));
  contains("/mnt/user/",file_get_contents("/boot/x.json"));
});
test("writeJsonFile: bytes that are not UTF-8 do not empty the file",function() {
  writeJsonFile("/boot/x.json",["a"=>"b\xff","c"=>"d"]);
  same("d",readJsonFile("/boot/x.json")['c'] ?? null);
});
test("dirContents: lists a folder, also one that does not exist",function() {
  Server::file("/boot/a/one"); Server::file("/boot/a/two");
  same(["one","two"],array_values(dirContents("/boot/a")));
  same([],dirContents("/boot/none"));
});
test("randomFile: a new name in the folder",function() {
  ok(preg_match('~^/tmp/\d+\.tmp$~',randomFile("/tmp")));
});

# ---- text ----

test("startsWith: ignores upper and lower case, and only looks at the start",function() {
  same(true,startsWith("/mnt/user/appdata","/MNT/user"));
  same(false,startsWith("x/mnt/user","/mnt/user"));
  same(false,startsWith("/mnt","/mnt/user"));
  same(true,startsWith("abc",""));
});
test("ignoreKey: the text without tags, with entities as characters",function() {
  same("Share a & 'b' is \"c\"",ignoreKey("<font color='#f17272'>Share <b>a &amp; &#39;b&#39;</b> is &quot;c&quot;</font>"));
  same("a\u{FFFD}b",ignoreKey("a\xffb"));
});
test("jsArg: gives back the same text in JavaScript and cannot leave the attribute",function() {
  foreach ( ["plain","it's","a\"b","<b>&amp;</b>","\\n","</script>","é"] as $text ) {
    $attribute = jsArg($text);
    ok(! preg_match('/[\'"<>]/',$attribute),$attribute);
    same($text,json_decode(html_entity_decode($attribute,ENT_QUOTES)));
  }
});

$lists = ["addError"=>"error","addWarning"=>"warning","addOther"=>"other"];
foreach ( $lists as $add => $kind ) {
  test("$add: goes on its own list and in the log",function() use ($add,$kind) {
    $add("Share <b>a</b> isn't <em>right</em>","Fix it","https://example.com/help");
    reports("$kind: Share a isn't right");
    same("Fix it&nbsp;&nbsp;<a href='https://example.com/help' target='_blank'>More Information</a>",suggestion("Share a"));
    ok(ran("Share a isn"),"not logged");
    ok(! ran("** Ignored"));
  });
  test("$add: no link without an address",function() use ($add) { $add("x","Fix it"); same("Fix it",suggestion("x")); });
  test("$add: an ignored one goes on the ignored list only",function() use ($add) {
    $GLOBALS['ignoreList'] = ["Share a isn't right"=>"true"];
    $add("Share <b>a</b> isn't right","Fix it");
    reports("ignored: Share a isn't right");
    ok(ran("** Ignored"));
  });
  test("$add: an ignored one is not logged when that is switched off",function() use ($add) {
    $GLOBALS['ignoreList'] = ["Share a"=>"true"];
    $GLOBALS['fixSettings']['logIgnored'] = "no";
    $add("Share <b>a</b>","Fix it");
    reports("ignored: Share a");
    same([],Server::$ran);
  });
}

test("addLinkButton: the address and the name are escaped",function() {
  $button = addLinkButton("a'b <c>","/Shares/Share?name=a'b");
  contains("value='a&#039;b &lt;c&gt;'",$button);
  same(2,substr_count($button,"<")+substr_count($button,">"));
  ok(preg_match('/onclick=\'window\.location\.href=([^\']*)\'/',$button,$m));
  same("/FixProblems//Shares/Share?name=a'b",json_decode(html_entity_decode($m[1],ENT_QUOTES)));
});
test("fillLimits: whole numbers from 1 to 100, the default for anything else",function() {
  foreach ( [[1,1],["1",1],["95",95],[100,100],["",80],[null,80],["0",80],[-5,80],[101,80],["95.5",80],["95%",80],[[95],80],["<b>",80]] as [$saved,$limit] ) {
    same($limit,fillLimits(["dockerWarning"=>$saved])['dockerWarning'],json_encode($saved));
  }
  same(["varLogWarning"=>50,"varLogError"=>80,"dockerWarning"=>80,"dockerError"=>90,"rootfsWarning"=>75,"rootfsError"=>90],fillLimits(["other"=>5]));
});
test("applyFixButton: the template and the address arrive as they are",function() {
  $button = applyFixButton("/boot/my-a'b&c.xml","https://example.com/a b.xml?x=1&y=2");
  ok(preg_match('/openBox\((&quot;.*?&quot;),/',$button,$m));
  parse_str(parse_url(json_decode(html_entity_decode($m[1],ENT_QUOTES)),PHP_URL_QUERY),$query);
  same(["cmd"=>"templateURL","template"=>"/boot/my-a'b&c.xml","url"=>"https://example.com/a b.xml?x=1&y=2"],$query);
});

# ---- safeHTML ----

test("safeHTML: keeps the tags and buttons that the plugin writes",function() {
  foreach ( ["<b>a</b>","<i>a</i>","<em>a</em>","<strong>a</strong>","<h2>a</h2>","a<br>b","<font color='#f17272'>a</font>","<font color='red'>a</font>","<font size='3'>a</font>",
    "<a href='https://example.com/a?b=1' target='_blank'>a</a>",addLinkButton("a'b","/Docker"),addLinkButton("ünï","/Shares/Share?name=ü ö"),applyFixButton("/boot/x.xml","https://example.com/a b"),
    "<input type='button' id='12' value='Acknowledge Error' onclick='acknowledgeOOM(this.id);'>"] as $html ) same($html,safeHTML($html));
});
test("safeHTML: a font tag in a title, where ' has become &#39;",function() {
  same("<font size='3'>a</font>",safeHTML("<font size=&#39;3&#39;>a</font>",false,false));
  foreach ( ["<font size=&#39;3'>","<font size=&#39;3&#39; onclick=&#39;x&#39;>","<img src=&#39;x&#39;>"] as $html ) lacks("<",safeHTML($html));
});
test("safeHTML: shows every other tag as text",function() {
  foreach ( ["<img src=x onerror=alert(1)>","<script>","<b onclick='x'>","<a href='javascript:x'>","<a href='https://a' onclick='x'>","<input type='button' value='x' onclick='alert(1)'>",
    "<font color='red' onclick='x'>","<iframe>","a < b","<","<!-- x -->"] as $html ) {
    lacks("<",safeHTML($html));
    contains("&lt;",safeHTML($html));
  }
});
test("safeHTML: a tag inside a tag does not get through",function() { lacks("<img",safeHTML("<<b>img src=x>")); lacks("<img",safeHTML("<b<img src=x>>")); });
test("safeHTML: links and buttons can be switched off",function() {
  lacks("<a",safeHTML("<a href='https://example.com' target='_blank'>a</a>",false));
  lacks("<input",safeHTML(addLinkButton("a","/b"),true,false));
  same("<b>a</b>",safeHTML("<b>a</b>",false,false));
});
test("safeHTML: links always open a new tab and an empty one goes nowhere",function() {
  same("<a href='https://a.b/c' target='_blank'>x</a>",safeHTML('<a href="https://a.b/c">x</a>'));
  same("<a>x</a>",safeHTML("<a href='' target='_blank'>x</a>"));
});
test("feedHTML: links stay, buttons do not",function() {
  $text = feedHTML("<a href='https://a.b'>x</a>".addLinkButton("a","/b"));
  contains("<a href='https://a.b' target='_blank'>",$text);
  lacks("<input",$text);
  same("",feedHTML(["a"]));
});
test("textHTML: nothing stays a tag",function() {
  same("&lt;b&gt;a&lt;/b&gt; &amp; &#039;b&#039;",textHTML("<b>a</b> & 'b'"));
  same("",textHTML(["a"]));
  same("",textHTML(null));
});

# ---- versions, plugins, log ----

test("unRaidVersion: from /etc/unraid-version",function() { Server::file("/etc/unraid-version","version=\"7.1.4\"\n"); same("7.1.4",unRaidVersion()); });
test("versionCheck: the limits themselves are allowed",function() {
  foreach ( [["7.2.0","",true],["7.2.1","",false],["7.1.0","",true],["","7.2.0",true],["","7.1.9",false],["","7.3.0",true],["7.0.0","7.1.0",false],[" 7.2.0 ","",true],["7.2.0-rc.1","",true]] as [$min,$max,$result] ) {
    same($result,versionCheck(["MinVer"=>$min,"MaxVer"=>$max]),"$min - $max");
  }
  same(true,versionCheck([]));
  same(true,versionCheck(["MinVer"=>[],"MaxVer"=>null]));
});
test("checkPluginUpdate: a newer version is an update",function() {
  Server::plugin("a.plg",["version"=>"2026.01.01"]);
  same(false,checkPluginUpdate("/boot/config/plugins/a.plg"),"nothing was checked");
  foreach ( ["2026.01.02"=>true,"2026.01.01a"=>true,"2026.01.01"=>false,"2025.12.31"=>false] as $version => $update ) {
    Server::plugin("a.plg",["version"=>$version],"/tmp/plugins");
    same($update,checkPluginUpdate("a.plg"),$version);
  }
});
test("checkPluginUpdate: not when this Unraid version is too old for it",function() {
  Server::plugin("a.plg",["version"=>"2026.01.01"]);
  foreach ( ["min"=>"7.3.0","unRAID"=>"7.3.0"] as $key => $version ) { Server::plugin("a.plg",["version"=>"2026.02.01",$key=>$version],"/tmp/plugins"); same(false,checkPluginUpdate("a.plg"),$key); }
  foreach ( ["min"=>"7.2.0","unRAID"=>"7.2.0"] as $key => $version ) { Server::plugin("a.plg",["version"=>"2026.02.01",$key=>$version],"/tmp/plugins"); same(true,checkPluginUpdate("a.plg"),$key); }
});
test("logger: the text is one argument",function() {
  logger("it's; rm -rf / &amp; &#39;x&#39;",true);
  same(["logger -- ".escapeshellarg("it's; rm -rf / & 'x' ** Ignored")],Server::$ran);
});
test("notify: every part is one argument",function() {
  notify("a'b","s","d","m; x","alert");
  contains(" -e ".escapeshellarg("a'b")." -s 's' -d 'd' -m 'm; x' -i 'alert' ",Server::$ran[0]);
});

# ---- downloads ----

test("download_url: gives the text and saves it",function() {
  Server::$urls["https://a.b/c"] = "text";
  same("text",download_url("https://a.b/c","/tmp/x"));
  same("text",file_get_contents("/tmp/x"));
  same(["https://a.b/c"],Server::$fetched);
});
test("download_url: tries twice, then gives false",function() {
  same(false,download_url("https://a.b/c"));
  same(2,count(Server::$fetched));
});
test("download_url: the proxy of Community Applications is used",function() {
  Server::ini("/boot/config/plugins/community.applications/proxy.cfg",["port"=>"8080","tunnel"=>"1","proxy"=>"10.0.0.1"]);
  $used = null;
  Server::$urls["https://a.b/c"] = function($curl) use (&$used) { $used = $curl->options; return "text"; };
  same("text",download_url("https://a.b/c"));
  same(["10.0.0.1",8080,1],[$used[CURLOPT_PROXY] ?? null,$used[CURLOPT_PROXYPORT] ?? null,$used[CURLOPT_HTTPPROXYTUNNEL] ?? null]);
});
test("fullApplicationFeed: downloaded once, and again when the small feed is newer",function() {
  global $fixPaths;
  $url = $fixPaths['application-feed-full'];
  Server::feed([["Name"=>"a"]],["last_updated_timestamp"=>5]);
  Server::$urls[$url] = json_encode(["last_updated_timestamp"=>5,"applist"=>[["Name"=>"full"]]]);
  same("full",fullApplicationFeed()['applist'][0]['Name']);
  same("full",fullApplicationFeed()['applist'][0]['Name']);
  same([$url],Server::$fetched);
  Server::feed([["Name"=>"a"]],["last_updated_timestamp"=>6]);
  fullApplicationFeed();
  same(2,count(Server::$fetched));
});
test("fullApplicationFeed: a failed download leaves the old file",function() {
  global $fixPaths;
  Server::feed([],["last_updated_timestamp"=>6]);
  Server::json($fixPaths['templatesFull'],["last_updated_timestamp"=>5,"applist"=>[["Name"=>"old"]]]);
  ok(empty(fullApplicationFeed()['applist']));
  same("old",readJsonFile($fixPaths['templatesFull'])['applist'][0]['Name']);
  same(false,is_file($fixPaths['templatesFull'].".new"));
});
test("getRedirectedURL: the last address",function() {
  Server::$urls["https://a.b/old"] = [200,["location"=>"https://a.b/new"],"x"];
  same("https://a.b/new",getRedirectedURL("https://a.b/old"));
});
test("resolveCAProxyURL: the address behind the CDN of Community Applications",function() {
  same("https://raw.example.com/a.plg",resolveCAProxyURL("https://ca.example.com/cdn/https://raw.example.com/a.plg"));
  foreach ( ["https://a.b/c.plg","https://a.b/x/cdn/https://c.d","",null,false] as $url ) same($url,resolveCAProxyURL($url));
});
test("publish: to the channel of the page",function() {
  publish("fixscan","{}");
  same(["http://localhost/pub/fixscan?buffer_length=1","{}"],Server::$fetched);
});
test("publish: as text while diagnostics are made",function() {
  $GLOBALS['fromDiagnostics'] = true;
  publish("fixscan",json_encode(["test"=>"5% x"]));
  same(["http://localhost/pub/diagnostics?buffer_length=1","Fix Common Problems Scan: 5% x"],Server::$fetched);
});
test("ipaddr: the address of the protocol in use",function() {
  $GLOBALS['eth0'] = ["PROTOCOL:0"=>"ipv4","IPADDR:0"=>"10.0.0.2","IPADDR6:0"=>"fd00::2"];
  same("10.0.0.2",ipaddr());
  $GLOBALS['eth0']['PROTOCOL:0'] = "ipv6"; same("fd00::2",ipaddr());
  $GLOBALS['eth0']['PROTOCOL:0'] = "ipv4+ipv6"; same(["10.0.0.2","fd00::2"],ipaddr());
});

# ---- templates and appdata ----

test("readXmlFile: a docker template",function() {
  Server::file("/boot/t.xml","<Container><Name>Plex</Name><Repository>plexinc/pms-docker:latest</Repository><WebUI>http://[IP]:[PORT:32400]</WebUI><Support>https://a.b</Support><Icon>https://a.b/i.png</Icon>".
    "<Overview>Text</Overview><MinVer>7.0.0</MinVer><Network>host</Network><TailscaleEnabled>true</TailscaleEnabled></Container>");
  $o = readXmlFile("/boot/t.xml");
  foreach ( ["Name"=>"Plex","Repository"=>"plexinc/pms-docker:latest","Author"=>"plexinc","WebUI"=>"http://[IP]:[PORT:32400]","Support"=>"https://a.b","MinVer"=>"7.0.0","MaxVer"=>null,"Network"=>"host","TailscaleEnabled"=>"true","Description"=>"Text"] as $key => $value ) same($value,$o[$key],$key);
});
test("readXmlFile: false for a missing file",function() { same(false,readXmlFile("/boot/none.xml")); });
test("readXmlFile: a template without WebUI, Support and Icon gives no PHP warnings",function() {
  Server::file("/boot/t.xml","<Container><Name>a</Name><Repository>a/b</Repository><Overview>x</Overview></Container>");
  same("a",readXmlFile("/boot/t.xml")['Name']);
});
test("removeXMLtags: takes the brackets off tags, in every level",function() {
  $a = ["x"=>"<b>a</b>","y"=>["z"=>"&lt;script&gt;x"],"n"=>"a < 3","p"=>"plain"];
  removeXMLtags($a);
  same("ba/b",$a['x']); same("scriptx",$a['y']['z']); same("plain",$a['p']);
});
test("findAppdata: the host path of /config",function() {
  Server::ini("/boot/config/docker.cfg",["DOCKER_APP_CONFIG_PATH"=>"/mnt/user/appdata/"]);
  same("/mnt/user/other/plex",findAppdata(["/mnt/user/media:/media:rw","/mnt/user/other/plex:/config:rw"]));
  same(false,findAppdata(["/mnt/user/media:/media:rw"]));
  same(false,findAppdata(false));
});
test("findAppdata: or a path on the default appdata share",function() {
  Server::ini("/boot/config/docker.cfg",["DOCKER_APP_CONFIG_PATH"=>"/mnt/user/appdata/"]);
  Server::ini("/boot/config/shares/appdata.cfg",["shareUseCache"=>"only"]);
  same("/mnt/user/appdata/x",findAppdata(["/mnt/user/appdata/x:/data:rw"]));
  same("/mnt/cache/appdata/x",findAppdata(["/mnt/cache/appdata/x:/data:rw"]));
});
test("getAppData: container, default, docker folder and backup shares",function() {
  Server::folder("/mnt/cache","/mnt/disk1");
  Server::container("plex",["Volumes"=>["/mnt/user/plexdata/plex:/config:rw"]]);
  Server::container("none");
  Server::ini("/boot/config/docker.cfg",["DOCKER_APP_CONFIG_PATH"=>"/mnt/cache/appdata/","DOCKER_IMAGE_TYPE"=>"folder","DOCKER_IMAGE_FILE"=>"/mnt/user/system/docker"]);
  Server::json("/boot/config/plugins/ca.backup/BackupOptions.json",["destinationShare"=>"Backups/appdata"]);
  same(["plexdata","appdata","system","Backups"],array_keys(getAppData()));
});
test("getAppData: container shares only while Docker runs, and an image file is no share",function() {
  Server::container("plex",["Volumes"=>["/mnt/user/plexdata/plex:/config:rw"]]);
  rmdir("/var/lib/docker/tmp");
  Server::ini("/boot/config/docker.cfg",["DOCKER_APP_CONFIG_PATH"=>"","DOCKER_IMAGE_TYPE"=>"btrfs","DOCKER_IMAGE_FILE"=>"/mnt/user/system/docker.img"]);
  same([],getAppData());
});
test("searchArray: the index of the first match, or false",function() {
  $a = [["n"=>"a"],3=>["n"=>"b"],5=>["n"=>"b"],6=>["x"=>1]];
  same(3,searchArray($a,"n","b")); same(0,searchArray($a,"n","a")); same(false,searchArray($a,"n","c")); same(false,searchArray([],"n","c"));
});

# ---- certificates ----

test("certificates: the kind follows from the names in it",function() {
  Server::file("/boot/c.pem","x");
  $kinds = ["*.0a1b.myunraid.net"=>[false,true],"0a1b.unraid.net"=>[true,false],"tower.local"=>[false,false]];
  foreach ( $kinds as $name => [$legacy,$wildcard] ) {
    Server::command("openssl x509",[$name,$name]);
    same($legacy,isUnraidLegacyCert("/boot/c.pem"),$name); same($wildcard,isUnraidWildcardCert("/boot/c.pem"),$name);
  }
  Server::command("-nameopt multiline",["subject=","    organizationName          = Self-signed"]); same(true,isUnraidSelfSignedCert("/boot/c.pem"));
  Server::command("-nameopt multiline",["subject=","    organizationName          = Me"]); same(false,isUnraidSelfSignedCert("/boot/c.pem"));
});
test("certificates: false without a file",function() {
  foreach ( ["getCertCns","isUnraidLegacyCert","isUnraidWildcardCert","isUnraidSelfSignedCert"] as $function ) same(false,$function("/boot/none.pem"),$function);
  same(false,checkCertCn("/boot/none.pem","tower","tower.local"));
});
test("checkCertCn: a * of an own certificate stands for the server, in any case",function() {
  Server::file("/boot/c.pem","x");
  Server::command("openssl x509",["*.example.com","*.myunraid.net"]);
  same(true,checkCertCn("/boot/c.pem","tower","Tower.Example.com"));
  same(false,checkCertCn("/boot/c.pem","tower","nas.example.com"));
  same(false,checkCertCn("/boot/c.pem","tower","tower.myunraid.net"));
});
