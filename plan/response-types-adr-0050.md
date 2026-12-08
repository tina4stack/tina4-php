# Response types (ADR-0050) - PHP

Feature packet: `tina4-documentation/plan/v3/features/030-response-types.md`.
Contract: `tina4-documentation/plan/v3/fixtures/response_types_contract.json` (10 invariants, 63 cases).
Decision: `tina4-documentation/plan/v3/decisions/ADR-0050.md` with the owner amendments of 2026-12-08.

## Scope

- [x] One buffered builder: no helper writes to the client; `Tina4\ResponseFinaliser` commits once under a web SAPI, the socket writer under `tina4 serve`.
- [x] Automatic selection: Response unchanged, nothing -> as left or 204 when untouched, structures -> strict JSON, scalars -> JSON, string -> text/plain, `Tina4\Bytes` -> octet-stream, anything else -> `ResponseSerializationError` -> production 500.
- [x] Markup sniff removed (`Response::__invoke`, `Router::handlerResultToResponse`, `ResponseCache::normaliseResponse`).
- [x] Strict normaliser `Tina4\ResponseJson` with a bounded `$.path`; `ResponseData` protocol; ORM, DatabaseResult, ModelCollection implement it; `ORM::toJson()` is the same bytes.
- [x] `file()` canonical arguments, streams in 64 KiB chunks, ADR-0012 confinement, 404 for directory/FIFO/missing, shared MIME table, RFC 6266 disposition.
- [x] Header registry case-insensitive, `add_header` appends, Set-Cookie accumulates, `withHeaders()` folded into `header(array)`.
- [x] `status()` 200-599, `redirect()` 301/302/303/307/308 + URI reference + percent-encoding, bodyless HEAD/204/205/304.
- [x] Internal callers swept (Frond live fragment, DevAdmin JS file, Realtime attachment, ResponseCache replay/normalise, DevAdmin route list).
- [x] Relays forward upstream untouched through `DevAdmin::relay()`: the feedback relay (was decode + `json()`), `/ai/api/chat` (was a forced 200 `application/json`), `/image/v1/images/generations` (forced type). Found by the Python port's sweep.
- [x] MCP HTTP routes (app `POST {path}` + `{path}/message`, dev `/__dev/mcp` + `/message`) send the encoded JSON-RPC bytes via `McpServer::applyHttpOutcome()` (they decoded and re-sent: a big `id` was a 500); app `GET {path}/sse` answers through the response, not `echo`.
- [x] CHANGELOG Breaking section, CLAUDE.md, shipped skill reference.

## Parity

Python, Ruby and Node land the same fixture in parallel PRs (one worker each). PHP decisions the other ports do not share:

- Binary inside a structure is `Tina4\Bytes`; a plain string is text, so a string that is not UTF-8 raises at its path.
- The ORM turns a non-UTF-8 column value into Bytes and a datetime column stored as text into the `T` form.
- No set, naive datetime, date or UUID type exists; `SplObjectStorage` is refused.
- Numeric-string array keys become ints in PHP, so RT-J06 (a non-string key is refused) cannot be expressed: `[1 => 'a']` is `{"1":"a"}`.

## Tests

- [x] `tests/ResponseTypesContractTest.php`: 63 cases by fixture id and name, wire cases on Tina4\Server and php -S over real loopback, real SQLite, real temp filesystem, real 64 MiB file under a slow reader.
- [x] Watched red first: 54 of 63 red before the implementation.
- [x] Mutation table (one per witness): 15/15 witnesses red when mutated, green when restored - in the PR body.
- [x] Full suite at HEAD (`f4fafe3d`) vs origin/v3 baseline, both run from the same C: copy with HOME isolated: 7783 cases, 9 failing, 827 skipped against the baseline's 7707 / 11 / 828. No new failure. The 9 are all in the baseline too (this box has no ext-mongodb, no S3, and no live session-DB engines); the baseline's two DualPortContractTest failures pass at HEAD.

## Bugs found on the way

- The MCP encoder writes an empty PHP array as `[]` where MCP wants an object: a ping's `"result":[]` and tool schemas' `"properties":[]`. Encoder scope, reported, not fixed here.
- The SQLite adapter binds a PHP string as TEXT, so a BLOB with a NUL byte is cut at the NUL on insert. Not fixed here (adapter scope, all four ports); the contract inserts its BLOB as a hex literal and the finding is reported.

- `Feedback::identifyUser()` passed the request's `CaseInsensitiveArray` headers to `Auth::authenticateRequest(array)`; the TypeError was swallowed, so a Bearer token never identified a user. Fixed here (the relay test signs in with a real JWT).
- `tests/FeedbackTest.php` drives the turn route through a canned `DevAdmin::$supervisorTransport` (a test double). `tests/RelayPassThroughTest.php` covers the relay against a real loopback upstream; the doubles are reported, not removed here.

## Commits

- `64622d92` response: send one buffered response with explicit representation types (ADR-0050)
- `2d931aee` response: keep Set-Cookie visible in getHeaders() and sweep the stale tests
- `a3df3c57` response: keep getHeaders() and cookieHeaderLines() from overlapping
- `51e0cb8e` response: forward the feedback relay body untouched
- response: send the MCP reply bytes untouched
