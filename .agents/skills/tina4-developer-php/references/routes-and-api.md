# Routes & API Development (PHP)

## Creating Routes

Drop a file in `src/routes/` and it's auto-discovered. No registration needed. Route files load in
the **global namespace**, so reference framework classes with a leading backslash: `\Tina4\Router`.

Routes are registered with the static `\Tina4\Router` methods — `get`, `post`, `put`, `patch`,
`delete` — each taking `(string $path, callable $handler)`. **The handler must be a closure.**

```php
\Tina4\Router::get("/hello", function ($request, $response) {
    return $response("Hello World");
});

\Tina4\Router::get("/users/{id}", function ($request, $response) {
    $user = User::findById($request->params["id"]);
    return $response->json($user);          // ORM model -> array automatically
});

\Tina4\Router::post("/users", function ($request, $response) {
    $user = new User($request->body);              // body auto-parsed from JSON
    if (!$user->save()) {                          // $this on success, false on failure
        return $response(["error" => $user->getError()], 422);
    }
    return $response($user, 201);
});

\Tina4\Router::put("/users/{id}", function ($request, $response) {
    $user = User::findById($request->params["id"]);
    $user->name = $request->body["name"];
    $user->save();
    return $response->json($user);
});

\Tina4\Router::delete("/users/{id}", function ($request, $response) {
    User::findById($request->params["id"])->delete();
    return $response("", 204);
});
```

### The handler MUST be a closure — not a class-method array

