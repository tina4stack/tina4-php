# Task: the full PHP suite runs green on Windows

**Outcome:** on the Windows 11 maintainer box, `vendor/bin/phpunit` runs to the end with the lab
services and `TINA4_REQUIRE_SERVICES=1`: no hang, zero failures, and every remaining skip carries a
machine-readable `[needs:...]` tag that CI Linux supplies. Linux CI stays green.

## Scope
- [x] The ~50% hang (no services): `LegacyEnvGuardTest` read `php -S` stderr from a pipe after
      `stream_set_blocking(false)`; Windows pipes cannot be non-blocking, so the read waited for a
      server that never exits (stalled at 3904/7392). stderr now goes to a file
- [x] The services hang: `FirebirdWriteVisibilityTest` pdo leg blocked forever in `DROP TABLE` behind the
      native leg's still-open attachment (MON$ATTACHMENTS / MON$TRANSACTIONS, lock timeout -1).
      ext-interbase 5.x keeps the last-opened link as its default link, so `ibase_close($link)`
      only dropped a reference. Fixed in `FirebirdAdapter::releaseSharedLink()`
- [x] `composer install` needed `--ignore-platform-reqs`: the one failing requirement was
      `mongodb/mongodb 2.4.2 -> ext-mongodb ^2.4` (box had an un-enabled 2.1.1 DLL). Lab fix, no
      repo change: official php_mongodb 2.4.1 (8.4 TS vs17 x64, SHA256 verified), loaded per run
      via `PHP_INI_SCAN_DIR`; plain `composer install` now passes
- [x] `TestServer` used the POSIX `exec` builtin -> argv on Windows (and in four other suites)
- [x] `/dev/null` in descriptors and shell strings -> `Tina4\Shell::nullDevice()`
- [x] Socket pairs: PHP's Windows socketpair() is AF_INET-only -> `SocketPair::create()`, no skip
- [x] Symlinks: PHP's Windows symlink() never passes the unprivileged flag and refuses a missing
      target -> `TestLink::symlink()` (mklink fallback, else `[needs:symlink-privilege]`);
      vendor links are junctions (`TestLink::directory()`)
- [x] SIGTERM/SIGKILL are ext-pcntl constants -> `PosixSignal` (not defined globally)
- [x] Hand-built child envs lacked SystemRoot (no Winsock) -> `ChildEnv::platform()`
- [x] `PhpChild` read the compile-time conf.d -> `php_ini_scanned_files()`; `php_X.dll` names
- [x] Coordinates: MSSQL (`MssqlTestEnv`, lab URL carries ADR-0113 `trustServerCertificate=true`),
      S3 (`TINA4_TEST_S3_URL`), Redis/Valkey/memcached/Mongo/MQTT (`ServiceEnv`)
- [x] Test hygiene: AITest wrote the real `~/.claude/skills` and ran a real `pip install` ->
      temp HOME/USERPROFILE/PIP_TARGET, regression check
- [x] Every other Windows-only failure found by the runs (see Bugs)
- [x] Full suite with lab services, `TINA4_REQUIRE_SERVICES=1`: run #10 7518 tests, 0 failures,
      0 errors, 131 skipped, 43:52, no hang. Gate: 27 graph cases unexcused pending the driver
      decision (neo4j/memgraph/arango PHP clients are composer `suggest` only); the AI-port case it
      also flagged is fixed since

## Parity
| Pattern | Python | PHP | Ruby | Node |
|---------|--------|-----|------|------|
| netstat holder parsing (exact local port) | fixed (W-python) | fixed | relayed | relayed |
| boot probe on the bind host, exclusive on Windows | fixed (W-python) | fixed | relayed | relayed |
| replace-over-open-file (SecretFile) | relayed | fixed | relayed | relayed |
| AI-install tests writing real HOME / pip | relayed | fixed | relayed | relayed |

## Tests (new or made to run on Windows; red-before measured on Windows)
- `ShellTest`, `PortBindTest` (4/6 red before), `BootPortProbeTest` (both cases red before),
  `FirebirdLinkReleaseTest` (red before), `PortTakeoverContractTest` neighbour-port + netstat cases
  (red before), `AITest` scratch-HOME check, `ServerLargeResponseTest` (fork -> real child),
  `SecretFilePermissionsTest` / `ServeNativeSessionTest` / `TestServerContractTest` now run on Windows

## Bugs (framework, all fixed)
- `FirebirdAdapter`: final close left the native attachment open (the suite hang; deadlocks)
- `PortBind` (new): on Windows `stream_socket_server()` bound on top of a listening port
  (SO_REUSEADDR); used by Server, AI port, siblings, TcpService, WebSocket, findAvailablePort, bindable
