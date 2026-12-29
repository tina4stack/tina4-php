# Task: zero skipped tests in every CI job

**Outcome:** every CI job runs every test it selects, with `--fail-on-skipped`, and a test
that needs what another job provides is relocated there by group, so no job reports a skip.

## Scope
- [x] Print every skip and its reason in every run (`displayDetailsOnSkippedTests`)
- [x] test: live Firebird 5.0.2 (ext-interbase + pdo_firebird) - 155 skips
- [x] test: Keycloak 26.0 with the lab's tina4-contract realm (real OIDC) - 10 skips
- [x] swoole: group `swoole` runs there, excluded elsewhere - 7 skips
- [x] mssql-sqlsrv: new job, ODBC Driver 18 + ext-sqlsrv, group `sqlsrv` - 1 skip
- [x] graph: ext-grpc + the Ultipa driver for the connect-timeout case - 1 skip
- [x] graph: live Ultipa cases left to the lab (licence forbids a hosted runner), announced - 10 skips
- [x] firebird job retired: its files run in test, which has every engine - 99 skips
- [x] `--fail-on-skipped` on test, cache-driver, graph, swoole, mssql-sqlsrv
- [ ] php-compat (8.2 / 8.5 / 8.6 / 8.6 ZTS): ~550 skips per leg, see Bugs

## Parity
| Job | Before | After |
|-----|--------|-------|
| test | 174 | 0 |
| firebird | 99 | retired (runs in test) |
| graph | 11 | 0 (10 Ultipa cases on the lab) |
| swoole | 0 | 0 |
| cache-driver | 0 | 0 |
| mssql-sqlsrv | - | 0 |
| php-compat x4 | 561 | 552 (open) |

## Tests
- [x] Swoole leg of AppInvokeSessionCookieTest is its own method in group swoole
- [x] sqlsrv leg of ExecuteReturnsRowsContractTest is its own method in group sqlsrv
- [x] GraphTest data sets named after the engine (`--filter '@ultipa'`)

## Bugs
- [ ] php-compat runs the whole suite with only PostgreSQL, MySQL, Redis and Valkey. Getting
  it to zero needs either the test job's whole service set in each of the four legs, or every
  service-needing test in a group php-compat excludes (about 97 classes, several with
  per-engine data sets). Owner decision needed.

## Commits
- 4946fc62  tests: print every skipped test and its reason
- ea30f18d  tests: give the swoole, sqlsrv and ultipa legs a selectable home
- 5c91cacd  ci: run every selected test in every job, with no skips
- 04306d6f  ci: pass each excluded group on its own --exclude-group

## Status: In Progress (php-compat open)
