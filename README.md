# Fix Common Problems

An Unraid plugin that scans the server for common problems and configuration mistakes and suggests a fix for each one it finds. It is installed from Community Applications and appears under **Settings > User Utilities > Fix Common Problems**.

## Support

- **Questions about a warning or error the plugin shows:** start a new topic in [General Support](https://forums.unraid.net/forum/55-general-support/).
- **The plugin itself** (false positives, requests for new checks, problems with the plugin): the [support thread](https://forums.unraid.net/topic/47266-plugin-ca-fix-common-problems/).
- **What a warning means:** [Fix Common Problems: more information](https://forums.unraid.net/topic/120220-fix-common-problems-more-information/). Some results link to their own post there.
- **Bugs in the code:** [GitHub issues](https://github.com/unraid/fix.common.problems/issues).

The first two links are also on the plugin's own page.

## What it does

- **Scan:** runs every check and lists the results as errors, warnings and other comments, each with a suggested fix and, where possible, a button to the setting it refers to.
- **Ignore:** any result can be ignored from the results list. Ignored results stay listed separately and can be restored. The list is kept in `/boot/config/plugins/fix.common.problems/ignoreList.json`.

Settings and the ignore list live in `/boot/config/plugins/fix.common.problems/`.

## Repository layout

| Path | What it is |
|---|---|
| `plugins/fix.common.problems.plg` | The plugin file Unraid installs and checks for updates |
| `source/fix.common.problems/usr/local/emhttp/plugins/fix.common.problems/` | The plugin's files as installed on the server |
| `.../include/tests.php` | The checks |
| `.../scripts/scan.php` | Runs the checks, in the order of its `$tests` list |
| `.../scripts/checkList.php` | The plain-language list of checks |
| `source/fix.common.problems/pkg_build.sh` | Builds the package into `archive/` |
| `archive/` | Released packages |
| `tests/` | The unit tests. They are not part of the package |

## Adding a check

1. Write the check as a function in `include/tests.php`, using `addError()`, `addWarning()` or `addOther()` for its results. Keep the description text the same for the same problem: the ignore list matches on it. Declare the globals the check uses with `global`; the common ones are listed at the top of `tests.php`.
2. Add the function name to the `$tests` list in `scripts/scan.php`, and a line describing it to `scripts/checkList.php`.
3. The plugin supports Unraid 6.7.0 and later (`min` in the `.plg`), so code has to run on the PHP versions those releases ship.
4. Check changed PHP files with `php -l` on PHP 7.2 (the version Unraid 6.7.0 ships, for example the `php:7.2-cli` Docker image) and on a current PHP: a newer PHP accepts syntax that 7.2 cannot parse. Check changed Bash scripts with `bash -n`; `php -l` passes any file without PHP tags.
5. Add tests for the check in `tests/unit/`, and run all of them.

## Unit tests

```bash
php tests/run.php
php tests/run.php Shares
```

The second form runs only the test files with that text in their name. The tests need PHP 8 with the extensions curl, dom, simplexml, tokenizer, posix and ctype, and no Unraid server. So far they have only been run on macOS with PHP 8.5. They run the plugin's own code against a made-up server in a temporary folder: files, commands, downloads and the time all come from the test.

- `tests/lib/Server.php` sets up the server, for example `Server::share()` or `Server::command()`.
- `tests/lib/assert.php` has the comparisons, for example `reports("warning: ...")`.
- A PHP warning or notice in the plugin's code fails the test. The exception is undefined keys and variables in `scripts/extendedTest.php`.
- `knownBug()` describes how something should work that does not work yet, and names the text its failure has to contain. It does not fail the run. Once the bug is fixed it does, until you change it to `test()`.

## Licence

GPL-2.0, see [LICENSE](LICENSE).
