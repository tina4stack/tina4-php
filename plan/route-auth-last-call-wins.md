# Task: the last of ->secure() / ->noAuth() decides (PHP)

**Outcome:** a route's auth follows whichever of `->secure()` and `->noAuth()` was called
last, as tina4-python does, and the built-in GraphQL route can be secured with
`$gql->register()->secure()`. Same fix is landing in tina4-nodejs; Python already behaves this way.

## Scope
- [x] Measure PHP on a real server over real HTTP, both chain orders, write and read, `any()`
- [x] `Router::secure()` clears `noAuth`; `Router::noAuth()` clears `secure` unless a role/permission guard holds it
- [x] `GraphQL::register()` returns its route; resolvers get `$context['request']` (Ruby/Node/Python parity)
- [x] `.claude/commands/tina4-graphql.md`: built-in `register()` route, real GraphQL API only
- [x] Bundled skill (`.agents`, `.claude`, `.cursor`): `register()->secure()`, `$ctx['request']`
- [x] CLAUDE.md modifiers note; readme/AGENTS/CONVENTIONS/AITools no longer claim a GraphiQL IDE
- [x] CHANGELOG `## Unreleased` Security entry

## Parity
| Behaviour | Python | PHP | Ruby | Node |
|-----------|--------|-----|------|------|
| last call wins | ✅ | ✅ (this PR) | not measured here | fix in flight |
| built-in GraphQL route returns a chainable route | in flight (`register_route`) | ✅ (this PR) | not measured here | in flight (`registerRoute`) |

## Tests (written first, real — no mocks, positive + negative)
- [x] `tests/RouteAuthLastCallWinsTest.php` against `tests/fixtures/route_auth_order_server.php` (real App + socket server)
- [x] Red at base: 5 failures (POST/any() POST `->noAuth()->secure()` public, GET/any() GET `->secure()->noAuth()` locked, GraphQL `->secure()` a fatal)
- [x] Mutation-proved: 5 mutations, each turns the file red

## Bugs
- [x] POST `->noAuth()->secure()` stayed public
- [x] GET `->secure()->noAuth()` still asked for a token
- [x] `GraphQL::register()` returned void, so `->secure()` could not be chained
- [x] The built-in GraphQL route passed resolvers no context

## Commits
- 7edabf99  router: let the last of secure() and noAuth() decide a route's auth
- 6b2fe59c  docs: use the built-in GraphQL route and its real API
- PR https://github.com/tina4stack/tina4-php/pull/514

## Verification
- Local full suite, WSL Ubuntu, PHP 8.4.28, no services: HEAD 8313 tests vs base 8295; the same 7 failures and the same skips on both (service/CLI absences on that box), so nothing new fails
- CI run 52718070301 at 0563443c: every job green; `test` ran 8321 tests with `--fail-on-skipped`; php-compat 8.2 / 8.5 / 8.6 / 8.6 ZTS green

## Status: Complete (PR open, not merged)
