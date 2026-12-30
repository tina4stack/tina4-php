# Changelog

Tina4 keeps ONE version across all four frameworks (Python, PHP, Ruby, Node.js), so a version
number means the same thing everywhere.

**The authoritative release notes for every shipped version live in the documentation:**
https://tina4.com/php/36-releases

## Unreleased

### Security

- **A GraphQL query gets only the fields its type declares.** Nothing checked a selected field against its type, so a resolver that returned whole rows (`$db->fetch("SELECT * ...")->toArray()`) handed over any column a client named, a password hash the type leaves out included. A field asked for with no selection set was sent whole: `{ users }` on a `DatabaseResult` sent every column. A field the type does not declare is now refused with `Cannot query field "x" on type "T".`, and an object-typed field with no selection set is refused with `Field "x" of type "T" must have a selection of subfields.` Both are the GraphQL spec's rules, and both run before any resolver. A query that relied on either now gets an error instead of data: declare the field on the type. A type the schema does not declare is not checked. `fromOrm()` declares every column of the table, so a type built with it still answers for all of them; declare the type yourself with `addType()` to leave a column out.
- **The GraphQL route reads the media type of a request, not the whole `Content-Type` value.** It accepted any value that mentioned `application/json`, so a cross-site page could send a mutation a browser treats as a plain form post, with no CORS preflight. That matters when the CSRF middleware is off (`TINA4_CSRF` unset, the default) and the session cookie reaches cross-site requests (`TINA4_SESSION_SAMESITE=None`, or a sibling subdomain). The media type, the part before any `;` in any case, must now be `application/json`; anything else gets the same 415 as before. `application/json; charset=utf-8` still works. `Request::mediaType()` returns that part for your own checks.

### Added: shapes (ADR-0124, feature 143)

- **A shape declares what outside data should look like, and reading against it gives back clean data or every problem at once.** A shape extends `Tina4\Shape` and declares a `public array $fields = [...]`, the form the ORM's constraint overlay already takes, with the ORM's types (`int`, `float`, `decimal`, `bool`, `datetime`, `string`) plus `shape` for one nested shape and `list` for a list. `OrderIn::read($data)` returns an `OrderIn` whose values are their declared types, read as properties or array keys, or throws `Tina4\ShapeError` whose `problems` lists each `{field, message}`, with paths such as `lines[0].quantity`. A field the shape doesn't name is dropped; a shape with `public bool $refuseUnknown = true;` reports it instead. A `json` or `point` field, or a rule a shape doesn't read, is refused when the shape is first used.
- **A route takes a shape with `->accepts(OrderIn::class)`.** The body is read after the auth gate and the route's middleware, right before the handler. If it doesn't fit, the answer is the `VALIDATION_FAILED` 400 envelope with every problem under `errors`, and the handler isn't called. If it fits, the clean data is `$request->data` and `$request->body` still holds what was sent. A JSON body is read with `{}` and `[]` kept apart, which `$request->body` can't do.
- Swagger shows a route's shape as its request body, with nested shapes as their own components. A text field's pattern is published anchored, `^(?:AB|CD)$`, because a shape matches the whole text and JSON Schema's pattern would match anywhere.
- What counts as a whole number, a number, a yes/no, a date and text comes from one table, the same in all four frameworks (`shapes_contract.json`), in `Tina4\ShapeConvert`. Data nested more than 32 levels deep is refused before any field is read.
- Form posts read the way a form sends them: a ticked checkbox's `"on"` is yes, and a whole-number, number or date field sent as `""` counts as left out, taking its default or null, or "is required" when it's required.
- An app that declares no shape answers exactly as it did on 3.13.173, compared against a recording made there.

### Changed

- **MySQL connects over TLS when the server offers it**, and in plaintext only when it doesn't, as Python does. The certificate isn't checked.
- **A `caching_sha2_password` login without TLS is refused.** mysqlnd used to ask the server for its RSA key over plaintext; it no longer does, which is what Python does too. A `mysql_native_password` account still works without TLS, and so does a `caching_sha2_password` one the server has already cached.

### Fixed

- `Validator::integer` follows the same table as shapes. PHP accepted `true`, because `filter_var()` reads it as 1, digits with a blank round them, and whole numbers past 9007199254740991, which Python, Ruby and Node refuse. It refused `"007"`, which they accept.
- A GraphQL resolver that returns `$db->fetch(...)`, `all()` or `where()` gets the selected fields of each row, as a list. The result came back as one object with every field null.
- A GraphQL resolver that returns an ORM record answers a snake_case column the model holds as a camelCase property (`secret_note` for `$secretNote`). It came back null.
- A request child under `tina4 serve` (fork-per-request, the default on Linux and macOS) now closes every listening socket it inherited, not only the main port. It kept the `[::1]` sibling listener and every raw TCP service listener open, so after SIGTERM those ports still accepted new connections and then reset them while the request drained. It also kept its copy of each raw TCP client connection, so a device the server disconnected saw no close until that request finished.
- The consumer `tina4php generate queue` writes processes its jobs. It gave `Queue::process()` a closure typed `array $job`, but `process()` passes a `Job`, so every job failed with a `TypeError` and went to retry and then dead-letter without reaching your handler. It also returned as soon as the queue was empty, so the daemon ended after one pass and a job pushed later was never taken. It now takes one job at a time with `pop()`, hands `$job->payload` to the handler, and keeps polling until the service stops. Existing consumer files are not rewritten: generate a new one or copy the loop across.
- `$context->running` in a service handler turns false when the service is stopped. It was a plain `true` that nothing changed, so a daemon handler had no way to see a stop. The context is now a `Tina4\ServiceContext` whose `running` follows `ServiceRunner::stop()` (the stop file) and `ServiceRunner::shutdown()`, as `context.running` does in tina4-ruby and tina4-nodejs. A handler can still add its own properties, and setting `running` to false ends it. `name`, `lastRun` and `logger` are unchanged.
- `tina4php generate queue send-email` prints `tina4php queue work send-email` and `tina4php queue stats send-email`. It printed the file slug (`send_email`), and a worker on that name watches an empty queue.

### Upgrading

- **`Validator::integer` refuses more than it did.** A whole number is a JSON number with no fraction, or plain digits with an optional sign, from -9007199254740991 to 9007199254740991. It now refuses `true`, text with a blank round the digits such as `" 12"`, and whole numbers past that range, which it accepted. `1.5`, hex, `"1_000"` and `"1e3"` stay refused, and `"007"` is now accepted. If a client sends one of these, have it send plain digits. The message for an out-of-range value is `<field> must be at most 9007199254740991` (or at least the negative).

## 3.13.173 - 2026-12-21

### Security

- **A template calls only the functions the application gave it.** `{{ fmt(x) }}` used to call any PHP function whose name was in the render data under `fmt`, so an app that passes request values into `render()` could be made to run a function of the visitor's choice. A string or an array from the data is never called now, and it no longer hides a helper registered with `addGlobal`. A closure or an invokable object still works.
- **Mail refuses a line break in an address, a header name or value, the reply-to, the subject, the from name or an attachment name.** These values were written into the message and the SMTP conversation as given, so one taken from a contact form could add headers or recipients, or send a message of its own. The send returns a failure naming the field, before it connects. A header value may still be folded: a line break, then a space or tab, then more text.
- **A logout can no longer be undone.** A request that was saving the session when another one logged out wrote the deleted session back, so a copied cookie stayed signed in. A save now writes a stored session only while the store still holds it, on every store.
- **Login guards you copied from our docs need one more check.** The guards in the documentation accepted any valid token, and the form token a public page carries is one, so a visitor could pass them. The docs, the example app and the skills now check `Auth::isIdentityPayload($payload)`. The built-in guards always refused it.

### Fixed

- A child template's block replaces the layout's inside `{% spaceless %}`, `{% autoescape %}`, `{% cache %}`, `{% live %}` and a `{% set %}` body too. It was ignored there.
- `TINA4_SESSION_TTL=0` keeps a session, as documented. The file store read the "never expires" stamp as a lifetime of 0 seconds and deleted the record a second later.

### Upgrading

- Log out with `destroy()`. Our examples used `clear`, which empties the session and leaves it alive.
- `addGlobal('up', 'strtoupper')`, a function given by name, no longer runs. Register `strtoupper(...)` or a closure.
- If you wrote your own login guard with `validToken()`, add the identity check above.

## 3.13.172 - 2026-12-18

### Breaking: a middleware class without a hook stops the boot (ADR-0123)

- A middleware class with no public static `before*` or `after*` hook was accepted and never ran, so a guard with a misnamed hook let every request through: a hook that is not `public static` is not called. The app now refuses to start with `MiddlewareConfigError`, naming the class, the route it is on and the methods it has. A class attached after the boot refuses its requests with a logged 500 instead of letting them through.
- **Upgrading:** if the boot stops, give the class a hook such as `beforeCheck`, or remove it. If it was meant to guard a route, that route has been open: check what was reachable.

### Fixed

- An `after*` hook that returns the `[$request, $response]` pair keeps the response again, as it did up to 3.13.170, and logs a warning once per hook. 3.13.171 answered 500, which took down every page of an app with one such global hook. `null`, or a Response to replace it, is still the form to write. A pair carrying a different response stays a logged 500.
- Security: the built-in server no longer copies a request header into `$_SERVER['HTTP_PROXY']`, which command-line HTTP clients read as the outgoing proxy setting. The header stays on `$request->headers`. Apps served by Apache, nginx or PHP-FPM were not affected by this server.

## 3.13.171 - 2026-12-17

### Breaking: middleware hooks answer from one table (ADR-0045)

- **An `after*` hook that returns the `[$request, $response]` pair now answers 500.** It returns `null` to keep the response, or a `Response` to replace it. Anything else, the pair and `false` included, is logged as `middleware protocol error` and the request gets a 500. When the hook is global that is every routed page, health checks you route yourself included. Up to 3.13.170 the pair was accepted, and 3.13.172 accepts it again.
- **Upgrading:** in every `after*` hook, change `return [$request, $response];` to `return null;` (or drop the return). Changes the hook made to the response are kept.
- `before*` hooks still accept the pair. Returning something outside their table (`true`, a string, a pair carrying a different response) is now a logged 500 as well, instead of carrying on. `Middleware::applyHookResult()` is replaced by `applyBeforeResult()` and `applyAfterResult()`.

### `->cache()` really caches

- `Router::get(...)->cache()` set a flag nothing read, so the route was never cached unless `ResponseCache` was also listed as middleware. Now it puts the route behind the response cache with no middleware listed, on every method an `any()` registered. `->cache($ttl)` takes an optional TTL; with none it is `TINA4_CACHE_TTL` (default 60). It is the same `ResponseCache` with the same rules (no-store, RFC 9111 freshness, per-credential entries, never a page with a cookie-bound form token). A route that also lists `ResponseCache` runs one cache, in either order: a `ResponseCache` listed before `->cache()` is kept (a TTL given to `->cache()` replaces its TTL), and one listed after `->cache()` replaces the one `->cache()` added. `->noCache()` takes the route off the cache again.
- X-Cache-TTL now reports the lifetime a stored response was cached for on a MISS and the seconds left on a HIT (it was the configured TTL); a response the cache does not store carries no X-Cache headers.
- Upgrading: a route marked `->cache()` that relied on the declaration doing nothing will now serve cached responses for its TTL. Remove the declaration from any route whose GET response must be fresh on every request.

### Breaking: rate limiting settled (ADR-0049)

The limiter stays off by default, as it was in PHP: it ran only once `TINA4_RATE_LIMIT` was set, and that is unchanged. Since 3.13.170 `App::start()` attached it as a global middleware; it is now the router's own first stage, counted once per request whether or not `App::start()` ran. What it does once on, what it accepts and where it keeps its counts changed.

