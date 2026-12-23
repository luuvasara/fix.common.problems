<?php
# Checks of docker containers, their templates, and what the application feed says about apps and plugins
require PLUGIN."/include/helpers.php";
require PLUGIN."/include/tests.php";

const RAW = "https://raw.githubusercontent.com";

# A container, and the template that Docker Manager saved for it ($template null: made by compose or docker run).
# $configs: attributes of its <Config> lines, and "value".  $container: what DockerClient and getAllInfo() tell about it
function app($name,$template=[],$configs=[],$container=[]) {
  Server::container($name,$container);
  $path = false;
  if ( $template !== null ) {
    $path = "/boot/config/plugins/dockerMan/templates-user/my-$name.xml";
    $template += ["Name"=>$name,"Repository"=>$container['Image'] ?? "owner/$name","Registry"=>"","Network"=>"bridge","Support"=>"","Project"=>"","Overview"=>"","WebUI"=>"","TemplateURL"=>"","Icon"=>"","ExtraParams"=>"","CPUset"=>""];
    $text = "<?xml version=\"1.0\"?>\n<Container version=\"".($template['version'] ?? "2")."\">\n";
    unset($template['version']);
    foreach ( $template as $tag => $value ) $text .= $value === "" ? "  <$tag/>\n" : "  <$tag>".htmlspecialchars($value,ENT_XML1)."</$tag>\n";
    foreach ( $configs as $config ) {
      $value = $config['value'] ?? "";
      unset($config['value']);
      $text .= "  <Config";
      foreach ( $config as $key => $attribute ) $text .= " $key=\"".htmlspecialchars($attribute)."\"";
      $text .= ">$value</Config>\n";
    }
    Server::file($path,"$text</Container>\n");
  }
  Server::$templateInfo[$name] = ["running"=>true,"cpuset"=>$container['cpuset'] ?? "","template"=>$path];
  return $path;
}

# an entry of the feed for owner/$name
function feedApp($name,$more=[]) {
  return $more + ["Name"=>$name,"Repository"=>"owner/$name","WebUI"=>"http://[IP]:[PORT:80]/","Support"=>"https://forums.unraid.net/topic/$name","TemplateURL"=>RAW."/owner/templates/main/$name.xml"];
}
function feedPlugin($name,$more=[]) {
  return $more + ["Name"=>$name,"Plugin"=>true,"PluginURL"=>RAW."/owner/$name/main/$name.plg","Repository"=>RAW."/owner/$name/main/$name.plg","Support"=>"https://forums.unraid.net/topic/$name"];
}

# ---- checkForModeration ----