- `App::findAvailablePort`: probed 127.0.0.1 not the bind host; listening probe dropped boot clients
- `PortTakeover`: netstat matched ":port" anywhere; Windows kill was a no-op reporting KILLED
- `DevAdmin` / `MCP`: `2>/dev/null` and drive-blind `cd` in shell strings; MCP rel paths had `\`
  so the post-write `php -l` never ran; phpunit was executed directly
- `SecretFile::update`: renamed over an open file (fails on Windows): dev secret never persisted
- `bin/tina4php`: `tina4Which` never found .bat/.cmd; lint printed `src\Bad.php`
- `App::openBrowser`: `start "url"` opened a titled console, not a browser
- `Docs::search`: walked every framework file per search (50ms budget broken on NTFS)
- `MSSQLAdapter` (sqlsrv): LoginTimeout does not bound the TCP connect (23.6s for a 2s bound);
  the preflight connect now does
- [x] `DevAdmin` deps/install and scaffold/run built a cmd/sh string around request values; they
  now start composer / `tina4php generate` from an argv list (`Shell::run`), no shell. The old
  allowlist + escapeshellarg already kept a name to one argument (the quoted mutant stays green);
  the unquoted string shape is red in `ShellTest::testDependencyInstallKeepsThePackageNameAsOneArgument`
- Not fixed, environment: psqlODBC driver absent (`[needs:odbc-driver]`), no pdo_dblib build for
  Windows (`[needs:runtime=pdo_dblib]`), Developer Mode off (`[needs:symlink-privilege]`)

## Commits
a14368f3  Make framework shell strings portable to cmd.exe
5cc74451  Match the port takeover holder by its exact local port on Windows
8b7fa2be  Read the S3 test coordinate from TINA4_TEST_S3_URL
e4228a59  Keep AITest off the developer's real HOME and Python
d30b4e33  Make the test harness run on Windows without skips
41e3eecc  Report MCP file paths with forward slashes on Windows
b17b08d7  Tag ODBC cases [needs:odbc-driver] when the host lacks the DSN's driver
98213ab6  Run the port-reclaim session case on Windows
93edb762  Build every MSSQL test connection from one shared coordinate
f9b54622  Read Redis/Valkey/memcached/Mongo/MQTT test coordinates from TINA4_TEST_*
3fd75d0d  Find .bat/.cmd tools on PATH on Windows; report lint paths with /
7459196a  Spawn test servers as argv, not 'exec ...' shell strings
51df7686  Restore LF line endings in MCP.php and PortTakeover.php
dde468e9  Probe the boot port by binding without listening
72b2b958  Give the stream early-close case a server of its own
1981c89f  Install the delegated-command test client as tina4.cmd on Windows
8e9e30e9  Persist an updated credential file on Windows
6dac0417  Give the PGPASSWORD case a child with the variable from birth
7873131a  Detach the native Firebird link on the final close (the suite hang)
a99996bc  Refuse a port another socket listens on, on Windows too
0d72a571  Probe the boot port on the host the server binds
7606c464  Open the browser on Windows with explorer, not 'start "url"'
c761c0de  Pin test servers' error_log to stderr; inspect the pid on Windows too
bc6a3e2c  Walk the framework tree for Docs reindexing at most every 2s
0b184184  Compare log paths by path, not slash style; tag the dblib leg on Windows
f1498093  Update the Windows test-suite plan
afe4611d  Bound the MSSQL (sqlsrv) TCP connect by TINA4_DATABASE_CONNECT_TIMEOUT
494dda16  Split PortBind and SecretFile so the metrics ratchet holds
f94cc538  Follow the port the server names in the stale-listener case
5564c177  Start the MSSQL TLS-option cases from the coordinate without its query
4b199657  Run the suite with memory_limit=-1, as CI already does
5c18597d  Tag the absolute-exptime case when memcached's clock is out of sync
d0bcc5ad  Send the memcached stats command with its CRLF terminator
1a04460c  Honour the coordinate's Redis/Valkey database index in tests
bf3b260c  Read server RSS and error_log output portably in two suites
2bff329a  Fix the PHP suite's hang on Windows: LegacyEnvGuardTest read a live pipe
f14ab898  Run every Kafka integration case on Windows, without pcntl
314f4876  Run the logger and live-reload contract cases on Windows
919d8823  Spawn the no-driver probe by argv; MSSQL readback via the shared coordinate
73286b22  Session tests: platform env for listeners, canonical Redis/Valkey coordinates
71191124  Run the SQLite absolute-path cases on Windows
8e842612  Exclude the env contract fixture from its own scan on Windows too
82a51438  Canonical Redis/RabbitMQ coordinates and portable shell in four suites
89cd4a6a  Run the mail TLS cases on Windows
10593b35  S3 retry cases without fork; tag the POSIX-only server modes
dfd8bc26  Reserve the AI test port with the server port in debug socket apps

## Status
Fixes complete; run #10 (lab, gate on) is green apart from the 27 graph-driver cases awaiting a
dependency decision. Linux CI on php#450 pending (org runner queue).
