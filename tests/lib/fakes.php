<?php
# PHP functions that would reach outside the test (see php-options.php), and the parts of the Unraid webgui that the plugin loads.

function exec($command,&$output=null,&$exitCode=null) {
  [$lines,$exitCode] = Server::run($command);
  $output = array_merge((array)$output,$lines);
  return $lines ? rtrim(end($lines)) : "";
}
function shell_exec($command) { [$lines] = Server::run($command); return $lines ? implode("\n",$lines)."\n" : null; }
function passthru($command,&$exitCode=null) { [,$exitCode] = Server::run($command); return null; }

function glob($pattern,$flags=0) {
  $folder = dirname($pattern);
  if ( ! is_dir($folder) ) return [];
  $found = [];
  foreach ( array_diff(scandir($folder),[".",".."]) as $name ) if ( fnmatch(basename($pattern),$name,FNM_PERIOD) ) $found[] = "$folder/$name";
  return $found;
}

function disk_free_space($path)  { return Server::$space[$path][0] ?? 5e11; }
function disk_total_space($path) { return Server::$space[$path][1] ?? 1e12; }
function dns_get_record($host,$type=0) { return array_map(function($ip) use ($host) { return ["host"=>$host,"type"=>"A","ip"=>$ip]; },Server::$dns[$host] ?? []); }
function gethostbynamel($host) { return Server::$dns[$host] ?? false; }

function time() { return Server::$now; }
function date($format,$time=null) { return gmdate($format,$time ?? Server::$now); }
function sleep($seconds) { return 0; }
function header($text) { Server::$headers[] = $text; }
function posix_getpwuid($id) { return ["name"=>$id == 99 ? "nobody" : "root"]; }
function posix_getgrgid($id) { return ["name"=>$id == 100 ? "users" : "root"]; }
function fileowner($path) { return Server::$owners[$path] ?? 99; }
function filegroup($path) { return 100; }

function curl_init($url=null) { return (object)["options"=>$url === null ? [] : [CURLOPT_URL=>$url],"code"=>0,"url"=>$url]; }
function curl_setopt($curl,$option,$value) { $curl->options[$option] = $value; return true; }
function curl_setopt_array($curl,$options) { $curl->options = $options + $curl->options; return true; }
function curl_exec($curl) {
  $url = $curl->options[CURLOPT_URL];
  Server::$fetched[] = $url;
  if ( isset($curl->options[CURLOPT_UNIX_SOCKET_PATH]) ) { Server::$fetched[] = $curl->options[CURLOPT_POSTFIELDS] ?? ""; return ""; }
  $answer = Server::$urls[$url] ?? false;
  if ( $answer instanceof Closure ) $answer = $answer($curl);
  if ( ! is_array($answer) ) $answer = [$answer === false ? 0 : 200,[],$answer];
  [$curl->code,$headers,$body] = $answer;
  $curl->url = $headers['location'] ?? $url;
  if ( isset($curl->options[CURLOPT_HEADERFUNCTION]) ) foreach ( $headers as $name => $value ) $curl->options[CURLOPT_HEADERFUNCTION]($curl,"$name: $value\r\n");
  return $body;
}
function curl_getinfo($curl,$option=null) { return $option === CURLINFO_EFFECTIVE_URL ? $curl->url : $curl->code; }
function curl_close($curl) {}

# ---- the Unraid webgui.  Its files are not in this repository, so the parts that are used are written again here ----

class DockerClient {
  function getDockerContainers() { return Server::$containers; }
  # docker lists every mount of a container in Mounts; those of --mount are not in Volumes
  function getDockerJSON($url) {
    return array_map(function($container) {
      $mounts = $container['Mounts'] ?? [];
      foreach ( $container['Volumes'] ?? [] as $volume ) {
        $part = explode(":",$volume);
        $mounts[] = ["Type"=>"bind","Source"=>$part[0],"Destination"=>$part[1],"RW"=>! in_array("ro",explode(",",$part[2] ?? ""))];
      }
      return ["Names"=>["/{$container['Name']}"],"Mounts"=>$mounts];
    },Server::$containers);
  }
}
class DockerTemplates {
  function getUserTemplate($name) { return Server::$templates[$name] ?? false; }
  function getAllInfo($reload=false) { return Server::$templateInfo; }
}

function plugin($method,$path="") {
  if ( ! is_file($path) ) return false;
  $xml = @simplexml_load_string(file_get_contents($path));
  return $xml && isset($xml[$method]) ? (string)$xml[$method] : false;
}
function parse_plugin_cfg($plugin) {
  $read = function($file) { return is_file($file) ? parse_ini_file($file) : []; };
  return array_merge($read("/usr/local/emhttp/plugins/$plugin/default.cfg"),$read("/boot/config/plugins/$plugin/$plugin.cfg"));
}

Server::$ownFiles = [];