test("checkForModeration: containers without comments, or that CA does not know",function() {
  app("good"); app("own");
  Server::feed([feedApp("good")]);
  Server::moderation(["owner/other"=>["Blacklist"=>true,"ModeratorComment"=>"Unable to be pulled"],"owner/good"=>["Video"=>"https://www.youtube.com/watch?v=1"]]);
  checkForModeration();
  reportsNothing();
});
test("checkForModeration: a comment, a deprecated app and a blacklisted app",function() {
  app("noted"); app("old"); app("bad");
  Server::feed([]);
  Server::moderation(["owner/noted"=>["ModeratorComment"=>"Needs a <b>GPU</b>"],"owner/old:latest"=>["Deprecated"=>true,"ModeratorComment"=>"No longer maintained"],"owner/bad"=>["Blacklist"=>true,"Deprecated"=>true,"ModeratorComment"=>"Unable to be pulled"]]);
  checkForModeration();
  reports("other: Docker application noted has moderator comments","warning: Docker application old has moderator comments","warning: Docker application bad has moderator comments");
  contains("Needs a <b>GPU</b>",suggestion("noted"));
  contains("No longer maintained",suggestion("old"));
  contains("has been deprecated",suggestion("old"));
  contains("has been blacklisted",suggestion("bad"));
});
test("checkForModeration: a comment for one tag is not for another",function() {
  app("app",[],[],["Image"=>"owner/app:nightly"]);
  Server::feed([]);
  $bad = ["Blacklist"=>true,"ModeratorComment"=>"Unable to be pulled"];
  Server::moderation(["owner/app:beta"=>$bad,"owner/app"=>$bad]);
  checkForModeration();
  reportsNothing();
});
test("checkForModeration: flags that only the feed has",function() {
  app("old"); app("bad"); app("plain");
  Server::feed([feedApp("old",["Deprecated"=>true,"ModeratorComment"=>"Use new instead"]),feedApp("plain",["Deprecated"=>true,"ModeratorComment"=>"Deprecated application"]),feedApp("bad",["Blacklist"=>true,"Support"=>""])]);
  Server::moderation(["owner/x"=>["ModeratorComment"=>"x"]]);
  checkForModeration();
  reports("warning: Docker application old is deprecated in Community Applications","warning: Docker application bad is blacklisted in Community Applications",
    "warning: Docker application plain is deprecated in Community Applications");
  lacks("Reason given",suggestion("plain"));
  contains("Use new instead",suggestion("old"));
  contains("https://forums.unraid.net/topic/old",suggestion("old"));
  lacks("More Information",suggestion("bad"));
});
test("checkForModeration: a comment of a moderator cannot put a button on the page",function() {
  $button = ["ModeratorComment"=>addLinkButton("Fake","/Docker")];
  app("noted"); app("old"); app("bad");
  Server::moderation(["owner/noted"=>$button,"owner/old"=>["Deprecated"=>true] + $button,"owner/bad"=>["Blacklist"=>true] + $button]);
  checkForModeration();
  foreach ( ["noted","old","bad"] as $name ) lacks("<input",suggestion($name));
});
test("checkForModeration: docker is off, or the list was not downloaded",function() {
  app("bad");
  Server::feed([feedApp("bad",["Blacklist"=>true])]);
  checkForModeration();
  Server::moderation(["owner/bad"=>["Blacklist"=>true,"ModeratorComment"=>"Unable to be pulled"]]);
  $GLOBALS['dockerRunning'] = false;
  checkForModeration();
  reportsNothing();
});

# ---- pluginNotCompatible ----

function installed($name,$url=null) {
  Server::plugin("$name.plg");
  Server::command("scripts/plugin pluginURL '/var/log/plugins/$name.plg'",[$url ?? RAW."/owner/$name/main/$name.plg"]);
}

test("pluginNotCompatible: the limits of the version, and none",function() {
  foreach ( ["free","min","max","empty"] as $name ) installed($name);
  Server::feed([feedPlugin("free"),feedPlugin("min",["MinVer"=>"7.2.0"]),feedPlugin("max",["MaxVer"=>"7.2.0"]),feedPlugin("empty",["MinVer"=>"","MaxVer"=>""])]);
  pluginNotCompatible();
  reportsNothing();
});
test("pluginNotCompatible: too old or too new",function() {
  installed("min"); installed("max");
  Server::feed([feedPlugin("other",["MaxVer"=>"6.0"]),feedPlugin("min",["MinVer"=>"7.2.1"]),feedPlugin("max",["MaxVer"=>"7.1.99"])]);
  pluginNotCompatible();
  reports("warning: min.plg Not Compatible with Unraid version 7.2.0","warning: max.plg Not Compatible with Unraid version 7.2.0");
  contains("Minimum OS Version: 7.2.1",suggestion("min.plg"));
  lacks("Maximum OS Version",suggestion("min.plg"));
  contains("Maximum OS Version: 7.1.99",suggestion("max.plg"));
  lacks("Minimum OS Version",suggestion("max.plg"));
});
test("pluginNotCompatible: the moderators' limit and message count for more",function() {
  installed("app");
  Server::feed([feedPlugin("app",["MaxVer"=>"7.9"])]);
  Server::moderation([RAW."/owner/app/main/app.plg"=>["MaxVer"=>"7.0.9","VerMessage"=>"This plugin appears to have been abandoned.".addLinkButton("Fake","/Docker")]]);
  pluginNotCompatible();
  reports("warning: app.plg Not Compatible");
  contains("appears to have been abandoned",suggestion("app.plg"));
  contains("Maximum OS Version: 7.0.9",suggestion("app.plg"));
  lacks("<input type='button' value='Fake'",suggestion("app.plg"),"a button from the feed");
});
test("pluginNotCompatible: an address that redirects, and one of the CA cache",function() {
  $target = RAW."/owner/app/main/app.plg";
  installed("app","https://github.com/owner/app/raw/main/app.plg");
  installed("cached","https://ca.unraid.net/cdn/".RAW."/owner/cached/main/cached.plg");
  Server::$urls["https://github.com/owner/app/raw/main/app.plg"] = [200,["location"=>$target],""];
  Server::feed([feedPlugin("app",["MaxVer"=>"7.0"]),feedPlugin("cached",["MaxVer"=>"7.0"])]);
  pluginNotCompatible();
  reports("warning: app.plg Not Compatible","warning: cached.plg Not Compatible");
});
# 'applist' is read without a test whether it is there
knownBug("pluginNotCompatible: the application feed was not downloaded",'Undefined array key "applist"',function() {
  installed("app");
  pluginNotCompatible();
  reportsNothing();
});

