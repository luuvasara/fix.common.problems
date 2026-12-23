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
# A test of what the plugin should do but does not do yet.  It has to fail, with $failure in the message; once it passes, the bug is
# fixed and this becomes test().  When PHP reports something too, $failure is an array that also names that
$bugs = [];
function knownBug($name,$failure,$body) { global $bugs; test($name,$body); $bugs[$name] = $failure; }
# ends a test that this computer cannot run
class Skipped extends Exception {}
function skip($why) { throw new Skipped($why); }

require $file;

$passed = $failed = $known = $skipped = 0;
if ( Server::$phpErrors ) { $failed++; echo "FAIL ".basename($file)."  while it was loaded\n     PHP reported: ".implode("; ",array_unique(Server::$phpErrors))."\n"; }
foreach ( $tests as $name => $body ) {
  if ( $filter !== "" && stripos($name,$filter) === false ) continue;
  Server::reset();
  try {
    $body();
    if ( Server::$phpErrors ) throw new Exception("PHP reported: ".implode("; ",array_unique(Server::$phpErrors)));
    if ( isset($bugs[$name]) ) throw new FixedBug("this passes now: change knownBug() to test()");
    $passed++;
  } catch (Skipped $e) {
    $skipped++;
  } catch (Throwable $e) {
    $why = $e->getMessage();
    if ( isset($bugs[$name]) && ! ($e instanceof FixedBug) ) {
      $php = implode("; ",array_unique(Server::$phpErrors));
      $in = function($text) { return function($part) use ($text) { return strpos($text,$part) !== false; }; };
      $texts = (array)$bugs[$name];
      if ( array_filter($texts,$in("$why\n$php")) == $texts && array_filter($texts,$in($why)) && ( $php === "" || array_filter($texts,$in($php)) ) ) { $known++; continue; }
      if ( $php !== "" && strpos($why,$php) === false ) $why .= "\nPHP reported: $php";
      $why = "this known bug fails in another way than ".show($bugs[$name])."\n$why";
    }
    $failed++;
    $at = "";
    foreach ( array_merge([["file"=>$e->getFile(),"line"=>$e->getLine()]],$e->getTrace()) as $step ) {
      if ( ($step['file'] ?? "") === $file ) { $at = ":".$step['line']; break; }
    }
    echo "FAIL ".basename($file)."$at  $name\n     ".str_replace("\n","\n     ",$why)."\n";
  }
}
Server::remove();
echo "RESULT $passed $failed $known $skipped ".count($tests)."\n";