- **A token bucket replaces the sliding window.** The limit is the burst and tokens come back at limit/window a second, so a client that used its quota gets one request back every window/limit seconds instead of all of them at the end of the window. A refused request takes no token.
- **`TINA4_RATE_LIMIT=true` (or `on`, `yes`) turns it on at 240 per 60 seconds**; it used to stop startup. A positive whole number is still the limit; the policy default `RateLimiter::getLimit()` reports with no setting is 240 (was 100). `TINA4_RATE_WINDOW` accepts decimals (`0.5`) and is checked even while the limiter is off.
- **`X-RateLimit-Reset` is the Unix time the bucket is full again** (it was the end of the oldest request's window). Every allowed response carries the three `X-RateLimit-*` fields, written last so a route cannot overwrite them.
- **The 429 body is `{"error":"Too Many Requests","status":429,"retry_after":N}`** (it was `{"error":"Too Many Requests"}`), with `Retry-After: N`, `Cache-Control: no-store`, the security headers, no body for HEAD, and CORS for an allowed origin when `CorsMiddleware` is registered. Migrate: a client that read only `error` keeps working; read `retry_after` or `Retry-After` for the wait.
- **The counts live in memory or in Redis/Valkey, nowhere else.** New `TINA4_RATE_LIMIT_URL`: `memory://` (default) or `redis://[[user]:password@]host[:port][/db][?prefix=name]` / `valkey://`, one atomic script shared by every process. The shared cache (`TINA4_CACHE_BACKEND`) and the `data/ratelimit/` file store are no longer used, so memcached, database and MongoDB stop counting. php-fpm, Apache and `php -S` start every request in a fresh process, and `TINA4_SERVE_WORKERS` or `WEB_CONCURRENCY` above 1 runs several, so there limiting on with `memory://` stops startup (every request answers 500 naming `TINA4_RATE_LIMIT_URL`). The built-in server's per-request fork counts in its parent, so `memory://` keeps working there. With limiting on, a Redis that does not answer stops startup; an outage after startup lets requests through with no rate headers, logs one error a minute and sets `\Tina4\Middleware\RateLimit::isDegraded()`; it never falls back to memory. Migrate: under php-fpm, Apache, `php -S` or a worker pool, set `TINA4_RATE_LIMIT_URL=redis://...` (the same Redis your cache uses is fine; the keys are `tina4:rl:ip:<address>` unless `?prefix=` says otherwise) and delete the `data/ratelimit/` folder.
- **`TINA4_TRUSTED_PROXIES` is validated at startup.** A malformed entry (an empty member, a port, brackets, a zone id, a hostname, a zero-padded octet, a bad prefix, or a comma list mixed with a JSON array) stopped being skipped with a log line: the server now refuses to start, naming it (`Tina4\TrustedProxyConfigError`, a `RateLimitConfigError`). A JSON array (`["10.0.0.0/8", "fd00::/8"]`) is accepted too. Migrate: fix the entry.
- **`$request->ip` is resolved by one rule** (`Tina4\TrustedProxy::clientIp()`): a malformed `X-Forwarded-For` from a trusted proxy is ignored as a whole and the proxy's own address is the client; when every hop is a trusted proxy the leftmost one is the client (it was the proxy); a list in `X-Real-IP` is ignored; every address is canonical (IPv6 compressed lower case, IPv4-mapped unmapped). It reads the request's own headers only, never `$_SERVER['HTTP_X_FORWARDED_FOR']`, and an unknown peer is `""` (it was `$_SERVER['REMOTE_ADDR']`, else `127.0.0.1`) and counts in one bucket, `ip:unknown`. Migrate: compare `$request->ip` against canonical spellings; a synthetic `new Request()` that needs an address passes `ip:` or `remoteIp:`.
- **`RateLimiterMiddleware` and `new RateLimiter()` use the global buckets** and never count one request twice; attached to a route, `RateLimiterMiddleware` no longer keeps a count of its own. `new RateLimiter($limit, $window)` is a limiter with its own buckets, and is now route middleware too. Migrate: for a route's own count write `->middleware([new \Tina4\Middleware\RateLimiter(5, 60)])`. `RateLimiterMiddleware::check($ip)` takes a token (it only looked) and returns the decision with the absolute reset.
- **The internal API changed.** `RateLimitStore` is an interface (`MemoryRateLimitStore`, `RedisRateLimitStore`); its static `hit()`, `cacheHit()`, `memoryHit()`, `countInMemory()`, `tracked()` and `directory()` are gone. `RateLimitPolicy::parsePolicy()`, `loadPolicy()`, `policy()`, `isProbe()` and `reset()` became `RateLimitPolicy::parse()` (a value object) and `RateLimit::loadPolicy()`, `RateLimit::policy()`, `RateLimit::reset()`. `RateLimiter::enforce()` is gone, and `RateLimiter::attachFromEnv()` reads the policy and registers nothing. Migrate: call `RateLimit::loadPolicy()` where you called `RateLimitPolicy::loadPolicy()`, and `RateLimiter::resetStatic()` in tests.

### A public form page stores no session (ADR-0119)

- `{{ form_token() }}` rendered for a visitor without a session binds the token to a signed `tina4_csrf` cookie (HttpOnly, SameSite=Lax, Path=/, Secure on HTTPS, browser-session lifetime) instead of storing a session. A visitor with a session keeps the session binding. The CSRF middleware refuses a cookie-bound token without its cookie, with a cookie whose signature does not verify, or with another visitor's cookie (403 `CSRF_INVALID`).
- A response carrying a cookie-bound token is sent `Cache-Control: no-store`, replacing any `Cache-Control` the route set, and `ResponseCache` never stores it.
- Upgrading: forms rendered before the upgrade keep working (their session was stored and lives until it expires). During a rolling upgrade, an anonymous form rendered by 3.13.171 and posted to an older instance is refused with 403.

### Breaking: one buffered response, strict JSON, explicit types (ADR-0050)

Every response helper now only changes the request's response; the server commits it once, after the after-hooks. What a handler returns picks the representation by its type, and nothing is guessed from the content.

- **A returned string is text, never HTML.** `return '<h1>Hi</h1>'` and `$response('<h1>Hi</h1>')` now send `text/plain; charset=utf-8`; the `<...>` sniff is gone. Migration: `return $response->html($markup);` or `$response->render('page.twig', $data)`.
- **A handler that returns nothing and never touched the response answers 204**, with no body and no Content-Type. One that set something (`$response->json([...])` with no `return`) sends what it set. Migration: return what you mean, or set the status.
- **JSON is strict and compact.** `json()`, a returned array and `toJson()` send compact UTF-8 with no pretty-printing. NaN, INF, an integer beyond +/-(2^53-1), a cycle, a string that is not UTF-8 and an object with no JSON form raise `Tina4\ResponseSerializationError` with a path such as `$.users[2].balance` (never the value); dispatch answers the production 500 and keeps nothing the handler set. Migration: send big integers as strings; wrap binary in `new \Tina4\Bytes($data)` (base64 in JSON, `application/octet-stream` when returned); give an application class `toDict()`, `JsonSerializable` or `Tina4\ResponseData`.
- **`DateTimeInterface` is ISO 8601** with a `T`, `Z` for UTC, the fraction only when non-zero. The ORM sends a datetime column stored as text (`2026-12-08 10:00:00.250`) as `2026-12-08T10:00:00.25`, a BLOB as base64, and `toJson()` is exactly what a response sends for the model.
- **`file()` has the canonical arguments** `file($path, $status = null, $contentType = null, $download = false, $filename = null, $root = null)`. Migration: `file($p, 'text/plain', true)` becomes `file($p, contentType: 'text/plain', download: true)`. It streams in 64 KiB chunks instead of reading the file into memory; a directory, FIFO or missing file is 404, a `..` segment 403, and with `root` the resolved file must stay inside it. The extension table is the shared one (`.js` is `text/javascript; charset=utf-8`). `filename` sets the download name (RFC 6266 `filename*` for non-ASCII). A bridge that sends `App::__invoke()`'s result itself (Swoole, RoadRunner) reads a file body from `$response->fileChunks()` when `$response->isFile()`; `getBody()` is empty for it.
- **`withHeaders()` is removed.** Migration: `$response->header(['X-A' => '1', 'X-B' => '2'])`. Header names are case-insensitive (a second `content-type` replaces the first), `add_header()` appends `, value` (Set-Cookie gets its own line), and `removeHeader()` is new. `getHeaders()['Set-Cookie']` is a string for one cookie and a list once `add_header()` has given it several; a bridge that copies `getHeaders()` onto its own response sends each list entry as its own field.
- **`send()` no longer writes to the client.** With arguments it is `$response(...)`; with none it does nothing. The transport commits through `Tina4\ResponseFinaliser`. Migration: return the response.
- **`html()`, `text()` and `xml()` take a string only** (an object is a `TypeError`, never its string form), and their charset is lowercase `utf-8`. New `binary($bytes, $status, $contentType)`.
- **`status()` accepts 200-599 and `redirect()` accepts 301, 302, 303, 307 or 308** with one URI reference; anything else is `InvalidArgumentException` and nothing changes. Non-ASCII in a redirect is percent-encoded, and a redirect has no body or Content-Type.
- **HEAD, 204, 205 and 304** carry no body; 204, 205 and 304 carry no Content-Type or Content-Length. A helper given no status keeps the current one.
- PHP has no set, naive datetime, date or UUID type: a UUID or a bcmath decimal is a string and stays one, `BcMath\Number` is its exact string, and `SplObjectStorage` is refused.
- **The relays forward what upstream sent.** `/__feedback/api/turn`, `/ai/api/chat` and `/image/v1/images/generations` send the upstream reply's bytes, status and Content-Type through `DevAdmin::relay()`. The feedback relay used to decode the agent's reply and re-send it with `json()`, which changed big integers, spacing and key order, and now under strict JSON a value such as 2^53+1 became a 500. The AI chat proxy always answered 200 `application/json` whatever the backend said.
- **The MCP HTTP routes send the JSON-RPC reply as the MCP server encoded it.** `POST {path}` and `{path}/message` on an application `McpServer`, and `/__dev/mcp` and `/__dev/mcp/message`, decoded the encoded reply and re-sent it, so a client-chosen `"id": 9007199254740993` answered 500 under strict JSON. They send the bytes as `application/json` through `McpServer::applyHttpOutcome()`. The legacy `GET {path}/sse` handshake answers through the response instead of `echo` (under `tina4 serve` the echo never reached the socket, and its `null` return is now a 204).

### Breaking: a bad shutdown timeout stops the boot (ADR-0047)

- **`TINA4_SHUTDOWN_TIMEOUT` must be a positive number of seconds.** `0`, a negative number, or anything that is not a plain decimal (`abc`, `30s`, `1e3`, `Infinity`, `+5`) now stops the boot with a message naming the variable: the server prints it to stderr and exits 1 before it listens, and under php-fpm, Apache or `php -S` every request answers 500 with the message in the log. It used to log a warning and drain for 30 seconds. Fractions are accepted now (`7.5`; they used to be refused). Migrate: set a positive number of seconds, or remove the variable for the 30-second default.
- **The timeout is the whole shutdown budget, split in two.** In-flight requests drain for `timeout - reserve`; the hooks, the database close and the final log flush then get a guaranteed reserve of `min(5s, timeout / 4)`, so a slow request can no longer eat the cleanup time. With the default 30s, requests drain for 25s. The SIGALRM and `set_time_limit()` fuses take whole seconds and are rounded up. A hook still running when the whole budget is spent is cut; the database and the log still close and the process exits 0.
- **`$app->onShutdown()` hooks run newest first, before Tina4 closes the database, and the method returns a handle.** They ran oldest first, after the server had already closed the database and reset the log. `onShutdown()` now returns a `Tina4\ShutdownHandle` whose `remove()` takes that one registration back, instead of returning the app, and registering once shutdown has begun throws `RuntimeException`. Migrate: split a chained `$app->onShutdown($a)->onShutdown($b)` into two calls, keeping in mind that `$b` now runs before `$a`; a hook can use the database again instead of reopening it. `$app->shutdown()` now returns `bool` (true for the call that ran the shutdown).
- **Pool workers shut down like a single server.** With `TINA4_SERVE_WORKERS` above 1, a SIGTERM to the supervisor reaches every worker, and each one drains until its drain deadline, then runs its own hooks and closes its own resources. The supervisor never respawns a worker during shutdown and SIGKILLs only a worker still running when the whole budget is spent.

### Added

- **`$app->shuttingDown()` and `$server->shuttingDown()`** say whether this process has begun its graceful shutdown. `Tina4\ShutdownCoordinator` (from `$app->shutdownCoordinator()`) is the process's one shutdown state machine, `STARTING -> RUNNING -> QUIESCING -> DRAINING -> CLEANUP -> STOPPED`, and `Tina4\ShutdownBudget::fromEnvironment()` resolves the budget.
- Shutdown logs the same events in all four frameworks: `shutdown_started`, `shutdown_timeout` (a deadline cut work off), `shutdown_resource_error` (a hook or resource threw; the next one still runs) and `shutdown_completed outcome=drained|forced`. They replace "Graceful shutdown started", "Graceful shutdown exceeded TINA4_SHUTDOWN_TIMEOUT", "Shutting down Tina4 application" and "Tina4 application stopped".

- **`TINA4_COEP`, an opt-in Cross-Origin-Embedder-Policy header (ADR-0097).** Unset or blank sends
  no header, as before. `require-corp`, `credentialless` or `unsafe-none` is sent as written on
  every response the security headers reach (routed, static, 404); with `TINA4_COOP=same-origin`
  that makes the page cross-origin isolated, which `SharedArrayBuffer` and WASM threads need.
  Any other value sends no header and logs one warning naming it. Proven by `tests/CoepContractTest.php` on a
  real server.
- **`ormcollection_contract.json` (ADR-0064).** The shared fixture ADR-0064 owed now drives
  `tests/OrmCollectionContractTest.php` against a real SQLite file and real PostgreSQL. No behaviour change: all
  four frameworks already agreed on every call.
- **A route can set its own request body limit** (ADR-0121). `->maxBodySize($bytes)` on the route chain, or `@maxBodySize <bytes>` in the handler's docblock beside `@noauth`, replaces `TINA4_MAX_UPLOAD_SIZE` on that route, up or down; a route without one and an unmatched path keep the global cap. `tina4 serve` finds the route from the request head and answers 413 before reading a declared body over it, and counts a chunked body against it; the 413 reads `exceeds the route's max_body_size (<limit> bytes)`. `TINA4_MAX_REQUEST_BODY` stays the outer ceiling on a declared length. Under `php -S`, PHP-FPM and Apache the host's own limit still applies. A value that is not an int of 0 or more throws `InvalidArgumentException` at registration. The cap is applied before the auth gate.
- **A swallowed Redis/Valkey cache error is logged** (ADR-0024 amendment; started by Schalk in #490). When `get`, `set`, `delete`, `clear` or `stats` meets a backend error and stays fail-open (a miss, a no-op, `false`, size 0), the cache logs `Cache <op> failed; serving fail-open (backend error swallowed)` with the server's error, at most once per operation per 60 seconds; the next line says how many were held back. This covers the ext-redis transport too, where phpredis hands an error reply back as `false`. A genuine miss logs nothing, and building a backend that cannot be reached logs only the "falling back" line. `RedisBackend::increment()`, the PHP-only atomic counter, does the same under `increment`: a backend error gives `null` and one throttled `Cache increment failed` line, where it used to fail without a word.

### Fixed

- A Redis or Valkey that refuses `SELECT` (a database index it does not have) makes the backend unavailable, so the cache falls back to the file backend. Both transports carried on in database 0 before. A refused `AUTH` on the raw transport is reported as `redis AUTH rejected`, not as an unreachable server.
- **The feedback widget recognises a signed-in user.** `Feedback::identifyUser()` handed `Auth::authenticateRequest()` the request's `CaseInsensitiveArray` headers, and the `TypeError` was swallowed, so a valid Bearer token never identified anyone and only `TINA4_FEEDBACK_DEV_USER` worked.
- MCP replies send an empty object as `{}`, as the protocol requires: a `ping` result, the `inputSchema` `properties` of a tool with no parameters, an empty property schema and empty notification `params`. PHP encoded each as `[]`, which a strict MCP client refuses. Real lists stay lists (`tools/list` on a server with no tools is still `"tools":[]`). The MCP HTTP routes (`{path}`, `{path}/message`, `/__dev/mcp`, `/__dev/mcp/message`) now send the JSON-RPC text as the server encoded it, as `application/json`: decoding it and sending it again turned every `{}` back into `[]`, and `/__dev/mcp` pretty-printed it. Python, Ruby and Node already sent `{}`.
- Under `php -S` (and PHP-FPM and Apache, which take the same `App::handle()` path), a body over `TINA4_MAX_UPLOAD_SIZE` is answered 413 with the same JSON body and headers `tina4 serve` sends; it was a 500 "Server Error". A chunked body there is now measured too: with no `Content-Length` it used to pass the cap unchecked.

### Changed

- A database connect timeout is decided on the monotonic clock as well as reported on it (as in Python, Ruby and Node); it was decided on the wall clock, so a wall-clock step turned a fast connect failure into a "timeout". `ConnectTimeoutTrait::connectTimeoutError()` no longer takes a wall-clock elapsed argument.
- A route parameter never carries a `..` segment: `/files/..`, `/files/%2e%2e` and `/files/a%2F..` now get 404 instead of reaching a `/files/{name}` route with `..` in the parameter (same in all four frameworks).
- New `Auth::needsRehash($hash)`: after the password check passes, it says whether the stored hash should be replaced with a fresh `Auth::hashPassword($password)` (it is not in the `pbkdf2_sha256$iterations$salt$hash` form, or uses fewer iterations than new hashes). The generated `/api/auth/login` route now does this.
- `Tina4\Api` treats a path as an absolute URL only when it starts with `http://` or `https://`; `httpbin/x` is now joined to the base URL (it was sent as the URL itself).
- **The gallery has moved to [tina4stack/tina4-demos](https://github.com/tina4stack/tina4-demos)** (ADR-0120) (the `php/` folder). If you deployed a gallery demo into `src/`, delete it; [`demos/README.md`](demos/README.md) lists the files. A deployed demo calls `Router::galleryRoutes()`, which is gone, so a demo left in `src/routes` stops the app at boot.
- The package no longer ships `Tina4/gallery/`. The dashboard no longer serves `/__dev/api/gallery` or `/__dev/api/gallery/deploy`.
- `Router::galleryRoutes()` is removed, with the debug exemption it gave: no route skips the auth gate because of how or where it was registered, in debug or not. `Router::getRoutes()` entries no longer carry a `gallery` key, and the Swagger document follows the same rule.
- The welcome page shows a short Demos section with links to the demos repository instead of the gallery cards and **Try It** buttons. It makes no request of its own.

### Breaking: CORS policy validated at startup (ADR-0048)

- **`TINA4_CORS_ORIGINS=*` with `TINA4_CORS_CREDENTIALS=true` now stops the app at startup** with an error naming both settings (`Tina4\Middleware\CorsConfigError` from `App::start()`). It used to warn and send no credentials header. Migrate: list the exact origins (`TINA4_CORS_ORIGINS=https://app.example.com`), or set `TINA4_CORS_CREDENTIALS=false` if the browser sends no cookies.
- **An invalid `TINA4_CORS_*` value stops startup** naming the setting: an origin with a path, query, userinfo or wildcard host, a scheme other than http(s), `*` beside other origins, an empty list entry (`a,,b`), a method or header name that is not a token, `*` in `TINA4_CORS_EXPOSE_HEADERS`, a credentials value other than true/false/1/0/yes/no/on/off, or a max-age that is not a whole number of seconds. A list may also be a JSON array (`["https://a.example","https://b.example"]`). A configured origin is compared as `scheme://host[:port]` lower-cased, so `https://App.Example:443/` matches the browser's `https://app.example`.
- **The policy is read once, after `.env`**, and every request uses it, including a `CorsMiddleware` registered by hand; changing the environment while the app runs changes nothing.
- **New: `Access-Control-Expose-Headers: X-Request-ID`** on an allowed cross-origin response (never on a preflight or a refusal), so browser code can read the request id. `TINA4_CORS_EXPOSE_HEADERS` changes the list.
- **CORS applies without `Router::use(CorsMiddleware::class)`.** `App::start()` registers it, as Python, Ruby and Node always have. An app with `TINA4_CORS_ORIGINS` set and no registration now sends CORS headers; the explicit call still works and can stay.
- Under the built-in socket server (a child per request), a refused-origin warning is logged once per reason per serving process, as it already was with `TINA4_SERVE_FORK=false` (ADR-0066 s5). The forked children share a reason-only ledger in a private temp directory that the server removes when it stops.

### Added: the logger can name a wrapper's caller

- **`levelsBack` on every `Log` event method** (`debug`, `info`, `warning`, `error`, `critical`; third argument, or `levelsBack:` by name). A logging helper passes `levelsBack: 1` and the `function` field (`TINA4_LOG_FUNC=true`) names the helper's caller instead of the helper. The default of 0 stamps exactly as before, a negative value counts as 0, and a depth past the top of the stack leaves `function` out. A closure counts as a frame. The value must be an `int`: `'1'`, `1.5`, `true`, `null` or `'abc'` throws `LogArgumentError` naming `levels_back`, and nothing is written. The parameter is typed `mixed` and checked inside so every non-integer fails the same way, as in the other three frameworks. A context key called `levels_back` is still ordinary data. Started by Schalk in #488.
- **The logger finds its own frames by class, not by function name.** An app function or facade method called `info` or `error` used to be skipped as if it were the logger: it was never stamped, and a facade that passed `levelsBack: 1` named one frame too high. Both are fixed.

### AutoCrud pagination bounds (PAGE-DEC-01)

- The list endpoint now clamps the low end the way it already capped the high end. `?limit=0`, a negative `?limit=` or a zero or negative `?per_page=` gives a one-row page (it used to read the whole table, past the 100-row cap), a negative `?offset=` becomes 0, and an offset past 9007199254740991 (2^53-1), sent directly or worked out from a huge `?page=`, is clamped to it instead of answering 500. A non-numeric `?limit=` (`?limit=abc`) now falls back to the default page of 10, as in Python; it used to become a one-row page. Thanks to Schalk (SAB13711), who wrote the clamp.
- The reported `page` is capped at 9007199254740991 as well. With the offset at that ceiling and `?limit=1`, the page worked out to 2^53, which the strict JSON encoder refuses, so `?offset=<huge>&limit=1` answered 500; it now answers 200 with `page` 9007199254740991. `DatabaseResult::toPaginate()` and `ModelCollection::toPaginate()` cap the page the same way for a direct caller.

## 3.13.170 - 2026-12-05

### Hardening and behaviour changes

- **A token always expires.** `Auth::getToken($p, null, 0)` (or the 2-arg `getToken($p, 0)`) now uses the default lifetime (`TINA4_TOKEN_EXPIRES_IN`, then `TINA4_TOKEN_LIMIT`, then 60 minutes); a lifetime of 0 or less used to mint a token with no `exp`. A negative lifetime logs one warning. An `exp` passed in the payload no longer survives a lifetime of 0 (#447).
- **A failed Bearer token is a 401,** also next to a live SSO session (it used to be let in on the SSO identity) (#447).
- **A token on the request decides who the request is.** With a valid Bearer (or body `formToken`) token and a live SSO session for someone else, the request used to run as the session's user. The SSO session now ranks after the header and body tokens, and an invalid presented token is refused even with a live SSO session (#445).
- **`FreshToken` keeps the expiry it arrived with.** For a body `formToken` the gate returns the same token instead of re-signing it with a new full lifetime (#447).
- `validToken` returns null for a signed token whose payload is a JSON list (the gate used to accept one) (#447).
- **Token time claims** beyond the integer range are compared as the number they are: a far-future `nbf` keeps a token not yet valid, and a non-finite claim is a 401 (#452).
- **Password hashes:** `checkPassword` refuses a stored iteration count that is not a plain whole number from 1 to 5,000,000, or an empty salt or hash, before any hashing; `hashPassword` throws `ValueError` outside that range. The default stays 260000 (#447, #452).
- A route with `->role()`/`->can()` that is also `->noAuth()` needs a token in either order: the right role gets 200, the wrong role 403, no token 401 (every caller used to get 403). The Swagger document uses the gate's own rule (#444).
- **Debug gallery routes:** in debug mode only the shipped gallery demos answer without a token. An application route under `/gallery/` or `/api/gallery/` keeps the normal auth rules (#444).
- `TINA4_CSRF` is read through `DotEnv::getEnv`, so a value set only in `$_ENV` takes effect. With it on, a Bearer value with whitespace around it no longer exempts a write from the form-token check, and the scheme is read in any case (#444, #447).
- **Proxy headers:** the session cookies (`tina4_session` and `PHPSESSID`), HSTS and the CORS same-origin check honour `X-Forwarded-Proto` only from a peer listed in `TINA4_TRUSTED_PROXIES` (#446).
- **Sessions:** a failed store read keeps the cookie's id but marks it unconfirmed, so for the rest of that request nothing is written under that id and no cookie is sent. The native session starts in `use_strict_mode` under a web server whatever the host's ini says. A session id that ends in a line break is no longer well formed (#446, #451).
- **Sign-in:** the README, example app and skill references now call `$request->session->regenerate()` at sign-in, so the id the browser had before signing in does not open the signed-in session. Do the same in your own sign-in routes (#451).
- **Rate-limit counts outlive the request.** Under php-fpm, Apache, `php -S` and the built-in server's fork and worker modes, each request used to start from an empty count. Counts now live in the configured shared cache (atomic increment on Redis, Valkey and Memcached) or, without one, in a locked file per client under `data/ratelimit/`. The global limiter runs before route matching and the auth gate, so 404s and failed sign-ins count (#448).
- **SSO:** introspection mode (the default) now checks the ID token's `iss`, `aud`/`azp`, `exp`, `iat`, `sub` and `nonce`, as `TINA4_SSO_VERIFY=jwks` does; its `sub` must match the introspected subject, and a refresh that returns an ID token is checked the same way. `iat` is required in both modes. A wrong `state` gets a 400 without cancelling the sign-in in progress (#445).
- **SSO settings have ceilings:** `TINA4_SSO_CLOCK_SKEW` at most 300 and `TINA4_SSO_JWKS_MAX_AGE` at most 86400, plain ASCII digits only; anything else fails configuration with an error naming the setting (#452).
- **`$request->path` is the path the router matches:** percent-escapes decoded once, except `%2F` and `%25`. The new `$request->rawPath` is the path as sent; the dev-admin gate, the feedback widget and the CORS preflight read it (#449).
- **Response cache:** an entry never outlives the response's own `s-maxage`/`max-age`/`Expires`, and a response that is stale on arrival is not stored (#449).
- The dev dashboard's `deps/install` and `scaffold/run` start composer and `tina4php generate` from an argument list, without a shell (#450).

### Fixes

- **The API key works as documented.** `Authorization: Bearer <TINA4_API_KEY>` opens secured routes (it answered 401). No user is attached, so `->role()`/`->can()` routes still answer 403. With `TINA4_CSRF` on, a write authenticated by the key is not asked for a form token (#444, #447).
- With `TINA4_JWT_ALGORITHM=RS256` and the private key in `TINA4_SECRET`, `validToken` verifies with its public half, so the app accepts the tokens it signs (#447).
- `Auth::getToken` and `Auth::refreshToken` honour `TINA4_TOKEN_EXPIRES_IN`/`TINA4_TOKEN_LIMIT` (both were a fixed 60), as do Frond form tokens. New helper `Auth::bearerFromHeader()` (#447).
- `auth_required` in `Router::getRoutes()` and the dev MCP `route_list` now matches the gate (`Router::routeRequiresAuth()`) (#443).
- **Sign-out always works.** `POST /auth/logout` is public and ends the local session even after the provider's token lifetime has passed, or with no session. `post_logout_redirect_uri` defaults to the local path on the origin of `TINA4_SSO_REDIRECT_URI` (#445).
- **Session cookie:** it is re-sent on every response for a stored session, so it no longer lapses one TTL after the first visit; `destroy()` sends an expired cookie; the sweep runs for the `filesystem` handler; `gc()` sweeps the MongoDB store (#446, #451).
- **Concurrent session saves:** the file store writes to a temporary file and renames it into place, so a reader never sees a half-written or locked record. Across processes the later save wins (documented in CLAUDE.md) (#446).
- The MongoDB session store's built-in client fails loudly on an `ok: 0` reply (#451).
- A status set with `$response->status()` is kept by `$response($data)` and `render()` called without a status (#449).
- `new Api('')` sends its Authorization header, and per-call Authorization/Cookie headers, to the URL each call names. A redirect to another origin still drops them (#449).
- Under a web server, SSO no longer fetches the provider's discovery document on every request: it is fetched when the SSO routes are used and cached under `TINA4_CACHE_DIR` for an hour (#452).
- Firebird: the final release of a connection now closes the attachment, which could hold a table open and hang a later `DROP TABLE` (#450).

### Windows

- `PortBind` binds exclusively on Windows, so two servers can no longer share a port and the free-port probe tells the truth. `App::findAvailablePort` probes the host the server binds without listening (#450).
- `PortTakeover` matches the exact local port and stops the holder with `taskkill` (#450).
- The dev dashboard and MCP shell commands, the post-write `php -l` and the test runner work on Windows; `SecretFile::update` persists the dev secret; `bin/tina4php` finds `.bat`/`.cmd` tools; `App::openBrowser` opens a browser instead of a console window; `Docs::search` stays within its time budget on NTFS (#450).
- The full PHPUnit suite runs on Windows against the lab services (#450).

### Behaviour changes users will notice

- **Setting `TINA4_RATE_LIMIT` switches the limiter on**; before, it also needed `Router::use()`. A `TINA4_RATE_LIMIT` or `TINA4_RATE_WINDOW` that is not a positive whole number throws `RateLimitConfigError` naming the setting: the built-in server does not start, and under php-fpm, Apache or `php -S` every request answers 500. `false`, `0`, `no` or `off` switches it off (logged once). Health and readiness probes are never counted (#448).
- **SSO starts while the provider is unreachable.** The SSO routes answer `503 SSO_PROVIDER_UNAVAILABLE` and retry discovery at most once every 60 seconds; under a web server every page used to answer 500 (#452).
- **`TINA4_SESSION_TTL=0` never expires** (it used to be replaced by 3600), and the cookie lasts for the browser session. Negative, decimal and text values use 3600 with one warning (#446).
- An invalid `TINA4_SESSION_NAME` (not an HTTP token) is replaced by `tina4_session` with one logged error (#451).
- A MongoDB session store with credentials (in `TINA4_SESSION_MONGO_URI` or the new `TINA4_SESSION_MONGO_USERNAME`/`TINA4_SESSION_MONGO_PASSWORD`) needs ext-mongodb and `mongodb/mongodb`; without them each operation fails with an error naming them (#451).
- A body `formToken` that fails verification is skipped, so a signed-in user posting a stale form is authenticated by the session (it was a 401) (#447).
- `getToken` throws `\JsonException` for a payload `json_encode` cannot encode, instead of signing an empty payload (#447).
- A doubled leading slash is no longer collapsed: `//admin/report` does not reach `/admin/report` (#449).
- On a request the auth gate refuses, the app-wide after-hooks now run and the route's own do not; the 401 page gets the debug toolbar (#449).
- In debug mode a gallery demo deployed into `src/routes` by an earlier version asks for a token until it is deployed again from the dev dashboard (#444).

### Upgrade notes

- If your app ever minted tokens with a lifetime of 0 or less, those tokens never expire: rotate `TINA4_SECRET`.
- Behind a TLS-terminating proxy, list it in `TINA4_TRUSTED_PROXIES` (or set `TINA4_SESSION_SECURE=true`). Only a listed proxy's `X-Forwarded-Proto` counts for the session cookies' `Secure` flag, HSTS and the CORS same-origin check, and the rate limiter tells clients apart only through a listed proxy.
- A MongoDB session store with credentials needs the official driver: ext-mongodb and `composer require mongodb/mongodb`.
- An invalid rate-limit setting now stops startup: check `TINA4_RATE_LIMIT` and `TINA4_RATE_WINDOW` before you deploy.

## 3.13.169 - 2026-12-02

### Breaking: behaviour that changed

- **A `src/` file that fails to load stops startup (ADR-0112).** Outside `TINA4_DEBUG`, a route or model file that fails to load (a parse error included) now throws `Tina4\DiscoveryError`. `php index.php` and `tina4php serve` exit 1 before listening and name the file and the cause; under `php -S`, PHP-FPM or Apache every request, `/health` included, answers 500. Before, the file was logged, skipped and the app served without it. Debug boots and re-scans keep skip-and-log. **Upgrade:** fix the file, or set `TINA4_STRICT_DISCOVER=false` to restore the old behaviour (#404).
- **Database URL query options reach the driver (ADR-0113).** The query string of a database URL is now connection options, read once by `Tina4\DatabaseUrl`, handed to the driver and never dropped or folded into the database name. An option the engine or driver cannot honour is refused at connect instead of being ignored. `?sslmode=require` on PostgreSQL now applies (it used to connect in plain text), `?application_name=` reaches the server, MySQL `?charset=` sets the connection charset, and MSSQL `?encrypt=` / `?trustServerCertificate=` map to ext-sqlsrv (pdo_dblib refuses `encrypt=true`, as FreeTDS cannot require TLS per connection). Firebird accepts `charset` and `driver` only; PostgreSQL refuses endpoint keys (`host`, `port`, `dbname`, `user`, `password` and similar) in the query. **Upgrade:** a URL that carries an option your driver cannot honour now fails at connect; remove it or use a driver that supports it (#403).
- **One connection per process.** A forked process never uses a connection it inherited. Under `TINA4_SERVE_FORK` (the default where pcntl exists) and the `TINA4_SERVE_WORKERS` pool, a database opened before the fork was the same server session in every process, so one request's rollback could undo another request's write on PostgreSQL and MySQL. Each child now opens its own connection on first use; the parent's stays untouched. SQLite is unaffected (#399).
- **Docker base image is `php:8.6.0-nts-alpine3.23`.** The image moves from `php:8.4.27-cli-alpine3.23` to the PHP 8.6 non-thread-safe build, with mbstring compiled in (PHP 8.6 images no longer bundle it). The Dockerfile that `tina4php init` writes matches (`php:8.6-nts-alpine3.23`, mbstring built, `TINA4_OVERRIDE_CLIENT=true` so the container starts). Do not use `php:8.6-cli-*`, which is thread-safe from PHP 8.6 (#400).
- **A path parameter no longer replaces the handler's `request` / `response` argument.** A `Request` / `Response` type hint (or, untyped, `request` / `req` and `response` / `res`) now binds the request and response first, so `/items/{request}` no longer handed the segment to `$request` or raised a `TypeError` for a typed handler. The segment stays in `$request->params` (#398).
- **`tina4php generate` takes nested names for `route` only.** `generate route reports/sales` writes `src/routes/reports/sales.php`; every other generator refuses a nested name before writing anything, with a message and a non-zero exit. A failed write now rolls the whole generate back and says `Nothing was written.`; it no longer prints `Created` after a failed write (#402).

### Security

- The standalone `WebSocket` server reads each connection's upgrade request in its select loop, within `WebSocket::HANDSHAKE_TIMEOUT` (10 seconds) and `WebSocket::MAX_REQUEST_HEAD` (16 KiB), the same limits as tina4-python and tina4-ruby. A request that arrives in pieces is served, other clients are answered meanwhile, a connection that sends no complete request in time is closed, and an oversized head is answered 400 (GHSA-4gr9-chq4-jjmm, high; #407).
- `TINA4_WS_MAX_CONNECTIONS` (default 10000; a value that is not a positive whole number uses the default) caps open WebSocket connections on both the built-in and the standalone server. Past the cap the upgrade is answered 503 before the handshake, and a closed connection frees its slot. In a `TINA4_SERVE_WORKERS` pool the cap applies per worker (#405).
- When a handler has already sent its status line and part of its body, an error afterwards is logged and the response ends there: no error page is appended and `http_response_code()` is not called again (#408).
- The value of a secret-valued database URL option (`password`, `pass`, `pwd`, `passwd`, `sslpassword`, or any name containing `password`, `secret` or `token`, in any letter case) is masked as `key=***` wherever a URL is shown: `DatabaseUrl::redact()`, `toSafeString()`, `print_r` / `var_dump` / `json_encode` of a `DatabaseUrl`, `scrubMessage()`, the PostgreSQL connect error and the dev MCP `env_list`. Other options such as `sslmode=require` stay readable (#409).

### Added

- `TINA4_SSO_VERIFY=jwks` verifies the ID token against the provider's JWKS (RS256 and ES256 only; strict `iss`, `aud`, `azp`, `exp`, `nbf` and `nonce`), so providers with no introspection endpoint, such as Microsoft Entra ID, work (ADR-0114). `TINA4_SSO_CLOCK_SKEW` (default 60) and `TINA4_SSO_JWKS_MAX_AGE` (default 3600) tune it; a token with no `kid` is accepted only when exactly one key fits. In both modes UserInfo is merged only when its `sub` matches the ID token's. Needs ext-openssl (#401).
- `Database::addConnectHook()` registers a hook that runs on every open connection and on each new one; the ext-pgsql and pdo_pgsql adapters replay it after a reconnect, before any statement runs. `TINA4_DB_RECONNECT_RETRY=false` surfaces a dropped connection instead of re-running the statement (#404).

### Fixed

- A PostgreSQL connection that drops after a raw-SQL `BEGIN` is no longer retried as a lone statement in autocommit, which committed half the transaction. The retry reads the server's transaction status and refuses it; pdo_pgsql also no longer swallows a drop in `fetch()`'s count probe, and reopens its handle after a `COMMIT` or `ROLLBACK` fails on a dead link. Both adapters log a warning when they reconnect (#404).
- `Migration::detectDialect()` reads the database type every wrapper forwards, so a cached or wrapped adapter gets its engine's migration DDL (#403).
- The standalone `WebSocket` server no longer discards bytes that arrive after the upgrade request head; they are kept as the connection's first frames. On Windows, a request that arrived a moment after the connection opened is served instead of being closed unanswered (#407).
- `.claude/commands/tina4-websocket.md` gave the WebSocket connection default as 1000; it is 10000 (#405).

### Changed

- The dev MCP `env_list` masks secret-valued options in a database URL or keyword DSN instead of returning it as written (#409).
- Tests pin that binary stream chunks reach the wire byte for byte and binary `Api` bodies are returned byte for byte, and that a WebSocket connection is released when the peer closes its side (#398, #406).

## 3.13.168 - 2026-12-01

### Security

- One request can no longer stop `tina4 serve` (GHSA-q36h-qvr9-vgj4, high). The socket server parses a request in its own process before it hands it off, and an exception raised while parsing one connection's request unwound out of the accept loop and ended the server for every client. The official `tina4stack/tina4-php` image runs this server, so rebuild images based on it. A per-connection safety net now logs the failure without the request body, answers that connection 500, closes it and keeps serving; in a forked request child it ends the child. PHP-FPM, Apache and `php -S` were not affected (#392).
- A query string or form body with more fields than php.ini's `max_input_vars` keeps the first `max_input_vars` fields, logs PHP's "Input variables exceeded" warning through `Tina4\Log`, and the request runs, as under PHP-FPM. Raise `max_input_vars` in php.ini to accept more (#395).
- One WebSocket frame can no longer hang `tina4 serve` (GHSA-xwww-f5w8-v9g9, high). `WebSocket::decodeFrame()` read a frame's 64-bit length signed and had no size limit. It now refuses a declared length that RFC 6455 forbids or that is past `TINA4_WS_MAX_FRAME_SIZE` (default 1 MiB, the same setting and default as tina4-python) before it waits for the payload, and the socket server and the standalone WebSocket server log a warning and close that connection. **Upgrade:** an app that sends frames over 1 MiB must raise `TINA4_WS_MAX_FRAME_SIZE` (#397).
- A raw NUL byte in a query string or `application/x-www-form-urlencoded` body parses like `%00` on every PHP version, through the new `Request::parseQueryString()`, which the socket server, `Request`, `TestClient` and `WebSocket::wsToken()` all use. PHP 8.6 makes `parse_str()` throw on one, and PHP 8.2-8.5 silently dropped everything after it (#392).
- The dev-admin file endpoints refuse a path holding a NUL byte. On PHP 8.2-8.5 a trailing NUL was trimmed and the endpoint read, served or deleted the file it named; on PHP 8.6 it answered 500 (#392).

### Fixed

- PHP 8.5 and 8.6 support. No deprecated calls are left on the framework's own paths: response headers are read with `http_get_last_response_headers()` where it exists (PHP 8.4+) instead of `$http_response_header`, the dev-admin supervisor transport no longer calls `curl_close()`, and the AMQP frame-end check no longer calls `ord()` on the empty string `fread()` returns at EOF (#392).
- `Api` and `AI` clients: a chunked response whose chunk size is not 1-15 hex digits is refused with `ApiStreamError` / `AIHTTPError`, instead of being read as the end of the body or failing with a `TypeError` (#392).
- The demo app bundled in the Docker image serves its pages again: `/` and the shop pages answered 500, `/admin` answered 500 instead of redirecting to `/login`, and an unknown product answered 500 instead of 404. The image CI gate now requires those pages to answer, not just `/health` (#393).

### Changed

- CI runs the suite on PHP 8.2, 8.5 and 8.6, the last both non-thread-safe and thread-safe, in the official `php` images, and a PHP deprecation on any of them fails the build (#392). From PHP 8.6 the official `php:8.6-cli` image is the thread-safe build; the non-thread-safe build is `php:8.6-nts`.

## 3.13.167 - 2026-11-30

### Security

- The built-in server builds each request from that request's own bytes (GHSA-cg87-jj4v-7xj7, high). Under `tina4 serve` / `Tina4\Server`, `Request` was built before `$_SERVER` was refreshed, so a request with no query string took the previous request's `$request->queryString` and `$request->url`, which could carry another user's token; the response cache keys on that URL. WebSocket upgrades and messages never refreshed the superglobals, so a socket handler reading `$_COOKIE` or `$_SERVER` saw the last HTTP request's values. For JSON and form bodies `$request->rawBody` was always empty, which made webhook signature checks impossible. PHP-FPM, Apache and `php -S` were not affected (#382).
- Cookie names are never percent-decoded (GHSA-6j8p-j4p3-f8wh). The built-in server decoded cookie names and let the last pair win, so a cookie the browser knows as `%5F%5FHost-session` reached the app as `$_COOKIE['__Host-session']`, defeating the `__Host-`/`__Secure-` guarantees. Names are now matched literally, the first of two same-named cookies wins, `$_COOKIE` and `$request->cookies` share one parser, the session lookup no longer falls back to `$_COOKIE`, and `Response` no longer encodes cookie names (#382).
- A route or global middleware that cannot be found or called answers 500 instead of letting the request through unguarded (GHSA-fm6f-3pqq-h36h). Check your log for `Middleware not found` warnings before upgrading: a misspelt middleware name now fails closed (#382).
- Routes match the path with `%2F` and `%25` still encoded, and each parameter is decoded exactly once (GHSA-7vj6-vpp6-r82q, low). `/f/a%2Fb` no longer reaches a two-segment route, `/admin%0A` no longer matches `/admin` (patterns are `D`-anchored), `+` stays `+`, and `%00` is refused. Every `/__dev` gate classifies a request by the same decoded path the router matches (`DevAdmin::gatePath()` over `Router::matchablePath()`), so an escaped spelling such as `/__d%65v` is refused exactly like `/__dev` (#382, #389).
- The `Api` client refuses CR, LF and NUL in header values, and header names or methods that are not RFC 9110 tokens, on every send path (GHSA-wjrr-pmm8-x4h8). A refused request returns the normal error result and sends nothing; the value is never echoed (#383).
- The `Api` client no longer follows a redirect from https to http, or a 307/308 that would carry a request body to another origin; the 3xx is returned to the caller. Every non-GET/HEAD 301/302/303 becomes a bodyless GET, as in the Ruby and Node clients (GHSA-9pmj-4fhx-wh27, low) (#383).
- `Api` connection errors name only `scheme://host[:port]`, never the URL's password or query string (GHSA-v3mv-7jrj-6v3r, low) (#383).
- CSRF form tokens fail closed on session binding. `form_token()` now binds to the request's own Tina4 session (it bound to PHP's native session, which does not exist under `Tina4\Server`, so tokens were usually unbound). A bound token is refused when no session resolves or the session differs, and an unbound token is refused on any request that has a session. `ResponseCache` no longer stores a page that installs a new session. **Upgrade:** a form rendered before the upgrade is refused once, until the page is reloaded; code that posts a hand-minted `Auth::getToken(['type' => 'form'])` must render the form in the request instead (#384).
- The health endpoint (`/health`, `/__health`, `TINA4_HEALTH_PATH`) reports `version` only with `TINA4_DEBUG=true`; in production the body is `{"status", "uptime", "framework"}` (ADR-0078). Read the version from `\Tina4\App::$VERSION` instead (#386).
- `Tina4\App` chains onto an error handler the application installed before it, instead of replacing it: that handler sees each error first, and a warning it handles (returns `true`) no longer becomes a 500 (#387).

### Fixed

- `Api`: an explicit `$contentType` wins, else a Content-Type configured on the client (or a stream's per-call header), else `application/json`. The default no longer overwrites a configured Content-Type, and a header configured in another case (`content-type`, `user-agent`, `authorization`, `cookie`) replaces the framework's own instead of going out as a second line (#385).
- Graceful shutdown drains in-flight requests in fork-per-request mode, the Linux and macOS default (ADR-0017). SIGTERM used to exit at once and leave each request running in an orphaned child; Ctrl+C killed them mid-response. The server now waits for its request children up to `TINA4_SHUTDOWN_TIMEOUT` (default 30s), kills any still running, and exits 0 (#388). Pool mode (`TINA4_SERVE_WORKERS` above 1) gets the same drain: a worker that receives SIGTERM or SIGINT stops accepting and finishes its in-flight request, a connection arriving during the drain is refused instead of accepted and reset, and a worker still running at the deadline is killed instead of outliving the server (#390).

### Changed

- Under PHP-FPM, route parameters are percent-decoded once, as they already were under `tina4 serve`; under `tina4 serve`, `$request->path` is the raw path, as under PHP-FPM (#382).
- `Api::attempt()` (protected) takes `?string $contentType = null`; a subclass that overrides it with a `string` default must update its signature (#385).

## 3.13.166 - 2026-11-24

### Security

- Modifiers chained on `Router::any()` reach every method (GHSA-v2m3-jwg5-vv65, high, reported with a patch by Michael Smit). `any()` registered GET, POST, PUT, PATCH and DELETE but pointed the chain at the GET route only, so `Router::any('/admin', $h)->role('admin')` refused a user token on GET and answered 200 on POST, PUT, PATCH and DELETE. `role()`, `can()`, `secure()`, `noAuth()`, `noCsrf()`, `cache()`, `noCache()` and `swagger()` now apply to all five routes. `any()->noAuth()` and `any()->noCsrf()` now open all five methods, as written (#379).
- Database URL redaction never prints the password (GHSA-h2mr-m3v3-cq8c, reported by Michael Smit). A password containing `/ ? # @ %` or a space, a URL with one slash or no colon after the scheme, a URL with no host, or a non-numeric port printed the password, or part of it, in startup logs, connection errors and exception messages. One rule now finds the password (userinfo ends at the last `@`) and one parser replaces `parse_url()` at every call site; refusals never echo the value. Also covered: AMQP split at the first `@`, the MySQL/MSSQL error that printed the raw host string, the connect-timeout message that printed its target raw (ODBC's whole connection string included), and Kafka printing `kafka://u:pw@h`. A dumped or JSON-serialised `GraphUrl` hides its password. An unencoded `@` in a path or query is refused (encode it as `%40`) (#380).

### Fixed

- A failing seed file fails loud (ADR-0108). `seedDir` reported seeds it never ran: it required each file but never called the closure the file returns. It now calls it, returns the executed paths in order, skips `_` files, and on a failure logs and throws `Tina4\SeedError` naming the file, the files that ran before it and the cause. `tina4php seed` runs through `seedDir` and exits 1 on a failure (it died with exit 255) (#375, #376).
- Windows: the built-in server shuts down gracefully on Ctrl+C, Ctrl+Break and a service stop through a console control handler; with no pcntl on Windows it had no graceful shutdown at all (#374).

## 3.13.165 - 2026-11-22

### Fixed

- Windows: the broken-import marker name drops the drive letter's colon. It kept `C:` in the filename, so NTFS wrote an alternate data stream and no `data/.broken/*.broken` listing found the marker (#372; same rule in tina4-python#328, tina4-ruby#183, tina4-nodejs#211).
- `DatabaseSessionHandler::close()` releases a connection the handler opened itself. It was a no-op, so the connection, and SQLite's `-wal` / `-shm` files, stayed open until the process ended. An injected connection is never closed; `close()` is idempotent and the next use reopens lazily (#372; same rule as tina4-ruby and tina4-nodejs).

### Changed

- AI skills: tina4-developer-php carries `updated_for_version: 3.13.165`. Its content changed in 3.13.164 while the field still said 3.13.147, so an older install reported itself current; it now reports itself out of date.

## 3.13.164 - 2026-11-17

### Fixed

- Static `\Tina4\Frond::addGlobal` / `addFilter` / `addTest` now reach every page `$response->render` produces, whenever they are registered; before, only engines built after the call saw them, and the response engine already exists after `App::start()`. Instance-level registrations stay local to their engine (#368, #370; ADR-0106, ADR-0107; parity with tina4-python, tina4-ruby, tina4-nodejs).
- The worker pool no longer grows when it reaps a process it did not spawn. `runWorkerPool()` reaped with `pcntl_waitpid(-1)` and respawned a worker for every reaped pid, so an orphan re-parented to the master (PID 1 in a container, or a subreaper) added a worker each time - 8 grew to 15 in a day. Only the pool's own workers are replaced now; other children are still reaped (#360, closes #358).
- A SIGTERM that arrives while the accept loop builds its read set no longer exits 255. `stop()` could close the listening sockets between building the list and `stream_select()`, which then threw a `TypeError` that `@` does not suppress. A shutdown in progress now leaves the loop cleanly and exits 0; any other error still surfaces (#364).
- `tina4php serve` no longer prints "Port N is in use; takeover is disabled outside dev mode" for a port nothing holds (#362, parity with tina4-python#318, tina4-ruby#173, tina4-nodejs#198).
- `/__dev` memory figures report the process's resident memory (VmRSS, peak VmHWM) where the OS exposes it, not PHP's allocator heap, which read about 30 MB low. `memory_source` says which was used (#363).

### Changed

- AI skills: the shared tina4-maintainer and tina4-js skills are synced with tina4-python; tina4-developer-php's contradictions are fixed against the code (frond.js API, `getPayload` is an unverified decode - use `validToken`, `ModelCollection` reads, the WebSocket handler signature, realtime auth by default); the skill forbids patching the framework (#366, #369).
- AI tool files point at `CLAUDE.md` for the full API; `AGENTS.md` / `.cursorrules` give PHP's port 7145 (they said 7146) (#367).
- `llms.txt` follows the llmstxt.org specification, with link lists to the markdown docs and a CI check (#365).
- Test-only: the raw-TCP contract tests take their own free port instead of the HTTP port + 1 (#361).

## 3.13.163 - 2026-11-13

### Fixed

- A Kafka tombstone (a null-value record, such as a Debezium delete marker) no longer stalls the consumer. The decoder answered a tombstone with the same null it uses for "nothing", without its offset, so `fetchNext` never advanced: every `pop()` returned null, the records behind the tombstone were never read, and nothing reported an error. `pop()` now steps past a tombstone (or an empty value) and keeps reading within a 1 s deadline, capping the broker's long-poll wait to the time left once past one, and stops rather than spins if the offset would not advance. Nothing is committed on the tombstone path: acknowledging the next record commits past the skipped tombstones, so a restart gets past them too. Acknowledge, retry and dead-letter are unchanged. Verified against a live broker producing real tombstones (#357, parity with tina4-python#309, tina4-ruby#169, tina4-nodejs#194).
- Correction to the 3.13.162 entry below: it says PHP "was never affected" by the tombstone bug. That is true of the crash only; the PHP consumer stalled at a tombstone in 3.13.162 and earlier, fixed above.

## 3.13.162 - 2026-11-10

### Changed

- Version bump to keep all four frameworks (Python, PHP, Ruby, Node.js) on one version line. The substantive fix in 3.13.162 is the Kafka tombstone (null-value) consumer crash in the Python and Ruby consumers (tina4-python#303). PHP's pure-protocol Kafka decoder already guards a null value-length field, so PHP was never affected — this is a version-only bump for PHP.

## 3.13.161 - 2026-11-09

### Fixed

- TestClient now loads `.env` the way the app does (first-wins, `.env.local` then `.env`), so a test that does not boot the app still sees `TINA4_SECRET` and other variables instead of failing with a misleading error that points at `.env` (#296).
- `TestResponse` response-header lookups are now case-insensitive, matching `getList()`: a new `header()` accessor reads a single header by any case (`header('Location')`), since a PHP array cannot be subscripted case-insensitively (#300).

## 3.13.160 - 2026-11-07

### Fixed
- The secure-by-default auth gate answered a tokenless request to a protected route with
  a raw `401 {"error": "Unauthorized"}` JSON body whatever the client's `Accept`, and a
  role/permission-guarded (RBAC) route answered a bare `403` the same way — so a browser
  that posted a form after its session expired saw raw JSON instead of the error page. Both
  now route through `Router::renderError`, the shared negotiated renderer every other
  framework error already used (ERR-DEC-02): a browser gets `errors/401.twig` /
  `errors/403.twig`, an API client the `{error, code, message, status, request_id}`
  envelope (#342).
- `Middleware::middleware500` answered a raw `500 {"error": "Internal Server Error",
  "status": 500}` body regardless of `Accept` and with no request id. It now negotiates the
  same way (via the new public `Router::negotiatedError`) — `errors/500.twig` for a browser,
  the JSON envelope with the request id for an API client — while keeping the exception out
  of the body (CWE-209) (#342).
- `401` gained its `UNAUTHORIZED` entry in the error-code-name map, so the negotiated 401
  JSON envelope carries a real code rather than `HTTP_401`.

## 3.13.159 - 2026-11-06

### Fixed
- `generate route/service/queue/websocket/listener` co-emitted a test that asserted the
  stub still threw `RuntimeException`, so filling the handler in correctly turned the
  project's own suite red. The generated test now asserts the handler is wired and stays
  green both as the scaffold stub and once implemented (#270).
- `tina4php migrate` applied a freshly scaffolded comment-only migration and recorded it
  passed, so the real SQL written later under the same filename never ran. The runner now
  keeps a migration pending while it still bears a `tina4:edit` marker and has no
  executable SQL; a scaffolded `CREATE TABLE` is real DDL and still applies (#288).
- `migrate:create create_*_view` scaffolded a runnable `CREATE TABLE <name>_view`, so
  `migrate` built a table and never the view. A `*_view` name now scaffolds commented
  `CREATE VIEW` guidance that is kept pending until written (#297).

## 3.13.158 - 2026-11-05

### Added
- Raw TCP service primitive (feature 142, ADR-0102): an in-process TCP listener with
  on_connect/on_data/on_close callbacks and a connection registry for server->device push.
- ORM chainable `skip()` / `offset()` / `take()` on the query builder.

### Changed
- Kafka queue backend commits consumer-group offsets durably, per record, and consumes
  externally-produced records (ADR-0105).
- Frond `date` filter accepts both strftime and Twig/PHP `date()` letters (ADR-0103); an
  unclosed `{% block %}` now fails loud (ADR-0104); `form.collect()` sends every selected
  option of a `<select multiple>`.

### Security
- frond.js no longer sends the signed-in bearer token to another origin or accepts a
  FreshToken from one, and no longer writes the token into a `formToken` field
  (GHSA-q2gc-fpw5-3v3c).
- The dev-reload WebSocket is gated on the raw socket peer, not only the Host header (GHSA-fppx-fvq6-w3wc).
- Resolves additional advisories shipped in this release; full notes in the documentation.
- Database/MQTT/Messenger/Graph credentials are kept out of exception stack traces via `#[\SensitiveParameter]` (GHSA-rmg6-3r7f-pcw6, GHSA-r2x2-4r3v-rhqx).

## 3.13.157 - 2026-11-02

### Added
- Parity regression guard for the Frond malformed-`{% endblock %}` contract
  (`tests/FrondMalformedEndblockHangTest.php`). PHP's token-bounded template
  parser is already immune to the hang fixed in tina4-python#271; this locks the
  contract. Version bump keeps all four frameworks in lockstep.

## 3.13.156 - 2026-11-01

### Added
- Kafka queue: `Queue::push($payload, $priority, $delay, raw: true)` (and
  `produce(..., raw: true)`) now produces the value with NO Tina4 envelope
  (`{payload, priority, attempts}`) and no injected `id`, so a non-Tina4 service
  consuming the topic receives the exact top-level schema it expects
  (tina4-php#264). It is a Kafka-only option; the file/rabbitmq/mongodb backends
  refuse `raw=true` by name (the envelope is internal bookkeeping that
  pop/retries/dead-lettering depend on). The default path is unchanged.

### Fixed
- Kafka queue: the consumer's `auto.offset.reset` was hardcoded to `earliest`,
  so a new consumer group could not opt into `latest`. It now reads
  `TINA4_KAFKA_AUTO_OFFSET_RESET` (then the bare `KAFKA_AUTO_OFFSET_RESET`),
  defaulting to `earliest` so current behaviour is unchanged (tina4-php#263).
  Surfaced on the declared consumer config for parity; this backend's raw fetch
  path reads from the earliest retained offset.

## 3.13.155 - 2026-10-29

Version bump for cross-framework parity. No PHP framework changes this release —
the 3.13.155 fixes were in tina4-python's scaffolding generator and development
server (generated sync-ORM handlers, the generated test secret, and a serve test
port above 65535). PHP already handled every one of those cases.

## 3.13.154 - 2026-10-23

### BREAKING
- Realtime (WebRTC): `GET /api/rtc/config` (which mints ephemeral TURN
  credentials) and the `/ws/rtc/{room}` signalling socket now require a valid
  token by default (ADR-0101, tina4-python#252). They were public, with no way
  for an app to close them, so the TURN relay was an open resource. Opt out with
  `TINA4_RTC_REQUIRE_AUTH=false` (or `0`/`no`/`off`) for anonymous calling; any
  other value keeps them secured. If your app relied on the open routes, set
  that env var.

### Fixed
- Frond: a bare reference to a zero-argument `Closure` global is now invoked and
  its return value used for both `{{ g }}` output and `{% if g %}` truthiness,
  matching Node (ADR-0085, tina4-documentation#90). `g()` still calls exactly
  once; a non-callable global and a `Closure` that declares parameters are
  unchanged.
- CSP: the per-response nonce is no longer injected into a `script-src` /
  `style-src` directive that already carries `'unsafe-inline'` (ADR-0100, #330).
  A browser ignores `'unsafe-inline'` once a nonce joins the same directive, so
  inline content an app deliberately allowed through `TINA4_CSP` was silently
  blocked from 3.13.143 on. The app's explicit choice now wins; the strict
  default policy is still nonced.
- PostgreSQL: `PdoPostgresAdapter` reconnects after the server drops the link,
  so the next statement recovers instead of failing (#245).
- Security: connection secrets are kept out of stack traces (#326).

### Changed
- Docker: the shipped image is pinned to patched PHP 8.4.27 for
  CVE-2026-109618 / CVE-2026-109619 (#325).
- Skills: the maintainer skill gains an off-skill self-audit reflex.

## 3.13.153 - 2026-10-21

### Fixed
- Skills: restore the bundled AI skills that earlier releases dropped —
  tina4-seo and tina4-a11y (#117), and tina4-design's stop-and-wait approval
  gates (#128). No framework code change; this release re-tags the restored
  skills so the install bundle and its CDN fallback mirrors carry them again,
  and the bundle generator now refuses to ship a skill set smaller than the one
  already published.## 3.13.152 - 2026-10-20

### Fixed
- Database: the PostgreSQL adapter reconnects after the server drops the
  connection (failover, idle reap, pg_terminate_backend) instead of failing
  every statement until a restart, and surfaces transaction-control failures
  raw so the connection pool can discard a dead connection - parity with the
  Python master (#244).
- CLI: `--help` / `-h` on any command prints that command's usage and changes
  nothing. Before, handlers never looked for it and ran for real:
  `generate model --help` wrote a model named `--help`, `init --help` scaffolded
  a project, `lint --help` installed phpcs, `serve --help` started a server.
- CLI: an unknown option is refused with a did-you-mean (`--feilds` ->
  `--fields`) instead of being silently dropped, and a value option given no
  value is refused instead of being ignored (`--fields`, `--every`).
  `--name=value` works as well as `--name value`.
- CLI: `test` hands its arguments to PHPUnit (`tina4php test --filter Product`),
  as `tina4python test` does to pytest. They used to be dropped, so
  `test --filter x` silently ran the whole suite.
- CLI: `generate` refuses a name that starts with `-`.
- CLI: `ai --all` installs every context file, as its help says; it opened the
  menu before (`ai all` still works).
- CLI: `generate crud <Name> --skip-model` works. `generate model` has always
  suggested it, but no generator had the option; it was silently ignored and
  would now be refused.

## 3.13.151 - 2026-10-15

### Security
- Cross-Origin-Opener-Policy joins the default security-header set (`TINA4_COOP`,
  default `same-origin-allow-popups`). It pairs with a COEP header to unlock
  `SharedArrayBuffer` and WASM threads in the browser.
- S3 storage is a zero-dependency SigV4 client (no aws/aws-sdk-php). It now fails
  loud on a missing credential, retries 429/5xx and dropped connections with capped
  backoff, honours `Retry-After`, and keeps the endpoint path prefix.
- MongoDB keeps bound values out of the parsed SQL text, closing a SQL-text
  injection path in the provider.
- CRUD attributes are de-raw'd, the 302 redirect is guarded, CodeQL core findings
  are cleared, and the CI workflows run least-privilege with SHA-pinned actions.

### Docs
- The README built-in feature count is corrected (55 -> 140).

## 3.13.150 — 2026-10-11

### CRUD
- `AutoCrud` resolves its database LAZILY: the constructor DB is optional and
  `ORM::database()` is fetched only when a request actually queries. A `generate
  crud` route file now registers (`new AutoCrud()->register(Model)->generateRoutes()`)
  at route-discovery time with NO database bound — matching Python/Ruby — instead
  of throwing "No database configured". The generated route emits `new AutoCrud()`.

### Dev admin
- The dashboard AI talks to the `tina4 ai serve` gateway on :11435, not a model
  directly; `/__dev/split` serves the shared split-preview asset; the Code
  Landscape metrics bubbles are free to spread (zoom-out + Fit frame the layout).

## 3.13.149 — 2026-10-10

### CRUD
- A CRUD admin page out of the box: `Crud::toCrud($request, ['model' => Model::class])` renders a
  searchable, sortable, paginated admin screen and registers the model's AutoCrud routes (ADR-0094).

### Migrations
- Startup auto-migration holds a cross-process lock, so concurrent boots apply each migration
  exactly once; the SQLite/Firebird lock file now lives in the system temp dir (#277).

### Dev server
- The dev dashboard and toolbar are reachable from a Docker dev box via `TINA4_DEV_ALLOWED_PEERS`;
  a viewer the gate refuses gets no toolbar (#279).
- `Database::create()` accepts the `pgsql://` scheme as an alias of postgres (#280).
- A configurable SMTP timeout is reported as a timeout instead of hanging the request (#278).
- A refused startup auto-migration answers 500 without leaking a trace (#276).

## 3.13.148 — 2026-10-05

### Sessions
- An anonymous request stores no session: a request that never writes to the session no longer
  creates or persists an empty session record (cross-framework fix, landed in all four frameworks).

### AI skills
- `tina4-developer-php` skill `updated_for_version` bumped.

## 3.13.147 — 2026-10-05

### Dev MCP tools (fixes #271)
- `database_columns` reads schema metadata so an empty table returns its columns; a missing table returns a clear `table not found` error.
- Tool argument validation returns an actionable `missing/unknown argument` error instead of a raw ArgumentCountError / 500; `api_method` now populates `params` and `return`.
- `route_list` entries include each route's `middleware`, so a middleware-guarded route is distinguishable from an open one.
- `detectFileChanges` flags a new route file added at runtime (restart-required warning).
- Developer skill corrected: PHP routes/models need a restart, and `api_method` shown with argument names.

## 3.13.146 — 2026-10-04

### AI skills
- Every skill now opens with a content list (table of contents) and a degrees-of-freedom legend (what is inviolable, what is a default, what is judgement).
- New `tina4-cli` skill documents every `tina4` command and flag and the scaffolding discipline.
- `tina4-maintainer` gains task checklists (PR review, release, installer signing, parity sweep); `tina4-design` split into focused reference files.
- Skills installer now supports one-level-nested references; `install-skills.ps1` re-signed.

### Framework
- No framework code changes - the version bump carries the skills release across all four frameworks at parity.

## 3.13.145 — 2026-10-03

Three fixes land together. The Api client no longer carries an application-configured header onto a different origin: credentials travel under many names (`X-Api-Key`, a custom bearer header), so on a cross-origin redirect only content-negotiation and transport headers cross, and every configured or per-call header is bound to the origin it was meant for. `tina4php serve` no longer breaks native PHP sessions: the startup banner was `echo`ed, and in the CLI SAPI (output_buffering=0) the first echo marks headers as sent for the whole process, so PHP then refused `session_start()`/`session_regenerate_id()` on every request the server handled - the banner now writes straight to STDOUT (`Server::console`), leaving `headers_sent()` false. And `tina4php migrate` now exits non-zero when the database is unreachable or otherwise unusable: an uncaught connection failure on the CLI used to let a handler return and exit 0, so CI read a failed migration as success. All three are proven against real dependencies, no mocks. No required runtime dependencies.

## 3.13.144 — 2026-10-02

A routed HEAD now reports the `Content-Length` the GET would have sent, not `0`. The built-in socket server recomputed `Content-Length` from the response body just before writing it, and on a HEAD the body is already stripped to empty (the dispatcher sets the length then empties the body, RFC 9110 s9.3.2), so the recompute overwrote it with `strlen('') = 0` - every routed HEAD shipped `Content-Length: 0`, defeating the size estimate a link checker, monitor or cache validator probes for. The server now respects a `Content-Length` the response already declares (a HEAD answer, or a static file that pins its own) and only computes from the body when none was declared or a body is present, so a normal GET and a compressed body stay correct. The in-process conformance test never caught it because it reads the dispatcher's Response, not the wire; a new test boots the real server and reads the raw socket (exactly one `Content-Length` equal to the GET length, empty body), mutation-proven. Also internal: the serve-debug readiness harness is unified on the `Server:`-banner identity guard across all four frameworks. The framework still has no required runtime dependencies.

## 3.13.143 — 2026-10-01

A fresh project's own styling now loads under the strict default Content-Security-Policy. The framework serves `default-src 'self'`, which a browser enforces by refusing every inline `<style>` and `<script>` -- so a new project rendered unstyled with its scripts blocked. The framework now mints one nonce per response, injects it into the `style-src` and `script-src` directives, and stamps it on every inline block it emits, de-inlining the `style=` and `on*=` attributes it used to rely on; a template that needs an inline block stamps `csp_nonce()` on it (ADR-0088, #261). A session's expiry now slides on activity: a read-only request that touched a stored session re-writes the merged record to move the deadline forward, so a request in flight next to a logout no longer loses the wrong state (ADR-0087, #260). Internally, the serve-debug readiness probe is identity-guarded so a foreign server on a reused ephemeral port can no longer be mistaken for the child under test -- a continuous-integration flake fix with no runtime change (#262). The framework still has no required runtime dependencies.

## 3.13.142 — 2026-09-30

Calling `session_regenerate_id()` in the middle of a request used to lose the new session: PHP had already flushed the old `Set-Cookie` header, so the browser kept pointing at the retired id and the fresh session went nowhere. This was a PHP-native session bug, and the router now fixes it -- `Router::finishNativeSession` re-emits the session cookie after a mid-request regenerate, so the id that lands in the browser is the one you just rotated to (#253, #254). Rotate the session right after a login or a privilege change and it now sticks. Underneath, the framework tidies itself: four heavy functions shed their complexity -- `Docs::parseSource` (CC 57 to 23), `ORM::eagerLoad` (42 to 6), `Migration::splitStatements`, and `Frond::findMathOp` (50 to 3), the Frond hot path made allocation-free -- and a second dedup round moves repeated blocks into shared homes (#251, #252). The env-contract set gains the canonical `TINA4_TEST_NATS_URL` (ADR-0038, #256), and `tina4 metrics --fail-on-regression` now stands watch on CI as a ratchet: a new complexity offender fails the build against a committed baseline, so the cleanup above cannot quietly slide back (ADR-0002, #257). The framework still has no required runtime dependencies.

## 3.13.141 — 2026-09-29

Windows `composer install` fell over on the last release, and the package archive was to blame: a container build had leaked its own PHP conf.d into the repo as 134 committed symlinks, each an absolute link pointing off at `/etc/php/8.3/cli/conf.d/*.ini`. On Windows the extractor takes one look at that absolute target, calls it a "Dangerous link path" and quits, so the archive never unpacks and composer never finishes. Nothing in the running app ever read those links, they were pure container cruft, so this release deletes all three `.confd_*` snapshots and ignores the directory pattern so a future build cannot stage them again. A new guard, `scripts/check-no-symlinks.sh`, now stands watch on every push and pull request -- it asks git for anything committed as a symlink and fails loudly the moment one appears, with a mutation-proof test that stages a real symlink in a throwaway repo and proves the guard bites. The framework still has no required runtime dependencies.

## 3.13.140 — 2026-09-28

The SQLite path trait now refuses a relative path that tries to climb out of its own directory, so a stray `../` cannot wander outside the data folder (ADR-0086), and the resolver that finds the database file moves into one shared trait every engine leans on. The database adapters stop repeating themselves: MySQL, MSSQL and Firebird share a single parseConnection, and the CrudSqlTrait folds its duplicated blocks into two helpers, characterised by real tests before a line was touched (#247). The command-line scaffolder stops double-pluralising a crud route and template name. The skill checker resolves its own stale check and warns when an addGlobal closure hides from it, and the web-push skill mirrors sync back to the canonical copy. On CI a new doc-drift gate reads every symbol CLAUDE.md documents and fails the moment the code no longer has it, and the three PSR-7 MIT dependencies are reviewed so the release-package gate passes. The framework still has no required runtime dependencies.

## 3.13.139

Outbound requests from the Api client and Web Push are guarded against SSRF: private, loopback and link-local targets are refused unless explicitly allowed (ADR-0084). The development admin surface is hardened -- the health endpoint no longer discloses the framework version outside debug, and development binds loopback by default (ADR-0078). Production refuses to boot with a blank or short HMAC secret so tokens cannot be forged (ADR-0079). Queue reject() dead-letters immediately and size("dead") reports the dead-letter depth (ADR-0022, ADR-0023). Session table first-use is concurrency-safe across every engine. Mail encryption follows the configured TLS/STARTTLS contract (ADR-0071). Log output, driver-install hints and WSDL/mail diagnostics redact credentials and URLs. Publishing is gated behind a protected environment with release actions pinned by commit SHA, and a medium-severity API token-leak path is closed. The framework still has no required runtime dependencies.

## 3.13.138

- Bind HTTP credentials to the configured origin on every transfer path; trust forwarded host and protocol only from trusted transport peers. Gate all development endpoint methods by peer, Host and browser Origin, confine resolved file paths, and validate table identifiers. Preserve the documented MCP transport API-key fallback and health version.

- Persist generated secrets and dashboard credentials with owner-only permissions; reject symlink, hardlink, and non-regular targets. Preserve in-memory development secrets if persistence fails.

This release is available under MPL-2.0, with separate commercial terms available from Code Infinity. Copyright Code Infinity. Previously published releases retain their original licences.

Security and interoperability release, integrating the reviewed changes since 3.13.137.

- Update the development-only MongoDB SDK to 2.4.2 (security fix floor 2.4.1), with its PHP 8.5 polyfill updated and reviewed licence inventory refreshed. No required runtime dependencies are added.

- HTTP handling rejects CR/LF/NUL in headers and ambiguous request framing, including duplicate Content-Length headers. Security headers cover every response and entry point; same-origin requests do not trigger CORS. Explicit Content-Type is preserved exactly once, binary responses remain byte-for-byte intact, and invalid upload-limit configuration falls back safely.
- Pooled database operations hold exclusive leases per Fiber or Swoole coroutine. Cross-context dirty reads and rolled-back unrelated writes are prevented; exhaustion fails immediately, failed commits retain leases until rollback, and broken connections are discarded. PostgreSQL transaction commands now raise on server failure instead of silently reporting success. Direct adapter I/O uses checkout/checkin.
- ORM, AutoCrud and database write helpers allow only declared fields or plain column identifiers. AutoCrud and GraphQL address rows by bound primary keys, respect the selected connection, and reject malformed filter/sort values. DocStore validates SQLite fallback field paths; delete accepts lists of filter maps; mapped-field read-back is covered across live engines.
- Database writes through fetch/fetchOne execute once, without pagination or stale query-cache results, and commit correctly. Execute returns produced rows. Placeholder parsing preserves question marks inside SQL literals, identifiers and comments, and parameter-free SQL is sent unchanged. Firebird relation checks look up the table by name; MSSQL captures IDENTITY in the insert batch and uses the available connection-timeout constant.
- Frond preserves trusted SafeString form markup, re-escapes values after filters, sanitises data URIs, and hardens JavaScript, CSS and HTML-attribute escaping. Unicode escaping works without mbstring; shared fixtures cover escape strategies.
- MongoDB session and cache clients share a complete BSON codec, including replica-set reply types exercised against MongoDB 8.
- Messenger uses verified implicit TLS for ssl on any port and requires successful STARTTLS when requested. Redis WebSocket backplanes authenticate and select the configured database. API, MQTT and database errors redact credentials; missing-driver diagnostics name the package and installation command. Explicit Kafka brokers override environment defaults without treating an AMQP queue URL as Kafka brokers.
- SOAP rejects malformed/empty or non-UTF-8 bodies and resolves operations by local name. GraphQL treats commas as insignificant between arguments, fields and list values.
- Development-server banners report the actual bound address. Browser opening obeys the shared development/CI gate, and test processes disable browser launches by default.
- Maintainer skills estimate work from measured agent durations and carry the shared ISO control guidance. Contribution/security policies and DCO/CLA checks are included. CI enforces tagged service-skip reasons, provisions PostGIS, TLS mail and authenticated Redis, and covers live WebSocket and MongoDB replica-set behavior.

## 3.13.137

Gemini joins the Ai client as a first-class provider. Set TINA4_AI_PROVIDER=gemini with a
TINA4_AI_KEY and the AI client reaches Google Gemini through its OpenAI-compatible endpoint,
with the same normalised responses, streaming, tool-use, retries and embeddings every other
provider gets and no new dependency. Gemini rides the existing OpenAI wire family, so the
whole provider is a thin alias: the base URL, the endpoint suffix, and the Bearer key.

## 3.13.136

The AI skills learn to build to the user journeys. The tina4-architect skill now maps goals,
user journeys, and system flows with a completeness net before it scaffolds a file (a visible
map marker flags that work while it happens), the developer skills build to those journeys,
and a new tina4-design skill runs the visual-identity chain (brand guidelines plus an
interactive UI guide). Framework: a guard test proves a fresh composer require pulls in no
third-party runtime dependency. Full notes: https://tina4.com/php/36-releases

## 3.13.135

Fix release. The dev-admin version check returns no version and a reason when it cannot
reach Packagist (set TINA4_VERSION_CHECK_URL to override the registry), so the toolbar
reports "could not check" instead of a false "up to date". The dev server also listens on
the sibling loopback family on its main port, so localhost reaches it on Windows whether the
OS resolves to IPv4 or IPv6 (dual-stack, matching the other three frameworks). Web Push pads
every P-256 coordinate, private scalar, and ECDH secret to the fixed 32-byte width, so a
leading-zero value never yields a malformed VAPID key. Full notes:
https://tina4.com/php/36-releases

## 3.13.134

Feature 140 Web Push is now available with provider-neutral subscription delivery,
native result envelopes, fail-closed configuration, and the documented runtime
configuration. Developer skills now include the Web Push API and configuration
reference for all supported language stacks.

## 3.13.133

Maintainability pass, no behavior changes. Swagger.generate decomposed into cohesive
helpers (Python 64->6, PHP 83->6, Node 52->2 cyclomatic; Ruby already lean) with the
OpenAPI document byte-for-byte identical. Ruby dev-admin handle_request split from a
138-branch dispatcher into per-concern methods (CC 138->11); routes, responses, and
the localhost/auth gate unchanged. Full notes: https://tina4.com/python/36-releases

## 3.13.132

ORM reads return a ModelCollection carrying the query total (ADR-0064): where,
select, find (filter form), all, and with_trashed hand back the page of models AND
the total for the filter, so you paginate without a second query. get_total_records()
/ to_paginate() (Python, Ruby); getTotalRecords() / toPaginate() (PHP, Node). The
total reuses the count the query already ran - zero extra queries. Python's
where(..., with_count=True) tuple is removed; PHP's return type changes from a bare
array to an array-compatible ModelCollection object (toArray() escape hatch). Also:
the dev server binds dual-stack loopback so localhost works on Windows; the dev-admin
agent chat surface is removed and the dashboard no longer self-reloads; Firebird DDL
no longer reads a row count and Firebird adapters close cleanly on GC (Python); the
Valkey session handler subclasses Redis and shared fetch/execute/Frond loops are
hoisted (behaviour unchanged). Full notes: https://tina4.com/python/36-releases

## 3.13.131

AI skills for a global team: plain English, short replies, effort matched to the
task, ask-before-guess, and a grounding fallback for tools without the coder server.

## 3.13.130

AI skills discipline pass: objective on ideas (disagree when a design is weak),
claim only what was verified, and chat instead of narrate.

## 3.13.129

tina4 generate model stops silently pluralising a reserved-word table. It prints a
note and offers --table-name, so a downstream route or query does not fail with no
clue the table was renamed.

## 3.13.128

tina4 lint: one command runs the project linter (ruff, phpcs, rubocop, or eslint),
installs it as a dev dependency on demand, and falls back to a zero-dependency syntax
baseline with --no-install.

## 3.13.127

A bare TRUE or FALSE now reaches SQL Server and Firebird as 1/0 in every framework.
Node, PHP and Ruby had skipped the boolean translation on SQL Server, and Ruby on
Firebird too.

## 3.13.126

The fake-data seeder reads the column name: a products.name column fills with product
names, not person names.

## 3.13.125

Scaffolded migrations apply on every engine. tina4 generate migration wrote
SQLite-only DDL (TEXT, REAL, CREATE TABLE IF NOT EXISTS); the generators now emit
engine-correct types so a migration runs on Firebird and the rest.

## 3.13.124

The database session backend works on Firebird in all four frameworks, with a
session-engine test in each so the gap cannot reopen.

## 3.13.123

tina4 generate queue <topic> returns the generate_v1_1 envelope: edit_hints[] naming
the handler line to fill and next[] naming what to run after.

## 3.13.122

The default Content-Security-Policy (default-src 'self') no longer fails silently:
when an app relies on something the policy blocks, the framework surfaces it instead
of leaving a blank page.

## 3.13.121

Every migration surface speaks the ADR-0063 generate_v1_1 envelope - the CLI
migrate:create, the MCP migration_create, and the rest, not just tina4 generate
migration. Adds a pre-tag release guard.

## 3.13.120

Scaffolding envelope v1.1 (ADR-0063): every tina4 generate verb reports what to edit
next and what to do after, not just where files went. Introduces the tina4-architect
skill.

## 3.13.119

Three real fixes ship in this release.

### ImportHelper: autoload callback must not throw (fix by me)

Regression from 3.13.117. The last-resort `spl_autoload_register`
callback in `Tina4\ImportHelper` threw `\Error` on any unknown
Tina4\* class. That broke `class_exists('X', true)` -- which is
supposed to return false when the class cannot be loaded -- and any
snippet that expected a "class not found" would fatal instead. Three
tests failed on v3 at 3.13.118: `GraphTest::testGraphConnectTimeout`
(references optional Tina4\Ultipa\Client),
`SQLTranslatorTest::testPreRenameClassNameNoLongerExists`
(intentionally names an old class to prove the rename), and
`LazyFeatureLoadingTest::testReferencingAnEagerFilesNameDoesNotFatal`
(a snippet uses the bare-name typo `Tina4\Constants` -- the real
class is at `Tina4\Bootstrap\Constants`).

Fix: replace the `throw new \Error(...)` at both throw sites in
`ImportHelper::handle()` with `error_log('[Tina4] ...')`. The hint
is still visible (greppable by `[Tina4]` in logs and phpunit
output) and the autoloader now behaves per PHP's own contract:
silently return when the class isn't ours. PHP's own "Class 'X'
not found" fatal fires cleanly afterwards IF the caller genuinely
tried to `new X` or `extends X`.

New test `tests/ImportHelperDoesNotThrowFromAutoloadTest.php` pins
the invariant against regression, mutation-proven.

### Skill repair across three trees (@MichaelC8E, #205)

Three defects fixed across `.claude/skills/`, `.agents/skills/`,
`.cursor/skills/`:

- Codex and Cursor copies of `tina4-maintainer` were UTF-8-with-BOM
  with both em dashes replaced by the cp1252 round-trip
  `c3 a2 e2 82 ac e2 80 9d`. Corruption sat inside the `description`
  frontmatter (the text that decides when a skill triggers), and
  the BOM sat in front of the opening `---` (which some frontmatter
  parsers reject outright). All eight tracked copies across the
  language ports were byte-identical, so every diff-based check
  reported them clean.
- Two shared files had gone stale against canonical in tina4-python.
- Codex and Cursor copies of `tina4-developer-php` were around 60
  lines behind `.claude`, and shipped none of the seven `references/`
  files their own SKILL.md cites.

### Messenger AUTH LOGIN + STARTTLS negotiation (@cwvermaak-codeinfinity, #204)

Three real bugs found while migrating an application off a third-
party relay onto a local Postfix that queued and retried. Messenger
could not talk to the local MTA at all.

- `if ($this->username !== null && $this->password !== null)`
  against `private string` properties defaulting to `''` -- the
  properties are never null, so AUTH LOGIN was ALWAYS sent. A
  Messenger with no credentials configured sent two empty base64
  strings and the far end rejected the handshake with
  `454 4.7.0 Temporary authentication failure`, which reads like
  a credential problem.
- STARTTLS was gated on hardcoded `$this->port === 587`. Encryption
  asked for on any other port was silently not applied -- the
  connection was made in clear, the credentials went out in clear,
  and `send()` still returned success. Submission on 25 and 2525
  is ordinary.
- `testConnection()` had the same shape in its own guard, so a
  Messenger with no host configured probed localhost:587 and only
  reported failure because the empty AUTH was rejected. Fix 1 turned
  that into a false success, so `testConnection` now routes through
  the `smtpConfigured` flag `shouldCapture()` uses.

The whether-a-channel-can-be-encrypted decision now reads the EHLO
capability list rather than the port number. New test file
`tests/MessengerSmtpNegotiationTest.php` + real fixture
`tests/fixtures/smtp_negotiation_server.php`.

Parity: tina4-python 3.13.119 and tina4-nodejs 3.13.119 are
version-parity bumps. tina4-ruby 3.13.119 ships @MichaelC8E's
tina4-ruby#44 skill repair + a small CLAUDE.md footer bump.

## 3.13.118

Version-parity bump. No framework code changes in PHP for this
release; the version aligns with tina4-python 3.13.118 which
carries an urgent regression fix (@MichaelC8E's #124 fixed a
3.13.117 pre-import defect in `_import_helper.py`).

In flight for 3.13.119:

- @MichaelC8E's #205 - skill repairs across three skill trees:
  Codex and Cursor copies of `tina4-maintainer` had UTF-8-with-BOM
  + cp1252 mojibake in the `description` frontmatter (byte-identical
  across copies, invisible to diff-based checks). Codex and Cursor
  copies of `tina4-developer-php` were around 60 lines behind
  `.claude`, missing seven `references/` files. Two shared files
  had gone stale against canonical in tina4-python.
- @cwvermaak-codeinfinity's #204 - Messenger AUTH LOGIN and STARTTLS
  negotiation fixes. Three guards were testing `!== null` against
  properties that could never be null (`private string` defaulting
  to ''), so AUTH LOGIN was ALWAYS sent (even with no credentials
  configured, breaking local MTAs with a confusing 454), and STARTTLS
  was gated on hardcoded `port === 587` instead of reading the EHLO
  capability list.

Both PRs are approved and queued in the tina4stack Actions runner
backlog. They ship in 3.13.119 the moment CI clears.

## 3.13.117

Agent-experience release. Two paired features (import-hint fallback +
generate-resolution transparency) attack the same defect class: the
framework silently transforming input, then failing downstream with a
message that never names the transformation. See ADR-0062.

### Import-hint fallback (Tina4\Route -> Tina4\Router)

- New `Tina4/ImportHelper.php`: a last-resort `spl_autoload_register`
  callback throwing `\Error` with a Levenshtein-picked suggestion
  drawn from the real `Tina4/` directory walk (cached). Installed
  eagerly from `Tina4/Bootstrap/Constants.php` (already in Composer's
  `files` autoload map, so no composer.json change).
- Fires only when Composer's PSR-4 loader already failed. Never masks
  a real `Class 'X' not found` where the class DOES exist but its
  body threw.
- 5 real-subprocess tests: positive-happy, negative-hint
  (`new Tina4\\Route()` names `Tina4\\Router`), negative-no-match
  (browsable list of real classes), masking-gate, idempotence.

### Generate-command resolution transparency

- `tina4php generate model|route|migration|middleware --json` emits
  a versioned envelope on stdout, matching the `generate_v1`
  contract advertised in `commands --json`.
- `--dry-run` computes resolution WITHOUT writing files. Composable
  with `--json`.
- Bare invocation prints a human-readable resolution block to stderr
  naming every transformation, path and warning; files are written
  as before.
- PHP had no reserved-word table before this release. Introduced
  `SQL_RESERVED_TABLE_NAMES` mirroring the Python master, plus
  `pluralizeTable()` and `toTableNameWithTransform()`. `generate
  model Order` now surfaces the "auto-pluralized" transformation
  and names the `--table X --quote` override flag (parsed but the
  quoted-identifier ORM mode it opts into is tracked at
  tina4-python#123 for a follow-up).
- `commands --json` gains `"resolution_contract": {"version": "1",
  "envelope": "generate_v1"}`.
- 5 real-subprocess tests covering json+dry_run, reserved-word
  transformation, bare stderr, reserved-name stderr, manifest
  advertisement.

Parity: tina4-python, tina4-ruby, tina4-nodejs ship the same two
features in 3.13.117 through their language-native mechanisms.

## 3.13.116

Cooperative service-runner shutdown + version-contract test hardening.
Parity with tina4-python #118, tina4-nodejs #58, and the tina4-ruby
port landing in this same release.

### ServiceRunner::stop() calls the registered Service instance

Before: `ServiceRunner::stop($name)` only posix_killed the pid, wrote
the stop file, and mutated `self::$status[$name]`. It never touched
`self::$services[$name]['instance']`, so a `Service` subclass whose
`run()` looped on `shouldStop()` never exited under cooperative
shutdown — the outer stop-file / status path only helps the
plain-callable and forked-child modes.

Fix: at the top of `stop()`, look up the registered instance and if
it is a `Service`, call its `stop()` cooperatively (wrapped in
try/catch so a misbehaving user-override cannot block the outer
signal path). Existing SIGTERM / stop-file / pid-file / status logic
runs unchanged for the plain-callable and forked-child modes.

The docblocks in `Service.php:16-27` and `ServiceRunner.php:57-95`
have promised this wiring since v3 arrived — the code was missing.

Regression: `tests/ServiceRunnerStopClassInstanceTest.php` — real
`Service` subclass, real `registerService()`, real `ServiceRunner::stop()`,
asserts the instance's `shouldStop()` flips. Gate proven by
mutation (positive test fails without the fix).

### Version-contract test hardening

- `tests/VersionContractTest.php`: static `parseCommandsManifest()`
  helper locates the first `{` in the child's stdout before
  json_decode, and throws RuntimeException with a 400-char stdout
  slice on parse failure. `cliManifestVersion()` now spawns child
  PHP with `-d display_errors=stderr -d error_reporting=E_ALL` so
  a broken `php.ini` (e.g. a missing `grpc.so`) can never route a
  startup warning to stdout ahead of the JSON payload.
- Two named regression tests: positive (polluted stdout still
  parses) + negative (no-JSON stdout throws with context).
- Reproduces the failure that hit the 3.13.115 cut when
  display_errors=stdout printed a startup warning ahead of the JSON.

Parity: sibling Python / Ruby / Node fixes landing alongside.

## 3.13.115

Parity version bump. No framework code changes in PHP for this
release — PHP already carried the 3.13.114 tool-loop and typed-
streaming features. The bundled `tina4-developer-php` skill gains
a "Project layout" section that codifies the full-stack paradigm
(never pollute the root with source; split into `backend/` and
`frontend/` with per-side `plan/` folders; ask the backend framework
before scaffolding). See tina4-php#203.

Companion release: tina4-nodejs 3.13.115 fixes issue #56 (bundler-
renamed handler args mapped to the wrong object; every POST body
read as empty under a bundler); Node-only fix, no PHP impact.

## 3.13.114

The tool loop closes. `AI::chat` accepts an outbound `tools` list and a
`toolChoice` mode, and it accepts a tool-result turn on the next call in
either OpenAI form (`role:'tool'`) or Anthropic form (a user turn with a
`tool_result` content block). The client translates whichever the caller
sent to whichever shape the current provider wants, so an agent loop is
provider-neutral. Feature 141 / ADR-0061.

### AI::chat outbound tools + tool_choice

- `AI::chat($messages, tools: [...], toolChoice: ...)` declares tools to
  the model. Each tool is `['name' => string, 'description' => string,
  'parameters' => <JSON-Schema object>]`.
- `toolChoice` accepts `'auto' | 'none' | 'required' | ['name' => 'x']`.
  On the wire: OpenAI/local get the string modes as-is and named as
  `{type:'function', function:{name}}`; Anthropic gets `{type:'auto'}`,
  `{type:'any'}`, `{type:'tool', name}`, and 'none' OMITS `tools`
  entirely (Anthropic has no 'none').
- `parameters` (the JSON-Schema object) passes through verbatim — nested
  types, enums, `$defs`, `required`, `additionalProperties` all preserved.

### AI::chat accepts tool-result messages

- OpenAI form: `['role' => 'tool', 'tool_call_id' => id, 'content' => str]`.
- Anthropic form: `['role' => 'user', 'content' => [['type' => 'tool_result',
  'tool_use_id' => id, 'content' => str]]]`.
- Either input works on either provider — the client normalises OpenAI
  `role:'tool'` to an Anthropic user-turn with a `tool_result` block, and
  a user turn whose ONLY parts are `tool_result` becomes N `role:'tool'`
  messages when going to OpenAI/local.
- Assistant messages carrying `tool_calls` are accepted (needed for the
  agent-loop round-trip context).
- Malformed tool-result parts (missing `tool_call_id` / `tool_use_id` /
  `content`, unknown `toolChoice` string, bad tool declaration) raise
  `AIConfigError` BEFORE any request is sent.

### Fixture + tests

- `tests/AIClientContractTest.php` grows 14 real-socket tests covering the
  four new invariant groups (`ai-tool-declaration-outbound`,
  `ai-tool-choice-mode-translation`, `ai-tool-result-message-shape`,
  `ai-agent-loop-round-trip`), plus a config-error negative sweep. No mocks.
- `tests/fixtures/ai_client_contract_server.php` adds an Anthropic-shape
  echo endpoint and two stateful SSE endpoints that turn once for
  tool_call, then again for text_delta — proving the send + receive
  halves compose end to end for both providers.

## 3.13.113

Breaking release. `Ai::chat(stream: true)` yields typed AiEvent-shaped
arrays instead of raw text strings, message content accepts multimodal
parts, and `Api` gains three new streaming primitives that the AI
client and any other consumer can share. Feature 140 / ADR-0060.

### Ai::chat streaming yields typed events (breaking)

- `Ai::chat($messages, stream: true)` returns an iterator of associative
  arrays shaped as one of `text_delta` / `tool_call` / `done` / `error`
  (the AiEvent union). Text arrives per-chunk; tool_calls are aggregated
  (OpenAI `tool_calls[i].function.arguments` fragments and Anthropic
  `input_json_delta` fragments buffer until their JSON parses cleanly);
  `done` fires exactly once after all deltas; `error` fires only for
  mid-stream failures and replaces `done`. No retry occurs after the
  first event is yielded.
- Migration: `for ($chunk of $stream)` becomes
  `foreach ($stream as $event) if ($event['type'] === 'text_delta') ...`
  There is no shim; ADR-0053 pre-1.0 streaming is superseded by ADR-0060.
- Malformed tool-call JSON raises `AIParseError` mid-stream.

### Ai::chat accepts multimodal content parts

- `message['content']` accepts a string OR a list of parts. Each part is
  either `['type' => 'text', 'text' => string]` or
  `['type' => 'image', 'source' => 'data:<mime>;base64,<payload>'|'https://...']`.
- Malformed parts (missing keys, unknown type, wrong value type,
  disallowed source scheme) raise `AIConfigError` BEFORE any request is
  sent.
- The client translates internally to each provider's shape: OpenAI /
  local get `image_url`, Anthropic gets `content-block` with
  `source.type = base64` (with `media_type`) for data URIs and
  `source.type = url` for https URLs.

### Api streaming primitives

- `Api::streamBytes($path, $opts)` yields raw response body chunks in
  the order the transport delivered them. Ends cleanly on EOF; raises
  `Tina4\ApiStreamError` (or `ApiStreamTimeoutError` / `ApiStreamHttpError`)
  on transport failure or non-2xx status.
- `Api::streamLines($path, $opts)` yields one UTF-8 string per complete
  line (LF or CRLF). Trailing line without a newline is yielded on EOF;
  multibyte sequences buffer across chunk boundaries.
- `Api::streamSse($path, $opts)` yields SSE event records
  `['data' => string, 'event' => ?string, 'id' => ?string, 'retry' => ?int]`.
  Blank line = event boundary; multi-line `data:` fields are concatenated
  with `"\n"`; leading-colon lines are comments (ignored); `data: [DONE]`
  is delivered verbatim as the last event and the iterator ends.
- `Ai::chat` streaming is built on `Api::streamSse` - there is one SSE
  framer, not two.
- `$opts` recognises `method`, `body`, `headers`, `content_type`,
  `timeout` (default `TINA4_API_TIMEOUT`) and `connect_timeout`
  (default `TINA4_API_CONNECT_TIMEOUT`). Closing the iterator before EOF
  closes the transport promptly.

### Tests

- `tests/AIClientContractTest.php` covers the six ADR-0060 stream cases
  and the six multimodal cases, all against a real local HTTP fixture
  server over real sockets.
- `tests/ApiStreamContractTest.php` (new) covers every case in the
  extended `api_stream_contract.json` fixture against a raw-socket
  fixture server that owns its own listener (php -S buffers responses
  whole and cannot exercise chunk-boundary or mid-stream-drop cases).

## 3.13.107

Feature: RBAC role and permission guards (parity across all four frameworks).
`role(...)` / `can(...)` route guards read the cryptographically-verified JWT
`roles` / `permissions` claims — OR within a guard, AND by stacking guards, with
granted-side wildcards (`posts.*`, `*`) and a legacy singular `role` claim coerced
to a list. A guarded route implies auth: no or invalid token → 401, authenticated
but unauthorised → 403; the handler never runs on a miss. Feature 138 / ADR-0058.

## 3.13.105

Bug release. Route inspection stops touching the app; Firebird's migration
ledger tolerates whatever case the driver hands back; PHP loses a colon-in-
filename that broke Windows checkouts.

### Route inspection scans, never boots

- `tina4 routes` now walks canonical route files and never executes the
  application entrypoint or starts the server. Feature 115 / ADR-0058.
- Fixes the case where `tina4 routes --override` would boot the app on the
  same port and kill whatever process was already holding it (tina4-python
  issue #104).

### Firebird migration ledger is case-agnostic

- `tina4_migration` reads and writes work regardless of the case the
  Firebird driver returns for the `migration_name` column.
- Uses the atomic sequence table pattern already in place for other engines.

### Dev toolbar works under the framework's own default CSP

- The dev toolbar's CSS and JS now ship from two dedicated `/__dev/toolbar.css`
  and `/__dev/toolbar.js` routes instead of inline `<style>` / `<script>`
  blocks and inline event handlers.
- The suppression signal for the AI port is a `data-reload="0"` attribute on
  the toolbar root; the JS in the external asset reads it and early-returns.
- Zero CSP change and no nonce -- the toolbar works under the strict
  `default-src 'self'` policy that `SecurityHeadersMiddleware` sets by
  default. tina4-php PR #195, credited to @justin-k-bruce.
- Python and Node share the same inline-CSP-hostile pattern and receive the
  same treatment in 3.13.106 (tina4-python#115).

### Windows checkouts stop dying on a colon-in-filename

- A stray `sqlite::memory:` file was tracked in the repository. Windows
  disallows colons in filenames, so `git clone` failed the first time it
  reached that entry. Removed. tina4-php PR #197.

### Queue and ORM audit bugs closed

- **`Model.clear_cache()` cascades to `db.cache_clear()`.** Under both
  `TINA4_AUTO_CACHING=true` and `TINA4_DB_CACHE=true`, a manual `clear_cache()`
  used to leave the DB-layer cache holding stale rows (PY-06-22).
- **`Queue.retry()` revives every dead letter.** The no-arg form used a
  generator inside `any(...)` and short-circuited after the first success.
  Now materialised so all N dead letters revive (PY-12-04).
- **`Job.retry()` unlinks the dead-letter file.** Iterating `dead_letters()`
  and calling `.retry()` on each used to leave the failed directory carrying
  every revived job, so the next `dead_letters()` call re-reported them
  (PY-12-05).
- **MongoDB `retry_job(id)` searches the dead-letter namespace by data.id,
  deletes the DL doc, and upserts the original back to pending.** The old
  filter `{_id, self._topic, "failed"}` could never match a dead letter.
- **MongoDB `purge(status)` returns `deleted_count`, honours every status, and
  routes dead/failed/dead_letter aliases to the `.dead_letter` namespace.**
  Previously returned None and only handled `pending` — via `clear()`, which
  nuked every doc under the topic regardless of status.

### Test-harness fixes

- **SIGTERM port probe checks both interfaces.** The graceful-shutdown test
  probed only `0.0.0.0`; on macOS with the framework's default `127.0.0.1`
  listener holding the port, that bind succeeded and the pre-assertion
  concluded the port was free. Now probes both interfaces.
- **MySQL connect-timeout assertion parses the reported elapsed via regex**
  and checks it against the configured bound instead of the outer clock;
  mysql-connector's post-abort cleanup adds ~0.7s that the two stopwatches
  legitimately disagreed on.
- **AI installer tests sandbox `HOME` per-test.** `install_context()` writes
  the global skills bundle to `Path.home()/.claude/skills` by design; in the
  test suite that raced other tests and hit stale root-owned files from prior
  sudo runs. `monkeypatch.setenv("HOME", ...)` redirects the global install
  to a throwaway dir.

### Developer skills — announce and 💩

- **Announce before you act.** All four framework developer skills now
  instruct: say what you are about to do in one line before doing it —
  Plan / Next / Done. Never write more than two files between announcements.
  Never run a schema migration, install a dependency, or edit the boot file
  without a preceding "About to:" line.
- **💩 stale-skill detection.** All four framework developer skills gained
  `updated_for_version: 3.13.105` in the frontmatter and a self-check that
  compares this to the latest published skill version at
  `https://tina4.com/skills/<name>/version` (never against the project's
  framework version — the framework version is the developer's call). If a
  newer skill is available, 💩 rides beside 🤖 on every reply plus a one-time
  update instruction.

### Doc parity

- `Queue.size()`, `Queue.failed()` and `Queue.dead_letters()` gained matching
  in-source docstrings across Python, PHP, Ruby and Node: `size("failed")` /
  `size("dead")` / `size("dead_letter")` are aliases for the dead-letter
  count (== length of `dead_letters()`); `failed()` lists retryable-but-
  attempted jobs, counted under `size("pending")`, NOT `size("failed")`.

## 3.13.103

### Metrics reports what it can prove

- Require signed Tina4 client 3.8.76 for the native metrics handoff.
- Expose `has_referencing_test` as a source-reference signal. It does not claim
  that a test ran or that coverage exists.
- Fail when the native client is stale instead of falling back to a second
  framework-owned analyser.

### Frond stays stable and gets smaller

- Split expression parsing and evaluation into focused internal steps.
- Preserve public APIs and the shared 84-case expression corpus across all four
  languages.

### One client starts every project

- Lead framework skills with `tina4 init` and `tina4 serve`.
- Keep scaffolding guidance visible and separate runtime dependencies from
  language extensions.

### PHP connection timeout diagnosis

- Treat libpq's explicit `timeout expired` result as the configured connection
  timeout at the clock boundary, while preserving instant refusal errors.

### Release integrity

- Align source, runtime, package, lockfile, and AI-facing guide versions.
- Reject a release tag that does not match the source package version before
  any registry publish begins.

+## 3.13.101

### Breaking: metrics has one owner

- Remove the framework `metrics` command and local quick census. Use the native `tina4 metrics` CLI.
- Keep dev-admin metrics as a thin `/metrics/full` and `/metrics/file` JSON handoff to that CLI.

### App-facing AI client

- Add zero-dependency `AI::chat`, `AI::complete`, and `AI::embed`.
- Rename the developer-tool installer class to `AITools`; the new application client owns
  the case-insensitive `AI` class name.
- Support local/OpenAI-compatible, OpenAI, and Anthropic chat providers.
- Normalize chat responses, stream ordered deltas, and preserve embedding cardinality.
- Fail closed on missing hosted-provider keys, verify TLS, redact sensitive failures, and
  distinguish bounded connection and total-request timeouts.
- Retry only transient connection, HTTP 429, and HTTP 5xx failures, never a partial stream.

## 3.13.100

### Breaking: Frond instance extensions stay local

Calling `addFilter`, `addGlobal`, or `addTest` on a Frond instance now changes
that renderer only. Register on `Frond` itself when every later instance must
inherit the extension.

- Reject a second `{% extends %}` tag instead of replacing the first parent without warning.
- Lock PHP's already-correct nested block behavior with the shared regression.
- Bound template, fragment, and expression caches, with TTL sweeps for stale entries.
- Retry transient AI skill-download failures.
- Activate the tina4-js skill for `tina4js` and `Tina4 JS` spellings as well as `tina4-js`.
- Keep the runtime version and AI-facing guide on one version.

## 3.13.99

### Breaking: `$request->params` is route-params-only

Client input now lives only in `$request->query` and `$request->body`; `$request->params`
holds route params and nothing else, closing a param-pollution surface in the other three
frameworks. Header `header()` lookup is case-fold only now.

**Migration.** Replace any `$request->params[...]` read of a client-supplied value with
`$request->query[...]` or `$request->body[...]`.

### Breaking: security headers, CSRF, and the dev server default on

`Content-Security-Policy: default-src 'self'` and the other security headers now emit by
default (relax with `TINA4_CSP`; HSTS on HTTPS via `TINA4_HSTS`). `TINA4_CSRF=true` now
actually attaches the CSRF middleware instead of being inert, and a blank `TINA4_SECRET`
fails closed instead of minting a forgeable public-default token. The dev server binds
`127.0.0.1` by default (`TINA4_HOST=0.0.0.0` to expose it), refuses a cross-origin `/__dev`
mutation, and never serves `.env` through the file endpoints. The public-directory search
order is now `public` before `src/public`.

**Migration.** Set `TINA4_CSP` if you depend on inline scripts or a third-party CDN. Set
`TINA4_HOST=0.0.0.0` if you need the dev server reachable from another machine.

### Breaking: Mongo, Firebird, and file-upload footguns closed

An unparseable/unsupported MongoDB WHERE now raises instead of silently matching every
document (a DELETE/UPDATE with no WHERE is rejected). MongoDB's next-id generator now raises
on error instead of silently returning `1`. Firebird's `$db->insert()->lastId` /
`$db->update()`/`$db->delete()` `->affectedRows` return real values instead of a missing or
zero value. A repeated multipart file field now yields a list instead of silently dropping
every upload but the last; the safe-save helper rejects `..`/absolute filenames, and an
over-limit upload now answers `413` mid-stream instead of after buffering the whole body.
Frond `{% include %}`/`{% extends %}`/`{% import %}` now raise on a path that escapes the
templates directory.

**Migration.** Add an explicit WHERE to any Mongo query relying on the old match-all
fallback, or call `truncate()`. Handle `$request->files[x]` as a list when multiple files can
share a field name.

### Breaking: `App::background()` returns a handle, not `$this`

`App::background()` used to be fluent, returning `$this`. It now returns a
`Tina4\BackgroundTask` handle, the same stop-handle surface Python/Ruby/Node share.

**Migration.** Split a chained `->background(a)->background(b)` into two separate calls.

### Breaking: ORM write-path and AutoCrud parity fixes

`datetime` name-inference is anchored now, so a column whose name only substring-matched
(`runtime`, `downtime`, `updated_by`) is no longer typed as a datetime. `create_table()`
injects `is_deleted` for a `softDelete = true` model automatically. A soft-deleted child no
longer appears through relationship traversal. The imperative `hasMany` cap changes from a
silent 100 to the whole result set. AutoCrud returns `422` (was `500`) on an invalid
create/update, and never accepts `is_deleted` or a client-supplied primary key in the write
body. `seed_table` now routes through the parameterized adapter insert instead of hand-written
MySQL/SQLite backtick SQL. The two validators now speak one canonical message vocabulary;
PHP's own messages drop the trailing colon (`"name: is required"` -> `"name is required"`).

**Migration.** Declare an explicit `\DateTime` property (or an `*_at`/`*_date`/`*_time` name)
on a column that relied on the old substring datetime match.

### Breaking: response, database-adapter, and dev-tooling fixes

Responses gzip-compress when eligible; a cacheable 200 gets a strong ETag, and the
static-file ETag format is unified to `W/"<size>-<mtime>"` across all four frameworks. A
`403` now negotiates HTML vs JSON like `404`/`500`, and `404` carries a `request_id`. The
Swagger UI CDN default moves to jsdelivr, off unpkg. A route group's prefix join is
normalized (PHP's own join was already correct). `tina4php serve` no longer crashes the
process when the AI port (`base + 1000`) is busy; it warns and skips. `new Server()`'s
default port changes from 7146 to 7145 (only affects a direct no-argument construct). The
CLI's `--version`/`commands --json` report the real framework version instead of `0.0.0` in
a git checkout. The session cookie now emits under a testing `Response`. The inline `@tests`
descriptor builders are renamed `Testing::assert*` -> `Testing::expect*`;
`Testing::discover()` now scans only an explicit tests directory and parses `@tests`
arguments as literals, never `eval`. `DatabaseAdapter`'s interface no longer requires the
removed `query`/`lastInsertId`/`error` methods and now requires `connect`/`getDatabaseType`/
`autocommit`, which `CachedDatabase`/`Database` were both missing and would have hard-fatalled
on class load. `Database::executeMany()` now delegates once instead of looping through the
facade.

**Migration.** Rename any `Testing::assert*` descriptor call to `Testing::expect*`. Move an
`@tests` docblock into the tests directory if it lived outside it. Expect every cache to
revalidate once after upgrade, since the static-file ETag format changed.

### Fixed: router literal-parenthesis 404, and the built-in server's first-time session cookie

`Router::compilePath()` interpolated a literal path segment unescaped, so a route like
`/products/(sale)` 404'd because `(`/`)`/`.` compiled as regex syntax; only `{param}` becomes
a capture group now. Separately, `emitSessionCookie()` branched on `headers_sent()`, which is
never true under `Tina4\Server`'s raw socket, so a first-time login through `tina4 serve`
produced no `Set-Cookie` header and session auth silently failed. A new
`Response::$rawSocket` flag (kept separate from the `testing` flag, which would also break
SSE streaming) fixes it.

### Changed (3.13.96 Swagger + Messenger cross-framework parity)

Swagger and the Messenger IMAP read path were measured side by side across all
four frameworks and moved onto one settled shape (Python is the reference).

Swagger (`Tina4\Swagger`):

- `components.schemas.<Model>` now carries a `required` array derived from column
  nullability: a NOT NULL, non-auto-increment column is required. The ORM field
  map (`getFieldDefinitions()`) gained a `nullable` flag read from the declared
  property type (`string` is NOT NULL, `?string` and untyped are nullable).
- `info.contact` now emits `name` and `url`, not only `email`. It reads
  `TINA4_SWAGGER_CONTACT_TEAM` and `TINA4_SWAGGER_CONTACT_URL` (with the legacy
  `SWAGGER_CONTACT_TEAM` / `SWAGGER_CONTACT_URL` as a fallback).
- Framework-internal routes are excluded from the published document by one
  shared list: `/swagger`, `/__dev`, `/__feedback`, and the AI/RAG service
  prefixes (`/ai`, `/rag`, `/vision`, `/embed`, `/image`), plus the bare `/`
  landing page. PHP was publishing ten service routes it registers itself.

Breaking: `info.description` now defaults to `""` (was "Auto-generated from Tina4
routes") and `servers[0].url` defaults to `"/"` (was `http://localhost:7145`,
which is wrong off port 7145). `TINA4_SWAGGER_DESCRIPTION`, `TINA4_SWAGGER_SERVERS`
and `SWAGGER_DEV_URL` still override. Migration: set those env vars if you relied
on the old defaults.

Messenger (`Tina4\Messenger`), IMAP read path:

- Every `inbox()` / `search()` item now carries `snippet` (decoded,
  transfer-decoded, tag-stripped plain text, truncated to 200 chars; `mb_*`
  guarded so it works without ext-mbstring).
- `read()` now returns a `headers` map (name => value).
- New methods: `markUnread()`, `sendTemplate()` (renders a Frond template), and
  `delete()` (flags `\Deleted` and expunges).
- IMAP credentials are now separate from SMTP: `TINA4_MAIL_IMAP_USERNAME` /
  `TINA4_MAIL_IMAP_PASSWORD` (falling back to `TINA4_MAIL_USERNAME` /
  `_PASSWORD`), and constructor params `imapUsername` / `imapPassword`. PHP used
  to authenticate IMAP to the SMTP account and could return someone else's mail.
- `imapEncryption` is now a constructor parameter (explicit beats env, ADR-0041).
  The default is port-aware (993 = tls, else none), reproducing the previous
  port-based connection selection, so nothing regresses for callers who never
  set it.
- `read()` attachments now carry their raw decoded `content` bytes (issue #69).
  Each attachment is `{filename, content_type, size, content}`, where `content`
  is the transfer-decoded bytes (base64 / quoted-printable back to the original
  bytes -- the same convention as an uploaded file's `content`) and `size` is
  that byte length, so an attachment is downloadable straight from `read()`
  (parity with the Python master's per-attachment `content`).

Breaking (inbox/read item keys): an `inbox()`/`search()` item is now exactly
`{uid, subject, from, to, date, snippet, seen}`. `to` was ADDED; `msgno`,
`flagged` and `size` were REMOVED; `date` is now ISO-8601 (was raw RFC 2822).
`read()` likewise emits `date` as ISO-8601 and adds `headers`. Migration: a
consumer that read `msgno`/`flagged`/`size` from an inbox item must stop; a
consumer that parsed the raw RFC 2822 `date` must parse ISO-8601 instead; `to`
is now available directly.

Breaking (read() item keys, issue #70): `read()` now returns EXACTLY the 10
canonical keys `{uid, subject, from, to, cc, date, body_text, body_html,
attachments, headers}`. The PHP-only extras `msgno`, `message_id`, `seen` and
`flagged` were REMOVED: `msgno` is the IMAP SEQUENCE NUMBER ADR-0042 forbids as a
public id, `message_id` duplicated `headers['Message-ID']`, and `seen`/`flagged`
are inbox()-listing concerns, not read() fields. Each attachment item likewise
dropped `mime` and `part_number` in favour of `content_type` and the new
`content`. Migration: read the Message-ID from `headers['Message-ID']`; use
`inbox()`/`unread()` for seen/unread state; read an attachment's type from
`content_type` (was `mime`). (`imap_msgno()` is still used INTERNALLY to fetch,
just never exposed in the result.)

### Fixed (Firebird held a table for the life of the process, #170)

A parameterised statement on the native ext-interbase driver kept its table
locked FOREVER -- after a successful `commit()`, after `close()`, for as long
as the PHP process lived. Any later DDL against that table from another
connection then waited forever rather than erroring, because both the native
default transaction (`IBASE_WAIT`) and pdo_firebird use a WAIT lock policy.

The cause was the statement, not the transaction. `doExecute()` bound
parameters through `ibase_prepare()` + `ibase_execute()`, and a prepared
statement's compiled request stays registered on the ATTACHMENT -- which
ext-interbase does not detach on `ibase_close()` while the process is alive.
Only PARAMETERISED statements did it, reads as well as writes; an
unparameterised one goes through `ibase_query()`, whose statement is
driver-owned and dropped with its result.

Parameters are now bound through `ibase_query()` too. They are still bound by
the driver -- no interpolation, no injection risk -- and the transaction still
leads the call, so statements join the active transaction exactly as before.
Nothing changes for a caller.

`close()` also now ROLLS BACK an explicit transaction that never reached a
commit, instead of nulling the handle and leaving the transaction open
server-side holding its locks. Rollback on close is what every mainstream
database API does; an unfinished unit of work must never be silently kept.

Measured on Ubuntu 24.04.4, PHP 8.3.6, Firebird 5.0.4, ext-interbase built
from source: unparameterised statements always released the table,
parameterised ones never did, and no ordering of `ibase_free_query()` /
`ibase_free_result()` changed that.

This is what made three test files unrunnable on any host where ext-interbase
is actually installed -- `FirebirdWriteVisibilityTest` and `MigrationV3Test`
hung indefinitely and `FirebirdOrmWriteTest` failed with `RECREATE TABLE ...
deadlock ... concurrent transaction number is N`. One cause, all three.

`tests/FirebirdStatementLeakTest.php` locks it in with three REAL php processes
against a REAL Firebird: a creator that exits, a holder that writes and closes
but stays alive, and a prober that must still be able to run DDL under a
wall-clock deadline. Red at 20s before the fix, green in 1.2s after, with an
unparameterised control that passes either way.

### Fixed (FirebirdUrlTest pointed at a server that was not there)

The three live tests hard-coded `localhost:53050` and `/firebird/data/tina4.fdb`
-- one particular container layout -- so on a host running Firebird anywhere
else they skipped every run, reporting "Firebird not reachable", which reads
like a missing service rather than a misconfigured test. They now derive host,
port, path and credentials from `TINA4_TEST_FIREBIRD_URL` when it is set,
falling back to the old constants.

### Fixed (the documented cursor chain fatalled on real MongoDB, ADR-0036)

**This was a PUBLISHED example that did not run.** From this file's own DocStore
section:

```php
foreach ($orders->find(['total' => ['$gt' => 5]])->sort('total', -1)->limit(10) as $doc)
```

It worked on the SQLite fallback and died on a real MongoDB with

```
Error: Call to undefined method MongoDB\Driver\Cursor::sort()
```

`MongoDB\Collection::find()` EXECUTES and returns a cursor with no `sort`,
`limit` or `skip` - PHP's driver takes those as `find()` OPTIONS, so by the time
find() returned there was nothing left to chain.

`getCollection()->find()` now returns `Tina4\DocStoreQuery`, a DEFERRED
chainable query: it issues NO query, accumulates `sort`/`limit`/`skip`, and calls
`find($filter, $options)` exactly once when you iterate it or call
`toArray()`/`toList()`. Nothing is buffered, so a large result still streams, and
anything else on the driver cursor is still reachable through `__call`. This is
the shape `Mongo::Collection::View` and pymongo's `Cursor` already had.

`sort()` also now accepts all three driver spellings on both providers -
`sort('total', -1)`, `sort(['total' => -1])`, `sort([['total', -1]])`. The MAP
form used to raise `TypeError: DocStoreCodec::extract(): Argument #1 ($field)
must be of type string` on the fallback while working on the driver.

  **Breaking: `find()` on the Mongo path returns `Tina4\DocStoreQuery`**, not a
  wrapped `MongoDB\Driver\Cursor`. Every documented operation is unchanged;
  a CLASS check on the return value is not. Same consequence ADR-0035 already
  carries for the collection itself.

  MEASURED 2026-08-04 against a real MongoDB 7.0.39: 4 chain cases x 2 providers
  x 4 frameworks = 32 combinations, of which **10 failed** before this change and
  0 fail after. Pinned by the substitutability suite in all four frameworks,
  which asserts every spelling on BOTH providers, that `skip` composes, that an
  ASCENDING sort actually ascends (a direction ignored outright would pass a
  descending-only test), and that the chain is LAZY - a document inserted after
  the chain is built but before it is iterated must appear.

### Fixed (the uniform DocStore spellings now work on the real provider, ADR-0035)

- `$cursor->toList()` and `$result->insertedId` worked on the SQLite fallback and
  did not exist on the MongoDB driver, so code that used them broke the moment
  `TINA4_MONGO_URI` was set. They now work on BOTH providers.

  `getCollection` returns `Tina4\DocStoreDelegator` on the Mongo path, which adds
  `toList()` plus a `__get` that resolves a uniform property name to the driver's
  getter, and forwards the entire driver surface untouched. `aggregate`,
  `bulkWrite`, `createIndex`, `watch`, `withOptions`, sessions and transactions
  are all still reachable; measured 2026-08-04 against a real MongoDB 7.0.39 with 0
  fallback-only collection methods. `->unwrap()` returns the bare driver object.

  ADDITIVE, not a replacement. `toArray()` and `getInsertedId()` are the driver's
  spellings, they are unchanged, and both forms return the same value. On the
  fallback the backing properties stay PRIVATE - the property spelling is served
  by the `DocStoreResultAccessors` trait, so there is still one mechanism.

  ADR-0025 corollary 1 said to DELETE a method the driver lacks. ADR-0035
  supersedes that corollary only: a method may exist on the fallback when it also
  exists on what `getCollection` RETURNS, and Tina4 may supply it on both sides.
  The core rule and corollaries 2, 3 and 4 stand.

  Pinned by `tests/DocStoreSubstitutabilityTest.php`, which reads a document back
  through every spelling on BOTH providers and measures the fallback's public
  methods against the wrapped driver rather than a hand-kept list.

  **Breaking: on the Mongo path `getCollection` now returns a delegator, so a
  CLASS check answers differently.** Every method call and the whole driver
  surface behave exactly as before, but

      getCollection('x') instanceof \MongoDB\Collection   // was true, now false
      get_class(getCollection('x'))                       // was MongoDB\Collection

  **Migration:** stop type-checking the return, or reach the real object with
  `->unwrap()`:

      getCollection('x')->unwrap() instanceof \MongoDB\Collection   // true

  Nothing in the framework type-checks it; this is stated because a user
  application might.

  KNOWN and NOT fixed here: the fallback `Cursor` carries `sort`, `limit` and
  `skip`, which `MongoDB\Driver\Cursor` does not have, so
  `find([...])->sort('total', -1)` still works locally and fatals on Mongo. That
  needs a `find()`/`Cursor` redesign, not a delegator method.

### Fixed (redis/valkey stats() size on the zero-dependency transport, ADR-0004)

- `Tina4\Cache\RedisBackend::stats()` computed `size` only when the ext-redis
  CLIENT was loaded. On the raw RESP transport - the zero-dependency default
  install - it returned 0 no matter how many entries were cached, so every
  reader of that number was reading a constant: a monitoring dashboard,
  `cacheStats()`, or an operator checking whether a clear had worked.

  Same root cause as the earlier `clear()` no-op: the default transport had no
  coverage.

  `size` and `clear()` now drive ONE scoped SCAN walk (`walkPrefixedKeys()`) on
  BOTH transports, so the two can never disagree about what the cache holds.
  The client path moves off `keys()` for the same reason `clear()` did: KEYS is
  O(N) and blocks the whole server, and Redis's documentation says to prefer
  SCAN. When counting, keys are de-duplicated - SCAN never MISSES a key that was
  present throughout the walk, but it may return one twice if the keyspace is
  resized mid-walk.

  Pinned by `testStatsReportsARealSizeOnBothTransports` in
  `tests/CacheClearInvalidatesTest.php` against a real Redis.

### Fixed (memcached TTL beyond 30 days vanished instantly, ADR-0024)

- `Tina4\Cache\MemcachedBackend::set()` interpolated the caller's TTL into the
  memcached `set` exptime field RAW. memcached reads that field as RELATIVE
  seconds at or below 2592000 (30 days) and as an ABSOLUTE UNIX TIMESTAMP above
  it, so any `TINA4_CACHE_TTL` over 30 days was read as a date in 1970 and the
  entry expired the instant it was written. memcached still answers `STORED`,
  so this presented as a 100% miss rate with nothing logged - a cache that looks
  like it is working and never returns a hit.

  MEASURED on real memcached 1.6.45: exptime 2592000 survives; 2592001 and
  5184000 vanish immediately despite STORED.

  The fix CONVERTS, it does not CLAMP. Clamping to 2592000 also makes the entry
  survive and is also wrong: it silently discards more than half the lifetime
  the operator explicitly configured, which is the same class of
  silent-wrong-answer as the bug it would replace. `MAX_RELATIVE_EXPTIME` is a
  public class constant; `exptime()` maps ttl <= 0 to 0, ttl > MAX to
  `time() + ttl`, and leaves everything else alone.

  The local write log deliberately keeps the RAW ttl. Building it from the
  converted value would set the deadline to `now + <a unix timestamp>` - about
  166 years out - so the map would never expire anything and `stats()` would
  report expired entries as live forever.

  Pinned by `tests/CacheMemcachedExptimeTest.php` against a real memcached. The
  load-bearing case reads the SERVER's own remaining lifetime (`mg <key> t` ->
  `HD t<seconds>`, memcached 1.6+), because a survival check alone passes under
  a clamp exactly as it does under a convert.

### Fixed (cache sweep on the database backend, ADR-0024)

- `Tina4\Cache\DatabaseBackend` had no `sweep()`, so it inherited the base
  class's `return 0`. redis, valkey, memcached and mongodb expire entries
  SERVER-SIDE, so 0 is the honest answer for them - nothing was evicted because
  there was nothing left to evict. A SQL table expires nothing by itself: rows
  were deleted only when someone happened to re-read that exact key, so expired
  rows accumulated forever while the one API whose job is reclaiming that space
  reported success having done nothing.

  `sweep()` now counts and deletes rows matching `expires_at > 0 AND expires_at
  < now`, returning the real number evicted. The `expires_at > 0` guard is
  load-bearing: an entry stored with `ttl <= 0` is permanent and carries 0, so a
  bare `now > expires_at` would evict every permanent entry on the first sweep.

  Pinned by `tests/CacheSweepCountsTest.php` against real backends (in-process,
  a real directory on disk, a real SQLite database, plus live Redis, Valkey,
  memcached and MongoDB), with negative cases for "nothing expired reports 0"
  and "an entry with no TTL is never swept".

### Breaking (query-cache key carries database identity, ADR-0024)

- The persistent DB query-cache key now includes the DATABASE IDENTITY of the
  connection it came from. It was `sha256(sql . params)` with nothing naming the
  connection.

      before:  sha256(sql . json_encode(params))
      after:   sha256(identity . "\0" . sql . "\0" . json_encode(params))
      identity: engine://host:port/database   (NO username, NO password)

  WHY: with no database identity in the key, two databases sharing ONE cache
  backend cross-served each other's rows. Two apps pointed at one Redis, or a
  single app with a primary and an analytics connection, silently read each
  other's data. Identical SQL text is exactly what a multi-tenant deployment
  runs, so the collision was the COMMON case, not an edge case. This is a
  data-isolation failure that looked like a caching optimisation. Measured
  2026-08-04 against a real shared Redis with two real SQLite files AND two real
  PostgreSQL databases: database B was served database A's row in both.

  The identity carries NO credentials, deliberately. A password in a key means
  every rotation silently cold-starts the cache, and a shared backend's key
  namespace is visible to every tenant of that backend. It also carries nothing
  per-process (no pid, no object id, no salt) - that would isolate databases by
  accident and destroy the point of a shared cache, since no instance would ever
  hit another instance's entry.

  MIGRATION: every entry already in a persistent cache backend becomes a MISS on
  upgrade, because its key no longer matches. Nothing needs to be done - the
  cache refills on the next read, and the stale entries expire under their own
  TTL. A cold cache is safe; cross-served rows are not. If you want the space
  back immediately, call `cacheClear()` on any connection (or `FLUSHDB` the
  cache database if it is dedicated to Tina4) during the deploy.

  `CachedDatabase::__construct()` takes a new optional trailing `$url` argument
  (the connection URL). Code that builds the decorator by hand keeps working -
  the argument defaults to an empty string - but SHOULD pass the URL, or every
  hand-built wrapper shares one identity. `Database` passes it automatically.

  Pinned by `tests/CacheKeyDatabaseIdentityTest.php`, which runs against a real
  shared Redis plus real SQLite and real PostgreSQL, with negative cases
  asserting the key is STABLE for the same database (not per-connection) and
  that credentials never reach it.

### Fixed (session write, PHP-only defect)

- `Session::saveToFile()` discarded the return value of `file_put_contents()`.
  That function returns `false` on failure and does NOT throw, so a write that
  never landed - a read-only file, a full disk, a revoked permission - left
  `save()` returning `true` and the caller believing the session was persisted.
  It now throws on a failed write; `safeWrite()` catches it and degrades per the
  log-loud policy, so `save()` returns `false` and the dirty flag is retained.

  PHP-only by construction: Python (`open().write`), Ruby (`File.write`) and Node
  (`writeFileSync`) all RAISE on failure, so their identical `safeWrite` wrappers
  already caught it. Verified empirically on Ruby (logs + returns false); the
  other two share the same architecture. No port required.

# Changelog

Tina4 keeps ONE version across all four frameworks (Python, PHP, Ruby, Node.js), so a version
number means the same thing everywhere.

**The authoritative release notes for every shipped version live in the documentation:**
https://tina4.com/php/36-releases

This file is deliberately NOT a copy of those notes. Duplicating them is exactly how a
changelog rots into claiming a version that was never cut, so this file records only
UNRELEASED work. When a version ships, its notes go to the release notes above.

### Breaking (DocStore: a missing MongoDB driver now raises)

`TINA4_MONGO_URI` set with the `mongodb` extension or the `mongodb/mongodb` library NOT installed used to return the local SQLite collection. It now
raises `Tina4\DocStoreDriverMissing`, naming the provider and what is missing (ADR-0033,
applying ADR-0024 rule 3).

Re-measured 2026-08-04 at `v3` HEAD in a REAL driverless environment - no mock, no
faked import - one env produced two shapes and four messages across the family:
Python, PHP and Ruby silently returned the local SQLite store, Node threw a bare
`ERR_MODULE_NOT_FOUND`. Silent degradation here means production writes landing in a
container-local file nobody reads, which vanishes on the next deploy, with no error at
any point.

**Migration - one of two lines:**

```
pecl install mongodb              # the PHP extension
composer require mongodb/mongodb  # the high-level library
unset TINA4_MONGO_URI             # or use the local SQLite store, explicitly
```

Also changed: `isServerless()` is now CONFIGURATION ONLY. It used to also return true when ext-mongodb was absent, which is
what routed the call into the local branch; without this an app branching on it would
take the local path and never reach the raise. The error message names the env var that
supplied the URI and never its VALUE, because a Mongo URI routinely carries
`user:password@` and an error string is the most-logged text a framework emits.

PHP had a **second door** that no test had opened: with `ext-mongodb` PRESENT but the
`mongodb/mongodb` library absent - the shape a production `composer install --no-dev`
produces, since that package is `require-dev` plus a `suggest` - `isServerless()`
reported FALSE while `getCollection()` still returned `Tina4\SqliteCollection`. The two
disagreed exactly as the DocStore contract forbids. Each piece is now named separately,
because telling an operator who already has the extension to "install the driver" sends
them looking in the wrong place.


### Fixed (queue operations acted on the local file store, not the configured backend)

Every operation must act on the CONFIGURED backend. These calls appeared to succeed
while operating on the wrong data, which is the worst failure class because nothing
surfaces it. `pop_by_id` was broken in ALL FOUR frameworks.

- `clear()` and `purge()` called the local file store unconditionally, so clearing a
  mongodb-backed queue emptied a local directory and left every real job in place.
- `popById()` returned `null` on every external backend, commented "External backends
  don't support ID-based pop natively" - which mongodb does.
- `clear`, `purge` and `popById` are now on the `QueueBackend` INTERFACE, so the type
  system enforces the routing, and `LiteBackend::clear()` returns its count.

### Fixed (a queue method could be a fatal error instead of resolving)

Every public `Queue` method must RESOLVE on every backend the framework offers. A
method that does not exist cannot even reach a refusal, so the upgrade path is
severed rather than degraded.

- `failed()`, `deadLetters()`, `retry()` and `retryFailed()` were a FATAL
  "Call to undefined method" on the rabbitmq AND kafka backends. The root cause was
  structural: the `QueueBackend` INTERFACE never declared them, so only LiteBackend
  and MongoBackend happened to define them while `Queue` called them on everything.
  They are now on the interface, so the type system enforces this permanently, and
  the brokers answer with a refusal naming the backend and the method rather than an
  empty list (an empty list would claim nothing has failed).
- A failed broker connect stored `false` in the socket while `ensureConnected()` only
  reconnects on `null`, so every later call did `fwrite(false, ...)` and died with a
  TypeError instead of a clean, reconnectable exception.

### Fixed (queue priority was ignored on every backend but file)

- `push(..., priority)` is now honoured on the `mongodb` backend: priority is stored
  top-level and the dequeue sorts highest-first, ties oldest-first — the same policy
  the file backend already applied. An urgent job queued behind a backlog used to wait
  for all of it in production while prioritising correctly in development. Here `Queue::push()` built a SEPARATE message array for the external-backend branch
  carrying no priority, and even once that was unified `MongoBackend` stored
  priority only INSIDE the `message` sub-document (where a sort cannot reach it)
  and sorted on `created_at` alone.
- **Breaking:** pushing with a priority to `rabbitmq` or `kafka` now RAISES, naming the
  backend and the operation, instead of silently discarding it. A RabbitMQ queue is
  FIFO: native priority needs the queue DECLARED with `x-max-priority`, and an existing
  queue cannot be redeclared with one (the broker answers PRECONDITION_FAILED), so
  switching it on would break every queue already in service. Kafka has no priority
  concept at all. Migration: use the `file` or `mongodb` backend for prioritised jobs.
  A push with priority 0 (the default) is unaffected.

### Fixed (a queue delay was silently dropped on every non-file backend)

- `push(..., delay)` is now honoured on the `mongodb` backend. It was silently DROPPED
  on every non-file backend in ALL FOUR frameworks, so a scheduled job fired immediately
  in production and on time in development. Here `Queue::push()` built a SEPARATE message array for the external-backend branch
  that carried neither `priority` nor `delay_seconds`, so the value never reached
  the backend at all. Both branches now share ONE message shape, which also
  restores `priority` on the external backends.
- **Breaking:** pushing with a delay to `rabbitmq` or `kafka` now RAISES, naming the
  backend and the operation, instead of silently discarding the delay. Neither broker
  has a per-message delay: RabbitMQ's delayed-message-exchange is a non-core plugin and
  the TTL + dead-letter workaround head-of-line blocks, and Kafka reads a partition in
  offset order. Migration: use the `file` or `mongodb` backend for delayed jobs, or
  schedule the push itself. A push with no delay is unaffected.

### Fixed (an unknown queue backend name silently used the file store)

- An unrecognised `TINA4_QUEUE_BACKEND` now RAISES, naming the bad value and the
  valid set, instead of falling through to the local file store. The name is also
  normalised (trimmed + lowercased), so ` RabbitMQ ` resolves.

  WHY: MEASURED 2026-08-03. A typo in `TINA4_QUEUE_BACKEND` produced a RUNNING app
  writing every job to local disk while the operator believed they were in
  RabbitMQ - jobs nothing consumes, on a container filesystem that vanishes on
  the next deploy, with no error at any point.

      python   raised, named the valid set     <- already correct
      ruby     raised, named the valid set     <- already correct
      php      SILENT FALLBACK to file
      nodejs   SILENT FALLBACK to file

  This is the same rule the SESSION backend already adopted, for the same
  reason, so two of four were simply behind.

  Pinned by `tests/QueueBackendValidationTest.php`, with a negative case asserting the guard still accepts
  every documented name - without it, "make everything raise" would pass.
  Mutation-proved in both directions (guard disabled, normalisation removed).

### Fixed (array queries diverged from MongoDB, ADR-0025 clause 4)

- A query against an ARRAY field now behaves the way MongoDB behaves. The rule is
  one sentence: a condition on an array-valued field matches when ANY ELEMENT
  matches it (or the whole array equals the operand), and a negation matches when
  NO element does. Implemented over SQLite's `json_each`.

  WHY: MEASURED 2026-08-03 against a real MongoDB with an 18-case matrix. EIGHT
  behaviours diverged IDENTICALLY in all four frameworks, which is the signature
  of a contract nobody had written down:

      tags = "x" against ["x","y"]      mongo 1, fallback 0   (containment)
      tags $in ["x"]                    mongo 1, fallback 0
      nums = 1 against [1,2,3]          mongo 1, fallback 0
      nums $lt 2 against [1,2,3]        mongo 1, fallback 0
      tags $regex "^x$"                 mongo 1, fallback 0
      tags $nin ["x"]                   mongo 0, fallback 1   <- FALSE POSITIVE
      tags $ne "x"                      mongo 0, fallback 1   <- FALSE POSITIVE
      nums $gt 9 against [1,2,3]        mongo 0, fallback 1   <- FALSE POSITIVE

  The three false positives are the worst of it: the fallback returned documents
  Mongo EXCLUDES. `nums $gt 9` matched [1,2,3] because json_extract of an array
  returns its JSON TEXT and SQLite sorts any text above any number - a wrong
  answer, not a missing feature.

  Also fixed in the same pass: an object field is no longer matched by one of its
  values, and IS matched by the whole object.

  Pinned by `tests/DocStoreSubstitutabilityTest.php`, which runs a 20-case matrix against BOTH providers and
  asserts they return the SAME counts - not a hard-coded number, so the test
  cannot drift towards whatever the fallback happens to do. Mutation-proved by
  removing the array branch from equality.

## Unreleased

### Breaking: the rate limiter keys on the socket peer, not X-Forwarded-For

`X-Forwarded-For` is written by whoever sends it. Reading it unconditionally let
any client pick its own rate-limit bucket, and - worse - pick SOMEONE ELSE'S,
exhausting a third party's quota. Measured with `TINA4_RATE_LIMIT=3`: a rotating
`X-Forwarded-For` scored 200,200,200,200,200,200 where a fixed one correctly
scored 200,200,200,429,429,429.

`X-Forwarded-For` and `X-Real-IP` are now read ONLY when the raw socket peer is
listed in the new `TINA4_TRUSTED_PROXIES`. Within the chain the RIGHTMOST hop
that is not itself a trusted proxy wins, matching Rack and Express (a client can
prepend its own hop, so the leftmost entry is attacker-controlled even behind a
real proxy).

**Migration.** If your app runs behind a proxy, load balancer or ingress, set
`TINA4_TRUSTED_PROXIES` to that proxy's address or range. It accepts a
comma-separated mix of exact addresses and CIDR ranges, IPv4 and IPv6:

```
TINA4_TRUSTED_PROXIES=10.0.0.0/8
TINA4_TRUSTED_PROXIES=192.168.1.5, ::1, fd00::/8
```

It is EMPTY by default, which means trust nothing. If you leave it unset behind a
proxy, every client is bucketed under the proxy's address and you will
over-limit. That is deliberate: over-limiting is a degraded service, while the
previous behaviour was an open door. Direct-to-internet apps need no change.

See ADR-0019.

### Breaking: json/html/text/xml keep an explicitly-set status code

`$response->status(429)->json([...])` returned **200**. The helpers took a
defaulted `int $status = 200` which overwrote whatever `status()` had just set.

This was not academic: `RateLimiterMiddleware::beforeRateLimit` ends in exactly
that call, so the rate limiter answered 200 to requests it was blocking. A client
reads the status, not the body, so a throttled client was told it succeeded and
never backed off.

The parameter is now a null sentinel: an explicitly-set status is preserved, an
explicitly-passed one still wins, and a fresh response still defaults to 200.

**Migration.** None for correct code. If you relied on `json()` RESETTING a
previously-set status to 200, pass the status you want explicitly:
`$response->json($data, 200)`.

### Fixed: RateLimiter::apply() could never have worked

It read `$info['limit']`, `['remaining']` and `['reset']` out of `check()`,
which returns only `allowed`/`headers`/`status`, emitting three EMPTY
`X-RateLimit-*` headers plus three PHP warnings; then on the over-limit path it
called `Response::setStatusCode()`, a method that does not exist, which is a
hard fatal. Nothing tested it. It now uses `check()`'s real headers and
`Response::status()`.

`X-RateLimit-Reset` is also now emitted (as an absolute Unix timestamp, matching
tina4-ruby and tina4-nodejs); PHP previously sent it nowhere.
### Breaking: the response cache obeys RFC 9111 (Authorization and Vary)

The response cache keyed entries on method plus URL, with NO request header in
the key. It is a shared, server-side store, so on a secured GET route the first
caller's body was served to every later caller of the same URL. Measured
end-to-end on a real secured route: a valid token for `bob` returned alice's
private body with `X-Cache: HIT`. In Node, where route middleware runs before
the auth gate, an ANONYMOUS request returned 200 with alice's body.

Two RFC 9111 rules now apply, as they do in Varnish, nginx and Rails:

- Section 3 / 3.5: a response to a request carrying `Authorization` is NOT
  stored unless the response carries `Cache-Control: public`, `s-maxage` or
  `must-revalidate`.
- Section 4.1: `Vary` is honoured. The nominated request headers are recorded
  with the entry and must match on lookup; an absent field matches only an
  absent field. `Vary: *` is never stored.

**Migration.** Authenticated GETs are no longer cached by default. If a
response body is genuinely identical for every caller, opt back in per
response:

```php
$response->header('Cache-Control', 'public');
```

Only add it where the body carries nothing user-specific. Public GET caching is
unchanged. See ADR-0020 and `plan/v3/features/043-caching.md`.

### Breaking: an unknown TINA4_CACHE_BACKEND raises instead of falling back to memory

An unrecognised name silently became an in-process memory cache, so a typo
(`TINA4_CACHE_BACKEND=redsi`) produced a running app that shared nothing while the
operator believed it was Redis. It now raises, naming the bad value and the valid
set - the contract `TINA4_SESSION_BACKEND` already uses.

**Migration.** Fix the spelling. Valid: `memory`, `file`, `redis`, `valkey`,
`memcached`, `mongodb`, `database` (plus the aliases `memcache`, `mongo`, `db`).

### Breaking: {% cache %} TTL semantics now match Python, Ruby and Node

PHP parsed a missing TTL as `0` and then treated `0` as "cache forever", so both
ends of the contract were inverted against the other three frameworks:

- `{% cache "key" %}` never re-rendered for the life of the process. It now
  defaults to 60 seconds.
- `{% cache "key" 0 %}` cached forever. `0` now means NOT cached, which is what
  `now + 0` already meant in Python, Ruby and Node.

**Migration.** A block that relied on `0` meaning "cache forever" needs an
explicit positive TTL: `{% cache "key" 86400 %}`.

### Fixed: ->middleware([ResponseCache::class]) now actually caches

It was a silent no-op: `Middleware::discoverMethods()` collects only PUBLIC
STATIC methods and `beforeCache`/`afterCache` are instance methods, so no hook
was ever discovered - no warning, no header, no caching. Static
`beforeResponseCache`/`afterResponseCache` hooks now delegate to the module
singleton. Routes using this form start caching for the first time; the route's
responses are now subject to the RFC 9111 rules above.

### One middleware return-value contract, both entry points

`Middleware::runBefore()` / `runAfter()` (the orchestrator) and
`Router::dispatch()` (the real dispatcher) read a hook's return value from the
same table now, at every scope - global and per-route:

| A hook returns | The pipeline does |
|---|---|
| a `Response` object | SHORT-CIRCUIT. That object IS the response, at ANY status |
| the `[$request, $response]` pair | rebind both, continue |
| `false` | SHORT-CIRCUIT. The response as set; 403 when still default |
| `null` | continue |

The Response rule is the primary one because it is the only rule that can
express a 302: a hook returning `$response->redirect('/login')` now ends the
chain instead of falling through to the handler. The pre-existing
"status >= 400 also short-circuits the before pass" rule is RETAINED as a legacy
compatibility path so middleware that signals by status alone keeps working.

`Middleware::runBefore()` / `runAfter()` return a THIRD element - the response
that ended the chain, or `null`. Existing callers destructuring
`[$request, $response]` are unaffected (list assignment ignores extra elements);
the dispatcher needs it because a 302 or a plain 200 `Response` is a
short-circuit no status check can recognise. The table itself lives in one
place, `Middleware::applyHookResult()` (parity with the Python master's
`Middleware.apply_hook_result`).

**Breaking:** a `before*` / `after*` hook that returned a `Response` object
where it meant "carry on" now ends the chain. Hooks that return
`[$request, $response]`, `null`, or nothing are unaffected - that is every
built-in middleware and the documented convention. PHP's fluent `Response`
methods return `$this`, so the shape to check for is a hook whose last statement
is `return $response->header(...)` or similar; change it to
`return [$request, $response];`. (Since 3.13.171 this holds for `before*` hooks only: an
`after*` hook returns `null`.)

**Breaking:** `false` no longer renders 403 unconditionally. A hook that set a
status or body before returning `false` now sends what it set (a deliberate 402
stays a 402); a hook that returned `false` against an untouched response still
gets the 403 it meant.

### Fixed: per-route middleware never ran its `after*` hooks

A middleware class attached with `->middleware([Audit::class])` ran its
`before*` hooks and nothing else - `Router::runClassMiddlewareHooks()` looped
only over `before`, and the dispatcher's single `runAfter()` call was passed the
GLOBAL set. The route's own `after*` methods were unreachable code. The same
class registered globally ran both, so whether a hook fired depended on how it
was attached. Python and Ruby both run the route-level after pass.

**Breaking (PHP only):** an `after*` method on a class attached per route is
currently INERT and will start executing. Audit the `after*` hooks on any class
used with `->middleware()` / `Router::group()` before upgrading - code that has
never run once will now run on every request through that route. The migration
risk differs per framework: in Ruby the equivalent call raises `NoMethodError`
today, so there it is broken-to-working rather than inert-to-live.

The after pass now runs on every request that MATCHED a route, including one a
middleware short-circuited - the dispatcher used to return the short-circuit
directly and skip the after pass entirely, which contradicted the documented
"after* always run, even on a 4xx" rule. An unmatched path (404) still has no
after pass. Order is the global set followed by the route's classes, mirroring
the before pass.

### Fixed: inherited middleware hooks ran before the base class they inherit from

`Middleware::discoverMethods()` trusted `get_class_methods()` to return
"parent methods first, then the class's own". It does the opposite - a class's
OWN methods come first and inherited ones after (verified on PHP 8.5.7) - so a
subclass's hooks ran BEFORE the base hooks they build on, the reverse of Python
and Ruby. Discovery now walks the class hierarchy explicitly, most distant
ancestor first, taking only the methods each class declares, so definition order
survives within a class and an override keeps the position of the base
declaration it replaces.

**Breaking:** a middleware class that extends another now runs `beforeBase`
before `beforeSub` (and the same for `after*`). A subclass hook that relied on
running first will need reordering.

The docblock asserting the old, false claim about `get_class_methods()` is gone.
### CORS denies by default, and never pairs the wildcard with credentials

**Breaking:** `TINA4_CORS_ORIGINS` defaulted to `*`, which allowed every origin
on a fresh install. It now defaults to UNSET, which denies every cross-origin
request: no `Access-Control-Allow-Origin` is sent, and the browser's own CORS
check blocks the request. Django, Rails and ASP.NET all require an explicit
policy before emitting any CORS header, and now so does Tina4.

**Migration:** name the origins your frontend runs on.

```
TINA4_CORS_ORIGINS=https://app.example.com
```

Comma-separate several. `TINA4_CORS_ORIGINS=*` restores the old allow-any
behaviour for anyone who wants it: only the DEFAULT changed, not the capability.
Non-browser clients (curl, server-to-server) never consult CORS and are
unaffected. The status code of a denied preflight is unchanged at 204.

Also in this change:

- `Access-Control-Allow-Origin: *` is never sent alongside
  `Access-Control-Allow-Credentials: true`. The Fetch Standard's CORS check
  treats `*` as a literal once the request carries credentials, so every browser
  rejects the pair. When both are configured the wildcard wins, credentials are
  dropped, and a warning names the fix.
- `Vary: Origin` is now sent whenever the allowed origin is computed from the
  request's `Origin` header, including when the origin is REJECTED. Without it a
  shared cache can store one origin's response and serve it to another
  (RFC 9110 s12.5.5). It is not sent for a constant `*`, which does not vary.
- Every rejected cross-origin request logs an actionable warning naming the
  origin, the environment variable, and the fix. Silence was the common thread
  in every defect this audit found.

See ADR-0018.

### CORS preflight responses now carry `Allow`

A CORS preflight (`OPTIONS` with an `Origin`) returned 204 with the
`Access-Control-*` headers but no `Allow`, while a bare `OPTIONS` to the same
path returned `Allow`. A preflight IS an OPTIONS response, so it now carries
`Allow` too, derived from the router's real method set (RFC 9110 s9.3.7).

This is conformance, not a deviation - see ADR-0013. The frameworks' own
OPTIONS handlers already emit `Allow` (Django's `View.options()`, Express's
router). The add-on CORS libraries omit it only because they short-circuit
ahead of the framework and skip its OPTIONS handler. Tina4 owns both paths in
one dispatcher.

`Allow` and `Access-Control-Allow-Methods` are NOT interchangeable: `Allow` is
what the RESOURCE supports, `Access-Control-Allow-Methods` is what the CORS
POLICY permits cross-origin (`TINA4_CORS_METHODS`, a static list as in every
mainstream library). A policy naming DELETE on a GET-only route is still a 405.

Non-breaking: one added response header on a 204; no existing header changes.

### Fixed: CorsMiddleware swallowed the bare OPTIONS handler

`CorsMiddleware::beforeCors` short-circuited on ANY `OPTIONS` request with no
`Origin` check, so registering it meant a plain `OPTIONS` from a link checker
or monitoring probe got a 204 with no `Allow` - the RFC 9110 s9.3.7 handler
never ran. Only a real preflight (one carrying an `Origin`) short-circuits now,
matching Ruby, Python and Node.

`CorsMiddleware` also read the `Origin` from `$_SERVER` only, so the header was
invisible to anything not running under a web SAPI - the in-process TestClient,
the CLI, or a hand-built `Request`. It now reads the `Request` first and falls
back to `$_SERVER`.

`Router::methodsAllowedForPath()` is now `public` (it was `private`); the
equivalent was already public in the other three frameworks.


### Global middleware split into pre-match and post-match passes

Dispatch order is now identical in all four frameworks:

```
pre-match globals -> match -> post-match globals -> auth gate -> route middleware -> handler
```

PHP ran the WHOLE global set before route matching, singling CORS out with a
hardcoded `is_a(CorsMiddleware::class)` check. That check is gone: a middleware
now opts into the pre-match pass with `public static bool $preMatch = true`, and
`CorsMiddleware` declares it, so CORS behaviour is unchanged. See ADR-0012.

**Migration:** global middleware that does NOT declare `$preMatch` now runs
after route matching rather than before. That is what makes
`$request->handler` readable to it (how `CsrfMiddleware` honours a route marked
`->noAuth()`). Middleware that must run even when NO route matched - CORS, a
rate limiter, an access log - needs `public static bool $preMatch = true`.

The auth gate is unchanged: it still runs after the global passes and before
route middleware, so a global rate limiter or access log still sees 401s.


### Changed

- **Breaking: the Messenger IMAP `uid` is a STRING, not an int.** `inbox()`,
  `read()` and `search()` emitted `uid` as an int, so the same endpoint answered
  `{"uid": 1}` in PHP and `{"uid": "1"}` in Python and Node. The Python master
  sets `"uid": uid.decode() if isinstance(uid, bytes) else str(uid)` -- a string --
  and identical API responses across the four frameworks is a project rule, not
  a preference. `read()` and `markRead()` now accept `string|int` so existing
  int-passing callers keep working; only the value you READ BACK changed type.

  Migration -- a strict comparison against an int no longer matches:

  ```php
  // before
  if ($envelope['uid'] === 1) { ... }
  // after
  if ($envelope['uid'] === '1') { ... }   // or (int)$envelope['uid'] === 1
  ```

  A loose `==` comparison, string interpolation, and passing the uid straight
  back into `read()` / `markRead()` are all unaffected. JSON consumers that
  decoded `uid` into an int-typed field must widen it to a string.

- **Breaking: the metrics payload is now the native engine's shape.** `fullAnalysis` no
  longer returns a `violations` key. The ranked `offenders` list replaces it and
  `--fail-on` reads that same list, so one concept has one name instead of two.
  Verified before removal: zero consumers outside the tests.

- **Breaking: `fileDetail` returns the engine's per-file shape.** It no longer returns
  `total_lines`, `classes`, `imports` or `warnings`, and `functions` is now a COUNT rather
  than a list. Anything reading those keys must move to the engine's fields, or call
  `fullAnalysis` and read `most_complex_functions` for per-function detail.

- **Breaking: the empty-class warning is gone and is not coming back.** The old
  hand-rolled analyzer flagged `class Foo {}` with no members. An empty class is usually
  CORRECT rather than a defect: marker classes, base exception types, DTO placeholders.
  Tina4 itself ships `MetricsEngineError` as exactly that, so the check flagged the
  framework's own correct code. A check that fires on correct code is noise, and noise is
  why the offenders list went unread for months. The engine's vocabulary stays the four
  things that are actionable: complexity, large file, low maintainability, untested.

- **Breaking: the column-metadata primary-key flag is `primaryKey`.** PHP and Node use `primaryKey`; Python and Ruby use `primary_key`. Each follows its own
  language's paradigm because this is framework API surface, not data. The COLUMN NAME
  itself is unaffected and still mirrors the database verbatim.

- **Breaking: metrics REQUIRE the `tina4` CLI on PATH, with no fallback.** All four
  frameworks deleted their own hand-rolled analyzer, so `fullAnalysis`, `offenders` and
  `fileDetail` now shell out to `tina4 metrics --json` (ADR-0002: one engine, so a number
  measured in one language is comparable with the same number measured in another). A
  missing or stale CLI raises and names the install command instead of quietly returning
  worse numbers; the dev-admin endpoints answer 503, or 404 for an unknown file path.
  Previously a failure fell back to the local analyzer, which is exactly how four
  frameworks came to disagree about the same file. The file census behind the dashboard
  (`quick_metrics`) stays in-process and needs no CLI: it is a glob-and-count, and the
  engine is 8x to 37x slower on that path.

- **Breaking: every ORM read path that takes a `$limit` now defaults to 100 rows.**
  `select()`, `where()`, `withTrashed()`, `cached()` and a `scope()`-generated method
  defaulted to 20; they now default to 100. `all()`, `find()` and `$db->fetch()` already
  capped at 100 and are unchanged. Two methods differing only in how you spell the filter
  used to return a fifth as many rows. Pagination is a default, so every read path that
  advertises a limit now uses the same number.

  Migration: pass the limit explicitly wherever you relied on the old 20, for example
  `$model->select($sql, [], 20)`. Code that already passes a limit is unaffected.

  `QueryBuilder::get()` and `fetchAll()` are deliberately UNCHANGED and stay uncapped.
  Neither takes a `$limit`, so a cap there can only ever be silent, and that silent
  `LIMIT 100` was the data-loss-on-read footgun removed in 3.13.39. The rule: a path that
  advertises `$limit` caps at 100, a path without one never caps.

- **Breaking: an unsupported `TINA4_JWT_ALGORITHM` now throws instead of silently
  signing HS256.** `Auth::getToken()`, `Auth::validToken()` and
  `Auth::authenticateRequest()` throw `\InvalidArgumentException` naming the
  supported set (`HS256`, `HS384`, `HS512`, `RS256`) and the env var. Previously a
  typo such as `HS-256` was ignored: the token was signed HS256 while the operator
  believed something else was in force, so a misconfiguration produced a weaker
  token than asked for and said nothing.

  **Migration:** set `TINA4_JWT_ALGORITHM` to one of the four supported values, or
  leave it unset for the `HS256` default. A value that used to be silently ignored
  now fails at the first token operation.

- **Breaking: `Auth::validToken()` rejects a token whose header `alg` is not the
  configured algorithm.** The header used to be ignored entirely during
  verification. To be precise about what this is and is not: it was **not**
  exploitable. Verification always computed the signature using the *configured*
  algorithm and never read the header to choose a verifier, so a token minted for
  a different algorithm produced a different signature and was already rejected,
  and rewriting a real token's header invalidates its signature because the
  header is part of the signing input. What changes is that a mismatched `alg`  -
  including `alg: "none"`  - is now refused up front, before any signature work,
  instead of being caught incidentally by the comparison. The value is parity with
  the other three frameworks, early rejection, and a regression lock against a
  future refactor that trusts `header.alg`. Marked breaking because a token whose
  header disagrees with the algorithm that signed it no longer authenticates.

- `Auth::authenticateRequest()`'s third parameter changed from
  `string $algorithm = 'HS256'` to `?string $algorithm = null`, and is now actually
  forwarded to `validToken()`. It was previously accepted and dropped on the floor,
  so a caller asking for a specific algorithm silently got the environment's.
  `null` resolves `TINA4_JWT_ALGORITHM`, then `HS256`; passing `'HS256'`
  explicitly behaves as before.

- **Breaking: `Auth::validToken()` now honours the `nbf` (not-before) claim.**
  A post-dated token is refused until its `nbf` passes, with 60 seconds of clock
  skew tolerated (`Auth::JWT_LEEWAY_SECONDS`). A token with no `nbf` claim is
  unaffected, so tokens already in circulation keep working. `getToken()` does not
  stamp an `nbf`  - parity with the Python and Node masters. Closes tina4-php#187.

- **Breaking: `\Tina4\SqlTranslation` is renamed to `\Tina4\SQLTranslator`.**
  The SQL dialect-translation class was the only one of the four frameworks not called
  `SQLTranslator` (Python, Ruby and Node.js all already used that name), drifting on both the
  acronym casing and the noun. PHP is now aligned. PSR-4 means the file moved too:
  `Tina4/SqlTranslation.php` -> `Tina4/SQLTranslator.php`.

  **Migration:** replace `\Tina4\SqlTranslation` with `\Tina4\SQLTranslator`. Method names and
  behaviour are unchanged. There is deliberately NO compatibility alias - the project rule is
  to rename the primary rather than accumulate shims.

### Fixed

- **`TINA4_JWT_ALGORITHM=HS384` / `HS512` were broken in both directions.**
  `Auth::sign()` hardcoded `sha256`, so a token advertising `HS512` in its header
  carried an HMAC-SHA256 signature  - a 32-byte digest where the header promised 64  -
  which any RFC-conformant verifier rejects. Verification was worse: `validToken()`
  only knew `HS256` and `RS256`, so with `HS512` configured *every* token was
  invalid. The digest is now looked up from the algorithm, so the header always
  names the digest that actually signed, and the whole HMAC family verifies.
  `RS256` is unchanged and still works.

- **`tina4 deploy docker` produced images that could not start.** Of the eight
  Dockerfile generators in the stack (four templates in the `tina4` CLI plus one
  in each framework's own CLI), exactly one was correct. Python named
  `python -m tina4_python.cli`, a package with no `__main__.py`, so the container
  died on startup; PHP ran `php index.php <addr>`, but `App::run(?host, port)`
  never reads argv so the address was dropped and production never engaged;
  Node named a path that exists only inside the tina4-nodejs monorepo and
  depended on tsx, which `npm ci --omit=dev` strips. Every generator now names a
  published entry point and requests production. Verified by scaffolding,
  generating, building and running a container for all four languages.
- **`serve` no longer kills PID 1.** The port-reclaim step read `lsof -ti`
  without validating it. Where lsof prints a different shape, a non-numeric field
  coerced to 0 or 1 -- and signalling PID 0 hits every process in the caller's
  own process group. In a container the server IS PID 1, so it killed itself
  (Node logged "Killed existing process on port 7148 (PID: 1 ...)" then exited
  143; PHP logged the same attempt and survived by luck). Reclaiming is now
  skipped inside a container, only all-digit PIDs are accepted, and PID 0, PID 1
  and the current process are never signalled.

## Earlier history (pre-3.x)

Kept for reference only. Everything from 3.x onward is in the release notes linked above.
Note: the 2.0.99 entry below was duplicated in this file with overlapping content; the two
copies have been merged into the single entry that reflects what actually shipped.

## [2.0.99] - 2026-03-14

### Changed
- Performance audit and cleanup across the ecosystem

### Added
- MIT LICENSE file
- CI workflow