# ---- checkWebUI (scan.php does not run it) ----

test("checkWebUI: another address than the author's",function() {
  app("same",["WebUI"=>"http://[IP]:[PORT:80]/"]);
  app("query",["WebUI"=>"http://[IP]:[PORT:80]/?a=1&b=2"]);
  app("moved",["WebUI"=>"http://192.168.1.5:8080/"],[],["Image"=>"owner/moved:nightly"]);
  app("own",["WebUI"=>"http://192.168.1.5:9000/"]);
  Server::feed([feedApp("same"),feedApp("query",["WebUI"=>"http://[IP]:[PORT:80]/?a=1&amp;b=2"]),feedApp("moved")]);
  checkWebUI();
  reports("warning: Docker application moved does not have the same webUI");
  contains("specified is http://[IP]:[PORT:80]/ and the webUI you are using is http://192.168.1.5:8080/",suggestion("moved"));
});
test("checkWebUI: no feed, docker is off, or the author gave no address",function() {
  app("app",["WebUI"=>"http://192.168.1.5:8080/"]);
  checkWebUI();
  Server::feed([feedApp("app",["WebUI"=>[]])]);
  checkWebUI();
  Server::feed([feedApp("app")]);
  $GLOBALS['dockerRunning'] = false;
  checkWebUI();
  reportsNothing();
});
# getAllInfo() has false as the template of such a container, and that is read as if it were one
knownBug("checkWebUI: a container without a saved template is not compared",['did not expect ["warning: Docker application app does not have the same webUI','Trying to access array offset on false'],function() {
  app("app",null);
  Server::feed([feedApp("app")]);
  checkWebUI();
  reportsNothing();
});
# many apps in the feed have no 'WebUI' at all; only an empty one that became an array is expected
knownBug("checkWebUI: an app without a web page in the feed is not compared",['did not expect ["warning: Docker application app does not have the same webUI','Undefined array key "WebUI"'],function() {
  $app = feedApp("app");
  unset($app['WebUI']);
  app("app",["WebUI"=>"http://192.168.1.5:8080/"]);
  Server::feed([$app]);
  checkWebUI();
  reportsNothing();
});

# ---- extraParamInRepository ----

test("extraParamInRepository: parameters after the image",function() {
  app("good",["Repository"=>"owner/good:latest "]);
  app("compose",null);
  $path = app("pinned",["Repository"=>"--cpuset-cpus=1 owner/pinned"]);
  extraParamInRepository();
  reports("warning: Docker application pinned appears to have extra parameters contained within its Repository entry");
  contains("xmlTemplate=edit:",suggestion("pinned"));
  contains(basename($path),suggestion("pinned"));
  unset($GLOBALS['warnings']);
  $GLOBALS['dockerRunning'] = false;
  extraParamInRepository();
  reportsNothing();
});

# ---- templateURLMissing (scan.php does not run it) ----
# PHP can run it only once per process, because it defines a function; that is why everything is in one test.  More in MiscChecksTest.php

