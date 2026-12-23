<?php
# PHP functions that reach outside the test.  They are switched off, and lib/fakes.php defines them again.
function fcpTestPhpOptions() {
  $replaced = ["exec","shell_exec","passthru","glob","disk_free_space","disk_total_space","dns_get_record","gethostbynamel",
    "curl_init","curl_setopt","curl_setopt_array","curl_exec","curl_getinfo","curl_close",
    "time","date","sleep","posix_getpwuid","posix_getgrgid","fileowner","filegroup","header"];
  return ["-n","-d","short_open_tag=1","-d","memory_limit=512M","-d","date.timezone=UTC","-d","error_reporting=".E_ALL,
    "-d","display_errors=stderr","-d","opcache.enable_cli=0","-d","disable_functions=".implode(",",$replaced)];
}
