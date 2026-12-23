<?php
# Sends the server's paths to the temporary folder.  Every other path is used as it is, so the tests can be loaded.
class FileWrapper {
  public $context;
  private $handle, $list;

  static function on()  { stream_wrapper_unregister("file"); stream_wrapper_register("file",self::class); }
  static function off() { stream_wrapper_restore("file"); }

  static function real($path) {
    $path = preg_replace('~^file://~',"",$path);
    if ( strpos($path,Server::$root) === 0 || strpos($path,REPO."/") === 0 ) return $path;
    if ( strpos($path,PLUGIN."/") === 0 && ! isset(Server::$ownFiles[$path]) ) return PLUGIN_SOURCE.substr($path,strlen(PLUGIN));
    if ( preg_match('~^/(boot|mnt|var|tmp|etc|proc|sys|usr|root|dev|lib|run)(/|$)~',$path) ) return Server::$root.$path;
    return $path;
  }

  private static function call($function,...$arguments) {
    self::off();
    try { return $function(...$arguments); } finally { self::on(); }
  }

  function stream_open($path,$mode,$options,&$opened) {
    $real = self::real($path);
    $quiet = ! ($options & STREAM_REPORT_ERRORS);
    $this->handle = self::call(function() use ($real,$mode,$quiet) {
      if ( ! file_exists($real) && strpbrk($mode,"waxc") === false ) return false;
      return $quiet ? @fopen($real,$mode) : fopen($real,$mode);
    });
    return (bool)$this->handle;
  }
  function stream_read($count) { return fread($this->handle,$count); }
  function stream_write($data) { return fwrite($this->handle,$data); }
  function stream_eof() { return feof($this->handle); }
  function stream_tell() { return ftell($this->handle); }
  function stream_seek($offset,$whence) { return fseek($this->handle,$offset,$whence) === 0; }
  function stream_flush() { return fflush($this->handle); }
  function stream_close() { fclose($this->handle); }
  function stream_stat() { return fstat($this->handle); }
  function stream_lock($operation) { return $operation ? flock($this->handle,$operation) : true; }
  function stream_truncate($size) { return ftruncate($this->handle,$size); }
  function stream_set_option($option,$a,$b) { return false; }
  function stream_metadata($path,$option,$value) {
    $real = self::real($path);
    return self::call(function() use ($real,$option,$value) {
      if ( $option == STREAM_META_TOUCH ) return touch($real,...$value);
      if ( $option == STREAM_META_ACCESS ) return chmod($real,$value);
      return false;
    });
  }
  function url_stat($path,$flags) {
    $real = self::real($path);
    return self::call(function() use ($real,$flags) {
      clearstatcache();
      return ($flags & STREAM_URL_STAT_LINK) ? @lstat($real) : @stat($real);
    });
  }
  function unlink($path) { $real = self::real($path); return self::call(function() use ($real) { return file_exists($real) && unlink($real); }); }
  function rename($from,$to) { $a = self::real($from); $b = self::real($to); return self::call("rename",$a,$b); }
  function mkdir($path,$mode,$options) { $real = self::real($path); return self::call("mkdir",$real,$mode,(bool)($options & STREAM_MKDIR_RECURSIVE)); }
  function rmdir($path,$options) { return self::call("rmdir",self::real($path)); }
  function dir_opendir($path,$options) {
    $real = self::real($path);
    $this->list = self::call(function() use ($real) { return is_dir($real) ? scandir($real) : false; });
    return $this->list !== false;
  }
  function dir_readdir() { $name = current($this->list); next($this->list); return $name; }
  function dir_rewinddir() { reset($this->list); return true; }
  function dir_closedir() { $this->list = null; return true; }
}
