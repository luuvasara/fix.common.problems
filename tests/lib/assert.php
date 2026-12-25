<?php
# What a test can claim.  A failed claim ends the test.

function show($value) {
  $text = is_string($value) ? "\"$value\"" : json_encode($value,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
  return strlen($text) > 3000 ? substr($text,0,3000)." ..." : $text;
}

function same($expected,$actual,$what="") {
  if ( $expected !== $actual ) throw new Exception(($what ? "$what\n" : "")."expected ".show($expected)."\ngot      ".show($actual));
}
function ok($condition,$what="expected true") { if ( ! $condition ) throw new Exception($what); }

function contains($part,$text,$what="") {
  if ( strpos((string)$text,$part) === false ) throw new Exception(($what ? "$what\n" : "")."expected to find ".show($part)."\nin ".show($text));
}
function lacks($part,$text,$what="") {
  if ( strpos((string)$text,$part) !== false ) throw new Exception(($what ? "$what\n" : "")."did not expect ".show($part)."\nin ".show($text));
}

# The titles that the checks added, as plain text: ["error"=>[...],"warning"=>[...],"other"=>[...],"ignored"=>[...]]
function found() {
  $plain = function($list) { return array_map(function($item) { return html_entity_decode(strip_tags($item['error']),ENT_QUOTES); },$GLOBALS[$list] ?? []); };
  return ["error"=>$plain("errors"),"warning"=>$plain("warnings"),"other"=>$plain("otherWarnings"),"ignored"=>$plain("ignored")];
}

# The check added exactly these: each one is "error|warning|other: a part of the title", in any order
function reports(...$expected) {
  $all = [];
  foreach ( found() as $kind => $titles ) foreach ( $titles as $title ) $all[] = "$kind: $title";
  $left = $all;
  foreach ( $expected as $text ) {
    foreach ( $left as $key => $line ) {
      [$kind,$part] = explode(": ",$text,2);
      if ( strpos($line,"$kind: ") === 0 && strpos($line,$part) !== false ) { unset($left[$key]); continue 2; }
    }
    throw new Exception("expected ".show($text)."\ngot      ".show($all));
  }
  if ( $left ) throw new Exception("did not expect ".show(array_values($left)));
}
function reportsNothing() { reports(); }

# The suggestion that goes with the title that contains $part
function suggestion($part) {
  foreach ( ["errors","warnings","otherWarnings","ignored"] as $list ) {
    foreach ( $GLOBALS[$list] ?? [] as $item ) if ( strpos(strip_tags($item['error']),$part) !== false ) return $item['suggestion'];
  }
  throw new Exception("nothing was reported with ".show($part));
}

function ran($part) { return (bool)array_filter(Server::$ran,function($command) use ($part) { return strpos($command,$part) !== false; }); }

# Runs the same for each case, with empty lists every time.  The message of a failure starts with: with "the case".
# For knownBug(): first a case that works, so that a mistake in the test cannot pass for the bug
function forEachCase($cases,$body) {
  foreach ( $cases as $case ) {
    foreach ( ["errors","warnings","otherWarnings","ignored"] as $list ) unset($GLOBALS[$list]);
    try { $body($case); } catch (Exception $e) { throw new Exception("with ".show($case)."\n".$e->getMessage(),0,$e); }
  }
}