test("templateURLMissing: no template address, or not the author's",function() {
  app("good",["TemplateURL"=>RAW."/owner/templates/main/good.xml"]);
  app("amp",["TemplateURL"=>"https://example.com/get?a=1&b=2"]);
  app("empty");
  $path = app("moved",["TemplateURL"=>RAW."/former/templates/main/moved.xml"],[],["Image"=>"owner/moved:latest"]);
  app("tagged",[],[],["Image"=>"owner/tagged:beta"]);
  app("latest");
  app("compose",null);
  app("unknown");
  app("nourl");
  Server::feed([feedApp("good"),feedApp("amp",["TemplateURL"=>"https://example.com/get?a=1&b=2"]),feedApp("empty"),feedApp("moved"),feedApp("tagged"),feedApp("latest",["Repository"=>"owner/latest:latest"]),feedApp("compose"),feedApp("nourl",["TemplateURL"=>""])]);
  templateURLMissing();
  reports("warning: Template URL for docker application empty is missing.","warning: Template URL for docker application latest is missing.","warning: Template URL for docker application moved is not");
  contains(applyFixButton($path,RAW."/owner/templates/main/moved.xml"),suggestion("moved"));
});

# ---- templateRequiredFields ----

function field($type,$target,$more=[]) { return $more + ["Name"=>"Field $target","Target"=>$target,"Default"=>"","Mode"=>$type == "Port" ? "tcp" : "","Type"=>$type,"Required"=>"true"]; }
# the full feed; $fields as field() makes them
function fullFeed($apps) {
  foreach ( $apps as &$app ) {
    $app['Config'] = array_map(function($field) { $value = $field['value'] ?? ""; unset($field['value']); return ["@attributes"=>$field,"value"=>$value]; },$app['Config'] ?? []);
  }
  Server::json("/tmp/fix.common.problems/templatesFull.json",["last_updated_timestamp"=>1,"applist"=>$apps]);
  Server::feed([]);
}
function url($name) { return ["TemplateURL"=>RAW."/owner/templates/main/$name.xml"]; }
# container "app" with these fields, and what its template in the feed has
function required($feedFields,$savedFields=[],$template=[]) {
  Server::$containers = Server::$templateInfo = [];
  unset($GLOBALS['otherWarnings']);
  app("app",$template + url("app"),$savedFields);
  fullFeed([feedApp("app",["Config"=>$feedFields])]);
  templateRequiredFields();
}
const MISSING = "other: Docker application app is missing settings that its template now asks for";

