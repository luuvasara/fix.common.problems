<?php
# Checks of the code itself

function sources() {
  static $files = [];
  if ( ! $files ) foreach ( ["include/*.php","scripts/*.php","*.page"] as $pattern ) $files = array_merge($files,glob(PLUGIN_SOURCE."/$pattern"));
  return $files;
}
# the PHP tokens of a file; a .page file has a header above its first ---
function phpTokens($file) { $text = file_get_contents($file); return token_get_all(substr($file,-5) == ".page" ? explode("---\n",$text,2)[1] ?? $text : $text); }

test("every PHP file can be parsed",function() {
  ok(count(sources()) > 15);
  foreach ( sources() as $file ) {
    $text = file_get_contents($file);
    try { token_get_all(substr($file,-5) == ".page" ? explode("---\n",$text,2)[1] : $text,TOKEN_PARSE); } catch (ParseError $e) { throw new Exception(basename($file).":".$e->getLine()." ".$e->getMessage()); }
  }
});
test("nothing is used that PHP 7.2 does not have",function() {   # Unraid 6.7, the oldest version that the plugin supports, has PHP 7.2
  $functions = ["array_key_first","array_key_last","is_countable","hrtime","str_contains","str_starts_with","get_debug_type","mb_str_split","array_is_list","array_find","array_any","array_all","json_validate"];
  $tokens = ["T_FN","T_MATCH","T_COALESCE_EQUAL","T_NULLSAFE_OBJECT_OPERATOR","T_ATTRIBUTE","T_ENUM","T_READONLY"];
  foreach ( sources() as $file ) {
    $all = phpTokens($file);
    foreach ( $all as $i => $token ) {
      if ( ! is_array($token) ) continue;
      $used = in_array(token_name($token[0]),$tokens) || ( $token[0] === T_STRING && in_array(strtolower($token[1]),$functions) && ($all[$i+1] ?? "") === "(" );
      ok(! $used,basename($file).":".$token[2]." uses ".$token[1]);
    }
  }
});
test("every button on the settings page calls a function that exists",function() {
  $page = file_get_contents(PLUGIN_SOURCE."/FixProblems.page");
  preg_match_all('/\son(?:click|change|input)=[\'"](\w+)\(/',preg_replace('/<!--.*?-->/s',"",$page),$calls);
  ok(count($calls[1]) > 8);
  $webgui = ["done","openBox"];   # these come from the Unraid webgui
  foreach ( array_diff(array_unique($calls[1]),$webgui) as $name ) ok(strpos($page,"function $name(") !== false,"$name() does not exist");
});
test("every setting on the page is loaded, sent and saved",function() {
  $page = file_get_contents(PLUGIN_SOURCE."/FixProblems.page"); $save = file_get_contents(PLUGIN_SOURCE."/include/fixExec.php");
  foreach ( ["frequency","notifications","disableSpinUp","hacksPerDay","logIgnored","dockerContainerCheck","excludedPerms"] as $name ) {
    same(1,preg_match_all("/id='$name'/",$page),$name); contains("$(\"#$name\").val(<?=",str_replace('val("<?=','val(<?=',$page)); contains("$name:$name",$page); contains("\$settings['$name']",$save);
  }
});
test("every limit on the page is loaded and sent",function() {
  $page = file_get_contents(PLUGIN_SOURCE."/FixProblems.page");
  preg_match_all("/id='(\w+)' class='fillLimit'/",$page,$limits);
  same(["varLogWarning","varLogError","dockerWarning","dockerError","rootfsWarning","rootfsError"],$limits[1]);
  foreach ( $limits[1] as $name ) {
    contains("$(\"#$name\").val(\"<?=\$settings['$name']?>\")",$page); contains("$name:$name",$page);
  }
});
test("the plugin file can be read, and its package is in the archive",function() {
  $xml = simplexml_load_string(file_get_contents(REPO."/plugins/fix.common.problems.plg"),"SimpleXMLElement",LIBXML_NOENT);
  ok($xml !== false);
  $version = (string)$xml['version']; ok(preg_match('/^\d{4}\.\d{2}\.\d{2}[a-z]?$/',$version),$version);
  $package = REPO."/archive/fix.common.problems-$version-x86_64-1.txz"; ok(is_file($package),"no package of $version");
  contains(md5_file($package),file_get_contents(REPO."/plugins/fix.common.problems.plg")); contains("###$version",(string)$xml->CHANGES);
});
