<?php
require PLUGIN."/include/helpers.php";

$digest = "sha256:".str_repeat("a",64);

test("normalizeImage: all spellings of one image are the same",function() use ($digest) {
  foreach ( ["owncloud"=>["library/owncloud","latest",false],"docker.io/library/owncloud:latest"=>["library/owncloud","latest",true],"Owner/App:V1"=>["owner/app","V1",true],
    "lscr.io/linuxserver/plex"=>["lscr.io/linuxserver/plex","latest",false],"host:5000/a/b"=>["host:5000/a/b","latest",false],"host:5000/a/b:2"=>["host:5000/a/b","2",true],
    "a/b@$digest"=>["a/b","",false],"a/b:3@$digest"=>["a/b","3",true]," a/b "=>["a/b","latest",false],""=>["","latest",false]] as $image => [$name,$tag,$tagged] ) {
    same(["name"=>$name,"tag"=>$tag,"tagged"=>$tagged],normalizeImage($image),$image);
  }
  same("",normalizeImage(["a"])['name']);
});
test("sameImage: the tag counts, unless any tag is allowed",function() use ($digest) {
  same(true,sameImage("a/b","docker.io/a/b:latest"));
  same(false,sameImage("a/b:1","a/b"));
  same(true,sameImage("a/b:1","a/b",true));
  same(false,sameImage("a/b:1","a/b:2",true));
  same(true,sameImage("a/b@$digest","a/b"));
  same(false,sameImage("a/b@$digest","a/b:1"));
  same(false,sameImage("ghcr.io/a/b","a/b"));
  same(false,sameImage("",""));
});
test("moderationForImage: an exact key first, the last one wins, then the same image",function() {
  $m = ["a/b"=>["Name"=>"1"],"a/b:latest"=>["Name"=>"2"],"docker.io/c/d"=>["Name"=>"3"],"bad"=>"text"];
  same("2",moderationForImage($m,"a/b",["a/b","a/b:latest"])['Name']);
  same("3",moderationForImage($m,"c/d:latest",["c/d:latest"])['Name']);
  same([],moderationForImage($m,"c/d:latest",["c/d:latest"],"Blacklist"));
  same([],moderationForImage($m,"bad",["bad"]));
});
test("templatesForImage: the entry with the tag, else those without one",function() {
  $apps = [["Repository"=>"a/b"],["Repository"=>"a/b:1"],["Repository"=>"x/y"],["Name"=>"none"],["Repository"=>["a"]]];
  same([1],array_keys(templatesForImage($apps,"a/b:1")));
  same([0],array_keys(templatesForImage($apps,"a/b:2")));
  same([],templatesForImage($apps,"q/r")); same([],templatesForImage(null,"a/b"));
});

# ---- caFeedStatus ----

$plugin = function($more=[]) { return $more + ["Plugin"=>true,"PluginURL"=>"https://a.b/x.plg","Name"=>"X","Support"=>"https://a.b/s"]; };
$flags = function($status) { return $status === null ? null : [$status['Deprecated'],$status['Blacklist']]; };