test("templateRequiredFields: new required fields without a default",function() {
  required([field("Path","/config"),field("Port","8080"),field("Variable","API_KEY"),field("Variable","OLD")],[field("Variable","OLD")]);
  reports(MISSING);
  contains("has: Path <b>/config</b> (required, no default), Port <b>8080</b> (required, no default), Variable <b>API_KEY</b> (required, no default).",suggestion("app"));
});
test("templateRequiredFields: fields that need nothing from the user",function() {
  required([field("Path","/a",["Required"=>"false"]),field("Path","/b",["Default"=>"/mnt/user"]),field("Variable","C",["value"=>"set"]),
    field("Variable","D",["Name"=>"Disabled: D"]),field("Disabled:Path","/e"),field("Variable",""),field("Device","/dev/dri"),field("Label","x")]);
  reportsNothing();
});
test("templateRequiredFields: fields that the container has",function() {
  required([field("Path","/config/"),field("Port","53",["Mode"=>"udp"]),field("Port","80",["Mode"=>""]),field("Variable","KEY")],
    [field("Path","/config"),field("Port","53",["Mode"=>"udp"]),field("Port","80",["Name"=>"Web"]),field("Disabled:Variable","KEY")]);
  reportsNothing();
});
test("templateRequiredFields: a port of the other protocol is another field",function() {
  required([field("Port","53",["Mode"=>"udp","Name"=>"DNS udp"])],[field("Port","53",["Name"=>"DNS tcp"])]);
  reports(MISSING);
});
test("templateRequiredFields: the same field at another target is the user's choice, but not for a variable",function() {
  required([field("Path","/data",["Name"=>"Media"]),field("Port","80",["Name"=>"Web"])],[field("Path","/media",["Name"=>"media"]),field("Port","8080",["Name"=>"Web"])]);
  reportsNothing();
  required([field("Variable","NEW",["Name"=>"Key"])],[field("Variable","OLD",["Name"=>"Key"])]);
  reports(MISSING);
  required([field("Path","/data",["Name"=>"Data"])],[field("Port","80",["Name"=>"Data"])]);
  reports(MISSING);
  required([field("Path","/data",["Name"=>"Media"]),field("Path","/media",["Name"=>"Media"])],[field("Path","/media",["Name"=>"Media"])]);
  reports(MISSING);
});
test("templateRequiredFields: ports mean nothing on the network of the host or another container",function() {
  $port = [field("Port","80")];
  foreach ( [["Network"=>"host"],["Network"=>"none"],["Network"=>"container:vpn"],["ExtraParams"=>"--net=host"],["ExtraParams"=>"--network container:vpn"]] as $template ) {
    required($port,[],$template);
    same([],found()['other'],json_encode($template));
  }
  required($port,[],["Network"=>"hostnet"]);
  reports(MISSING);
  required([field("Path","/config")],[],["Network"=>"host"]);
  reports(MISSING);
});
test("templateRequiredFields: given with Extra Parameters",function() {
  $fields = ["Variable"=>["KEY",["-e KEY=1","--env='KEY=1'","--env-file /boot/app.env"],["-e KEYS=1","KEY=1"]],
    "Path"=>["/config",["-v /mnt/user/appdata/app:/config:rw","-v /mnt/user/appdata/app:/config/","--mount type=bind,source=/mnt/user/a,target=/config"],["-v /config:/other","-v /mnt/a:/config2"]],
    "Port"=>["80",["-p 8080:80","--publish=8080:80/tcp","-p 80"],["-p 80:8080","-p 8080:801"]]];
  foreach ( $fields as $type => [$target,$given,$other] ) {
    foreach ( $given as $extra ) { required([field($type,$target)],[],["ExtraParams"=>"--restart=always $extra"]); same([],found()['other'],$extra); }
    foreach ( $other as $extra ) { required([field($type,$target)],[],["ExtraParams"=>"--restart=always $extra"]); same(1,count(found()['other']),$extra); }
  }
});
test("templateRequiredFields: finds the template by its address, written another way",function() {
  $addresses = [RAW."/owner/templates/master/app.xml",RAW."/owner/templates/refs/heads/main/app.xml","https://github.com/owner/templates/blob/main/app.xml","http://raw.github.com/Owner/templates/main/app.xml"];
  foreach ( $addresses as $address ) {
    required([field("Path","/config")],[],["TemplateURL"=>$address]);
    same(1,count(found()['other']),$address);
  }
  foreach ( [RAW."/owner/templates/main/app2.xml","false",""] as $address ) {
    required([field("Path","/config")],[],["TemplateURL"=>$address]);
    same([],found()['other'],$address);
  }
});
test("templateRequiredFields: only when the image is the same, also from another registry",function() {
  foreach ( ["ghcr.io/owner/app:nightly","docker.io/Owner/app@sha256:".str_repeat("a",64)] as $image ) {
    required([field("Path","/config")],[],["Repository"=>$image]);
    same(1,count(found()['other']),$image);
  }
  required([field("Path","/config")],[],["Repository"=>"fork/app"]);
  reportsNothing();
});
test("templateRequiredFields: two apps of one address are told apart by support or project, or not compared",function() {
  $feed = [feedApp("app",["Support"=>"https://a","Config"=>[field("Path","/a")]]),feedApp("app",["Support"=>"https://b","Project"=>"https://p","Config"=>[field("Path","/b")]])];
  foreach ( [[["Support"=>"https://a"],"/a"],[["Project"=>"https://p"],"/b"],[[],null]] as [$template,$expected] ) {
    Server::$containers = Server::$templateInfo = [];
    unset($GLOBALS['otherWarnings']);
    app("app",$template + url("app"));
    fullFeed($feed);
    templateRequiredFields();
    if ( $expected ) contains("has: Path <b>$expected</b> (required, no default).",suggestion("app")); else reportsNothing();
  }
});
test("templateRequiredFields: another app of the same address that has no fields does not count",function() {
  app("app",url("app"));
  fullFeed([feedApp("app"),feedApp("app",["Config"=>[field("Path","/config")]])]);
  templateRequiredFields();
  reports(MISSING);
});
test("templateRequiredFields: a template with one field, which the feed does not have in a list",function() {
  app("app",url("app"));
  fullFeed([]);
  $app = feedApp("app",["caTemplateURL"=>RAW."/owner/templates/master/app.xml","Config"=>["@attributes"=>field("Path","/config"),"value"=>""]]);
  Server::json("/tmp/fix.common.problems/templatesFull.json",["last_updated_timestamp"=>1,"applist"=>[$app]]);
  templateRequiredFields();
  reports(MISSING);
});
test("templateRequiredFields: without a container to compare the large feed is not downloaded",function() {
  app("compose",null); app("nourl"); app("false",["TemplateURL"=>"false"]); app("old",["version"=>"1"] + url("old"));
  Server::file(app("broken",url("broken")),"<?xml version=\"1.0\"?>\n<Container version=\"2\">\n  <Name>bro");
  templateRequiredFields();
  $GLOBALS['dockerRunning'] = false;
  app("app",url("app"));
  $GLOBALS['dockerRunning'] = false;
  templateRequiredFields();
  reportsNothing();
  same([],Server::$fetched);
});
test("templateRequiredFields: the feed cannot be downloaded",function() {
  app("app",url("app"));
  templateRequiredFields();
  reportsNothing();
  ok(Server::$fetched,"the feed was not asked for");
});

