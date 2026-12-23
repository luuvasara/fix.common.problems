<?php
# The state of the fake server.  Server::reset() runs before every test.
class Server {
  static $root = "";            # the temporary folder
  static $phpErrors = [];       # what PHP reported during the test; anything here fails it
  static $ownFiles = [];        # files below the plugin's folder that a test wrote itself
  static $commands = [];        # [pattern => [output lines, exit code] or a function]
  static $ran = [];             # every command that was run
  static $urls = [];            # [address => body, or false when there is no answer]
  static $fetched = [];         # every address that was asked for
  static $space = [];           # [path => [free, total]]
  static $dns = [];             # [host => addresses]
  static $now = 0;              # the clock
  static $containers = [];      # what DockerClient::getDockerContainers() returns
  static $templates = [];       # [container name => path of its user template]
  static $templateInfo = [];    # what DockerTemplates::getAllInfo() returns
  static $headers = [];
  static $owners = [];          # [path => user ID]; 99 for every other path

  static function start() {
    self::$root = $GLOBALS['argv'][3]."/".getmypid();
    mkdir(self::$root);
    register_shutdown_function([self::class,"remove"]);
    FileWrapper::on();
    foreach ( ["http","https","ftp","ftps"] as $scheme ) if ( in_array($scheme,stream_get_wrappers()) ) stream_wrapper_unregister($scheme);
    self::reset();
  }

  static function remove() {
    if ( self::$root === "" || strpos(self::$root,"/fcp-test-") === false ) return;
    FileWrapper::off();
    self::delete(self::$root);
    self::$root = "";
  }

  private static function delete($path) {
    if ( is_dir($path) && ! is_link($path) ) {
      foreach ( array_diff(scandir($path),[".",".."]) as $name ) self::delete("$path/$name");
      @rmdir($path);
    } else {
      @unlink($path);
    }
  }

  static function reset() {
    FileWrapper::off();
    foreach ( array_diff(scandir(self::$root),[".",".."]) as $name ) self::delete(self::$root."/$name");
    FileWrapper::on();
    self::$phpErrors = self::$ownFiles = self::$commands = self::$ran = self::$urls = self::$fetched = self::$space = self::$dns = [];
    self::$containers = self::$templates = self::$templateInfo = self::$headers = FileWrapper::$broken = [];
    self::$now = 1790000000;    # Mon 21 Sep 2026 14:13:20 UTC
    foreach ( ["boot/config/shares","boot/config/plugins/fix.common.problems","boot/config/plugins/dockerMan/templates-user","boot/config/pools",
      "mnt/user","mnt/user0","var/log/plugins","var/local/emhttp","var/run","tmp/fix.common.problems","tmp/plugins","etc","proc","root","usr/local/emhttp/state"] as $folder ) {
      self::folder("/$folder");
    }
    chmod("/tmp",01777);
    self::$owners = ["/tmp"=>0];
    # the webgui files that the plugin loads; what they define is in fakes.php
    foreach ( ["dynamix/include/Wrappers.php","dynamix.plugin.manager/include/PluginHelpers.php","dynamix.docker.manager/include/DockerClient.php"] as $file ) {
      self::file("/usr/local/emhttp/plugins/$file","<?php\n");
    }
    self::ini("/etc/unraid-version",["version"=>"7.2.0"]);
    foreach ( ["errors","warnings","otherWarnings","ignored"] as $list ) unset($GLOBALS[$list]);
    $GLOBALS['ignoreList'] = [];
    $GLOBALS['fixSettings'] = ["notifications"=>"all","disableSpinUp"=>"true","hacksPerDay"=>10,"logIgnored"=>"yes","dockerContainerCheck"=>"true"];
    $GLOBALS['autoUpdateOverride'] = $GLOBALS['developerMode'] = $GLOBALS['communityApplicationsInstalled'] = $GLOBALS['dockerRunning'] = $GLOBALS['fromDiagnostics'] = false;
    $GLOBALS['shareList'] = [];
    $GLOBALS['unRaidVars'] = ["mdState"=>"STARTED"];
    $GLOBALS['unRaidVersion'] = "7.2.0";
  }

  # ---- what a test sets up ----

  static function folder(...$paths) { foreach ( $paths as $path ) if ( ! is_dir($path) ) mkdir($path,0777,true); }

  static function file($path,$text="") {
    if ( strpos($path,PLUGIN."/") === 0 ) self::$ownFiles[$path] = true;
    self::folder(dirname($path));
    file_put_contents($path,$text);
  }

  # a folder that is there but cannot be written to, also not by root
  static function broken($path) { self::folder($path); FileWrapper::$broken[] = $path; }

  static function json($path,$data) { self::file($path,json_encode($data)); }

  # a .cfg or .ini file; an array as value makes a section
  static function ini($path,$data) {
    $text = "";
    foreach ( $data as $key => $value ) {
      if ( is_array($value) ) {
        $text .= "[\"$key\"]\n";
        foreach ( $value as $k => $v ) $text .= "$k=\"$v\"\n";
      } else {
        $text .= "$key=\"$value\"\n";
      }
    }
    self::file($path,$text);
  }

