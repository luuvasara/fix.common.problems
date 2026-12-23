<?php
# Runs the tests of one file.  Used by run.php
require __DIR__."/bootstrap.php";

[,$file,$filter] = $argv + ["","",""];
class FixedBug extends Exception {}
$tests = [];
function test($name,$body) {
  global $tests;
  if ( isset($tests[$name]) ) throw new Exception("two tests are named $name");
  $tests[$name] = $body;
}
# A test of what the plugin should do but does not do yet.  It has to fail; once it passes, the bug is fixed and this becomes test()
$bugs = [];
function knownBug($name,$body) { global $bugs; test($name,$body); $bugs[$name] = true; }

require $file;

$passed = $failed = $known = 0;
foreach ( $tests as $name => $body ) {
  if ( $filter !== "" && stripos($name,$filter) === false ) continue;
  Server::reset();
  try {
    $body();
    if ( Server::$phpErrors ) throw new Exception("PHP reported: ".implode("; ",array_unique(Server::$phpErrors)));
    if ( isset($bugs[$name]) ) throw new FixedBug("this passes now: change knownBug() to test()");
    $passed++;
  } catch (Throwable $e) {
    if ( isset($bugs[$name]) && ! ($e instanceof FixedBug) ) { $known++; continue; }
    $failed++;
    $at = "";
    foreach ( array_merge([["file"=>$e->getFile(),"line"=>$e->getLine()]],$e->getTrace()) as $step ) {
      if ( ($step['file'] ?? "") === $file ) { $at = ":".$step['line']; break; }
    }
    echo "FAIL ".basename($file)."$at  $name\n     ".str_replace("\n","\n     ",$e->getMessage())."\n";
  }
}
Server::remove();
echo "RESULT $passed $failed $known\n";
