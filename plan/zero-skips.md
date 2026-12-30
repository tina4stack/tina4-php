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
- [x] php-compat: groups `needs_services` / `needs_host` excluded, run in test - 548 skips
- [x] php-compat: `TINA4_TEST_REDIS_HOST/_PORT`, `TINA4_TEST_VALKEY_HOST/_PORT` - 4 skips
- [x] test: a step fails if a php-compat exclusion is also excluded from test
- [x] `--fail-on-skipped` on every job

## Parity
| Job | Before | After |
|-----|--------|-------|
| test | 174 | 0 |
| firebird | 99 | retired (runs in test) |
| graph | 11 | 0 (10 Ultipa cases on the lab) |
| swoole | 0 | 0 |
| cache-driver | 0 | 0 |
| mssql-sqlsrv | - | 0 |
| php-compat x4 | 561 | 0 |

## Tests
- [x] Swoole leg of AppInvokeSessionCookieTest is its own method in group swoole
- [x] sqlsrv leg of ExecuteReturnsRowsContractTest is its own method in group sqlsrv
- [x] GraphTest data sets named after the engine (`--filter '@ultipa'`)
- [x] 399 methods + MessengerImapGreenMailTest in needs_services, 2 in needs_host (760 cases)

## Bugs
- [x] php-compat ran with only PostgreSQL, MySQL, Redis and Valkey (owner ruling 2026-12-30:
  group the service-needing tests and exclude the groups from php-compat; they run in test).

## Commits
- 4946fc62  tests: print every skipped test and its reason
- ea30f18d  tests: give the swoole, sqlsrv and ultipa legs a selectable home
- 5c91cacd  ci: run every selected test in every job, with no skips
- 04306d6f  ci: pass each excluded group on its own --exclude-group
- 5ec85727  tests: mark the cases that need the test job's services
- 19be23d9  ci: run php-compat with no skips
- 7c8ff9a2  merge origin/v3 (#504, #505)
- f41ab4ed  tests: mark the no-TLS MySQL cases as needing the test job

## Status: Complete (CI run 52663325850 at f41ab4ed: every job 0 skipped)
