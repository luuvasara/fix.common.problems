<?php
# Unit tests for Fix Common Problems.   php tests/run.php [part of a file or test name]
#
# Each tests/unit/*Test.php runs in its own PHP process, several at a time, against a fake server (see lib/bootstrap.php).
# Needs PHP 8.0 or later: functions named in disable_functions can only be defined again since then.

if ( PHP_VERSION_ID < 80000 ) { fwrite(STDERR,"The unit tests need PHP 8.0 or later\n"); exit(2); }

foreach ( ["curl","dom","simplexml","tokenizer","posix","ctype"] as $extension ) {
  if ( ! extension_loaded($extension) ) { fwrite(STDERR,"The unit tests need the PHP extension $extension\n"); exit(2); }
}

$filter = $argv[1] ?? "";
require __DIR__."/lib/php-options.php";

$files = glob(__DIR__."/unit/*Test.php");
$byFile = array_values(array_filter($files,function($file) use ($filter) { return $filter !== "" && stripos(basename($file),$filter) !== false; }));
if ( $byFile ) { $files = $byFile; $filter = ""; }

# Every test process makes its fake server in this folder
$temp = realpath(sys_get_temp_dir())."/fcp-test-".getmypid();
mkdir($temp);
function removeFolder($path) {
  if ( is_dir($path) && ! is_link($path) ) {
    foreach ( array_diff(scandir($path),[".",".."]) as $name ) removeFolder("$path/$name");
    @rmdir($path);
  } else @unlink($path);
}
register_shutdown_function(function() use ($temp) {
  global $running;
  foreach ( $running as [,$process] ) { proc_terminate($process,9); proc_close($process); }
  removeFolder($temp);
});
if ( function_exists("pcntl_async_signals") ) {
  pcntl_async_signals(true);
  foreach ( [SIGINT,SIGTERM,SIGHUP] as $signal ) pcntl_signal($signal,function() { exit(130); });
}

$queue = $files; $running = []; $passed = $failed = $known = $skipped = 0; $broken = [];
while ( $queue || $running ) {
  while ( $queue && count($running) < 6 ) {
    $file = array_shift($queue);
    $out = tmpfile();
    $process = proc_open(array_merge([PHP_BINARY],fcpTestPhpOptions(),[__DIR__."/lib/run-file.php",$file,$filter,$temp]),[0=>["file","/dev/null","r"],1=>$out,2=>$out],$pipes);
    $running[] = [$file,$process,$out,microtime(true)];
  }
  foreach ( $running as $key => [$file,$process,$out,$start] ) {
    $status = proc_get_status($process);
    if ( $status['running'] && microtime(true) - $start < 120 ) continue;
    if ( $status['running'] ) proc_terminate($process,9);
    rewind($out);
    $text = stream_get_contents($out);
    if ( preg_match('/^RESULT (\d+) (\d+) (\d+) (\d+) (\d+)$/m',$text,$m) && $m[5] > 0 && ! $status['running'] && $status['exitcode'] === 0 ) {
      $passed += $m[1]; $failed += $m[2]; $known += $m[3]; $skipped += $m[4];
      $text = str_replace($m[0]."\n","",$text);
    } else {
      $broken[] = basename($file);
      $text .= "\n".basename($file).": stopped before the end, or has no tests\n";
    }
    if ( trim($text) !== "" ) echo $text;
    unset($running[$key]);
  }
  usleep(20000);
}
echo "$passed passed, $failed failed".($known ? ", $known known bugs" : "").($skipped ? ", $skipped skipped" : "").($broken ? ", not complete: ".implode(", ",$broken) : "")."\n";
if ( ! $passed && ! $failed && ! $known && ! $skipped && ! $broken ) echo "No test matches\n";
exit($failed || $broken || ! ($passed + $known + $skipped) ? 1 : 0);
