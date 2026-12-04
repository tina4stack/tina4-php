# Task: the full PHP suite runs green on Windows

**Outcome:** on the Windows 11 maintainer box, `vendor/bin/phpunit` runs to the end with
`TINA4_REQUIRE_SERVICES=1`: no hang, zero failures, and every remaining skip carries a
machine-readable `[needs:...]` tag that CI Linux supplies. Linux CI stays green.

## Scope
- [ ] Find the test that never returns (the hang at ~3721 / 7391) and why
- [x] `composer install` without `--ignore-platform-reqs`: the one failing requirement is
      `mongodb/mongodb 2.4.2 -> ext-mongodb ^2.4`; the box had only an un-enabled 2.1.1 DLL.
      Lab fix (no repo change): official php_mongodb 2.4.1 (8.4 TS vs17 x64), loaded per run
      through `PHP_INI_SCAN_DIR`
- [x] `TestServer::startScript()` used `exec` (a POSIX shell builtin) on Windows
- [x] `/dev/null` in proc_open descriptors and shell strings (tests): `Tina4\Shell::nullDevice()`
- [x] Framework: `2>/dev/null` and drive-blind `cd DIR &&` in DevAdmin + MCP git/composer/php
      shell strings -> `Tina4\Shell` (`discardStderr()`, `inDirectory()`), `where` vs `which`
      in `bin/tina4php`
- [x] Unix socket-pair tests: PHP's Windows socketpair() emulation is AF_INET-only
      (WSAENOPROTOOPT for AF_UNIX) -> `SocketPair::create()`; no skip
- [x] Symlink tests: PHP's Windows symlink() never passes
      SYMBOLIC_LINK_FLAG_ALLOW_UNPRIVILEGED_CREATE and refuses a missing target
      (php-src win32/ioutil.c) -> `TestLink::symlink()` falls back to `mklink`, else
      `[needs:symlink-privilege]`; `vendor/` links use a junction (`TestLink::directory()`)
- [x] `SIGTERM`/`SIGKILL` are ext-pcntl constants -> `PosixSignal::TERM/KILL` in tests
      (NOT defined globally: the framework reads `defined('SIGTERM')`)
- [x] Hand-built child envs lacked `SystemRoot` (Winsock cannot initialise) -> `ChildEnv::platform()`
- [x] `PhpChild` read the compile-time conf.d only; now the files PHP actually scanned
      (`php_ini_scanned_files()`), and `php_X.dll` names normalise to `X`
- [x] `ServerLargeResponseTest` forked a slow reader (pcntl) -> a real child process; no skip
- [x] Test hygiene: `AITest` wrote the developer's REAL `~/.claude/skills` and ran a real
      `pip install --upgrade tina4-ai` -> temp HOME/USERPROFILE/PIP_TARGET, with a regression check
- [ ] Every other Windows-only failure (list below as found)
- [ ] Full suite with lab services and `TINA4_REQUIRE_SERVICES=1`

## Parity
| Pattern | Python | PHP | Ruby | Node |
|---------|--------|-----|------|------|
| `2>/dev/null` / `cd` in framework shell strings | subprocess(cwd=) | fixed (Shell) | tbc | tbc |
| AI-install tests write real HOME / run pip | tbc | fixed | tbc | tbc |

## Tests
- `tests/ShellTest.php`: real shells; `2>/dev/null` negative control on Windows; cross-drive `cd /d`
- `AITest::testInstallAllWritesGlobalSkillsUnderTheScratchHomeNotTheRealOne`
- `ServerLargeResponseTest::testLargePayloadSurvivesFullSendBuffer` now runs on every OS

## Bugs
- Framework: `Tina4/DevAdmin.php` + `Tina4/Bootstrap/MCP.php` git status/branch/toplevel read
  "not a git repo" on Windows (`2>/dev/null` stopped cmd.exe before git ran); dev-admin
  test/migrate/seed/composer ran in the wrong directory across drives (`cd` without `/d`);
  `vendor/bin/phpunit` was executed directly (not runnable on Windows) -> `php vendor/bin/phpunit`.

## Commits

## Status
In progress.