test("caFeedStatus: a plugin that is fine, deprecated or blacklisted",function() use ($plugin,$flags) {
  same([false,false],$flags(caFeedStatus(["applist"=>[$plugin()]],"https://a.b/x.plg")));
  foreach ( [true,"true"] as $yes ) {
    same([true,false],$flags(caFeedStatus(["applist"=>[$plugin(["Deprecated"=>$yes])]],"https://a.b/x.plg")));
    same([false,true],$flags(caFeedStatus(["applist"=>[$plugin(["Blacklist"=>$yes,"Deprecated"=>$yes])]],"https://a.b/x.plg")));
  }
  same([false,false],$flags(caFeedStatus(["applist"=>[$plugin(["Deprecated"=>"false"])]],"https://a.b/x.plg")));
});
test("caFeedStatus: null for what the feed does not have",function() use ($plugin) {
  same(null,caFeedStatus(["applist"=>[$plugin()]],"https://a.b/other.plg"));
  same(null,caFeedStatus(["applist"=>[$plugin()]],"")); same(null,caFeedStatus([],"https://a.b/x.plg"));
  same(null,caFeedStatus(["applist"=>[["Repository"=>"https://a.b/x.plg"]]],"https://a.b/x.plg"),"a container is no plugin");
});
test("caFeedStatus: DeprecatedMaxVer counts above that version only",function() use ($plugin,$flags) {
  foreach ( ["7.1.0"=>true,"7.2.0"=>false,"7.3.0"=>false] as $max => $deprecated ) same([$deprecated,false],$flags(caFeedStatus(["applist"=>[$plugin(["DeprecatedMaxVer"=>$max])]],"https://a.b/x.plg")),$max);
});
test("caFeedStatus: one good entry is enough",function() use ($flags) {
  $status = caFeedStatus(["applist"=>[["Repository"=>"a/b","Blacklist"=>true],["Repository"=>"docker.io/a/b:latest"]]],"a/b",false);
  same([false,false],$flags($status));
  same([true,false],$flags(caFeedStatus(["applist"=>[["Repository"=>"a/b","Blacklist"=>true],["Repository"=>"a/b:latest","Deprecated"=>true]]],"a/b",false)));
});
test("caFeedStatus: an address that differs in case is used when no exact one is there",function() use ($plugin,$flags) {
  $other = $plugin(["PluginURL"=>"https://a.b/X.plg","Deprecated"=>true]);
  same([true,false],$flags(caFeedStatus(["applist"=>[$other]],"https://a.b/x.plg")));
  same([false,false],$flags(caFeedStatus(["applist"=>[$other,$plugin()]],"https://a.b/x.plg")));
});
test("caFeedStatus: the lists at the top of the feed",function() use ($flags) {
  $feed = ["applist"=>[],"deprecated"=>["a/b"=>"old"],"blacklisted"=>["c/d"=>"bad <b>x</b>"]];
  $status = caFeedStatus($feed,"a/b",false); same([true,false],$flags($status)); same("old",$status['Reason']);
  $status = caFeedStatus($feed,"c/d",false); same([false,true],$flags($status)); same("bad x",$status['Reason']);
});
test("caFeedStatus: an image by digest needs an entry without a tag",function() use ($digest,$flags) {
  same(null,caFeedStatus(["applist"=>[["Repository"=>"a/b:1","Deprecated"=>true]]],"a/b@$digest",false));
  same([true,false],$flags(caFeedStatus(["applist"=>[["Repository"=>"a/b","Deprecated"=>true]]],"a/b@$digest",false)));
});
test("caFeedStatus: text of the feed is made harmless",function() use ($plugin) {
  $status = caFeedStatus(["applist"=>[$plugin(["Name"=>"<b>'x'","Support"=>"javascript:alert(1)","ModeratorComment"=>"<script>x</script>'y'"])]],"https://a.b/x.plg");
  same("&lt;b&gt;&#039;x&#039;",$status['Name']); same("",$status['Support']); same("x&#039;y&#039;",$status['Reason']);
});

# ---- can an image still be pulled ----