# ---- checkDockerCompatible ----

test("checkDockerCompatible: the limits of the version",function() {
  foreach ( ["free","min","max","low","high"] as $name ) app($name);
  Server::feed([feedApp("free"),feedApp("min",["MinVer"=>"7.2.0"]),feedApp("max",["MaxVer"=>"7.2.0"]),feedApp("low",["MinVer"=>"7.2.1"]),feedApp("high",["MaxVer"=>"7.1.99"])]);
  checkDockerCompatible();
  reports("warning: low (owner/low) Incompatible","warning: high (owner/high) Incompatible");
  contains("Minimum OS Version: Unraid v7.2.1",suggestion("low"));
  contains("Maximum OS Version: Unraid v7.1.99",suggestion("high"));
});
test("checkDockerCompatible: a limit that the moderators set",function() {
  app("app",[],[],["Image"=>"docker.io/owner/app:nightly"]);
  Server::feed([feedApp("app",["MinVer"=>"6.12"])]);
  Server::moderation(["docker.io/owner/app"=>["MaxVer"=>"7.0.9"]]);
  checkDockerCompatible();
  reports("warning: app (owner/app) Incompatible");
  contains("Minimum OS Version: Unraid v6.12 Maximum OS Version: Unraid v7.0.9",suggestion("app"));
});
test("checkDockerCompatible: several templates for one image, and one of them fits",function() {
  app("app",[],[],["Image"=>"docker.io/owner/app:latest"]);
  $old = feedApp("app",["Name"=>"app-old","MaxVer"=>"6.12"]);
  Server::feed([$old,feedApp("app")]);
  checkDockerCompatible();
  reportsNothing();
  Server::feed([$old,feedApp("app",["MinVer"=>"7.3"])]);
  checkDockerCompatible();
  reports("warning: app-old (owner/app) Incompatible");
});
test("checkDockerCompatible: an official image belongs to no single app, but moderators can limit it",function() {
  app("redis",[],[],["Image"=>"redis:7"]);
  Server::feed([feedApp("redis",["Repository"=>"redis","MaxVer"=>"6.12"])]);
  checkDockerCompatible();
  reportsNothing();
  Server::moderation(["redis"=>["MaxVer"=>"7.0"]]);
  checkDockerCompatible();
  reports("warning: redis (redis) Incompatible");
});
test("checkDockerCompatible: docker is off, or CA does not know the image",function() {
  app("app"); app("local",[],[],["Image"=>"localhost:5000/local:1"]);
  Server::feed([feedApp("other",["MaxVer"=>"6.12"])]);
  checkDockerCompatible();
  Server::feed([feedApp("app",["MaxVer"=>"6.12"])]);
  $GLOBALS['dockerRunning'] = false;
  checkDockerCompatible();
  reportsNothing();
});
# 'applist' is read without a test whether it is there
knownBug("checkDockerCompatible: the application feed was not downloaded",'Undefined array key "applist"',function() {
  app("app");
  checkDockerCompatible();
  reportsNothing();
});

