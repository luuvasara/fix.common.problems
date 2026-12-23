<?php
# Runs a script of the plugin (scripts/*.php, or the page actions of fixExec.php) as if PHP had started it, more than once per
# process: its variables are the global ones, exit ends only the script, and functions it defined before are left out.
class ScriptExit extends Exception { public $status; function __construct($status=null) { parent::__construct("exit"); $this->status = $status; } }

function extractGlobals($values) { foreach ( $values as $name => $value ) $GLOBALS[$name] = $value; }

function runScript($file,$arguments=[]) {
  $GLOBALS['argv'] = array_merge([$file],$arguments);
  $source = preg_replace('/^#!.*\n/',"",file_get_contents(strpos($file,"/") === 0 ? $file : PLUGIN."/$file"));
  $tokens = token_get_all($source);
  $code = ""; $variables = []; $skip = null; $depth = 0;
  foreach ( $tokens as $i => $token ) {
    [$id,$text] = is_array($token) ? $token : [null,$token];
    if ( $skip === null && $depth == 0 && $id === T_FUNCTION && ($tokens[$i+2][0] ?? null) === T_STRING && function_exists($tokens[$i+2][1]) ) { $skip = 0; continue; }
    $open = $text === "{" || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES;
    if ( $skip !== null ) {
      if ( $open ) $skip++;
      if ( $text === "}" && --$skip == 0 ) $skip = null;
      continue;
    }
    if ( $open ) $depth++;
    if ( $text === "}" ) $depth--;
    if ( $id === T_VARIABLE && ! in_array($text,['$_POST','$_GET','$_SERVER','$GLOBALS','$this']) ) $variables[$text] = true;
    if ( $id === T_EXIT ) {
      $next = $tokens[$i+1] ?? null;
      $code .= $next === "(" ? "throw new ScriptExit" : "throw new ScriptExit()";
      continue;
    }
    if ( $depth == 0 && $id === T_STRING && $text === "extract" ) $text = "extractGlobals";
    $code .= $text;
  }
  $run = function() use ($code,$variables) { eval(($variables ? "global ".implode(",",array_keys($variables)).";" : "")." ?>".$code); };
  $status = 0;
  ob_start();
  try { $run(); } catch (ScriptExit $e) { $status = $e->status; } finally { $output = ob_get_clean(); }
  return [$output,$status];
}