test("fcpImageRef: registry, host, path and tag",function() use ($digest) {
  same(["docker.io","registry-1.docker.io","library/redis","latest"],fcpImageRef("redis"));
  same(["docker.io","registry-1.docker.io","a/b","1.2"],fcpImageRef("docker.io/A/b:1.2"));
  same(["ghcr.io","ghcr.io","a/b/c","x"],fcpImageRef("ghcr.io/a/b/c:x"));
  same(["localhost:5000","localhost:5000","a","latest"],fcpImageRef("localhost:5000/a"));
  same($digest,fcpImageRef("a/b:1@$digest")[3]);
  foreach ( ["","a b","a/b@sha256:12","a/b:-x","a//b",str_repeat("a",513),"a/b;ls"] as $bad ) same(false,fcpImageRef($bad),$bad);
});
test("fcpRegistryLogins: hosts with a login",function() {
  same([],fcpRegistryLogins());
  Server::json("/root/.docker/config.json",["auths"=>["https://index.docker.io/v1/"=>[],"GHCR.io"=>[]],"credHelpers"=>["quay.io"=>"x"]]);
  same(["docker.io","ghcr.io","quay.io"],fcpRegistryLogins());
  Server::json("/root/.docker/config.json",["credsStore"=>"pass"]); same(["*"],fcpRegistryLogins());
});
test("fcpRealmOK: only the registry itself or its known token service",function() {
  foreach ( [["registry-1.docker.io","https://auth.docker.io/token",true],["lscr.io","https://ghcr.io/token",true],["my.reg","https://my.reg/token",true],["my.reg","http://my.reg/token",false],["my.reg","https://evil.com/token",false],
    ["my.reg","https://user@my.reg/token",false],["my.reg","https://my.reg:8443/token",false],["my.reg","",false],["registry-1.docker.io","https://auth.docker.io.evil.com/",false]] as [$api,$realm,$result] ) same($result,fcpRealmOK($api,$realm),"$api $realm");
});
test("fcpPublicIPs: nothing when one address is not public",function() {
  same(["8.8.8.8"],fcpPublicIPs("8.8.8.8"));
  foreach ( ["10.0.0.1","192.168.1.1","127.0.0.1","169.254.1.1","100.64.0.1","100.127.255.255","198.18.0.1","224.0.0.1","192.0.0.1","[::1]","fd00::1"] as $ip ) same([],fcpPublicIPs($ip),$ip);
  same(["100.128.0.1"],fcpPublicIPs("100.128.0.1"));
  Server::$dns = ["good.com"=>["8.8.8.8","1.1.1.1"],"mixed.com"=>["8.8.8.8","10.0.0.1"]];
  same(["8.8.8.8","1.1.1.1"],fcpPublicIPs("good.com")); same([],fcpPublicIPs("mixed.com")); same([],fcpPublicIPs("none.com"));
});
test("fcpRegistryGet: asks public hosts over https only",function() {
  Server::$dns = ["a.com"=>["8.8.8.8"],"b.com"=>["10.0.0.1"]];
  Server::$urls = ["https://a.com/x"=>[401,["WWW-Authenticate"=>"Bearer x"],"body"]];
  same([401,["www-authenticate"=>"Bearer x"],"body"],fcpRegistryGet("https://a.com/x"));
  same([0,[],""],fcpRegistryGet("https://b.com/x")); same([0,[],""],fcpRegistryGet("http://a.com/x")); same([0,[],""],fcpRegistryGet("https://a.com/none"));
  same(["https://a.com/x","https://a.com/none"],Server::$fetched);
});
test("fcpRegistryLimit: a silent host is asked once",function() {
  $asked = [];
  $get = fcpRegistryLimit(function($url) use (&$asked) { $asked[] = $url; return [strpos($url,"up") ? 200 : 0,[],""]; },60);
  $get("https://up/1"); $get("https://up/2"); $get("https://down/1"); same([0,[],""],$get("https://down/2"));
  same(["https://up/1","https://up/2","https://down/1"],$asked);
  $late = fcpRegistryLimit(function() { return [200,[],""]; },-1); same(0,$late("https://up/1")[0]);
});

$registry = function($answers) { return function($url,$headers=[]) use (&$answers) { return array_shift($answers) ?? [0,[],""]; }; };
$login = [401,["www-authenticate"=>'Bearer realm="https://auth.docker.io/token",service="registry.docker.io"'],""];