# ---- CPUSet ----

test("CPUSet: pinned with Extra Parameters",function() {
  app("free"); app("page",["CPUset"=>"2,3"]);
  app("extra",["ExtraParams"=>"--cpuset-cpus=2,3"]);
  app("both",["ExtraParams"=>"--restart=always --cpuset-cpus=2","CPUset"=>"2"]);
  CPUSet();
  reports("warning: Docker Application extra has CPU cores pinned via the extra parameters","warning: Docker Application both has CPU cores pinned","error: Docker Application both has duplicated entries for CPU pinning");
});
test("CPUSet: not for removed containers, broken templates, before 6.6, or without docker",function() {
  app("app",["ExtraParams"=>"--cpuset-cpus=2"]);
  $GLOBALS['unRaidVersion'] = "6.5.3";
  CPUSet();
  $GLOBALS['unRaidVersion'] = "7.2.0";
  $GLOBALS['dockerRunning'] = false;
  CPUSet();
  $GLOBALS['dockerRunning'] = true;
  Server::$templateInfo = [];
  Server::file("/boot/config/plugins/dockerMan/templates-user/my-broken.xml","");
  CPUSet();
  reportsNothing();
  Server::$templateInfo["app"] = [];
  $GLOBALS['unRaidVersion'] = "6.6.0";
  CPUSet();
  reports("warning: Docker Application app has CPU cores pinned");
});

# ---- isolatedCPUdockerCollision ----

function isolated($option,$last="initrd=/bzroot") { Server::file("/proc/cmdline","BOOT_IMAGE=/bzimage $option $last\n"); }
function pinned($name,$cpus) { app($name,[],[],["cpuset"=>$cpus]); }

test("isolatedCPUdockerCollision: more than one isolated CPU",function() {
  isolated("isolcpus=2-4,8");
  pinned("none",""); pinned("others","0,1,5"); pinned("one","1,3"); pinned("range","2,4"); pinned("mixed","1,3,8");
  isolatedCPUdockerCollision();
  reports("error: Docker Application range has multiple CPUs pinned to isolated CPUs","error: Docker Application mixed has multiple CPUs pinned to isolated CPUs");
});
test("isolatedCPUdockerCollision: nothing is isolated, before 6.6, or without docker",function() {
  pinned("none",""); pinned("app","2,3");
  isolated("pcie_acs_override=downstream");
  isolatedCPUdockerCollision();
  isolated("isolcpus=2,3");
  $GLOBALS['unRaidVersion'] = "6.5.3";
  isolatedCPUdockerCollision();
  $GLOBALS['unRaidVersion'] = "7.2.0";
  $GLOBALS['dockerRunning'] = false;
  isolatedCPUdockerCollision();
  reportsNothing();
});
# the newline at the end of /proc/cmdline becomes part of the last CPU number
knownBug("isolatedCPUdockerCollision: isolcpus is the last option",'with ""',function() {
  pinned("app","2,3");
  forEachCase([" initrd=/bzroot",""],function($after) {
    Server::file("/proc/cmdline","BOOT_IMAGE=/bzimage isolcpus=2,3$after\n");
    isolatedCPUdockerCollision();
    reports("error: Docker Application app has multiple CPUs");
  });
});
# the CPUs of the container are only split at commas; --cpuset-cpus=2-3 in Extra Parameters gives a range
knownBug("isolatedCPUdockerCollision: a container that is pinned to a range",'with "2-3"',function() {
  isolated("isolcpus=2,3");
  forEachCase(["2,3","2-3"],function($cpus) {
    Server::$containers = [];
    pinned("app",$cpus);
    isolatedCPUdockerCollision();
    reports("error: Docker Application app has multiple CPUs");
  });
});

# ---- testXML ----