  # a user share: its settings file (null: none) and the places that have files of it
  static function share($name,$settings=[],$places=[]) {
    $GLOBALS['shareList'][] = $name;
    self::folder("/mnt/user/$name");
    if ( $settings !== null ) self::ini("/boot/config/shares/$name.cfg",$settings + ["shareUseCache"=>"no","shareInclude"=>"","shareExclude"=>""]);
    foreach ( $places as $place ) self::file("/mnt/$place/$name/file","x");
  }

  static function disks($disks) {
    $all = [];
    foreach ( $disks as $name => $disk ) $all[$name] = $disk + ["name"=>$name,"device"=>"sd".$name[0],"type"=>"Data","status"=>"DISK_OK","fsStatus"=>"Mounted","fsType"=>"xfs","rotational"=>"1","numErrors"=>"0"];
    self::ini("/var/local/emhttp/disks.ini",$all);
  }

  # an installed plugin; $attributes are those of <PLUGIN>.  $where: also "/boot/config/plugins" or "/tmp/plugins" (the update)
  static function plugin($file,$attributes=[],$where="/var/log/plugins") {
    $text = "<?xml version='1.0' standalone='yes'?>\n<PLUGIN";
    foreach ( $attributes + ["name"=>basename($file,".plg"),"version"=>"2026.01.01"] as $key => $value ) $text .= " $key=\"".htmlspecialchars($value)."\"";
    self::file("$where/$file","$text>\n</PLUGIN>\n");
  }

  # a container as DockerClient lists it, and its user template when $template is given (tag => value)
  static function container($name,$data=[],$template=null) {
    $GLOBALS['dockerRunning'] = true;
    self::folder("/var/lib/docker/tmp");
    self::$containers[] = $data + ["Name"=>$name,"Image"=>"owner/$name:latest","Id"=>substr(md5($name),0,12),"Running"=>true,"Volumes"=>[],"Ports"=>[],"NetworkMode"=>"bridge","Cmd"=>""];
    if ( $template !== null ) {
      $path = "/boot/config/plugins/dockerMan/templates-user/my-$name.xml";
      $text = "<?xml version=\"1.0\"?>\n<Container version=\"2\">\n";
      foreach ( $template + ["Name"=>$name,"Repository"=>"owner/$name"] as $tag => $value ) $text .= "  <$tag>".htmlspecialchars($value)."</$tag>\n";
      self::file($path,"$text</Container>\n");
      self::$templates[$name] = $path;
    }
  }

  # what a command prints.  $pattern: a part of the command, or a regular expression between slashes
  static function command($pattern,$output=[],$exitCode=0) { self::$commands[$pattern] = is_callable($output) ? $output : [(array)$output,$exitCode]; }

  # $feed: entries of the application feed
  static function feed($apps,$more=[]) { self::json("/tmp/fix.common.problems/templates.json",$more + ["last_updated_timestamp"=>1,"applist"=>$apps]); }

  static function moderation($data) { self::json("/tmp/fix.common.problems/moderation.json",$data); }

  # ---- used by the fakes ----

  static function run($command) {
    self::$ran[] = $command;
    foreach ( array_reverse(self::$commands,true) as $pattern => $answer ) {
      $match = ( strlen($pattern) > 2 && $pattern[0] === "~" ) ? preg_match($pattern,$command) : strpos($command,$pattern) !== false;
      if ( ! $match ) continue;
      return is_callable($answer) && ! is_array($answer) ? $answer($command) : $answer;
    }
    # plain reads of files give what the file holds
    if ( preg_match('~^(cat|grep) ~',$command) ) return self::shell($command);
    if ( preg_match('~^mkdir -p ([^ ]+)$~',$command,$m) ) { self::folder($m[1]); return [[],0]; }
    return [[],0];
  }

  # Runs cat and grep, also with "| grep ..." or "| tail ..." behind it, with the real tools, on the files of the fake server.  Each word is given
  # to the shell in quotes, so nothing in it can do anything else
  static function shell($command) {
    $command = preg_replace('~ 2>\s*/dev/null~',"",$command);
    $word = '(?:\'[^\']*\'|"[^"$`\\\\]*"|[^\s\'"$`\\\\|&;<>()*?\[\]{}\x7e#!]+)';
    if ( ! preg_match("~^(cat|grep)( +$word)+( *\\| *(grep|tail)( +$word)+)*$~",$command) ) throw new Exception("lib/Server.php does not run this: $command");
    $parts = [];
    preg_match_all("~\\||$word~",$command,$words);
    foreach ( $words[0] as $text ) {
      if ( $text === "|" ) { $parts[] = "|"; continue; }
      if ( $text[0] === "'" || $text[0] === '"' ) $text = substr($text,1,-1);
      if ( $text !== "" && $text[0] === "/" ) $text = FileWrapper::real($text);
      $parts[] = escapeshellarg($text);
    }
    $process = proc_open(["/bin/sh","-c","{ ".implode(" ",$parts)."; } 2>/dev/null"],[0=>["pipe","r"],1=>["pipe","w"]],$pipes);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $code = proc_close($process);
    return [$output === "" ? [] : explode("\n",preg_replace('/\n$/',"",$output)),$code];
  }
}