test("fcpImageState: ok with and without a token",function() use ($registry,$login) {
  same("ok",fcpImageState("ghcr.io/a/b",[],$registry([[200,[],""]])));
  same("ok",fcpImageState("a/b",[],$registry([$login,[200,[],'{"token":"t"}'],[200,[],""]])));
  same("ok",fcpImageState("a/b",[],$registry([$login,[200,[],'{"access_token":"t"}'],[200,[],""]])));
});
test("fcpImageState: asks for the token of this image only",function() use ($login) {
  $asked = [];
  $answers = [$login,[200,[],'{"token":"t"}'],[200,[],""]];
  fcpImageState("a/b:1",[],function($url,$headers) use (&$asked,&$answers) { $asked[] = [$url,end($headers)]; return array_shift($answers); });
  same("https://registry-1.docker.io/v2/a/b/manifests/1",$asked[0][0]);
  same("https://auth.docker.io/token?service=registry.docker.io&scope=repository%3Aa%2Fb%3Apull",$asked[1][0]);
  same("Authorization: Bearer t",$asked[2][1]);
});
$gone = '{"errors":[{"code":"MANIFEST_UNKNOWN"}]}'; $denied = '{"errors":[{"code":"DENIED"}]}';
test("fcpImageState: unavailable only when a big registry says so itself",function() use ($registry,$login,$gone,$denied) {
  same("unavailable",fcpImageState("ghcr.io/a/b",[],$registry([[404,[],$gone]])));
  same("unavailable",fcpImageState("ghcr.io/a/b",[],$registry([[403,[],$denied]])));
  same("unavailable",fcpImageState("a/b",[],$registry([$login,[200,[],'{"token":"t"}'],[401,[],'{"errors":[{"code":"UNAUTHORIZED"}]}']])));
  same("unknown",fcpImageState("ghcr.io/a/b",[],$registry([[404,[],"<html>not found"]])));
  same("unknown",fcpImageState("my.reg/a/b",[],$registry([[404,[],$gone]])));
});
test("fcpImageState: unknown with a stored login, no answer, or a limit",function() use ($registry,$login,$gone) {
  same("unknown",fcpImageState("ghcr.io/a/b",["ghcr.io"],$registry([[404,[],$gone]])));
  same("unknown",fcpImageState("ghcr.io/a/b",["*"],$registry([[404,[],$gone]])));
  foreach ( [0,302,429,500,503] as $code ) same("unknown",fcpImageState("ghcr.io/a/b",[],$registry([[$code,[],$gone]])),"$code");
  same("unknown",fcpImageState("a b",[],$registry([[200,[],""]])));
  same("unknown",fcpImageState("a/b",[],$registry([$login,[200,[],"no json"],[200,[],""]])));
  same("unknown",fcpImageState("a/b",[],$registry([[401,["www-authenticate"=>'Bearer realm="https://evil.com/t"'],""],[200,[],'{"token":"t"}'],[200,[],""]])));
});
test("fcpImageStates: ok is kept for 6 hours, anything else is asked again",function() {
  $asked = 0; $code = 200;
  $get = function() use (&$asked,&$code) { $asked++; return [$code,[],""]; };
  $at = 1000000;
  same(["ghcr.io/a/b"=>"ok"],fcpImageStates(["ghcr.io/a/b","ghcr.io/a/b"],"/tmp/c.json",$get,$at)); same(1,$asked);
  fcpImageStates(["ghcr.io/a/b"],"/tmp/c.json",$get,$at+21599); same(1,$asked);
  $code = 500;
  same(["ghcr.io/a/b"=>"unknown"],fcpImageStates(["ghcr.io/a/b"],"/tmp/c.json",$get,$at+21600)); same(2,$asked);
  fcpImageStates(["ghcr.io/a/b"],"/tmp/c.json",$get,$at+21601); same(3,$asked);
});
test("fcpTemplateURLKey: main and master are one branch",function() {
  same("o/r/a.xml",fcpTemplateURLKey("https://raw.githubusercontent.com/O/r/master/a.xml")); same("o/r/a.xml",fcpTemplateURLKey("https://raw.githubusercontent.com/o/r/refs/heads/main/a.xml"));
  contains("/dev/",fcpTemplateURLKey("https://raw.githubusercontent.com/o/r/dev/a.xml"));
});
test("fcpMovedImage: the new place of an image, with the tag in use",function() {
  $url = "https://raw.githubusercontent.com/o/r/main/a.xml";
  $app = function($more) use ($url) { return $more + ["TemplateURL"=>$url,"Repository"=>"ghcr.io/new/app"]; };
  same("ghcr.io/new/app:2",fcpMovedImage([$app([])],$url,"old/app:2"));
  same("redis:2",fcpMovedImage([$app(["Repository"=>"redis"])],$url,"old/app:2"));
  same("",fcpMovedImage([$app(["Repository"=>"old/app:9"])],$url,"old/app:2"),"the same image");
  same("",fcpMovedImage([$app(["Deprecated"=>true])],$url,"old/app"));
  same("",fcpMovedImage([$app([]),$app(["Repository"=>"x/y"])],$url,"old/app"),"two answers");
  same("",fcpMovedImage([$app([])],"https://a.b/other.xml","old/app")); same("",fcpMovedImage([$app([])],"","old/app"));
});
test("caFeedStatus and fcpMovedImage: broken entries are passed over",function() use ($plugin,$flags) {
  same([true,false],$flags(caFeedStatus(["applist"=>["text",$plugin(["PluginURL"=>["x"]]),$plugin(["PluginURL"=>["a","https://a.b/x.plg"],"Deprecated"=>true])]],"https://a.b/x.plg")));
  $url = "https://raw.githubusercontent.com/o/r/main/a.xml";
  same("x/y:latest",fcpMovedImage(["text",["TemplateURL"=>["a"],"Repository"=>"q/r"],["TemplateURL"=>$url],["TemplateURL"=>$url,"Repository"=>"x/y"]],$url,"old/app"));
  same("",fcpMovedImage([["TemplateURL"=>$url,"Repository"=>"x/y"]],$url,"not an image"));
});