test("testXML: broken templates, of the user and of a repository",function() {
  $template = file_get_contents(app("good",[],[field("Path","/config",["value"=>"/mnt/user/appdata"])]));
  Server::file("/boot/config/plugins/dockerMan/templates-user/my-cut.xml",substr($template,0,200));
  Server::file("/boot/config/plugins/dockerMan/templates/empty.xml","");
  Server::file("/boot/config/plugins/dockerMan/templates/readme.txt","no xml");
  testXML();
  reports("error: /boot/config/plugins/dockerMan/templates-user/my-cut.xml corrupted","error: /boot/config/plugins/dockerMan/templates/empty.xml corrupted");
});

# ---- updatePluginSupport ----

const PLG = "/boot/config/plugins/app.plg";
# a plugin file as authors write them, with entities, a script and a list of changes
function plg($support="",$url=RAW."/owner/app/main/app.plg") {
  Server::file(PLG,"<?xml version='1.0' standalone='yes'?>\n<!DOCTYPE PLUGIN [\n<!ENTITY name      \"app\">\n<!ENTITY version   \"2026.09.01\">\n<!ENTITY pluginURL \"$url\">\n]>\n\n".
    "<PLUGIN name=\"&name;\" author=\"owner\" version=\"&version;\" pluginURL=\"&pluginURL;\"$support>\n\n<CHANGES>\n##&name;\n\n###2026.09.01\n- a &lt; b\n</CHANGES>\n\n".
    "<FILE Run=\"/bin/bash\">\n<INLINE>\n<![CDATA[\nif [ 1 -lt 2 ] && true; then\n\n  echo \"<ok>\"\nfi\n]]>\n</INLINE>\n</FILE>\n</PLUGIN>\n");
}

test("updatePluginSupport: adds the support thread and keeps the rest of the file",function() {
  plg();
  $before = simplexml_load_file(PLG);
  Server::feed([feedPlugin("other"),feedPlugin("app",["Support"=>"https://forums.unraid.net/topic/1-app/?a=1&b=2"])]);
  updatePluginSupport();
  reports("other: app Support Updated");
  contains("https://forums.unraid.net/topic/1-app/?a=1&amp;b=2",suggestion("app"));
  $after = simplexml_load_file(PLG);
  same("https://forums.unraid.net/topic/1-app/?a=1&b=2",(string)$after['support']);
  foreach ( ["name","version","pluginURL"] as $attribute ) same((string)$before[$attribute],(string)$after[$attribute]);
  same((string)$before->CHANGES,(string)$after->CHANGES);
  same(trim($before->FILE->INLINE),trim($after->FILE->INLINE));
  contains("<!ENTITY version",file_get_contents(PLG));
  contains("version=\"&version;\"",file_get_contents(PLG));
});
test("updatePluginSupport: replaces another support thread",function() {
  plg(" support=\"https://forums.unraid.net/topic/old\"");
  Server::feed([feedPlugin("app")]);
  updatePluginSupport();
  reports("other: app Support Updated");
  same("https://forums.unraid.net/topic/app",plugin("support",PLG));
});
test("updatePluginSupport: leaves the file alone when there is nothing to change",function() {
  $states = [[" support=\"https://forums.unraid.net/topic/app\"",feedPlugin("app")],[" support=\"https://x\"",feedPlugin("app",["Support"=>""])],["",feedPlugin("other")]];
  foreach ( $states as [$support,$entry] ) {
    plg($support);
    $before = file_get_contents(PLG);
    Server::feed([$entry]);
    updatePluginSupport();
    same($before,file_get_contents(PLG));
  }
  reportsNothing();
});
test("updatePluginSupport: the old address of GitHub, and one of the CA cache",function() {
  Server::feed([feedPlugin("app")]);
  foreach ( ["https://raw.github.com/owner/app/main/app.plg","https://ca.unraid.net/cdn/".RAW."/owner/app/main/app.plg"] as $url ) {
    unset($GLOBALS['otherWarnings']);
    plg("",$url);
    updatePluginSupport();
    reports("other: app Support Updated");
  }
});
# 'applist' is read without a test whether it is there
knownBug("updatePluginSupport: the application feed was not downloaded",'Undefined array key "applist"',function() {
  plg();
  updatePluginSupport();
  reportsNothing();
});