The framework introspects the handler with `ReflectionFunction`, which only accepts a `Closure` (or
a function-name string). A class-method array like `["ExampleController", "index"]` will fail — it
either fails the `callable` type-hint (if the method isn't static) or blows up inside
`ReflectionFunction` — so **do not** pass one:

```php
// WRONG — fatals: ReflectionFunction cannot introspect a [class, method] array
\Tina4\Router::get("/reports", ["ExampleController", "index"]);

// RIGHT — wrap the call in a closure, keep the route thin
\Tina4\Router::get("/reports", function ($request, $response) {
    return $response->json((new \App\ReportService())->index($request));
});
```

### How handler arguments are injected

The router inspects your closure's parameters and injects by name/type:
- A parameter whose name matches a path placeholder (`{id}` -> `$id`) receives that path value.
- A parameter named `request` or type-hinted `\Tina4\Request` receives the request; anything else
  receives the `\Tina4\Response`.

So both of these work — pick the `($request, $response)` form as the default:
```php
\Tina4\Router::get("/users/{id}", function ($request, $response) {
    return $response->json(["id" => $request->params["id"]]);
});

// path param injected by name:
\Tina4\Router::get("/users/{id}", function (\Tina4\Request $request, \Tina4\Response $response, $id) {
    return $response->json(["id" => $id]);
});
```

## Smart Response Types

A route handler's return value picks the representation by its type (ADR-0050); nothing is
guessed from the content:
- Return a **`Response`** -> used as-is
- Return an **array**, an ORM model, a `ModelCollection` or a `DatabaseResult` -> strict, compact JSON
- Return a **bool, int or float** -> a JSON scalar (`return 404;` is the body `404`, never a status)
- Return a **string** -> `text/plain; charset=utf-8`, even when it looks like HTML. Use `$response->html()`
- Return a **`Tina4\Bytes`** -> `application/octet-stream`
- Return **nothing** -> the response as the handler left it, or 204 when it never touched it

`$response(...)` (invoke) and `$response->json(...)` normalise ORM models and collections at any
depth (a datetime column as ISO 8601 with a `T`, a BLOB as base64):
```php
return $response($user, 201);            // ORM model -> JSON, status 201
return $response->json(User::find([]));  // ModelCollection -> JSON list
```
A value JSON cannot represent (NaN, an integer beyond 2^53-1, a cycle, a string that is not UTF-8,
an object with no `toDict()`/`JsonSerializable`/`Tina4\ResponseData`) raises
`Tina4\ResponseSerializationError`, and the client gets the production 500.

Other response helpers:
- `$response->render("template.twig", $data)` -> Frond template rendering
- `$response->redirect("/path")` -> HTTP redirect (301, 302, 303, 307 or 308)
- `$response->file($path, contentType: null, download: false, filename: null, root: null)` -> streams a file; `..` is 403, a directory or missing file 404
- `$response->html($string)` / `$response->text($string)` / `$response->binary($bytes)` -> explicit content type
- `$response->header(['X-A' => '1'])` sets several headers; `add_header()` appends a value

## Path Parameters

Use `{name}` syntax in route paths; read them from `$request->params`:
```php
\Tina4\Router::get("/users/{id}/posts/{postId}", function ($request, $response) {
    $userId = $request->params["id"];
    $postId = $request->params["postId"];
    // ...
});
```

## Query Parameters

Access via `$request->query`, or `$request->param($key, $default)` which checks path then query:
```php
// GET /search?q=hello&page=2
\Tina4\Router::get("/search", function ($request, $response) {
    $query = $request->query["q"] ?? "";
    $page  = (int)($request->param("page", 1));
    // ...
});
```

## Middleware

Apply authentication, logging, or other cross-cutting concerns with a middleware class. A middleware
class exposes static `before*` / `after*` methods, and what each returns decides what happens next
(ADR-0045):

- `before*`: return a `Response` to answer and stop (any status, so a redirect works too), `false`
  to refuse with a 403, or `null` to continue. `[$request, $response]` also continues, but it does
  not swap objects: change the request and response in place. A response left at 400 or more after
  the hook stops the chain. Anything else is a logged 500.
- `after*`: change the response in place and return `null`, or return a `Response` to replace it.
  The `[$request, $response]` pair also keeps it, with a logged warning (it was a 500 in 3.13.171
  only). `false` or anything else is a logged 500. Every `after*` runs,
  whatever an earlier one returned.

A hook is a `public static` method whose name starts with `before` or `after`. A middleware class with none would never
run, so the app refuses to start and names the class and its route (`MiddlewareConfigError`,
ADR-0123, 3.13.172).

```php
// src/app/AuthCheck.php
namespace App;

use Tina4\Request;
use Tina4\Response;

class AuthCheck
{
    public static function beforeAuth(Request $request, Response $response): ?Response
    {
        $token = $request->bearerToken();
        $payload = $token ? \Tina4\Auth::validToken($token) : null;
        // validToken() checks the signature and expiry only, so it also accepts a
        // Frond form token, which any page with {{ form_token() }} hands to
        // anonymous visitors. Only an identity token is a login.
        if (!\Tina4\Auth::isIdentityPayload($payload)) {
            return $response->json(["error" => "Unauthorized"], 401);   // a Response answers and stops
        }
        $request->user = $payload;
        return null;                                                     // null continues
    }

    public static function afterStamp(Request $request, Response $response): ?Response
    {
        $response->header("X-Served-By", "tina4");
        return null;                                                     // keep the response
    }
}
```

Attach it per-route via the 3rd argument (an array of middleware), or register it globally:
```php
\Tina4\Router::get("/protected", function ($request, $response) {
    return $response->json(["secret" => "data"]);
}, [\App\AuthCheck::class]);

// Global (runs on every route):
\Tina4\Router::use(\App\AuthCheck::class);
```

For simple "requires a valid JWT" protection on a GET route, you don't even need a middleware class —
chain `->secure()`:
```php
\Tina4\Router::get("/me", function ($request, $response) {
    $auth = \Tina4\Auth::authenticateRequest($request->headers->toArray());
    return $response->json(User::findById($auth["user_id"]));
})->secure();
```

## Swagger / OpenAPI

Auto-generated at `/swagger`. Add metadata by chaining `->swagger([...])` on the route:

```php
\Tina4\Router::get("/users", function ($request, $response) {
    $users = (new User())->where("is_active = ?", [1]);
    return $response->json($users);
})->swagger([
    "summary"     => "List all active users",
    "description" => "Returns every active user account",
    "tags"        => ["Users"],
]);
```

## CSRF / Form Token Protection

All state-changing forms must include a CSRF token. Tina4 provides this built-in.

### In Frond Templates
```twig
<form method="post" action="/contact">
    {{ formToken() }}
    <input type="text" name="name">
    <button type="submit">Send</button>
</form>
```

`{{ formToken() }}` (and its snake_case alias `{{ form_token() }}`) renders a hidden input with a
secure, session-bound token. Enable CSRF with `TINA4_CSRF=true`; the framework then validates the
token on POST/PUT/DELETE and rejects a missing/invalid one with 403. Need just the raw token string
(e.g. for a meta tag or a fetch header)? Use `{{ formTokenValue() }}` / `{{ form_token_value() }}`.

A form token proves ORIGIN (this write came from a form you rendered), not identity. CSRF and
`->noAuth()` are orthogonal:

- **Public form** (contact, sign-up): `->noAuth()` route + `{{ form_token() }}` in the form. It posts
  with no login AND stays CSRF-protected. `->noAuth()` no longer skips CSRF.
- **Protected form**: a real identity token authenticates the write (frond.js sends it as the
  `Authorization: Bearer` header). A form token is not an identity, so a protected route 401s without
  one - send the login token, do not drop `->noAuth()`.
- **Webhook / server-to-server** (no browser, no form): chain `->noCsrf()` (with `->noAuth()`) to opt
  out of the form-token check.

### In frond.js
`frond.form.submit("formId", "/endpoint", "messageId")` collects every input in the form, including
the hidden `formToken` field exactly as the server rendered it, so the token travels with the POST.
If you POST by hand, read it from a meta tag you populated with `{{ formTokenValue() }}` and send it as a header.

**Never skip CSRF protection on forms.** It prevents cross-site request forgery attacks.

## CORS

Built-in: `\Tina4\Router::use(\Tina4\Middleware\CorsMiddleware::class);`. It is **deny by default**
(ADR-0018), in development too: with `TINA4_CORS_ORIGINS` unset no `Access-Control-Allow-Origin`
is sent and the browser blocks cross-origin calls. List the origins you allow, e.g.
`TINA4_CORS_ORIGINS=http://localhost:5173,https://app.example.com` (`*` allows any, and is then
never paired with credentials). Same-origin requests need nothing. Also: `TINA4_CORS_METHODS`,
`TINA4_CORS_HEADERS`, `TINA4_CORS_MAX_AGE`, `TINA4_CORS_CREDENTIALS`.

## Rate Limiting

Built-in and off by default (ADR-0049). `TINA4_RATE_LIMIT=true` turns it on at 240 requests per
60 seconds per client address; a number sets the limit (`TINA4_RATE_LIMIT=100`), and
`TINA4_RATE_WINDOW` sets the window in seconds (default 60, decimals allowed). `App::start()` reads
the policy once; no code is needed.

- It is a token bucket: the limit is the burst, and tokens come back at limit/window a second. A
  refused request takes no token.
- `TINA4_RATE_LIMIT=false` (or `0`, `no`, `off`, or unset) leaves it off; `false`/`off` also stand
  down any `RateLimiterMiddleware` you attached, and say so once in the log.
- A value that cannot work throws a `RateLimitConfigError` naming the setting: the limit, the
  window, `TINA4_RATE_LIMIT_URL` and `TINA4_TRUSTED_PROXIES` are all checked. The built-in server
  does not start, and under a web server every request answers 500 (the message is in the log).
- One process counts in memory (`TINA4_RATE_LIMIT_URL=memory://`, the default). Several processes
  share one quota through Redis or Valkey:
  `TINA4_RATE_LIMIT_URL=redis://:password@redis:6379/0?prefix=my-app`. php-fpm, Apache and `php -S`
  start every request in a fresh process, and `TINA4_SERVE_WORKERS` (or `WEB_CONCURRENCY`) above 1
  runs several, so limiting on with `memory://` there stops startup. The built-in server's
  per-request fork counts in its parent, so `memory://` works there. If Redis stops answering,
  requests are let through, one error is logged a minute, and
  `\Tina4\Middleware\RateLimit::isDegraded()` reports it until Redis is back.
- Every request counts before route matching and before the auth gate, so a 404, a static file and
  a failed sign-in count too. To slow down sign-in guessing, rely on this global limiter: a
  `\Tina4\Middleware\RateLimiterMiddleware` attached to a route uses the same buckets and never
  counts a request twice.
- Health and readiness probes (`TINA4_HEALTH_PATH` or `/__health`, `/health`, `/__ready`, `/ready`,
  exact paths only) and a CORS preflight are never counted.
- The client address is `$request->ip`, which honours `X-Forwarded-For` only from proxies listed in
  `TINA4_TRUSTED_PROXIES` (exact addresses or CIDR ranges, as a comma list or a JSON array). A
  malformed forwarded chain is ignored and the proxy's own address is used. Behind a proxy or load
  balancer, list it there, or every client shares one limit.
- Every allowed response carries `X-RateLimit-Limit`, `X-RateLimit-Remaining` and
  `X-RateLimit-Reset` (the Unix time the bucket is full again). A refusal is a 429 with
  `Retry-After`, `Cache-Control: no-store` and the body
  `{"error":"Too Many Requests","status":429,"retry_after":17}`.
- `new \Tina4\Middleware\RateLimiter($limit, $window)` is a limiter with buckets of its own:
  `->check($ip)` takes one token and returns `allowed`, `headers` and `status`, and
  `->apply($request, $response)` answers the 429.
