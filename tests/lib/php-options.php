<?php
# PHP functions that reach outside the test.  They are switched off, and lib/fakes.php defines them again.
function fcpTestPhpOptions() {
  $replaced = ["exec","shell_exec","passthru","glob","disk_free_space","disk_total_space","dns_get_record","gethostbynamel",
    "curl_init","curl_setopt","curl_setopt_array","curl_exec","curl_getinfo","curl_close",
    "time","date","sleep","posix_getpwuid","posix_getgrgid","fileowner","filegroup","header"];
  # these are not replaced: a test that gets to one of them fails
  $refused = ["system","popen","pcntl_exec","mail","fsockopen","pfsockopen","stream_socket_client","link","symlink",
    "tempnam","posix_mkfifo","error_log","gethostbyname","checkdnsrr","stream_socket_server","socket_create"];
  return ["-d","auto_prepend_file=","-d","auto_append_file=","-d","log_errors=0","-d","error_log=","-d","open_basedir=","-d","xdebug.mode=off","-d","short_open_tag=1","-d","memory_limit=512M","-d","date.timezone=UTC","-d","error_reporting=".E_ALL,
    "-d","display_errors=stderr","-d","opcache.enable_cli=0","-d","disable_functions=".implode(",",array_merge($replaced,$refused))];
}
