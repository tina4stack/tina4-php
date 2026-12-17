# Task: health and readiness as system routes (ADR-0046) - PHP port

**Outcome:** tina4-php answers `/__health`, `/health`, `/__ready` and `/ready` from a
system tier ahead of every middleware, matches `health_contract.json` v3 case for
case, bounds its database readiness probe with each driver's own timeouts, and ships
a HEALTHCHECK in every serving Dockerfile. Takes effect in 3.13.171.

Central plan and contract: `tina4-documentation/plan/v3/decisions/ADR-0046.md`,
`plan/v3/features/038-health-check.md`, `plan/v3/fixtures/health_contract.json`.

## Scope
- [x] `Tina4\Health`: path resolution + strict validation, system-route answer, `isSystemPath()`
- [x] `Tina4\Readiness`: register / unregister / list / clearApplicationChecks, one deadline
- [x] `Router::dispatchBody()` answers system routes first; route table no longer holds health
- [x] Reserved-path conflict and invalid configuration stop the boot (`SystemRouteError`)
- [x] Auto-ETag skips `Cache-Control: no-store` responses
- [x] Framework `database` check, registered when a Database opens; driver-bounded probes
- [x] HEALTHCHECK in `Dockerfile`, `example/Dockerfile`, the `tina4php init` template
- [x] `tests/HealthContractTest.php` + byte-identical fixture; audit finds every php case
- [x] readiness answers 503 with `checks {}` (not run) from the moment graceful shutdown begins (`readiness.draining`)
- [x] fork-per-request drain keeps serving connections accepted before the signal; probes stay in the server process while shutting down
- [x] framework `rate_limit` check when the limiter uses a shared provider; reads the degraded flag only

## Parity
| Feature | Python | PHP | Ruby | Node |
|---------|--------|-----|------|------|
| ADR-0046 system tier + readiness | ✅ | ✅ (this PR) | ✅ #242 | ✅ #284 |

## Tests (real, no doubles)
- [x] child servers over loopback; blocking middleware; reserved-path boot refusal
- [x] real lab PostgreSQL + MySQL: reachable, closed port, blackhole listener, frozen proxy, `pg_sleep`
- [x] mutation proof per guard: 33 mutants, all RED (table in the PR)
- [x] drain: real SIGTERM mid-request, probe on a pre-signal connection 503, `/health` 200, request drains, exit 0 (5 more mutants RED)
- [x] rate limit: lab Redis behind a real TCP relay, relay terminated, readiness 503 in < 1 s
- [ ] CI green on the PR

## Bugs
- [x] three contract cases could not fail (no-store ETag, uptime reset, closed database); fixed in the runner
- Known limit, not a bug: a SERIAL server (Windows, `TINA4_SERVE_FORK=false`, each pool worker) is inside the request it drains, so it cannot answer a probe until that request ends; its closed listener (connection refused) is what withdraws it, which `readiness.draining` allows
- [ ] pre-existing, not this PR: `GracefulShutdownTest::testForkModeProcessGroupSignalIsStillBoundedByTheShutdownTimeout` exits ~3.04 s instead of < 3 s about 1 run in 16 on WSL2 with origin/v3's Server.php too (measured 1/16 base, 1/24 with this PR)
- Known limit, not a bug: ext-interbase / PDO_Firebird expose no connect timeout, so a blackholed Firebird holds the probe until the client gives up (measured: still waiting at 40s)

## Commits
- bd260f9b  health: answer health and readiness as system routes (ADR-0046)
- 6b315d30  health: make three contract cases able to fail
- ccddde77  merge origin/v3
- 4ff8f7a4  database: move the PostgreSQL readiness probe into its own trait (metrics gate)
- 6a9baf8c  app: keep App's health constants loadable without the autoloader
- 40726bcc  merge origin/v3 (ADR-0045, ADR-0119)
- 312e9c2c  health: speak the ADR-0045 hook protocol in the contract fixture app
- c52fffaf  merge origin/v3 (ADR-0064/0097/0037: COEP, ModelCollection fixture)
- 4262631c  merge origin/v3 (ADR-0047 graceful shutdown; App.php conflict resolved: both boot errors caught, both constructor lines kept)

- e5600292  merge origin/v3 (ADR-0049 rate limiter)
- d29a19e6  health: withdraw readiness while draining and when the rate limiter degrades
- ea905eb5  merge origin/v3 (ADR-0048 CORS)

## Status: In Progress
