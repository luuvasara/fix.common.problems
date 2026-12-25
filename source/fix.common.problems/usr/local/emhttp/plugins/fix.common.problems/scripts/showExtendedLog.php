<?
# the log has names of files in it: nothing in it may run, also when an older version wrote it
header("Content-Security-Policy: sandbox; default-src 'none'");
readfile("/tmp/fix.common.problems/extendedLog");
?>