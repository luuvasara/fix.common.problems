<?php
# The fake server that the tests run on.
#
# The plugin's code is used as it is.  Its paths (/boot, /mnt, /var, ...) are sent to a temporary folder by a replacement for
# PHP's file:// handler, and commands, downloads, the clock and so on go to lib/fakes.php.  A write anywhere else is refused, also to the plugin's source.
# Classes that open files themselves, such as SQLite3, and proc_open() are not covered: the plugin does not use them.

define("REPO",dirname(__DIR__,2));
define("PLUGIN","/usr/local/emhttp/plugins/fix.common.problems");
define("PLUGIN_SOURCE",REPO."/source/fix.common.problems".PLUGIN);

require __DIR__."/FileWrapper.php";
require __DIR__."/Server.php";
require __DIR__."/fakes.php";
require __DIR__."/assert.php";
require __DIR__."/script.php";

Server::start();
set_error_handler(function($number,$message,$file,$line) {
  if ( error_reporting() & $number ) Server::$phpErrors[] = "$message (".basename($file).":$line)";
  return true;
});
