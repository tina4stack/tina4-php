<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


/**
 * Tina4 — The Intelligent Native Application 4ramework
 * Copyright (c) 2026 Code Infinity
 * License: MPL-2.0 https://mozilla.org/MPL/2.0/
 */

namespace Tina4;

/**
 * Zero-dependency HTTP router with dynamic params, middleware, groups, and caching.
 *
 * Usage:
 *   Router::get('/users/{id}', fn($req, $res) => $res->json(['id' => $req->params['id']]));
 *   Router::group('/api/v1', function() {
 *       Router::get('/users', $handler);
 *   });
 */
class Router
{
    /**
     * @var array<string, array<int, array{
     *     pattern: string,
     *     regex: string,
     *     paramNames: array<string>,
     *     callback: callable,
     *     middleware: array<callable>,
     *     cache: bool,
     *     secure: bool,
     *     noAuth: bool,
     *     catchAll: bool,
     *     catchAllName: string|null,
     * }>> Routes indexed by HTTP method
     */
    private static array $routes = [];

    /** @var array<int, array{path: string, handler: callable, secure: bool, auth_required: bool}> Registered WebSocket routes */
    private static array $wsRoutes = [];

    /** @var string Current group prefix */
    private static string $groupPrefix = '';

    /** @var array<callable> Current group middleware */
    private static array $groupMiddleware = [];

    // ── The dispatch pipeline ────────────────────────────────────
    //
    // dispatchInner was 440 lines at cyclomatic complexity 73 - the largest
    // function in the family. Its concerns are named below as DATA, so the
    // pipeline can be read, tested and compared across the four frameworks
    // without reading an implementation.
    //
    // Four groups, matching the shape of tina4-ruby's dispatch_pipeline.rb:
    //
    //   PROLOGUE_STAGES  run in dispatch(), before dispatchInner is entered.
    //   REQUEST_STAGES   run until one RETURNS a Response; that response is
    //                    the answer. dispatchNoMatch is terminal.
    //   ROUTE_STAGES     run for a matched route, in this order; each returns
    //                    a Response to short-circuit or null to continue.
    //   RESPONSE_STAGES  run over the finished Response on the way out.
    //
    // Ordering is BEHAVIOUR, not taste, and each entry is decided:
    // ADR-0010 (static resolves inside dispatchNoMatch, after matching),
    // ADR-0012 (post-match globals -> auth gate -> the route's own middleware).
    //
    // The methods NOT listed here - extractAuthTokens, bindHandlerArgs,
    // runOneRouteMiddleware, runClassMiddlewareHooks, runCallableMiddleware,
    // invokeCallableMiddleware, resolveMiddlewareClass,
    // middlewareResultToResponse, handlerResultToResponse - are HELPERS a
    // stage calls, not pipeline steps. The distinction matters: only a stage's
    // POSITION is a contract, and none of those nine has one.
    //
    // runGlobalMiddlewarePass used to be on that list, and by that same rule it
    // did not belong there: its position IS the contract - ADR-0012 in full.
    // The pre-match pass must run before the match so a global's headers
    // survive a short-circuited 401; the post-match pass must run after
    // $request->handler is assigned and BEFORE the auth gate. Leaving it out
    // meant PHP's list did not show where the globals sit relative to the gate,
    // which is the single most-argued ordering decision in this feature.
    // Ruby, Python and Node all list it. One method, two phases - which is
    // exactly what the pre/post split is.

    /** @var array<int, string> Stages run by dispatch() before dispatchInner. */
    public const PROLOGUE_STAGES = [
        'startNativeSession',
    ];

    /** @var array<int, string> Stages run until one returns a Response. */
    public const REQUEST_STAGES = [
        'trailingSlashRedirect',
        'runGlobalMiddlewarePass',
        'dispatchNoMatch',
    ];

    /** @var array<int, string> Stages run for a matched route, in order. */
    public const ROUTE_STAGES = [
        'runGlobalMiddlewarePass',
        'enforceRouteAuth',
        'runRouteMiddleware',
        'invokeRouteHandler',
    ];

    /** @var array<int, string> Stages run over the finished Response. */
    public const RESPONSE_STAGES = [
        'finaliseResponse',
        'saveSessionAndSetCookie',
        'stripHeadBody',
        'logRequest',
    ];

    /** @var string Base path for static file serving */
    public static string $basePath = '.';

    /** @var int Index of the last registered route (for chaining) */
    private static ?int $lastRouteIndex = null;

    /** @var string Method of the last registered route */
    private static ?string $lastRouteMethod = null;

    /**
     * Every [method, index] slot the chained modifiers (->noAuth(), ->secure(),
     * ->role(), ...) apply to. One slot after get()/post()/...; five after any(),
     * so a modifier chained on any() reaches every method it registered.
     *
     * @var array<int, array{0: string, 1: int}>
     */
    private static array $lastRouteTargets = [];

    /** @var bool True while devAdminRoutes() runs: routes added then are the dev dashboard's own */
    private static bool $registeringDevAdmin = false;

    /**
     * Memoised continuations for string middleware specs ("ResponseCache:300")
     * so one ResponseCache instance (and its backend) is reused across requests
     * — parity with Python resolving the spec once at registration.
     *
     * @var array<string, \Closure>
     */
    private static array $resolvedStringMiddleware = [];

    /** @var array<string, string>|null Cached template lookup: url_path => template_file */
    private static ?array $templateCache = null;

    /**
     * Auto-routing scans this single subdirectory of src/templates/. Only files
     * in src/templates/pages/ become URLs — everything else (partials, layouts,
     * base.twig, errors, components, macros) is never URL-exposed and remains
     * renderable only via {% include %} / {% extends %} / $response->render().
     *
     * Convention adapted from Next.js' pages/ directory and Nuxt's pages/ folder.
     * Explicit, secure by default, no skip lists to maintain.
     */
    private const TEMPLATE_PAGES_DIR = 'pages';

    /**
     * Register a global middleware class.
     *
     * Delegates to Middleware::use(). The middleware class should follow the
     * standardized convention with static `before*` and `after*` methods.
     *
     * Usage:
     *   Router::use(\Tina4\Middleware\CorsMiddleware::class);
     *   Router::use(\Tina4\Middleware\RateLimiter::class);
     *
     * @param string $class Fully-qualified middleware class name
     */
    public static function use(string $class): void
    {
        Middleware::use($class);
    }

    /**
     * Register a route for a specific HTTP method.
     * Core registration method — all convenience methods delegate here.
     *
     * @param string   $method   HTTP method (GET, POST, PUT, PATCH, DELETE, ANY)
     * @param string   $path     URL pattern
     * @param callable $handler  Route handler callable
     */
    public static function add(string $method, string $path, callable $handler, array $middleware = [], array $swaggerMeta = [], ?string $template = null): self
    {
        $method = strtoupper($method);
        if ($method === 'ANY') {
            return self::any($path, $handler, $middleware, $swaggerMeta, $template);
        }
        return self::addRoute($method, $path, $handler, $swaggerMeta, $middleware, $template);
    }

    /**
     * Register a GET route.
     */
    public static function get(string $path, callable $handler, array $middleware = [], array $swaggerMeta = [], ?string $template = null): self
    {
        return self::addRoute('GET', $path, $handler, $swaggerMeta, $middleware, $template);
    }

    /**
     * Register a POST route.
     */
    public static function post(string $path, callable $handler, array $middleware = [], array $swaggerMeta = [], ?string $template = null): self
    {
        return self::addRoute('POST', $path, $handler, $swaggerMeta, $middleware, $template);
    }

    /**
     * Register a PUT route.
     */
    public static function put(string $path, callable $handler, array $middleware = [], array $swaggerMeta = [], ?string $template = null): self
    {
        return self::addRoute('PUT', $path, $handler, $swaggerMeta, $middleware, $template);
    }

    /**
     * Register a PATCH route.
     */
    public static function patch(string $path, callable $handler, array $middleware = [], array $swaggerMeta = [], ?string $template = null): self
    {
        return self::addRoute('PATCH', $path, $handler, $swaggerMeta, $middleware, $template);
    }

    /**
     * Register a DELETE route.
     */
    public static function delete(string $path, callable $handler, array $middleware = [], array $swaggerMeta = [], ?string $template = null): self
    {
        return self::addRoute('DELETE', $path, $handler, $swaggerMeta, $middleware, $template);
    }

    /**
     * Register an explicit HEAD route.
     *
     * By default the framework auto-handles HEAD by falling back to the GET
     * route and stripping the body (RFC 9110 §9.3.2). Use this method only
     * when you need a HEAD handler that does something different from GET —
     * e.g. cheaper existence-check logic, custom validator headers without
     * the cost of building the body.
     *
     * The framework still strips the response body for you on the way out —
     * HEAD MUST NOT return content, even if your handler does, so we
     * enforce that unconditionally rather than relying on developer care.
     */
    public static function head(string $path, callable $handler, array $middleware = [], array $swaggerMeta = [], ?string $template = null): self
    {
        return self::addRoute('HEAD', $path, $handler, $swaggerMeta, $middleware, $template);
    }

    /**
     * Register an explicit OPTIONS route.
     *
     * By default the framework auto-handles OPTIONS by building an Allow
     * header from every method registered for the path and returning 204
     * (RFC 9110 §9.3.7). Use this method to take over that behaviour —
     * e.g. to return a richer OPTIONS payload describing the resource.
     */
    public static function options(string $path, callable $handler, array $middleware = [], array $swaggerMeta = [], ?string $template = null): self
    {
        return self::addRoute('OPTIONS', $path, $handler, $swaggerMeta, $middleware, $template);
    }

    /**
     * Register a route for any HTTP method.
     */
    public static function any(string $path, callable $handler, array $middleware = [], array $swaggerMeta = [], ?string $template = null): self
    {
        $targets = [];
        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            self::addRoute($method, $path, $handler, $swaggerMeta, $middleware, $template);
            $targets[] = [$method, self::$lastRouteIndex];
        }
        // Point lastRoute to the GET one for middleware(), and at every
        // method's slot for the other chained modifiers (noAuth, secure,
        // role, ...) so they reach all five routes, not only GET.
        self::$lastRouteMethod = 'GET';
        self::$lastRouteIndex = $targets[0][1];
        self::$lastRouteTargets = $targets;
        return new self();
    }

    /**
     * Define a route group with a shared prefix and optional middleware.
     *
     * @param string $prefix URL prefix for all routes in the group
     * @param callable $callback Closure that registers routes within the group
     * @param array<callable> $middleware Middleware to apply to all routes in the group
     */
    public static function group(string $prefix, callable $callback, array $middleware = []): void
    {
        $previousPrefix = self::$groupPrefix;
        $previousMiddleware = self::$groupMiddleware;

        self::$groupPrefix = $previousPrefix . rtrim($prefix, '/');
        self::$groupMiddleware = array_merge($previousMiddleware, $middleware);

        $callback();

        self::$groupPrefix = $previousPrefix;
        self::$groupMiddleware = $previousMiddleware;
    }

    /**
     * Register the dev dashboard's own routes.
     *
     * A route added inside the callback skips the auth gate, as the dashboard
     * needs. Only these routes do: a route of the application's own keeps the
     * normal auth rules, whatever its path (/__developer, /__dev/anything).
     *
     * @param callable $callback Closure that registers the dashboard routes
     */
    public static function devAdminRoutes(callable $callback): void
    {
        self::$registeringDevAdmin = true;
        try {
            $callback();
        } finally {
            self::$registeringDevAdmin = false;
        }
    }

    /**
     * Add middleware to the last registered route.
     *
     * @param array<callable> $middleware
     * @return $this
     */
    public function middleware(array $middleware): self
    {
        if (self::$lastRouteMethod !== null && self::$lastRouteIndex !== null) {
            $route = &self::$routes[self::$lastRouteMethod][self::$lastRouteIndex];
            // A ResponseCache listed here replaces the one cache() added, so a
            // cached route runs exactly one, the listed one.
            if (isset($route['cacheSpec']) && self::responseCacheIndex($middleware) !== null) {
                $at = array_search($route['cacheSpec'], $route['middleware'], true);
                if ($at !== false) {
                    array_splice($route['middleware'], (int)$at, 1);
                }
                unset($route['cacheSpec']);
            }
            $route['middleware'] = array_merge($route['middleware'], $middleware);

            // Middleware is purely additive — it never opens up auth as a
            // side effect. Developers explicitly open write routes with
            // ->noAuth() (or Router::any()) and lock GET routes with
            // ->secure(). Pre-3.13.2 this branch silently set
            // noAuth=true whenever middleware was attached, which let
            // POST/PUT/PATCH/DELETE routes serve unauthenticated traffic
            // the moment a logging or CORS middleware landed on them —
            // a security footgun. tina4-book#141 PY-10-02 parity fix.

            // If this was registered via any(), apply to all methods
            if ($this->wasAnyRoute()) {
                foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
                    $idx = $this->findMatchingRoute($method, $route['pattern']);
                    if ($idx !== null) {
                        self::$routes[$method][$idx]['middleware'] = $route['middleware'];
                        if (!isset($route['cacheSpec'])) {
                            unset(self::$routes[$method][$idx]['cacheSpec']);
                        }
                    }
                }
            }
        }
        return $this;
    }

    /**
     * Serve the last registered route (every method of an any() call) through
     * the response cache.
     *
     * The route's own middleware gains a ResponseCache unless it already lists
     * one; a given TTL replaces the listed one's. With no TTL the entry lives
     * for TINA4_CACHE_TTL seconds (default 60). It is the same ResponseCache
     * with the same rules: no-store, RFC 9111 freshness, per-credential
     * entries (ADR-0020), and never a page with a cookie-bound form token
     * (ADR-0119).
     *
     * @param int|null $ttl Seconds an entry lives; null for TINA4_CACHE_TTL
     * @return $this
     */
    public function cache(?int $ttl = null): self
    {
        foreach (self::$lastRouteTargets as [$m, $i]) {
            $route = &self::$routes[$m][$i];
            $route['cache'] = true;
            $spec = $ttl === null ? 'ResponseCache' : 'ResponseCache:' . $ttl;
            $listed = self::responseCacheIndex($route['middleware']);
            if ($listed === null) {
                $route['middleware'][] = $spec;
                $route['cacheSpec'] = $spec;
            } elseif ($ttl !== null) {
                $route['middleware'][$listed] = $spec;
            }
            unset($route);
        }
        return $this;
    }

    /**
     * Take the last registered route (every method of an any() call) off the
     * response cache: the flag is cleared and the ResponseCache that cache()
     * added is removed. A ResponseCache listed with middleware() stays.
     *
     * @return $this
     */
    public function noCache(): self
    {
        foreach (self::$lastRouteTargets as [$m, $i]) {
            $route = &self::$routes[$m][$i];
            $route['cache'] = false;
            if (isset($route['cacheSpec'])) {
                $at = array_search($route['cacheSpec'], $route['middleware'], true);
                if ($at !== false) {
                    array_splice($route['middleware'], (int)$at, 1);
                }
                unset($route['cacheSpec']);
            }
            unset($route);
        }
        return $this;
    }

    /**
     * The position of a ResponseCache in a route's middleware list
     * ("ResponseCache", "ResponseCache:N" or the class name), or null.
     *
     * @param array<int, mixed> $middleware
     * @return int|null
     */
    private static function responseCacheIndex(array $middleware): ?int
    {
        foreach ($middleware as $at => $mw) {
            if (!is_string($mw)) {
                continue;
            }
            $name = ltrim(explode(':', $mw, 2)[0], '\\');
            if ($name === 'ResponseCache' || $name === \Tina4\Middleware\ResponseCache::class) {
                return (int)$at;
            }
        }
        return null;
    }

    /**
     * Attach Swagger/OpenAPI metadata to the last registered route.
     *
     * #59: MERGE into any metadata already attached rather than replacing it, so
     * chained calls — the PHP analog of stacking @summary/@description/@tags
     * decorators — all survive. Each call contributes its keys; a later call may
     * override an earlier same key (last-write-wins) but never drops a sibling
     * key. A single swagger([...]) call with every key is unchanged. Mirrors the
     * Python master, where each decorator annotates the handler in place so no
     * stacked metadata is lost.
     *
     * @param array $meta Swagger metadata (summary, tags, description, example, etc.)
     * @return $this
     */
    public function swagger(array $meta): self
    {
        foreach (self::$lastRouteTargets as [$m, $i]) {
            $existing = self::$routes[$m][$i]['swagger'] ?? [];
            self::$routes[$m][$i]['swagger'] = array_merge($existing, $meta);
        }
        return $this;
    }

    /**
     * Mark the last registered route as secure (requires valid JWT).
     *
     * @return $this
     */
    public function secure(): self
    {
        foreach (self::$lastRouteTargets as [$m, $i]) {
            self::$routes[$m][$i]['secure'] = true;
        }
        return $this;
    }

    /**
     * Opt out of secure-by-default auth on a write route (POST/PUT/PATCH/DELETE).
     *
     * Write routes require a valid Bearer JWT by default. Call noAuth() to
     * mark the route as publicly accessible without a token. A ->role() or
     * ->can() guard on the same route still applies and still needs a token,
     * in either order.
     *
     * @return $this
     */
    public function noAuth(): self
    {
        foreach (self::$lastRouteTargets as [$m, $i]) {
            self::$routes[$m][$i]['noAuth'] = true;
        }
        return $this;
    }

    /**
     * Cap the request body of the last registered route at $bytes, in place
     * of TINA4_MAX_UPLOAD_SIZE.
     *
     * Raise it on an upload route and keep the global cap small; lower it on a
     * JSON endpoint. Zero means the route takes no body. The server applies it
     * from the request head, before a body byte is read and before the auth
     * gate (ADR-0121): a declared Content-Length over it is answered 413
     * unread, a chunked body is counted against it as it arrives. Under
     * php -S, PHP-FPM or Apache the host reads the body first, and its own
     * limit (post_max_size, client_max_body_size, LimitRequestBody) still
     * applies. Chained on any(), it reaches every method any() registered.
     *
     * @param mixed $bytes A whole number of bytes, zero or more
     * @return $this
     * @throws \InvalidArgumentException When $bytes is not an int of zero or more
     *         (a negative number, a float, a numeric string, a bool or null)
     */
    public function maxBodySize(mixed $bytes): self
    {
        $limit = self::validBodyLimit($bytes);
        foreach (self::$lastRouteTargets as [$m, $i]) {
            self::$routes[$m][$i]['maxBodySize'] = $limit;
        }
        return $this;
    }

    /**
     * Read the last registered route's body against a shape before the handler runs (ADR-0124).
     *
     * The body is read after the auth gate and the route's middleware, right
     * before the handler. Bad data is answered with the VALIDATION_FAILED 400
     * envelope, every problem under `errors`, and the handler is not called.
     * Good data is $request->data, an instance of the shape; $request->body
     * still holds what was sent. Swagger shows the shape as the request body.
     *
     * @param string $shape A Shape subclass, e.g. OrderIn::class
     * @return $this
     * @throws \InvalidArgumentException When $shape is not a Shape subclass, or its
     *         declaration names a type or a rule a shape cannot read
     */
    public function accepts(string $shape): self
    {
        Shape::declaration($shape);
        foreach (self::$lastRouteTargets as [$m, $i]) {
            self::$routes[$m][$i]['accepts'] = $shape;
        }
        return $this;
    }

    /**
     * Put the clean data on $request->data, or build the route's 400.
     *
     * A JSON body is decoded again with objects kept as objects, because
     * $request->body decodes {} and [] to the same empty array. A body no
     * parser could read stays text, which the shape refuses as "data must be
     * an object". Any other body is read as the request parsed it.
     *
     * @param string   $shape    The route's Shape subclass
     * @param Request  $request  The request
     * @param Response $response The response the 400 is built on
     * @return Response|null The 400 to send, or null when the data fits
     */
    private static function readShape(string $shape, Request $request, Response $response): ?Response
    {
        $data = $request->body;
        if ($request->rawBody !== '' && str_contains($request->contentType, 'application/json')) {
            try {
                $data = json_decode($request->rawBody, false, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $data = $request->rawBody;
            }
        }
        try {
            $request->data = $shape::read($data);
            return null;
        } catch (ShapeError $e) {
            $envelope = Response::errorResponse('VALIDATION_FAILED', $e->problems[0]['message'], 400);
            $envelope['errors'] = $e->problems;
            return $response->json($envelope, 400);
        }
    }

    /**
     * The body cap of the route a request would reach, or null when that
     * route sets none or no route matches (TINA4_MAX_UPLOAD_SIZE applies).
     *
     * The route is found the way dispatch finds it: the same method, the path
     * as sent with the query string dropped, the same parameter matching, the
     * HEAD-to-GET fallback, and no route at all for a path the trailing-slash
     * redirect answers. The server asks this from the request head, before a
     * body byte is read, so a request is never measured against one route and
     * served by another.
     *
     * @param string $method  The request method
     * @param string $rawPath The request path as sent, without the query string
     * @return int|null The route's maxBodySize in bytes, or null
     */
    public static function bodyLimitFor(string $method, string $rawPath): ?int
    {
        if (self::redirectsTrailingSlash($rawPath)) {
            return null;
        }
        $result = self::match($method, $rawPath);
        return $result === null ? null : ($result['route']['maxBodySize'] ?? null);
    }

    /**
     * The `@maxBodySize <bytes>` docblock annotation, the docblock spelling of
     * ->maxBodySize() beside `@noauth`. Null when the docblock has none.
     *
     * @throws \InvalidArgumentException When the value is not a whole number of
     *         zero or more that fits an int
     */
    private static function docblockBodyLimit(string $doc): ?int
    {
        if (preg_match('/@maxBodySize\b[ \t]*([^\s*]*)/i', $doc, $m) !== 1) {
            return null;
        }
        $bytes = preg_match('/^[0-9]+$/D', $m[1]) === 1
            ? filter_var($m[1], FILTER_VALIDATE_INT)
            : false;
        return self::validBodyLimit($bytes === false ? $m[1] : $bytes);
    }

    /**
     * A body limit as stored on a route: an int of zero or more, or a refusal.
     *
     * @throws \InvalidArgumentException When $bytes is anything else
     */
    private static function validBodyLimit(mixed $bytes): int
    {
        if (!is_int($bytes) || $bytes < 0) {
            throw new \InvalidArgumentException(
                'maxBodySize must be a whole number of bytes >= 0, got ' . get_debug_type($bytes)
                . (is_scalar($bytes) ? ' ' . var_export($bytes, true) : '')
            );
        }
        return $bytes;
    }

    /**
     * Opt a route OUT of CSRF form-token validation.
     *
     * For server-to-server endpoints (webhooks, payment callbacks) that carry no
     * browser session and so have no cross-site-request-forgery surface. ->noAuth()
     * no longer skips CSRF (#265): a public form must be able to be both open to
     * anonymous visitors AND protected against cross-site posts, so a form token is
     * still validated on an anonymous write route. CSRF (origin) and auth (identity)
     * are orthogonal — pair ->noCsrf() with ->noAuth() for a public webhook.
     *
     * @return $this
     */
    public function noCsrf(): self
    {
        foreach (self::$lastRouteTargets as [$m, $i]) {
            self::$routes[$m][$i]['noCsrf'] = true;
        }
        return $this;
    }

    /**
     * RBAC: require ONE of the named roles (OR). Reads the verified JWT `roles`
     * claim. Stack ->role()/->can() for AND. Implies auth. Feature 138 / ADR-0058.
     *
     * @param string ...$names Roles; the caller passes if it holds any one.
     * @return $this
     */
    public function role(string ...$names): self
    {
        if ($names !== []) {
            foreach (self::$lastRouteTargets as [$m, $i]) {
                self::$routes[$m][$i]['roles'][] = $names;
                self::$routes[$m][$i]['secure'] = true;
            }
        }
        return $this;
    }

    /**
     * RBAC: require ONE of the named permissions (OR). Reads the verified JWT
     * `permissions` claim; granted-side wildcards (`posts.*`, `*`) satisfy a
     * concrete requirement. Stack for AND. Implies auth. Feature 138.
     *
     * @param string ...$permissions Permissions; the caller passes if it holds any one.
     * @return $this
     */
    public function can(string ...$permissions): self
    {
        if ($permissions !== []) {
            foreach (self::$lastRouteTargets as [$m, $i]) {
                self::$routes[$m][$i]['perms'][] = $permissions;
                self::$routes[$m][$i]['secure'] = true;
            }
        }
        return $this;
    }

    /**
     * Match a request method and path to a registered route.
     *
     * @return array{route: array, params: array<string, string>}|null
     */
    public static function match(string $method, string $path): ?array
    {
        $method = strtoupper($method);
        $path = self::routingPath($path);

        // RFC 9110 §9.3.2: HEAD is identical to GET except no body. If the
        // app didn't register a dedicated HEAD route, transparently fall
        // back to the GET route. dispatchInner strips the body on the way
        // out so the handler doesn't need to know HEAD even happened.
        if ($method === 'HEAD' && empty(self::$routes['HEAD']) && !empty(self::$routes['GET'])) {
            return self::matchInTable('GET', $path);
        }

        if (!isset(self::$routes[$method])) {
            return null;
        }

        return self::matchInTable($method, $path);
    }

    /**
     * The path a route is matched against: decoded once (matchablePath), with
     * ONE trailing slash dropped and a leading "/" ensured.
     *
     * Only one: "/users/" reaches the /users route, "/users//" reaches none
     * (tina4-python matches the same way). Dropping every trailing slash let
     * "/users///" reach /users while a middleware comparing the path saw a
     * different string.
     *
     * A doubled leading slash is NOT collapsed: "//admin/report" is not
     * "/admin/report", so it reaches no route (tina4-python matches the same
     * way). Collapsing it here, while $request->path keeps both slashes, let a
     * middleware that guards "/admin" by path read "//admin/report" and let it
     * through to the /admin/report route.
     */
    private static function routingPath(string $path): string
    {
        $path = self::matchablePath($path);
        if (str_ends_with($path, '/')) {
            $path = substr($path, 0, -1);
        }
        return str_starts_with($path, '/') ? $path : '/' . $path;
    }

    /**
     * Decode a request path for route matching, leaving %2F and %25 encoded.
     *
     * The transports hand over the path as sent (still percent-encoded). Every
     * escape is decoded so a literal route reads naturally ("/caf%C3%A9"
     * reaches "/café", "/two%20words" reaches "/two words"), EXCEPT two:
     *
     *   - %2F stays encoded, so an encoded slash can never become a segment
     *     separator and split one parameter into two;
     *   - %25 stays encoded, so nothing is decoded twice: a captured
     *     parameter is rawurldecode()d exactly once after matching
     *     (matchInTable), and "%2541" must come out as "%41", not "A".
     *
     * "+" is a literal plus in a path, never a space. A decoded control
     * character (e.g. %0A) stays in the path; the D-anchored route patterns
     * refuse to treat it as the end of the path.
     *
     * Public so that every gate which classifies a request by its path (the
     * /__dev gate, the dev-reload socket) tests the SAME form the router
     * matches: a gate that tested the path as sent let "/__d%65v/api/status"
     * skip it while the router still served /__dev/api/status.
     *
     * @param string $path The request path as sent
     * @return string The path to match route patterns against
     */
    public static function matchablePath(string $path): string
    {
        return (string)preg_replace_callback(
            '/%(?!2[fF]|25)([0-9A-Fa-f]{2})/',
            static fn (array $escape): string => chr((int)hexdec($escape[1])),
            $path
        );
    }

    /**
     * Detect Express-style "function middleware" — a Closure (or other
     * non-class callable) that declares 3+ parameters. The third is the
     * `$next` continuation; the middleware calls `$next($req, $resp)` to
     * descend into the chain, or returns its own Response to
     * short-circuit. Class-string middleware (resolved via class_exists)
     * is dispatched separately via the before_ / after_ method pattern.
     *
     * Two-arg closures keep the legacy "filter" behaviour: run inline,
     * return false/Response to short-circuit. tina4-book#141 PY-10-01.
     */
    private static function isFunctionMiddleware(mixed $mw): bool
    {
        // Class strings → before_ / after_ dispatch, not function-style.
        if (is_string($mw)) {
            return false;
        }
        if (!($mw instanceof \Closure) && !is_callable($mw)) {
            return false;
        }
        try {
            $ref = $mw instanceof \Closure
                ? new \ReflectionFunction($mw)
                : new \ReflectionMethod($mw, '__invoke');
        } catch (\Throwable) {
            return false;
        }
        return $ref->getNumberOfParameters() >= 3;
    }

    /**
     * Resolve a string middleware spec to an Express-style continuation
     * closure, or null if the string is not a known parameterised middleware.
     *
     * Mirrors Python's `_resolve_string_middleware` registry. Accepts:
     *   "ResponseCache"      → ResponseCache with default TTL
     *   "ResponseCache:300"  → ResponseCache with ttl=300
     *
     * The returned closure ($req, $resp, $next) delegates to
     * ResponseCache::handle(), which short-circuits with a cached HIT
     * (skipping $next) or runs the handler via $next and stores the result on
     * a MISS — stamping X-Cache / X-Cache-TTL in both paths. This is the path
     * the dispatcher actually invokes (function-style middleware), so the
     * headers land on both the hit and miss responses the dispatcher returns.
     *
     * Unknown / plain class-name strings return null so the caller's
     * before_* static-method loop handles them unchanged.
     */
    private static function resolveStringMiddleware(string $spec): ?\Closure
    {
        $head = strstr($spec, ':', true);
        $name = $head !== false ? $head : $spec;
        $tail = $head !== false ? substr($spec, strlen($head) + 1) : '';

        // Registry of string-addressable instance middleware (parity with
        // Python). Only ResponseCache participates today; add entries here as
        // other instance middleware gain string specs.
        if ($name !== 'ResponseCache') {
            return null;
        }

        // Memoise one continuation per spec. Python resolves the string once at
        // route-registration time, so a single ResponseCache instance (and its
        // backend) is reused across requests — that is what makes the cache
        // actually hit on the 2nd request. PHP resolves per dispatch, so cache
        // the closure here to get the same single-instance behaviour.
        if (isset(self::$resolvedStringMiddleware[$spec])) {
            return self::$resolvedStringMiddleware[$spec];
        }

        // Parse the first colon-arg as the TTL (e.g. "ResponseCache:300").
        $config = [];
        if ($tail !== '') {
            $firstArg = strstr($tail, ':', true);
            $ttlArg = $firstArg !== false ? $firstArg : $tail;
            if (is_numeric($ttlArg)) {
                $config['ttl'] = (int) $ttlArg;
            }
        }

        $cache = new \Tina4\Middleware\ResponseCache($config);

        // ResponseCache::handle() is a self-contained continuation: lookup +
        // HIT short-circuit + MISS store, stamping X-Cache headers in every
        // path, without mutating the Request.
        $closure = static function (Request $request, Response $response, callable $next) use ($cache): mixed {
            return $cache->handle($request, $response, $next);
        };
        self::$resolvedStringMiddleware[$spec] = $closure;
        return $closure;
    }

    /**
     * Match a path against the route table for a single, already-uppercased
     * method. Extracted so HEAD's auto-fallback can reuse the GET table
     * without duplicating the param-extraction logic.
     */
    private static function matchInTable(string $method, string $path): ?array
    {
        foreach (self::$routes[$method] as $route) {
            if (self::routeMatches($route, $path, $matches)) {
                $params = [];

                // Extract named parameters with type casting
                $types = $route['paramTypes'] ?? [];
                foreach ($route['paramNames'] as $name) {
                    if (isset($matches[$name])) {
                        // Matched on the raw path; decode the value once, here.
                        $value = rawurldecode($matches[$name]);
                        $type = $types[$name] ?? 'string';
                        $params[$name] = match ($type) {
                            'int', 'integer' => (int) $value,
                            'float', 'number' => (float) $value,
                            default => $value,
                        };
                    }
                }

                // Extract catch-all parameter
                if ($route['catchAll'] && $route['catchAllName'] !== null) {
                    if ($route['catchAllName'] === '*' && isset($matches['__wildcard__'])) {
                        $params['*'] = rawurldecode($matches['__wildcard__']);
                    } elseif (isset($matches[$route['catchAllName']])) {
                        $params[$route['catchAllName']] = rawurldecode($matches[$route['catchAllName']]);
                    }
                }

                return [
                    'route' => $route,
                    'params' => $params,
                ];
            }
        }

        return null;
    }

    /**
     * Return the list of HTTP methods registered for a given path, in the
     * order they appear in $ALL_METHODS. Used by dispatchInner to build the
     * `Allow:` header on 405 / OPTIONS responses (RFC 9110 §10.2.1, §9.3.7).
     *
     * If GET is registered for the path, HEAD and OPTIONS are appended
     * implicitly — the framework handles those automatically, so they
     * count as supported even without explicit registration.
     *
     * @return string[] e.g. ['GET', 'POST', 'HEAD', 'OPTIONS']
     */
    /**
     * Whether a route matches the path. A match whose captured parameter, once
     * decoded, has a ".." segment is refused (404), as in Python, Ruby and Node:
     * a parameter never carries a step up the directory tree ("/files/..",
     * "/files/%2e%2e", "/files/a%2F..").
     *
     * @param array<string, mixed>            $route   A compiled route
     * @param array<int|string, string>|null $matches Filled with the captures
     */
    private static function routeMatches(array $route, string $path, ?array &$matches): bool
    {
        return preg_match($route['regex'], $path, $matches) === 1 && !self::capturesParentSegment($matches);
    }

    /** @param array<int|string, string> $matches The preg_match captures */
    private static function capturesParentSegment(array $matches): bool
    {
        foreach (array_slice($matches, 1) as $group) {
            if (is_string($group) && in_array('..', explode('/', rawurldecode($group)), true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The HTTP methods registered for a path, for Allow / 405 responses.
     *
     * PUBLIC because CorsMiddleware needs it to stamp Allow on a preflight
     * (RFC 9110 s9.3.7). The other three frameworks already expose their
     * equivalent (Router.methods_allowed_for_path / methodsAllowedForPath);
     * PHP was the only one keeping it private.
     *
     * @param string $path Request path to look up
     * @return array<int, string> Registered method names, e.g. ['GET','POST']
     */
    public static function methodsAllowedForPath(string $path): array
    {
        $path = self::routingPath($path);
        $methods = [];

        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'] as $m) {
            if (empty(self::$routes[$m])) {
                continue;
            }
            foreach (self::$routes[$m] as $route) {
                if (self::routeMatches($route, $path, $matches)) {
                    $methods[] = $m;
                    break;
                }
            }
        }

        // GET implies HEAD and OPTIONS auto-handling. Always append them
        // (without duplicates) whenever any concrete method exists for
        // the path — every path the router knows about supports OPTIONS,
        // and any path with GET supports HEAD.
        if (!empty($methods)) {
            if (in_array('GET', $methods, true) && !in_array('HEAD', $methods, true)) {
                $methods[] = 'HEAD';
            }
            if (!in_array('OPTIONS', $methods, true)) {
                $methods[] = 'OPTIONS';
            }
        }

        return $methods;
    }

    /**
     * Dispatch a request — match, run middleware, invoke handler.
     */
    public static function dispatch(Request $request, Response $response): Response
    {
        // v3.13.14: stamp the request start so we can log elapsed time below.
        $reqStart = microtime(true);

        // Feature 43: PER-REQUEST correlation id (was process-scoped in the App
        // constructor - useless for correlation under the long-running server,
        // where every request shared one id). Honour a sanitized inbound
        // X-Request-ID so a client/upstream can thread its own id through; an
        // attacker-controlled CR/LF, over-long or illegal-charset value is
        // rejected (never echoed), and an absent one is generated. Thread it into
        // the logger NOW so every log line for this request - including the 500
        // handler and logRequest() below - carries it; it is echoed on the
        // response at the end of dispatch().
        $requestId = Log::sanitizeRequestId($request->header('X-Request-ID'))
            ?? bin2hex(random_bytes(4));
        Log::setRequestId($requestId);
        // One CSP nonce per request (ADR-0088), published on the request-scoped
        // Tina4\Csp holder so the inline HTML body and the security middleware's
        // CSP header name the same value, and exposed on the response object for
        // routes. Cleared in `finally`, exactly like the request id, so an
        // overlapping request never observes a stale nonce.
        $requestNonce = Csp::generateNonce();
        Csp::setCurrentNonce($requestNonce);
        $response->cspNonce = $requestNonce;
        try {
            return self::dispatchBody($request, $response, $requestId, $reqStart);
        } finally {
            // The request pipeline installs the id before its first log and
            // clears it in `finally` after its last (Decision 12 / LOG-Q03),
            // so an overlapping request can never observe a stale id from a
            // request that already finished. The CSP nonce has the same lifetime.
            Log::clearRequestId();
            Csp::clearCurrentNonce();
        }
    }

    private static function dispatchBody(Request $request, Response $response, string $requestId, float $reqStart): Response
    {
        // SYSTEM ROUTES FIRST (ADR-0046): health and readiness are answered
        // before the session load, CORS, rate limiting, every middleware, the
        // auth gate and route matching, so no application code can turn a probe
        // into a 503 or shadow it. Only framework transport touches them: the
        // security headers, the HEAD body strip, the request log and the request
        // id - none of which can change the status.
        $system = Health::answer($request, $response);
        if ($system !== null) {
            $system = self::stripHeadBody($request, self::withSecurityHeaders($request, $system));
            self::logRequest($request, $system, $reqStart);
            $system->header('X-Request-ID', $requestId);
            return $system;
        }

        // Request-scoped DB query cache (default-on). Tina4 PHP runs a
        // LONG-RUNNING built-in server, so in-memory cache state persists
        // across requests. Clear the request-scoped layer on every live
        // connection at the START of each request so cached rows never leak
        // across requests (zero cross-request staleness). Persistent-mode
        // connections (TINA4_DB_CACHE=true) are left untouched. Every server
        // path — built-in Server, Swoole, RoadRunner, PHP-FPM — funnels
        // through dispatch(), so this is the universal request entry point.
        \Tina4\Database\CachedDatabase::resetRequestCaches();

        // Start PHP's native session so $_SESSION writes persist across
        // requests on every SAPI — Apache + PHP-FPM, FastCGI, CGI,
        // command-line — not just on the built-in dev server.
        //
        // Why this matters: PHP's default `session.auto_start = Off`
        // means $_SESSION is a transient empty array unless something
        // calls `session_start()`. The `php -S` built-in server
        // behaves as if auto_start were On for convenience, which
        // masks the bug in local development — code that reads or
        // writes $_SESSION works fine locally, then silently loses
        // every value when deployed to shared hosting.
        //
        // Tina4's own $request->session API (backed by the
        // tina4_session cookie + data/sessions/*.json files) is
        // untouched by this call; both coexist. We just make sure
        // native sessions are wired so existing app code that uses
        // $_SESSION directly — login flows, booking flows,
        // third-party integrations — keeps working.
        //
        // Storage: configurable via TINA4_PHP_SESSION_PATH (default:
        // data/sessions-php/ under the project root so shared-hosting
        // /tmp quotas don't surprise us). Cookie name via
        // TINA4_PHP_SESSION_NAME (default: PHPSESSID, PHP's default).
        //
        // Fixes tina4stack/tina4-php#112.
        self::startNativeSession($request);

        // Auto-start Tina4's own session — read session ID from cookie,
        // lazy-create on first use. This is independent of $_SESSION
        // above; both share nothing but coexist without conflict.
        //
        // Read the incoming cookie by the SAME configured name the write side
        // emits (TINA4_SESSION_NAME, default tina4_session) via
        // Session::cookieName() — the one shared resolver. Reading a hardcoded
        // "tina4_session" here while the write side honoured the env name meant a
        // renamed cookie was written but never read back, so the session silently
        // never resumed. $_COOKIE is keyed on the exact cookie name, so this is an
        // exact-name match (a renamed "tina4_session_foo" can never collide).
        //
        // $request->cookies FIRST (feature 131, TC-DEC-01 parity fix):
        // $_COOKIE is a raw PHP superglobal that only a real HTTP SAPI
        // (Apache/FPM/`php -S`) ever populates by parsing the actual `Cookie:`
        // header itself receives — a caller that builds $request by hand
        // (TestClient, over a CLI process with no such SAPI) can set
        // $request->cookies (Request::create() parses it from the SAME `Cookie`
        // header it was given) but can never make $_COOKIE agree. Reading
        // $_COOKIE alone meant a session-token login-then-authenticated-request
        // flow was structurally unreachable through TestClient: a login route
        // could set request->session, but the follow-up request replaying that
        // cookie could never resume it. For a real SAPI request the two sources
        // already agree (both parse the identical incoming header), so this is
        // additive there; $_COOKIE stays as the fallback ONLY for a caller that
        // never threads a Cookie header onto $request at all. A request that
        // carries a Cookie header is the whole truth about its cookies: in a
        // long-lived process $_COOKIE may describe a different request.
        $sessionCookieName = Session::cookieName();
        $sessionCookie = $request->cookies[$sessionCookieName]
            ?? (isset($request->headers['cookie']) ? null : ($_COOKIE[$sessionCookieName] ?? null));
        // LOG LOUD, THEN DEGRADE (ADR-0021). Session's own read/write policy
        // already logs and degrades, but CONSTRUCTION sits outside it: a
        // refused TINA4_SESSION_BACKEND throws from the constructor, and a
        // handler that cannot be built throws from start(). Both were unguarded
        // here, so an unusable session backend returned a 500 for EVERY request
        // instead of serving the page without a session.
        //
        // An EMPTY session never reaches this catch. start() returns an empty
        // session for an id the store has never heard of, which is an ordinary
        // outcome and not an error - logging that would put a line in the log
        // for every new visitor and bury the real outage.
        $session = null;
        try {
            $session = new Session();
            $session->start($sessionCookie);
        } catch (\Throwable $sessionError) {
            // Log::error, the same sink Session's own backend-failure policy
            // writes to, so an outage reads as one story rather than two.
            Log::error(
                'Session unavailable for this request ('
                . get_class($sessionError) . '): ' . $sessionError->getMessage()
            );
            if (DotEnv::isTruthy(DotEnv::getEnv('TINA4_SESSION_STRICT', 'false'))) {
                throw $sessionError;
            }
            $session = null;
        }
        $request->session = $session;

        $result = self::dispatchWithFormTokenSession($request, $response, $session);

        self::finishNativeSession($result);

        // No session means nothing to persist and no cookie to emit. The
        // request still serves - that is the degrade half of the policy.
        if ($session !== null) {
            self::saveSessionAndSetCookie($session, $sessionCookie, $sessionCookieName, $result, $request);
        }

        // Compression + ETag + conditional-GET (feature 40, CE-DEC-01/02) — the
        // ONE header-builder step every response funnels through, matching
        // Python's build_headers() + app() dispatch. Runs BEFORE stripHeadBody
        // so a HEAD response's preserved Content-Length reflects the (possibly
        // compressed) body the equivalent GET would have sent.
        $result = self::applyConditionalGet(
            $request,
            self::compressAndTag($request, $result)
        );

        $result = self::stripHeadBody($request, $result);

        // The global limiter's X-RateLimit-* fields go on LAST (ADR-0049): they
        // are framework-owned while it is on, so whatever a route or middleware
        // set under those names is replaced with this request's decision.
        Middleware\RateLimit::finalHeaders($request, $result);

        self::logRequest($request, $result, $reqStart);

        // Echo the correlation id on the response (the SAME id as the log lines
        // and the error page), whatever outcome dispatchInner produced - 200,
        // 404 or 500 - so a client or downstream service can reference it.
        $result->header('X-Request-ID', $requestId);

        return $result;
    }


    /**
     * Whether to emit a per-request log line (v3.13.14).
     *
     * TINA4_LOG_REQUESTS is the explicit control (true/false). When unset,
     * request logging follows dev mode: on under TINA4_DEBUG, off in
     * production. Same contract across all four frameworks.
     */
    private static function requestLoggingEnabled(): bool
    {
        $val = DotEnv::getEnv('TINA4_LOG_REQUESTS');
        if ($val !== null && $val !== '') {
            return DotEnv::isTruthy($val);
        }
        return DotEnv::isTruthy(DotEnv::getEnv('TINA4_DEBUG', 'false'));
    }

    /**
     * Inner dispatch — handles route matching, middleware, and handler invocation.
     */
    /**
     * Invoke the route handler, wrapped in any function-style middleware.
     *
     * The call is built as a closure so continuation middleware can wrap it
     * Express-style: each entry in $functionMiddlewares receives a $next that
     * descends to the next layer, or it returns early to short-circuit. First
     * declared is the OUTERMOST layer.
     *
     * A throwing handler is caught here: the trace goes to Log::error and to
     * any listener, the dev overlay renders it, and production gets the
     * generic page plus a request id. SECURITY (CWE-209): the production body
     * must NOT carry the stack trace.
     *
     * @param Request  $request             Rebound when middleware returns a new pair
     * @param Response $response            Rebound when middleware returns a new pair
     * @param array    $route               The matched route
     * @param array    $functionMiddlewares Continuation-style middleware, outermost first
     * @param Response $snapshot            The response as it was before the handler ran
     * @return mixed The handler's result, or a Response when it short-circuited or threw
     */
    private static function invokeRouteHandler(
        Request &$request,
        Response &$response,
        array $route,
        array $functionMiddlewares,
        Response $snapshot
    ): mixed {
        // Build the route handler invocation as a closure so function-style
        // middleware can wrap it Express-style. Each middleware in
        // $functionMiddlewares is given a $next continuation that either
        // invokes the next layer or — at the innermost layer — runs the
        // actual route callback. Iteration is reversed so the first
        // declared middleware ends up as the outermost wrapper.
        $invokeRouteHandler = function (Request $request, Response $response) use ($route): mixed {
            // tina4: ADR-0124 - a route with a shape reads its body here, after
            // the auth gate and every middleware, so bad data never reaches the
            // handler. A route without one carries no 'accepts' key and takes no
            // new step at all.
            if (isset($route['accepts'])) {
                $refused = self::readShape($route['accepts'], $request, $response);
                if ($refused !== null) {
                    return $refused;
                }
            }
            $args = self::bindHandlerArgs($request, $response, $route['callback']);

            return count($args) === 0
                ? ($route['callback'])()
                : ($route['callback'])(...$args);
        };

        $handlerChain = $invokeRouteHandler;
        foreach (array_reverse($functionMiddlewares) as $mw) {
            $next = $handlerChain;
            $handlerChain = static function (Request $req, Response $resp) use ($mw, $next): mixed {
                return $mw($req, $resp, $next);
            };
        }

        try {
            return $handlerChain($request, $response);
        } catch (ResponseSerializationError $e) {
            // A value JSON cannot represent commits nothing the handler set:
            // the 500 is built from the response as it was before the handler.
            return self::handlerFailure($e, $request, clone $snapshot);
        } catch (\Throwable $e) {
            return self::handlerFailure($e, $request, $response);
        }
    }

    /**
     * Log a handler failure, tell the listeners, and build the 500: the dev
     * overlay in debug mode, else the production page with no detail
     * (CWE-209). The trace stays in the log.
     *
     * @param \Throwable $e        What the handler (or its return value) raised
     * @param Request    $request  The request
     * @param Response   $response The response the 500 is built on
     * @return Response The 500
     */
    private static function handlerFailure(\Throwable $e, Request $request, Response $response): Response
    {
        // v3.13.7: Surface route failures to observability (CloudWatch,
        // Sentry, etc.) BEFORE rendering the 500. Listeners get the
        // canonical {exception, request} pair — same shape as Python /
        // Ruby / Node. Listener throws are swallowed + warning-logged
        // so a broken listener can't break the 500 page.
        Log::error(sprintf(
            'Route error: %s: %s',
            $e::class,
            $e->getMessage()
        ), [
            'method' => $request->method ?? null,
            'path'   => $request->path ?? null,
        ]);
        try {
            Events::emit('tina4.request.error', [
                'exception' => $e,
                'request'   => $request,
            ]);
        } catch (\Throwable $listenerErr) {
            try {
                Log::warning(sprintf(
                    'Listener for tina4.request.error raised: %s: %s',
                    $listenerErr::class,
                    $listenerErr->getMessage()
                ));
            } catch (\Throwable) {
                // Log failures must never block the 500 render.
            }
        }

        if (ErrorOverlay::isDebugMode()) {
            // OVERLAY-DEC-03: guard the dev-overlay render. This call site sits
            // INSIDE the catch, so if the overlay itself throws (a malformed
            // frame, an unrenderable request value) it would double-fault out of
            // dispatch. Wrap it and fall back to the same safe production page, so
            // a broken overlay still yields a bounded 500 — never a crash.
            try {
                $overlayHtml = ErrorOverlay::renderErrorOverlay($e, [
                    'REQUEST_METHOD' => $request->method,
                    'REQUEST_URI' => $request->path,
                    'CONTENT_TYPE' => $request->contentType ?? '',
                    'REMOTE_ADDR' => $request->ip ?? '',
                    'QUERY_STRING' => $request->query ?? '',
                    'headers' => $request->headers ?? [],
                    'params' => $request->params ?? [],
                    'body' => is_array($request->body) ? $request->body : [],
                    // The overlay renders its own copy of the dev toolbar, so
                    // tell it what injectDevToolbar() decides for this peer (#279) —
                    // keyed on the raw socket peer, not the overlay's REMOTE_ADDR.
                    'dev_toolbar_allowed' => DevAdmin::toolbarAllowed($request),
                ]);
                return $response->html($overlayHtml, 500);
            } catch (\Throwable $overlayErr) {
                try {
                    Log::warning(sprintf(
                        'Error overlay render failed, serving the safe page: %s: %s',
                        $overlayErr::class,
                        $overlayErr->getMessage()
                    ));
                } catch (\Throwable) {
                    // Log failures must never block the 500 render.
                }
                // fall through to the safe production page below
            }
        }
        // v3.13.7 SECURITY (CWE-209): production response body must
        // NOT contain the stack trace. The trace stays in Log::error
        // above and in any listener consumers. Clients only see the
        // generic page + request_id (request_id itself is resolved
        // centrally by renderError() from Log::getRequestId()).
        $errorResp = self::renderError($response, 500, 'Server Error', $request, [
            'error_message' => '',
        ]);
        return self::injectDevToolbar($request, $errorResp, 'error');
    }


    /**
     * TINA4_TRAILING_SLASH_REDIRECT: 301 `/foo/` to `/foo`, keeping the query.
     *
     * The bare `/` is skipped so the homepage still works. Dropping the query
     * on the redirect would silently lose the user's filters, which is why it
     * is rebuilt onto the target.
     *
     * @param Request  $request  The incoming request
     * @param Response $response Used to build the redirect
     * @return Response|null The 301, or null when the feature is off or N/A
     */
    private static function trailingSlashRedirect(Request $request, Response $response): ?Response
    {
        // TINA4_TRAILING_SLASH_REDIRECT — when truthy, any path with a trailing
        // slash (other than the bare "/") redirects 301 to the slash-stripped
        // form. Lets operators normalize URLs without per-route boilerplate.
        if (self::redirectsTrailingSlash($request->rawPath)) {
            // Collapse any leading run of "/" or "\" so the target stays a
            // same-origin absolute path. Without this, "//evil.com/" normalises
            // to "//evil.com", which a browser treats as the protocol-relative
            // absolute URL of another host — a trailing-slash convenience must
            // never double as an open redirect (security F3).
            $target = '/' . ltrim(rtrim($request->rawPath, '/'), "/\\");
            // Preserve query string when present
            if (!empty($request->query)) {
                $target .= '?' . http_build_query($request->query);
            }
            return $response->redirect($target, 301);
        }

        return null;
    }

    /** Whether TINA4_TRAILING_SLASH_REDIRECT answers this path with a 301 before any route. */
    private static function redirectsTrailingSlash(string $rawPath): bool
    {
        return $rawPath !== '/'
            && str_ends_with($rawPath, '/')
            && DotEnv::isTruthy(DotEnv::getEnv('TINA4_TRAILING_SLASH_REDIRECT', 'false'));
    }

    /**
     * Run the after-hooks and the two injectors, in that order.
     *
     * The dev toolbar goes first and the feedback widget second, so the
     * widget's <script> sits next to the toolbar's marker tags. Both target the
     * LAST </body> independently and are idempotent, so the order is about
     * placement rather than correctness. Both are no-ops when their feature
     * flags are unset.
     *
     * $afterMiddleware is the global set followed by the classes attached to
     * the matched route, so the after pass mirrors the order the before pass
     * ran in. Every dispatch that MATCHED a route ends here - including one a
     * middleware short-circuited - which is what makes the after pass reliable
     * enough to audit or add headers from. An unmatched path (404) has no
     * route and no after pass.
     *
     * @param Request    $request         Rebound by the after-hooks
     * @param Response   $finalResponse   The response to finish
     * @param array      $afterMiddleware Classes whose after* hooks are owed
     * @param array|null $result          The match result, for the toolbar's pattern label
     * @return Response The finished response
     */
    private static function finaliseResponse(
        Request $request,
        Response $finalResponse,
        array $afterMiddleware,
        ?array $result
    ): Response {
        if (!empty($afterMiddleware)) {
            [$request, $finalResponse] = Middleware::runAfter(
                $afterMiddleware, $request, $finalResponse, self::renderForbidden(...)
            );
        }

        $matchedPattern = $result !== null ? ($result['route']['pattern'] ?? '') : 'none';
        $finalResponse = self::injectDevToolbar($request, $finalResponse, $matchedPattern);

        return self::injectFeedbackWidget($request, $finalResponse);
    }

    /**
     * Run ONE already-normalised, non-continuation middleware.
     *
     * By the time this is called the caller has resolved any string spec and
     * peeled off the function-style set, so `$mw` is either a class name or a
     * plain callable.
     *
     *   - a resolvable class name runs its `before*` hooks;
     *   - a callable is invoked directly;
     *   - anything else (a misspelt or unloaded name, a non-callable value)
     *     fails CLOSED: it is logged as an error and answered with a 500, and
     *     the handler it was guarding never runs.
     *
     * @param Request  $request         Rebound when a middleware returns a new pair
     * @param Response $response        Rebound when a middleware returns a new pair
     * @param mixed    $mw              A class-name string or a callable
     * @param array    $classMiddleware Collects each resolved class, for the after pass
     * @return Response|null A response to send immediately, or null to continue
     */
    private static function runOneRouteMiddleware(
        Request &$request,
        Response &$response,
        mixed $mw,
        array &$classMiddleware
    ): ?Response {
        if (is_string($mw)) {
            $className = self::resolveMiddlewareClass($mw);
            if ($className !== null) {
                // Recorded BEFORE the hooks run: a class whose before* hook
                // short-circuits still owes its after* hooks (the after pass
                // runs on a 4xx, which is exactly when audit/header hooks
                // matter most).
                $classMiddleware[] = $className;
                // Returns null on success, which means "carry on" - the same
                // as the `continue` this replaced.
                return self::runClassMiddlewareHooks($request, $response, $className);
            }
            if (!is_callable($mw)) {
                return Middleware::missing500($response, $mw, $request);
            }
        } elseif (!is_callable($mw)) {
            return Middleware::missing500($response, get_debug_type($mw), $request);
        }

        $mwResult = self::runCallableMiddleware($request, $response, $mw, $short);
        if ($short !== null) {
            return $short;
        }

        return self::middlewareResultToResponse($mwResult, $request, $response);
    }

    /**
     * Invoke a callable middleware and unwrap the outcome.
     *
     * Thin wrapper over {@see invokeCallableMiddleware()} so both call sites
     * read the same two lines instead of repeating the unwrap. `$short` is set
     * when the invocation itself failed and a 500 must be sent.
     *
     * @param Request       $request  Passed to the middleware
     * @param Response      $response Passed to the middleware
     * @param callable      $mw       The middleware to invoke
     * @param Response|null $short    Set to a 500 when the invocation threw
     * @return mixed The middleware's own return value, or null when it threw
     */
    private static function runCallableMiddleware(
        Request &$request,
        Response &$response,
        callable $mw,
        ?Response &$short
    ): mixed {
        $outcome = self::invokeCallableMiddleware($request, $response, $mw);
        if ($outcome instanceof Response) {
            $short = $outcome;
            return null;
        }
        $short = null;
        return $outcome[0];
    }

    /**
     * Interpret what a callable middleware returned.
     *
     * A callable is the two-argument FILTER form, not a class hook, so it keeps
     * its own table ({@see Middleware::applyFilterResult()}): `true` still
     * continues, as filters have always been written.
     *
     * @param mixed    $mwResult What the middleware returned
     * @param Request  $request  Rebound when the middleware returns a new pair
     * @param Response $response Rebound when the middleware returns a new pair
     * @return Response|null A response to send immediately, or null to continue
     */
    private static function middlewareResultToResponse(
        mixed $mwResult,
        Request &$request,
        Response &$response
    ): ?Response {
        return Middleware::applyFilterResult(
            $mwResult,
            $request,
            $response,
            self::renderForbidden(...)
        );
    }

    /**
     * Run one global-middleware pass.
     *
     * The pre-match and post-match passes had identical bodies; this is that
     * body, once. The pass short-circuits when a hook ENDED it - it returned a
     * Response (at any status, which is how a redirect gets out) or `false` -
     * or when it leaves a non-default status: an error (4xx/5xx) or a CORS
     * preflight (204).
     *
     * $request and $response are BY REFERENCE because runBefore returns a
     * replaced pair, and the caller must see the replacement.
     *
     * @param array<int, class-string> $middleware The pass to run
     * @param Request                  $request    Rebound from the pass's result
     * @param Response                 $response   Rebound from the pass's result
     * @return Response|null A response to send immediately, or null to continue
     */
    private static function runGlobalMiddlewarePass(
        array $middleware,
        Request &$request,
        Response &$response
    ): ?Response {
        if (empty($middleware)) {
            return null;
        }

        [$request, $response, $shortCircuit] = Middleware::runBefore(
            $middleware, $request, $response, self::renderForbidden(...)
        );
        if ($shortCircuit !== null) {
            return $shortCircuit;
        }

        // A 204 is the CORS preflight answer: complete, and not an error, so
        // the status check still has one job the short-circuit signal does not
        // cover - a hook that sets 204 and returns the pair.
        return $response->getStatusCode() === 204 ? $response : null;
    }

    /**
     * Turn a handler's return value into a Response by automatic selection (ADR-0050).
     *
     * A Response is used unchanged. Nothing returned sends the response as
     * the handler left it, or 204 when the handler never touched it. Any
     * other value is represented by its type (Response::__invoke()): a string
     * is text, never sniffed as HTML.
     *
     * @param mixed    $handlerResult Whatever the handler returned
     * @param Response $response      The response being built
     * @param bool     $untouched     Whether the handler left the response exactly as it got it
     * @return Response The response to send
     * @throws ResponseSerializationError When the value cannot be represented
     */
    private static function handlerResultToResponse(mixed $handlerResult, Response $response, bool $untouched): Response
    {
        if ($handlerResult instanceof Response) {
            return $handlerResult;
        }
        if ($handlerResult === null) {
            return $untouched ? $response->status(204) : $response;
        }
        return $response($handlerResult);
    }

    /**
     * Start PHP's native session so $_SESSION writes persist on every SAPI.
     *
     * PHP's default `session.auto_start = Off` means $_SESSION is a transient
     * empty array unless something calls session_start(). The `php -S` built-in
     * server behaves as if auto_start were On, which MASKS the bug in local
     * development: code that reads or writes $_SESSION works fine locally, then
     * silently loses every value on shared hosting.
     *
     * Tina4's own $request->session API (the tina4_session cookie +
     * data/sessions/*.json) is untouched by this; both coexist. This only wires
     * native sessions so existing app code using $_SESSION directly - login
     * flows, booking flows, third-party integrations - keeps working.
     *
     * Storage is configurable via TINA4_PHP_SESSION_PATH (default
     * data/sessions-php/ under the project root, so shared-hosting /tmp quotas
     * do not surprise us) and TINA4_PHP_SESSION_NAME (default PHPSESSID).
     *
     * Fixes tina4stack/tina4-php#112.
     */
    private static function startNativeSession(?Request $request = null): void
    {
        // A dispatch inside a dispatch (TestClient from a handler, an internal
        // sub-request) shares the outer request's native session: it neither
        // starts one nor settles one, or it would consume the outer request's
        // bookkeeping and destroy a session the outer request is about to fill.
        if (!self::isCliWorker() && self::$routerNativeSessionActive) {
            self::$nativeSessionDepth++;
            return;
        }

        if (self::isCliWorker()) {
            self::resetCliWorkerNativeSession();
        }

        self::$routerNativeSessionKept = false;
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            self::configureNativeSessionStorage();
            self::hardenNativeSessionCookie($request);
            if (self::isCliWorker() && $request !== null) {
                self::startCliWorkerNativeSession($request);
            } elseif (!isset($_COOKIE[session_name()])) {
                self::startDeferredNativeSession();
            } else {
                // use_strict_mode whatever the host's ini says (PHP's own
                // default is 0): a PHPSESSID the store never issued is replaced
                // with a fresh id, never adopted, the same as the CLI-worker
                // branch below.
                @session_start(['use_strict_mode' => 1]);
            }
            self::$routerNativeSessionActive = session_status() === PHP_SESSION_ACTIVE;
        }
    }

    /**
     * A long-running process (the CLI SAPI: tina4's own server, Swoole,
     * RoadRunner) serves many users from one PHP process, and $_SESSION is
     * a process global. The native session this router opened for an
     * earlier request is closed and $_SESSION is emptied before this
     * request starts its own, so one user's session can never be read by
     * the next (ADR-0079 s5). A session the host application started
     * itself before dispatch is left alone.
     */
    private static function resetCliWorkerNativeSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE && self::$routerNativeSessionActive) {
            session_write_close();
        }
        if (session_status() !== PHP_SESSION_ACTIVE) {
            $_SESSION = [];
        }
        self::$routerNativeSessionActive = false;
        self::$routerNativeSessionIncomingId = null;
        self::$routerNativeSessionAdopted = false;
    }

    /**
     * Harden the native session cookie BEFORE session_start() sends it, and
     * before the router sends it on its own: PHP's ini defaults are bare.
     */
    private static function hardenNativeSessionCookie(?Request $request = null): void
    {
        // Harden the cookie BEFORE session_start() emits it. PHP's ini
        // defaults (session.cookie_httponly=0, cookie_samesite="",
        // cookie_secure=0) ship a bare `PHPSESSID=...; path=/` that is
        // readable by any XSS and sent on cross-site requests — and $_SESSION
        // is exactly where an app keeps auth state. Mirror the attributes the
        // tina4_session cookie already sets below; lifetime/path/domain are
        // carried over from ini so the cookie's scope is unchanged.
        $sameSite = getenv('TINA4_SESSION_SAMESITE') ?: 'Lax';
        // Secure when: explicitly asked for, forced by SameSite=None (browsers
        // reject None without Secure), or the client is really on https.
        $nativeSecure = DotEnv::isTruthy(DotEnv::getEnv('TINA4_SESSION_SECURE', 'false'))
            || strcasecmp($sameSite, 'None') === 0
            || self::clientIsOnHttps($request);
        $cookieParams = session_get_cookie_params();
        session_set_cookie_params([
            'lifetime' => $cookieParams['lifetime'],
            'path' => $cookieParams['path'],
            'domain' => $cookieParams['domain'],
            'secure' => $nativeSecure,
            'httponly' => true,
            'samesite' => $sameSite,
        ]);
    }

    /**
     * Start the native session for a CLI worker: bind it to THIS request's own
     * cookie (no SAPI parses it into $_COOKIE) and remember what the client sent.
     */
    private static function startCliWorkerNativeSession(Request $request): void
    {
        // No SAPI parses this request's cookie into $_COOKIE and none
        // will send header() output, so bind the session to THIS
        // request's own cookie and emit the cookie on the Response
        // (finishNativeSession) ourselves.
        // use_strict_mode: an id the store has never issued is replaced
        // with a fresh one, never adopted (no session fixation).
        $incoming = $request->cookies[session_name()] ?? null;
        $incoming = is_string($incoming) && preg_match('/^[A-Za-z0-9,-]{22,256}$/', $incoming) === 1
            ? $incoming : null;
        session_id($incoming ?? session_create_id());
        @session_start(['use_strict_mode' => 1]);
        // Remember the id the client actually sent (null when none, or
        // when its cookie was malformed / rejected by strict mode). The
        // cookie is re-emitted at finish whenever session_id() ends up
        // different from this - which is a brand-new session AND a
        // mid-request session_regenerate_id() (the login fixation
        // defence). A start-time "is new" flag missed the regenerate
        // case: the id changed after it was computed, so no Set-Cookie
        // went out and the client kept the stale id (#253).
        self::$routerNativeSessionIncomingId = $incoming;
        // Whether the session in use is one the client already held
        // (strict mode kept its id), as opposed to one minted now.
        self::$routerNativeSessionAdopted = $incoming !== null && session_id() === $incoming;
    }

    /**
     * Start a native session for a request that arrived without one, and send
     * no cookie for it yet. The cookie is sent, and the session kept, only when
     * the request used it: settleDeferredNativeSession() decides, at the end of
     * the request or when headers are about to go out, whichever comes first. A
     * request that touches nothing ($_SESSION untouched: static files, 404s,
     * /health) leaves no file and no PHPSESSID behind.
     *
     * session.use_cookies stays off for the rest of the request on purpose: the
     * cookie is ours to send, once, for whatever session_id() ends up being, so
     * a handler's own session_regenerate_id() or session_start() cannot send a
     * second, different one.
     */
    private static function startDeferredNativeSession(): void
    {
        @session_start(['use_cookies' => 0, 'use_strict_mode' => 1]);
        self::$routerNativeSessionDeferredCookie = true;
        self::$routerNativeSessionSettled = false;
        // A handler that exits, or sends output, never returns to the router,
        // so the end-of-request step would not run. Two moments still can: the
        // first output (headers about to be sent: the last chance for a cookie)
        // and shutdown, while the session is still open (with no output PHP
        // closes the session before it sends headers, so by then session_id()
        // is already gone).
        header_register_callback([self::class, 'settleDeferredNativeSession']);
        register_shutdown_function([self::class, 'settleDeferredNativeSession']);
    }

    /**
     * Decide, once, what becomes of a native session started without a cookie.
     * Public only so header_register_callback() can reach it; not an API.
     *
     * Keeps it, and sends its cookie, when the request put something in
     * $_SESSION or asked for it to be kept (keepNativeSession()). Otherwise the
     * session was never used and is removed. The decision reads the session's
     * final state (session_id(), $_SESSION), not whether it is still open, so a
     * handler that called session_write_close() is kept like any other.
     *
     * @internal
     */
    public static function settleDeferredNativeSession(): void
    {
        if (!self::$routerNativeSessionDeferredCookie || self::$routerNativeSessionSettled) {
            return;
        }
        self::$routerNativeSessionSettled = true;
        $used = !empty($_SESSION) || self::$routerNativeSessionKept;
        if (session_status() === PHP_SESSION_ACTIVE && !$used) {
            session_destroy();
            return;
        }
        if ($used && session_id() !== '' && !headers_sent()) {
            self::sendNativeSessionCookie();
        }
    }

    /** Nested dispatch depth under a real SAPI: only the outermost one starts and settles the native session. */
    private static int $nativeSessionDepth = 0;

    /** True once settleDeferredNativeSession() has decided for the request in flight. */
    private static bool $routerNativeSessionSettled = false;

    /** True when something this request did depends on the native session id (see keepNativeSession()). */
    private static bool $routerNativeSessionKept = false;

    /**
     * Keep the native session the router started for this request, and send its
     * cookie, even if $_SESSION ends the request empty. For framework code that
     * hands session_id() out, so that id has to mean something on the next
     * request: a form token bound to it (Frond's form_token()).
     */
    public static function keepNativeSession(): void
    {
        self::$routerNativeSessionKept = true;
    }

    /** True when the CLI-worker native session in flight is the one the client sent. */
    private static bool $routerNativeSessionAdopted = false;

    /** True when the router started the native session without a cookie (see startNativeSession()). */
    private static bool $routerNativeSessionDeferredCookie = false;

    /** True when the router opened the native session for the request in flight. */
    private static bool $routerNativeSessionActive = false;

    /**
     * The validated native session id the client sent on this request, or null
     * when none arrived (or the cookie was malformed / rejected by strict mode).
     * finishNativeSession() re-emits the cookie whenever the session id at the
     * end of the request differs from this - covering both a session created
     * for this request AND a mid-request session_regenerate_id() (#253).
     */
    private static ?string $routerNativeSessionIncomingId = null;

    /** One PHP process serves many requests: tina4's server, Swoole, RoadRunner, CLI. */
    /**
     * End the request's native session in a long-running process.
     *
     * Emits the native session cookie on the Response whenever the current
     * session id differs from the one the client sent (no SAPI will send one) -
     * a session created for this request, or one whose id changed mid-request
     * via session_regenerate_id() (#253) - then writes and closes the session
     * so its data persists and its file lock is released. $_SESSION is left
     * readable for code that runs after dispatch; the next dispatch empties it
     * before starting the next request's session.
     */
    private static function finishNativeSession(Response $result): void
    {
        if (!self::isCliWorker()) {
            if (self::$nativeSessionDepth > 0) {
                self::$nativeSessionDepth--;
                return;
            }
            self::settleDeferredNativeSession();
            self::$routerNativeSessionKept = false;
            return;
        }
        $kept = self::$routerNativeSessionKept;
        self::$routerNativeSessionKept = false;
        if (!self::$routerNativeSessionActive) {
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            // A session minted for this request that it left empty has nothing
            // to keep: removed, and no cookie sent for it.
            if (!self::$routerNativeSessionAdopted && empty($_SESSION) && !$kept) {
                session_destroy();
                self::$routerNativeSessionActive = false;
                self::$routerNativeSessionIncomingId = null;
                return;
            }
            if (session_id() !== (self::$routerNativeSessionIncomingId ?? '')) {
                self::emitNativeSessionCookie($result);
            }
            session_write_close();
        }
        self::$routerNativeSessionActive = false;
        self::$routerNativeSessionIncomingId = null;
    }

    /**
     * Put the native session cookie for the current session_id() on the Response.
     * Only a CLI worker uses this: it has no SAPI to send headers, so the cookie
     * travels on the Response that is returned. Under a real SAPI (Apache, FPM,
     * php -S) sendNativeSessionCookie() sends it instead.
     */
    private static function emitNativeSessionCookie(Response $result): void
    {
        $result->cookie(session_name(), session_id(), self::nativeSessionCookieOptions());
    }

    /** Send the native session cookie for the current session_id() with PHP's own setcookie(). */
    private static function sendNativeSessionCookie(): void
    {
        setcookie(session_name(), session_id(), self::nativeSessionCookieOptions());
    }

    /** @return array<string, mixed> The attributes the native session cookie carries, from the ini the router configured. */
    private static function nativeSessionCookieOptions(): array
    {
        $params = session_get_cookie_params();
        $options = [
            'path' => $params['path'] ?: '/',
            'secure' => (bool)$params['secure'],
            'httponly' => true,
            'samesite' => $params['samesite'] ?: 'Lax',
        ];
        if (!empty($params['domain'])) {
            $options['domain'] = $params['domain'];
        }
        if ((int)$params['lifetime'] > 0) {
            $options['expires'] = time() + (int)$params['lifetime'];
        }
        return $options;
    }

    /**
     * Point PHP's native session at a writable, predictable directory.
     *
     * Defaults to `data/sessions-php/` under the project root rather than
     * /tmp, so a shared-hosting /tmp quota does not surprise anyone. Override
     * with TINA4_PHP_SESSION_PATH; the cookie name with
     * TINA4_PHP_SESSION_NAME (default PHPSESSID, PHP's own).
     *
     * The directory is created if missing and only used when it is actually
     * writable - otherwise PHP's default is left alone rather than pointing
     * sessions at a path that silently fails to persist.
     *
     * NOTE the $basePath resolution is INSIDE this method. A first attempt at
     * this split left it in the caller, so $basePath was undefined here and
     * the save path became a bare "/data/sessions-php" - unwritable, so
     * session_save_path was never applied and sessions stopped persisting.
     * Two SessionCookieName resume tests caught it. PHP does not error on an
     * undefined variable in a string concatenation, so nothing else would have.
     */
    private static function configureNativeSessionStorage(): void
    {
            // Router::$basePath is set by App::__construct, so falling
            // back to getcwd() is defensive for code paths that use
            // Router::dispatch() directly in tests without booting an
            // App instance first.
            $basePath = self::$basePath !== '.' ? self::$basePath : getcwd();
            $sessionPath = getenv('TINA4_PHP_SESSION_PATH')
                ?: ($basePath . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'sessions-php');
            if (!is_dir($sessionPath)) {
                @mkdir($sessionPath, 0755, true);
            }
            if (is_writable($sessionPath)) {
                session_save_path($sessionPath);
            }
            $sessionName = getenv('TINA4_PHP_SESSION_NAME') ?: 'PHPSESSID';
            session_name($sessionName);
    }

    /**
     * Persist Tina4's own session and set its cookie after the handler ran.
     *
     * Every response for a session the store holds carries its cookie, the
     * same id included: the save just moved the stored deadline forward, and
     * the cookie's Expires has to move with it. Sent only when the id changed,
     * the browser dropped the cookie TINA4_SESSION_TTL seconds after the first
     * visit while the server still held the session, logging out a user who
     * was active the whole time.
     *
     * A request that called destroy() on the session its cookie named gets an
     * expired cookie, so the browser stops presenting the dead id. A session
     * save() found ended by another request is forgotten with no cookie.
     *
     * @param Session      $session            The session to save
     * @param string|null  $sessionCookie      The id that arrived on the request, if any
     * @param string       $sessionCookieName  The configured cookie name (Session::cookieName())
     * @param Response     $result             The response a Set-Cookie header is added to
     * @param Request|null $request            The request, for the Secure flag
     */
    private static function saveSessionAndSetCookie(
        Session $session,
        ?string $sessionCookie,
        string $sessionCookieName,
        Response $result,
        ?Request $request = null
    ): void {
        // Save session and set cookie after handler runs
        $session->save();

        // Probabilistic garbage collection (~1% of requests)
        if (random_int(1, 100) === 1) {
            try {
                $session->gc();
            } catch (\Throwable) {
                // GC failure is non-critical — silently ignore
            }
        }
        // Only a session the store holds gets a cookie. One minted for this
        // request and never written, or one whose write failed (an outage),
        // would name nothing, and would replace the cookie the browser holds.
        $sid = $session->getSessionId();
        if ($sid !== '' && $session->isStored()) {
            self::emitSessionCookie($sid, $sessionCookieName, $result, $request);
        } elseif ($sid === '' && $sessionCookie !== null && $sessionCookie !== '' && $session->owesLogoutCookie()) {
            // Only after destroy(): not for a session save() found ended by
            // another request (ADR-0087), nor one kept through a failed store
            // read (ADR-0021 s6).
            self::emitSessionCookie('', $sessionCookieName, $result, $request);
        }
    }

    /**
     * Whether the client reached this request over https: the connection's own
     * scheme, or X-Forwarded-Proto from a proxy listed in TINA4_TRUSTED_PROXIES
     * (Request::isSecure()). A header from any other sender is ignored, so a
     * client cannot turn the cookie's Secure flag on or off. Behind a TLS proxy
     * that is not listed, TINA4_SESSION_SECURE=true forces Secure on.
     */
    private static function clientIsOnHttps(?Request $request): bool
    {
        return $request !== null ? $request->isSecure() : Request::isSecureScheme('');
    }

    /**
     * Run the request with its session published to Frond, so form_token()
     * binds each token to the session that rendered it (CSRF). The outer
     * session is handed back afterwards: a dispatch nested inside another
     * (TestClient from a handler) restores it, and a render after the request
     * is over belongs to no session.
     */
    private static function dispatchWithFormTokenSession(Request $request, Response $response, ?Session $session): Response
    {
        $outer = Frond::setRequestSession($session);
        $outerCsrfCookie = CsrfCookie::beginRequest($request);
        try {
            $result = self::withSecurityHeaders($request, self::dispatchInner($request, $response));
            // After every after-hook, so a Cache-Control a route or middleware
            // set cannot reopen a page carrying a cookie-bound token (ADR-0119).
            CsrfCookie::apply($request, $result, Auth::resolveSecret());
            return $result;
        } finally {
            CsrfCookie::endRequest($outerCsrfCookie);
            Frond::setRequestSession($outer);
        }
    }

    /**
     * Whether this process is a php CLI worker (Swoole, RoadRunner, a PSR-7
     * bridge, TestClient): nothing sends PHP's own headers there, so a cookie
     * must travel on the Response that is returned.
     *
     * @return bool True under the cli / phpdbg SAPI
     */
    private static function isCliWorker(): bool
    {
        return PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg';
    }

    /**
     * Emit the Tina4 session cookie, by whichever route the SAPI allows.
     *
     * Two paths, and the choice is forced rather than stylistic: once headers
     * are sent PHP's setcookie() is a no-op with a warning, so the built-in
     * server path writes a Set-Cookie header onto the Response instead.
     * Apache/nginx/FPM use the native call so PHP owns the encoding.
     *
     * TINA4_SESSION_TTL, _SAMESITE and _SECURE are all honoured here. Secure is
     * forced on when SameSite=None, because browsers reject `SameSite=None`
     * without it and the cookie would be silently dropped. A TTL of 0 sends no
     * Expires: the browser keeps the cookie until it closes. An empty $sid
     * sends an already-expired cookie, which tells the browser to drop it.
     *
     * @param string       $sid                The session id to write, or '' to clear the cookie
     * @param string       $sessionCookieName  The configured cookie name
     * @param Response     $result             Response a Set-Cookie is added to on the header path
     * @param Request|null $request            The request, for the Secure flag
     */
    private static function emitSessionCookie(string $sid, string $sessionCookieName, Response $result, ?Request $request = null): void
    {
            $ttl = Session::configuredTtl();
            $sameSite = getenv('TINA4_SESSION_SAMESITE') ?: 'Lax';
            // Same rule as the native PHPSESSID cookie above: explicit opt-in,
            // forced by SameSite=None, or the client is really on https.
            $secure = DotEnv::isTruthy(DotEnv::getEnv('TINA4_SESSION_SECURE', 'false'))
                || strcasecmp($sameSite, 'None') === 0
                || self::clientIsOnHttps($request);
            // 0 = until the browser closes; a negative time = already expired.
            $expiresAt = $sid === '' ? 1 : ($ttl > 0 ? time() + $ttl : 0);

            if (headers_sent() || $result->isTesting() || $result->isRawSocket() || self::isCliWorker()) {
                // Built-in server mode: headers are managed via the Response object,
                // so setcookie() would trigger a fatal error. Build the Set-Cookie
                // header manually and attach it to the Response instead.
                //
                // $result->isTesting() (feature 131, TC-DEC-02 fix) catches a
                // case headers_sent() alone never could: a CLI process
                // (TestClient, PHPUnit) that will never send real headers at
                // all, so headers_sent() stays false for the whole request.
                // Before this, the ELSE branch below called PHP's native
                // setcookie() into the void -- no real SAPI ever reads it
                // back, so a TestClient-driven login route set
                // request->session, but the session cookie never reached
                // TestResponse, making a login-then-authenticated-request
                // test structurally impossible to write.
                //
                // $result->isRawSocket() (real-bug pre-merge, 3.13.99) closes
                // the gap feature 131 found and deliberately left open:
                // Tina4\Server (tina4 serve's OWN raw-socket engine) ALSO
                // never triggers headers_sent() -- a raw socket engages no
                // real PHP SAPI header-sending mechanism at all, so it isn't
                // caught by isTesting() either (a Server-driven Response is
                // genuinely transported, over a real socket, unlike a
                // TestClient Response that nothing ever sends). Before this,
                // the ELSE branch's native setcookie() call was reached under
                // Tina4\Server, into the same void -- no real SAPI ever reads
                // it back -- so a first-time session login under `tina4
                // serve` silently emitted NO Set-Cookie at all: session auth
                // was broken on the framework's own recommended dev/prod
                // server. Server::handleHttp() and Server::handle() both
                // construct their Response with rawSocket: true for exactly
                // this reason; App::__invoke() (Apache/nginx/FPM/php -S,
                // where headers_sent() is a REAL, meaningful signal) does
                // not, so this branch's reach on that path is unchanged.
                //
                // self::isCliWorker() closes the last gap: Swoole, RoadRunner
                // and every PSR-7 bridge call App::__invoke() inside a php CLI
                // worker and send the Response it RETURNS. headers_sent() never
                // flips there, so native setcookie() went into the void and no
                // first visit ever got its session cookie.
                $result->add_header('Set-Cookie', self::sessionCookieLine($sessionCookieName, $sid, $expiresAt, $sameSite, $secure));
            } else {
                // Apache/nginx/FPM mode: use PHP's native setcookie()
                setcookie($sessionCookieName, $sid, [
                    'expires' => $expiresAt,
                    'path' => '/',
                    'httponly' => true,
                    'samesite' => $sameSite,
                    'secure' => $secure,
                ]);
            }
    }

    /**
     * The Set-Cookie value for the session cookie, for the routes that put it on
     * the Response. $expiresAt 0 sends no Expires (the browser keeps the cookie
     * until it closes); an empty $sid is sent with Max-Age=0, which tells the
     * browser to drop the cookie.
     */
    private static function sessionCookieLine(string $name, string $sid, int $expiresAt, string $sameSite, bool $secure): string
    {
        $cookie = "{$name}={$sid}; ";
        if ($expiresAt !== 0) {
            $cookie .= 'Expires=' . gmdate('D, d M Y H:i:s T', $expiresAt) . '; ';
        }
        if ($sid === '') {
            $cookie .= 'Max-Age=0; ';
        }
        $cookie .= "Path=/; HttpOnly; SameSite={$sameSite}";
        return $secure ? $cookie . '; Secure' : $cookie;
    }

    /**
     * RFC 9110 s9.3.2: the server MUST NOT send content in a HEAD response.
     *
     * Applied unconditionally - even an explicit Router::head() handler that
     * accidentally returned a body gets it stripped here, so the framework
     * cannot ship a non-conformant HEAD response whatever the handler did.
     *
     * Content-Length is preserved as the byte count the GET-equivalent body
     * WOULD have been, so cache validators, link checkers and monitoring probes
     * still get useful size information (s9.3.2 SHOULD - same headers as the
     * equivalent GET).
     *
     * PHP strips LATE, at the single exit; Node wraps write/end EARLY because
     * it streams. ADR-0011 keeps the OUTCOME shared and the mechanism idiomatic
     * per runtime.
     *
     * @param Request  $request The request, read for its method
     * @param Response $result  The response to strip
     * @return Response The same response, body removed when this was a HEAD
     */
    /**
     * Gzip-compress + attach an ETag (feature 40, CE-DEC-01) — the one
     * header-builder step every response funnels through. A streaming
     * response (SSE) has no buffered body to compress or hash, so it is
     * skipped, mirroring Python's "streaming responses bypass ETag/compression".
     *
     * @param Request  $request  The incoming request (read for Accept-Encoding)
     * @param Response $response The response to compress/tag in place
     * @return Response The same instance, mutated
     */
    private static function compressAndTag(Request $request, Response $response): Response
    {
        if ($response->isStreaming()) {
            return $response;
        }
        $response->compressAndTag($request->headers['accept-encoding'] ?? '');
        return $response;
    }

    /**
     * Answer a matching conditional GET with a 304 that PRESERVES whichever
     * validators (ETag / Last-Modified) the 200 would have carried (feature 40,
     * CE-PY-304-DROPS-VALIDATORS was a Python-only bug — PHP's static path
     * already preserved them; this extends the SAME preservation to a dynamic
     * response, which never carried a validator to preserve before CE-DEC-01).
     *
     * A static-file 304 is already terminal by the time this runs
     * (StaticFiles::tryServe's own short-circuit already answered it, so its
     * status is 304, not 200) — the guard below leaves it untouched rather than
     * re-deciding it, so nothing here can double-304 or diverge from that
     * already-tested path.
     *
     * @param Request  $request  The incoming request (read for the conditional headers)
     * @param Response $response The candidate 200 response
     * @return Response Either $response unchanged, or a fresh 304
     */
    private static function applyConditionalGet(Request $request, Response $response): Response
    {
        if ($response->getStatusCode() !== 200 || $response->getBody() === '') {
            return $response;
        }

        $etag = $response->getHeader('ETag');
        $lastModified = $response->getHeader('Last-Modified');
        $ifNoneMatch = $request->headers['if-none-match'] ?? '';
        $ifModifiedSince = $request->headers['if-modified-since'] ?? '';

        // If-None-Match takes precedence over If-Modified-Since (RFC 9110 S13.1.3).
        $notModified = false;
        if ($ifNoneMatch !== '' && $etag !== null) {
            $notModified = Response::etagMatches($ifNoneMatch, $etag);
        } elseif ($ifNoneMatch === '' && $ifModifiedSince !== '' && $lastModified !== null) {
            $since = strtotime($ifModifiedSince);
            $modified = strtotime($lastModified);
            $notModified = $since !== false && $modified !== false && $modified <= $since;
        }

        if (!$notModified) {
            return $response;
        }

        $notModifiedResponse = new Response();
        $notModifiedResponse->status(304);
        if ($etag !== null) {
            $notModifiedResponse->header('ETag', $etag);
        }
        if ($lastModified !== null) {
            $notModifiedResponse->header('Last-Modified', $lastModified);
        }
        $notModifiedResponse->setBody('');
        return $notModifiedResponse;
    }

    /**
     * HEAD and the bodyless statuses (RFC 9110 s9.3.2, s15.3.5, s15.3.6,
     * s15.4.5): see ResponseFinaliser::applyBodyless(). Applied after the
     * compression step so a HEAD's Content-Length is the one the GET sends.
     */
    private static function stripHeadBody(Request $request, Response $result): Response
    {
        return ResponseFinaliser::applyBodyless((string)$request->method, $result);
    }

    /**
     * Emit the per-request log line.
     *
     * On by default in dev so `tina4 serve` shows request activity on stdout,
     * opt-in in production via TINA4_LOG_REQUESTS. Routed through Tina4\Log so
     * it lands on stdout like every other log. Same format across all four
     * frameworks.
     *
     * @param Request  $request  The request, for method and path
     * @param Response $result   The response, for the status
     * @param float    $reqStart microtime(true) captured at dispatch entry
     */
    private static function logRequest(Request $request, Response $result, float $reqStart): void
    {
        // Request log line (v3.13.14). On by default in dev (so `tina4 serve`
        // shows request activity on stdout), opt-in in production via
        // TINA4_LOG_REQUESTS. Routed through Tina4\Log so it lands on stdout
        // like every other log. Same format across all four frameworks.
        if (self::requestLoggingEnabled()) {
            $elapsed = round((microtime(true) - $reqStart) * 1000, 3);
            $status = $result->getStatusCode();
            Log::info("{$request->method} {$request->path} -> {$status} ({$elapsed}ms)");
        }
    }

    /**
     * Bind a route handler's parameters BY NAME.
     *
     * A handler declares whatever it needs - `($id, $request, $response)`,
     * `($request, $response)`, or nothing - and each parameter is resolved by
     * its own name and type hint:
     *
     *   1. a `Request` type hint (or, untyped, the name `request`/`req`) gets
     *      the request and a `Response` type hint (or the name
     *      `response`/`res`) gets the response - even when a path parameter
     *      has the same name, which stays readable in `$request->params`
     *      (parity with tina4-nodejs#233);
     *   2. otherwise a path parameter of that name gets its value;
     *   3. a param that matches NEITHER (untyped, unrecognised name) is
     *      unclaimed - with exactly two unclaimed-or-request/response params
     *      total and no OTHER param already claiming the request, the FIRST
     *      unclaimed one positionally becomes the request (parity with the
     *      Python/Ruby/Node masters, which bind an ambiguous 2-param handler
     *      positionally). This is what makes an untyped `fn($req, $res)`
     *      bind `$req` to the Request instead of both params silently
     *      landing on the Response (the pre-3.13.99 misbinding);
     *   4. anything still unclaimed after that gets the response.
     *
     * @param Request  $request  Candidate for injection, and the source of path params
     * @param Response $response The default injection for an unmatched parameter
     * @param callable $callback The handler whose signature is being read
     * @return array<int, mixed> Positional arguments for the handler
     */
    private static function bindHandlerArgs(Request $request, Response $response, callable $callback): array
    {
        $refParams = (new \ReflectionFunction($callback))->getParameters();
        $routeParams = $request->params;

        $args = [];
        $unclaimed = [];        // indices into $args a Request/Response type/name never pinned
        $requestClaimed = false; // some param already unambiguously claimed the request
        $remainingCount = 0;     // params not resolved by a path-parameter name

        foreach ($refParams as $i => $p) {
            $name = $p->getName();
            $type = $p->getType();
            $typeName = $type instanceof \ReflectionNamedType ? $type->getName() : '';
            // A type hint is the stronger signal; the name decides only when
            // the parameter is not typed as either.
            $isRequest = $typeName === Request::class
                || ($typeName !== Response::class && in_array($name, ['request', 'req'], true));
            $isResponse = !$isRequest && ($typeName === Response::class || in_array($name, ['response', 'res'], true));

            // The request/response names and type hints are resolved BEFORE the
            // path parameters: a route `/items/{request}` must not hand the URL
            // segment to `$request` (parity with tina4-nodejs#233). The segment
            // is still in `$request->params`.
            if (!$isRequest && !$isResponse && array_key_exists($name, $routeParams)) {
                $args[$i] = $routeParams[$name];
                continue;
            }

            $remainingCount++;

            if ($isRequest) {
                $args[$i] = $request;
                $requestClaimed = true;
            } elseif ($isResponse) {
                $args[$i] = $response;
            } else {
                $unclaimed[] = $i;
                $args[$i] = $response; // default; corrected below if it wins the positional fallback
            }
        }

        // Positional fallback: exactly two non-path params (the documented
        // `($request, $response)` arity) and nothing already pinned the
        // request explicitly - the first unclaimed param IS the request.
        // A param with an explicit type hint or literal name always wins;
        // this only ever corrects params that gave no signal at all.
        if ($remainingCount === 2 && !$requestClaimed && count($unclaimed) > 0) {
            $args[$unclaimed[0]] = $request;
        }

        return $args;
    }

    /**
     * Resolve a middleware string to a real class name.
     *
     * Tries the name as given, then ucfirst - so "authMiddleware" finds
     * `AuthMiddleware`.
     *
     * @param string $mw The middleware spec
     * @return string|null The resolved class name, or null when none exists
     */
    private static function resolveMiddlewareClass(string $mw): ?string
    {
        foreach ([$mw, ucfirst($mw)] as $candidate) {
            if (class_exists($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * The middleware classes the routes attach, each with the first route using it.
     *
     * @return array<string, string> Class name => "METHOD /path"
     */
    public static function classMiddlewareInUse(): array
    {
        $used = [];
        foreach (self::$routes as $method => $routes) {
            foreach ($routes as $route) {
                foreach ($route['middleware'] as $mw) {
                    // A string spec ("ResponseCache:300") and a callable are not classes.
                    $class = is_string($mw) && self::resolveStringMiddleware($mw) === null
                        ? self::resolveMiddlewareClass($mw)
                        : null;
                    if ($class !== null) {
                        $used += [$class => "{$method} {$route['pattern']}"];
                    }
                }
            }
        }
        return $used;
    }

    /**
     * Invoke a callable middleware, converting a throw into a clean 500.
     *
     * Both call sites in {@see runRouteMiddleware()} had this try/catch
     * written out identically; this is that body, once.
     *
     * The return is deliberately two-shaped so a thrown 500 cannot be confused
     * with a middleware that legitimately RETURNED a Response: a bare Response
     * means "the invocation failed, send this", while a one-element array
     * wraps whatever the middleware itself returned.
     *
     * @param Request  $request  Passed to the middleware
     * @param Response $response Passed to the middleware, and used to build a 500
     * @param callable $mw       The middleware to invoke
     * @return Response|array{0: mixed} A 500 to send, or [the middleware's result]
     */
    private static function invokeCallableMiddleware(
        Request &$request,
        Response &$response,
        callable $mw
    ): Response|array {
        try {
            return [$mw($request, $response)];
        } catch (\Throwable $error) {
            return Middleware::middleware500($response, 'Closure', '__invoke', $error, $request);
        }
    }

    /**
     * Run every `before*` static hook on a class-style middleware.
     *
     * Discovery and return-value handling both come from {@see Middleware},
     * so a class attached to a route behaves exactly as the same class
     * registered globally: base-class hooks first, definition order within a
     * class, and the before table of ADR-0045 ({@see Middleware::applyBeforeResult()}:
     * a Response ends it at any status, `false` ends it, null and the framework's
     * own pair continue, then 400 or more ends it; anything else is a logged 500).
     *
     * Each invocation is wrapped (M2): a throwing before* is logged and
     * converted to a clean 500 rather than an unhandled crash.
     *
     * @param Request  $request   Rebound when a hook returns a new pair
     * @param Response $response  Rebound when a hook returns a new pair
     * @param string   $className The middleware class to run
     * @return Response|null A response to send immediately, or null to continue
     */
    private static function runClassMiddlewareHooks(
        Request &$request,
        Response &$response,
        string $className
    ): ?Response {
        if (!Middleware\HookCheck::hasHooks($className)) {
            return Middleware\HookCheck::refuse($response, $className, $request);
        }
        foreach (Middleware::discoverMethods($className, 'before') as $method) {
            try {
                $mwResult = $className::$method($request, $response);
            } catch (\Throwable $error) {
                return Middleware::middleware500($response, $className, $method, $error, $request);
            }

            $stop = Middleware::applyBeforeResult(
                $mwResult,
                $request,
                $response,
                $className,
                $method,
                self::renderForbidden(...)
            );
            if ($stop !== null) {
                return $stop;
            }
        }

        return null;
    }

    /**
     * Build the 403 a middleware gets when it says no without saying what to send.
     *
     * Routed through the normal error renderer so a middleware refusal looks
     * like every other error page - a user template if the app ships one, the
     * framework's 403 template otherwise, JSON as the last resort.
     *
     * @param Request  $request  Read for the path shown on the error page
     * @param Response $response The response being built
     * @return Response The 403
     */
    private static function renderForbidden(Request $request, Response $response): Response
    {
        return self::renderError($response, 403, 'Forbidden', $request);
    }

    /**
     * Decide the request from the Authorization: Bearer slot alone, when it
     * can: a token that fails verification is a 401 (rendered), and the
     * configured TINA4_API_KEY authenticates with no user, so only the RBAC
     * guards are left (their 403, or null to let the request through). Returns
     * false when the Bearer slot is empty or holds a token that verifies, and
     * the rest of the gate decides.
     */
    private static function bearerDecision(Request $request, Response $response, array $route): Response|null|false
    {
        $bearer = $request->bearerToken();
        if ($bearer === null) {
            return false;
        }
        if (Auth::validateApiKey($bearer)) {
            return self::rbacForbidden($route, $request, $response);
        }
        return Auth::validToken($bearer) === null
            ? self::renderError($response, 401, 'Unauthorized', $request)
            : false;
    }

    /**
     * The request's candidate auth tokens, in priority order.
     *
     * Three transports, and the ORDER is the contract: an explicit
     * Authorization header beats a body formToken, which beats a session
     * token. The source travels with each token because a body token earns a
     * FreshToken response header and the other two do not.
     *
     * @param Request $request The incoming request
     * @param bool $withSession False leaves the session token out: a live SSO
     *        identity takes the session's place in the order
     * @return array<int, array{0: string, 1: string}> [token, source] pairs
     */
    private static function extractAuthTokens(Request $request, bool $withSession = true): array
    {
        $candidates = [];

        $bearerToken = $request->bearerToken();
        if ($bearerToken !== null) {
            $candidates[] = [$bearerToken, 'header'];
        }

        if (is_array($request->body) && !empty($request->body['formToken']) && is_string($request->body['formToken'])) {
            $candidates[] = [$request->body['formToken'], 'body'];
        }

        if ($withSession && $request->session !== null && $request->session->has('token')) {
            $sessionToken = $request->session->get('token');
            if (is_string($sessionToken) && $sessionToken !== '') {
                $candidates[] = [$sessionToken, 'session'];
            }
        }

        return $candidates;
    }

    /**
     * Run a route's own middleware, splitting it into two groups.
     *
     *   - class-style (string class names) run their `before*` static methods
     *     INLINE here, before the handler. Two-arg closures ($req, $resp) are
     *     treated as "filter" style and run here too.
     *   - function-style continuation middleware (closures/callables declaring
     *     3+ parameters: $req, $resp, $next) are COLLECTED into
     *     $functionMiddlewares and wrap the handler Express-style, each calling
     *     $next to descend or returning early to short-circuit. That is the
     *     pattern documented in chapter 10 for 8+ examples; pre-3.13.2 PHP
     *     silently ignored the $next argument and ran them as two-arg filters,
     *     which made the example bodies dead code (tina4-book#141 PY-10-01).
     *
     * Collecting the function-style set rather than running it here is not a
     * reordering: those middlewares were always deferred to the handler wrap.
     *
     * $request and $response are BY REFERENCE because a middleware may return
     * a replaced pair, and the caller must see the replacement.
     *
     * The class-style names are also COLLECTED into $classMiddlewares, because
     * their `after*` hooks belong to the response pass rather than to this one
     * - see {@see finaliseResponse()}.
     *
     * @param Request  $request              Rebound when a middleware returns a new pair
     * @param Response $response             Rebound when a middleware returns a new pair
     * @param array    $route                The matched route, read for its middleware list
     * @param array    $functionMiddlewares  Filled with the continuation-style middleware
     * @param array    $classMiddlewares     Filled with the class-style middleware
     * @return Response|null A response to send immediately, or null to continue
     */
    private static function runRouteMiddleware(
        Request &$request,
        Response &$response,
        array $route,
        array &$functionMiddlewares,
        array &$classMiddlewares
    ): ?Response {
        // Split middleware into two groups:
        //   - class-style (string class names) → before_*/before static
        //     methods run inline before the handler. Two-arg closures
        //     ($req, $resp) are also treated as "filter" style here.
        //   - function-style continuation middleware (closures/callables
        //     declaring 3+ parameters: $req, $resp, $next). These wrap
        //     the route handler Express-style — each one calls $next to
        //     descend, or returns early to short-circuit. This is the
        //     pattern documented in chapter 10 for 8+ examples; pre-3.13.2
        //     PHP silently ignored the $next argument and ran them as
        //     two-arg filters, which made the example bodies dead code.
        //     tina4-book#141 PY-10-01 parity fix.
        foreach ($route['middleware'] as $mw) {
            // String specs for known instance middleware ("ResponseCache",
            // "ResponseCache:300") resolve to an Express-style continuation
            // that runs the instance's before/after hooks around the handler.
            // Parity with Python's _resolve_string_middleware registry. Returns
            // null for plain class strings (handled by the before_* loop below).
            if (is_string($mw)) {
                $resolved = self::resolveStringMiddleware($mw);
                if ($resolved !== null) {
                    $mw = $resolved;
                }
            }
            if (self::isFunctionMiddleware($mw)) {
                $functionMiddlewares[] = $mw;
                continue;
            }
            $short = self::runOneRouteMiddleware($request, $response, $mw, $classMiddlewares);
            if ($short !== null) {
                return $short;
            }
        }

        return null;
    }

    /**
     * Whether the gate asks for a token on this route for this HTTP method.
     *
     * Public so everything that reports a route's auth (the Swagger document,
     * route lists) reads the same rule the gate enforces. $route is a
     * registered route or a Router::getRoutes() entry.
     *
     * - A route is the dashboard's when DevAdmin registered it, not when its
     *   path starts with "/__dev": that prefix test also opened any write route
     *   of the application's own named /__developer, /__devices or /__dev/anything.
     *   The dashboard's routes never need a token.
     * - A role or permission guard always needs a token, whatever order
     *   ->noAuth() and ->role()/->can() were chained in: without one the guard
     *   could never be satisfied.
     * - Write routes need one unless ->noAuth(); reads only when ->secure().
     *
     * @param array  $route  The route (registered entry or getRoutes() entry)
     * @param string $method The HTTP method (any case); it decides read vs write
     * @return bool True when a request must carry a token
     */
    public static function routeNeedsToken(array $route, string $method): bool
    {
        if (!empty($route['devAdmin'])) {
            return false;
        }
        if (!empty($route['roles']) || !empty($route['perms'])) {
            return true;
        }
        if (in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return empty($route['noAuth']);
        }
        return !empty($route['secure']);
    }

    /**
     * Enforce the secure-by-default auth gate for a matched route.
     *
     * The dev dashboard's own routes (registered through devAdminRoutes())
     * are always public. Write routes
     * (POST/PUT/PATCH/DELETE) are secure by default - use ->noAuth() or
     * @noauth to opt out. GET/HEAD/OPTIONS are open by default - use
     * ->secure() or @secured to require a token.
     *
     * The presence of custom middleware does NOT relax this gate
     * (tina4-book#141 PY-10-02 parity fix). Pre-3.13.2 PHP silently opened
     * write routes the moment any logging or CORS middleware was attached;
     * middleware is now purely additive.
     *
     * @param Request  $request  The incoming request; $request->user is set on success
     * @param Response $response The response being built; may gain a FreshToken header
     * @param array    $route    The matched route, read for noAuth / secure flags
     * @return Response|null A 401 to send, or null when the request may proceed
     */
    private static function enforceRouteAuth(Request $request, Response $response, array $route): ?Response
    {
        // ── Auth enforcement ──────────────────────────────────────
        // The dev dashboard's own routes are always public — no auth required.
        // Write routes (POST/PUT/PATCH/DELETE) are secure by default.
        // Use ->noAuth() or @noauth to opt out.
        // GET/HEAD/OPTIONS are open by default; use ->secure() or @secured to require auth.
        //
        // Note: presence of custom middleware does NOT relax this gate
        // (tina4-book#141 PY-10-02 parity fix). Pre-3.13.2 PHP silently
        // opened write routes the moment any logging/CORS middleware was
        // attached. Middleware is now purely additive — developers
        // explicitly open routes with ->noAuth() and lock GETs with
        // ->secure().
        $requiresAuth = self::routeNeedsToken($route, (string)$request->method);

        if ($requiresAuth) {
            // The Bearer slot is judged first. A Bearer token that fails
            // verification is always a 401, even next to a live SSO session or a
            // valid session token: a credential that is presented and fails is
            // never skipped in favour of another. TINA4_API_KEY is accepted in
            // the Bearer slot only, as .env.example documents; it attaches no
            // user, so a route with a role or permission guard still refuses it.
            $decided = self::bearerDecision($request, $response, $route);
            if ($decided !== false) {
                return $decided;
            }

            // A provider-verified OIDC identity counts only while it is live
            // (ADR-0079 s5). It ranks with the session's own token, AFTER the
            // header and body slots: a token the request presents decides who the
            // request is, and a live SSO session for someone else is not used.
            $ssoIdentity = Sso::liveSessionIdentity($request->session?->get('_tina4_sso'));

            // The first slot holding a token decides, except that a form token
            // ("type": "form") proves where a write came from, not who sent it:
            // it is skipped and the next slot is tried (ADR-0079 s1). So a
            // logged-in user posting a rendered form (form token in the body,
            // auth token in the session) is still authenticated by the session.
            // The body slot carries form tokens, so a body token that FAILS
            // verification (an expired or invalid form token) is skipped too, as
            // if no body token had been sent (ADR-0079 s1.3).
            //
            // Auth::validToken resolves TINA4_SECRET itself ($_ENV first, then
            // getenv); pre-resolving here with getenv() alone would disagree
            // with Auth::getToken and reject valid tokens.

            $payload = null;
            $tokenSource = null;
            $token = null;
            foreach (self::extractAuthTokens($request, $ssoIdentity === null) as [$candidate, $source]) {
                $candidatePayload = Auth::validToken($candidate);
                if ($candidatePayload === null && $source !== 'body') {
                    // ERR-DEC-02 (#342): a browser gets errors/401.twig, an API
                    // client the JSON envelope — the same negotiation every other
                    // framework error uses. Was an unconditional JSON body.
                    return self::renderError($response, 401, 'Unauthorized', $request);
                }
                if (!Auth::isIdentityPayload($candidatePayload)) {
                    // A form token, or a body token that failed (ADR-0079 s1.3).
                    continue;
                }
                [$payload, $tokenSource, $token] = [$candidatePayload, $source, $candidate];
                break;
            }

            if ($payload === null && $ssoIdentity !== null) {
                $request->user = $ssoIdentity;
                return self::rbacForbidden($route, $request, $response);
            }

            if ($payload === null) {
                return self::renderError($response, 401, 'Unauthorized', $request);
            }

            // Attach decoded JWT payload to the request for downstream use
            $request->user = $payload;

            // When a body token validates, hand the same token back as
            // FreshToken so frond.js can send it in the Authorization header from
            // now on. It is NOT re-signed with a new lifetime: renewal here would
            // let one token be kept alive for ever, so it keeps the expiry it
            // arrived with.
            if ($tokenSource === 'body') {
                $response->header('FreshToken', $token);
            }
        }

        // ── RBAC guards (Feature 138): authorization AFTER authentication ──
        // Auth has passed (401 ruled out above) or the route is public. If the
        // route carries role/permission guards, the verified $request->user must
        // satisfy them, else 403 (authenticated but forbidden).
        $deny = self::rbacForbidden($route, $request, $response);
        if ($deny !== null) {
            return $deny;
        }
        return null;
    }

    /**
     * Read a claim as a list of strings from the VERIFIED payload; coerce a
     * legacy singular string. Returns [] for a missing/non-array subject.
     *
     * @param array<string, mixed>|null $subject The verified JWT payload
     * @param string $key The claim key (roles / permissions)
     * @param string|null $legacy Optional legacy singular key to coerce
     * @return array<int, string>
     */
    private static function rbacClaimList(?array $subject, string $key, ?string $legacy = null): array
    {
        if ($subject === null) {
            return [];
        }
        $val = $subject[$key] ?? null;
        $out = [];
        if (is_string($val) && $val !== '') {
            $out = [$val];
        } elseif (is_array($val)) {
            $out = array_values(array_filter(array_map('strval', $val), static fn ($x) => $x !== ''));
        }
        if ($out === [] && $legacy !== null) {
            $lv = $subject[$legacy] ?? null;
            if (is_string($lv) && $lv !== '') {
                $out = [$lv];
            } elseif (is_array($lv)) {
                $out = array_values(array_filter(array_map('strval', $lv), static fn ($x) => $x !== ''));
            }
        }
        return $out;
    }

    /**
     * True if any GRANTED permission satisfies the concrete REQUIRED permission.
     * Wildcards live only on the granted side: `*` grants everything; `posts.*`
     * grants `posts.<anything...>` on the dot boundary (never `users.delete`).
     *
     * @param array<int, string> $granted The subject's permissions
     * @param string $required The concrete permission a route demands
     * @return bool
     */
    private static function rbacPermGranted(array $granted, string $required): bool
    {
        foreach ($granted as $g) {
            if ($g === '*' || $g === $required) {
                return true;
            }
            if (str_ends_with($g, '.*') && str_starts_with($required, substr($g, 0, -1))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Build a 403 when a route's RBAC guards are not satisfied, else null.
     *
     * AND across guard groups, OR within a group. Roles read the `roles` claim
     * (legacy singular `role` coerced); permissions read `permissions` with
     * granted-side wildcards. A missing subject satisfies no group.
     *
     * @param array<string, mixed> $route The matched route
     * @param Request $request The request (verified payload on $request->user)
     * @param Response $response The response to build a 403 from
     * @return Response|null A 403 when forbidden, null when authorised
     */
    private static function rbacForbidden(array $route, Request $request, Response $response): ?Response
    {
        $requiredRoles = $route['roles'] ?? [];
        $requiredPerms = $route['perms'] ?? [];
        if ($requiredRoles === [] && $requiredPerms === []) {
            return null;
        }
        $subject = is_array($request->user ?? null) ? $request->user : null;

        $roles = self::rbacClaimList($subject, 'roles', 'role');
        foreach ($requiredRoles as $group) {
            $ok = false;
            foreach ($group as $r) {
                if (in_array($r, $roles, true)) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                return self::renderError($response, 403, 'Forbidden', $request);
            }
        }

        $perms = self::rbacClaimList($subject, 'permissions');
        foreach ($requiredPerms as $group) {
            $ok = false;
            foreach ($group as $req) {
                if (self::rbacPermGranted($perms, $req)) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                return self::renderError($response, 403, 'Forbidden', $request);
            }
        }
        return null;
    }

    /**
     * Nothing matched the path: 405/OPTIONS, then static, then a template, then 404.
     *
     * Order is BEHAVIOUR. The RFC 9110 method scan runs FIRST, so a known path
     * with the wrong method is a 405 rather than being mistaken for a missing
     * file. Static resolution happens HERE - in the not-found fallback, after
     * matching - which is the ADR-0010 position: a file arriving from a build
     * step, an upload directory or a careless deploy must never shadow a
     * reviewed route.
     *
     * @param Request  $request  The incoming request
     * @param Response $response The response being built
     * @return Response The 204, 405, static asset, rendered template, or 404
     */
    private static function dispatchNoMatch(Request $request, Response $response): Response
    {
        // RFC 9110 conformance — if the path itself has registered methods but
        // the request's method isn't one of them, we owe the client 405 (not
        // 404) with an Allow header. §15.5.6 + §10.2.1.
        //
        // OPTIONS gets special handling: §9.3.7 says an OPTIONS request to an
        // existing resource returns 204 No Content with the same Allow header.
        // We treat it as a 204-shaped 405 — same scan, different status — so
        // the client can discover the resource's method set.
        //
        // TRACE and CONNECT (and any other unknown method like PROPFIND) fall
        // into this path naturally when the resource exists — they get 405,
        // never 200, because the framework deliberately ships no handlers.
        $allowedMethods = self::methodsAllowedForPath($request->rawPath);
        if (!empty($allowedMethods)) {
            $allowHeader = implode(', ', $allowedMethods);
            if (strtoupper($request->method) === 'OPTIONS') {
                $response->header('Allow', $allowHeader);
                // 204 No Content — OPTIONS responses have no body by
                // convention. Use the status setter, not the JSON helper, so
                // the body stays empty.
                return $response->status(204);
            }
            $errorResp = self::renderError($response, 405, 'Method Not Allowed', $request);
            $errorResp->header('Allow', $allowHeader);
            return self::injectDevToolbar($request, $errorResp, 'error');
        }

        // Path is genuinely unknown — try a static file before 404. The
        // conditional-request headers are passed through so a matching
        // validator is answered with a cheap 304 instead of re-streaming the
        // asset. Files are looked up by the DECODED path (a file named
        // "my file.txt" is requested as /my%20file.txt); decoding happens
        // before every traversal / dotfile check, and a path that decodes to
        // a control character is never looked up at all.
        $filePath = StaticFiles::decodeRequestPath($request->rawPath);
        $staticResponse = $filePath === null ? null : StaticFiles::tryServe(
            $filePath,
            self::$basePath,
            $request->headers['if-none-match'] ?? null,
            $request->headers['if-modified-since'] ?? null
        );
        if ($staticResponse !== null) {
            return $staticResponse;
        }

        // Try serving a template file (e.g. /hello -> src/templates/hello.twig
        // or hello.html). HEAD on a template path falls back here too,
        // matching GET's behaviour.
        if ($filePath !== null && ($request->method === 'GET' || $request->method === 'HEAD')) {
            $tplFile = self::resolveTemplate($filePath);
            if ($tplFile !== null) {
                return $response->render($tplFile, []);
            }
        }

        $errorResp = self::renderError($response, 404, 'Not Found', $request);
        return self::injectDevToolbar($request, $errorResp, 'error');
    }

    /**
     * Give every response the app emits the security headers.
     *
     * SecurityHeadersMiddleware's before hook decorates only the Response it is
     * handed, so anything built outside it went out bare: an unmatched path
     * (a static file - an SPA's index.html at "/" included - the template
     * fallback, a 404, a 405), a CSRF 403 (CSRF is attached, and runs, before
     * the security headers), and any middleware or handler answering with a
     * fresh Response. This runs once on the final response. It only FILLS
     * headers that are missing (case-insensitively), so a value the app set
     * itself - a route's own X-Frame-Options or CSP - is never overruled, and it
     * does nothing while the middleware is not registered.
     *
     * @param Request  $request  The incoming request
     * @param Response $response The response about to be sent
     * @return Response The same response, carrying the security headers when registered
     */
    private static function withSecurityHeaders(Request $request, Response $response): Response
    {
        if (!in_array(Middleware\SecurityHeadersMiddleware::class, Middleware::getGlobal(), true)) {
            return $response;
        }
        [, $defaults] = Middleware\SecurityHeadersMiddleware::beforeSecurity($request, new Response());
        $present = array_change_key_case($response->getHeaders());
        foreach ($defaults->getHeaders() as $name => $value) {
            if (!array_key_exists(strtolower($name), $present)) {
                $response->header($name, $value);
            }
        }
        return $response;
    }

    private static function dispatchInner(Request $request, Response $response): Response
    {
        // The rate limiter first (ADR-0049): one token per request, before the
        // trailing-slash redirect, route matching, every middleware and the auth
        // gate, so a 404, a static file and a failed sign-in all count. Health
        // and readiness probes and a valid CORS preflight never do. Its 429 is
        // finished like any response: security headers, HEAD body stripped.
        $refused = Middleware\RateLimit::stage($request, $response);
        if ($refused !== null) {
            return $refused;
        }

        $redirect = self::trailingSlashRedirect($request, $response);
        if ($redirect !== null) {
            return $redirect;
        }

        // PRE-MATCH global middleware: runs before a route is looked up, so its
        // headers survive a short-circuited 401/403. CORS opts in with
        // `public static bool $preMatch = true`.
        //
        // This REPLACES a hardcoded is_a(CorsMiddleware) check that ran the
        // WHOLE global set before matching and singled CORS out by class name.
        // Running everything pre-match only ever worked here because PHP's
        // CsrfMiddleware is attached per-route rather than globally; the other
        // three register it globally and read the matched route's metadata, so
        // the same ordering would break them. The flag says what each
        // middleware actually depends on instead of hardcoding one class.
        // Short-circuits when a global middleware set a non-default status -
        // an error (4xx/5xx) or a CORS preflight (204).
        $shortCircuit = self::runGlobalMiddlewarePass(Middleware::getPreMatch(), $request, $response);
        if ($shortCircuit !== null) {
            // The pre-match before hooks ran, so their after hooks are owed on
            // the refusal too, and what they return is what is sent (ADR-0045:
            // an after hook's Response replaces the current one). Python, Ruby
            // and Node already ran this pass; PHP returned without it.
            [, $shortCircuit] = Middleware::runAfter(
                Middleware::getPreMatch(), $request, $shortCircuit, self::renderForbidden(...)
            );
            return $shortCircuit;
        }

        // Matched from the path as sent: match() decodes it once, to the same
        // string $request->path holds, so the router and every middleware
        // agree on the path. Matching $request->path would decode it twice.
        $result = self::match($request->method, $request->rawPath);

        if ($result === null) {
            return self::dispatchNoMatch($request, $response);
        }

        $route = $result['route'];
        $request->params = $result['params'];

        // Expose the matched route's metadata on the request BEFORE any
        // middleware runs, so a middleware can read handler-level flags such
        // as `noAuth`. CsrfMiddleware skips a route marked ->noAuth() / @noauth
        // by reading `$request->handler['noAuth']`; without this assignment
        // `$request->handler` stayed null and that bypass was DEAD CODE on a
        // real dispatch — a @noauth POST guarded by CsrfMiddleware would be
        // wrongly blocked with 403 (tina4-python parity: request._handler).
        $request->handler = $route;

        // POST-MATCH global middleware: the default group. It runs after
        // $request->handler is assigned, so CSRF can read the matched route's
        // ->noAuth() flag, and BEFORE the auth gate below.
        //
        // That order is the mainstream one, not an internal accident: Django
        // ships CsrfViewMiddleware ahead of AuthenticationMiddleware and
        // enforces auth in a view decorator after all middleware; Laravel runs
        // the `web` group (VerifyCsrfToken) before the `auth` route middleware;
        // ASP.NET puts UseAuthorization last before the endpoint. Middleware
        // that ran only after the gate could not throttle a brute-force login
        // or log a 401 - both real operational bugs.

        // What the after pass will owe, gathered up front because EVERY exit
        // from here on - short-circuit included - finishes through
        // finaliseResponse(). The AFTER hooks run for the WHOLE global set,
        // both the pre-match and post-match groups, followed by the classes the
        // route itself attaches (filled in by runRouteMiddleware below).
        // Splitting the BEFORE pass by dependency (ADR-0012) says nothing about
        // the after pass: an after_* hook adds headers or logging and needs no
        // route metadata either way.
        //
        // REGRESSION GUARD: this assignment went missing when the pre/post
        // split landed (538cf99f) - the read survived but nothing set the
        // variable, so `!empty(null)` was false and NO global after_* hook ran
        // at all. It was silent because PHP treats an undefined variable in
        // empty() as empty. Locked by GlobalAfterMiddlewareTest.
        $globalMiddleware = Middleware::getGlobal();
        $classMiddlewares = [];

        $shortCircuit = self::runGlobalMiddlewarePass(Middleware::getPostMatch(), $request, $response);
        if ($shortCircuit !== null) {
            return self::finaliseResponse($request, $shortCircuit, $globalMiddleware, $result);
        }

        // Auth gate. Returns a 401 to send, or null to continue.
        $unauthorized = self::enforceRouteAuth($request, $response, $route);
        if ($unauthorized !== null) {
            // The global before-hooks ran, so their after-hooks run too; the
            // route's own middleware was never entered, so none of its
            // after-hooks run.
            return self::finaliseResponse($request, $unauthorized, $globalMiddleware, $result);
        }

        // Per-route middleware. Fills $functionMiddlewares for the handler
        // wrap below and $classMiddlewares for the after pass, and returns a
        // Response when a class-style middleware short-circuits.
        $functionMiddlewares = [];
        $shortCircuit = self::runRouteMiddleware($request, $response, $route, $functionMiddlewares, $classMiddlewares);
        if ($shortCircuit !== null) {
            return self::finaliseResponse($request, $shortCircuit, [...$globalMiddleware, ...$classMiddlewares], $result);
        }

        // Invoke the handler, wrapped in any function-style middleware.
        // Returns either the handler's raw result, or a Response when the
        // invocation short-circuited or threw.
        $given = $response;
        $snapshot = clone $response;
        $revision = $response->getRevision();
        $handlerResult = self::invokeRouteHandler($request, $response, $route, $functionMiddlewares, $snapshot);
        try {
            $untouched = $response === $given && $response->getRevision() === $revision;
            $finalResponse = self::handlerResultToResponse($handlerResult, $response, $untouched);
        } catch (ResponseSerializationError $e) {
            $finalResponse = self::handlerFailure($e, $request, clone $snapshot);
        }

        return self::finaliseResponse($request, $finalResponse, [...$globalMiddleware, ...$classMiddlewares], $result);
    }

    /**
     * Inject the customer feedback widget <script> into HTML responses for
     * whitelisted users. Mirrors {@see injectDevToolbar()} content-type +
     * dev-path gating — the actual whitelist/marker logic lives in
     * {@see Feedback::injectFeedbackWidget()}.
     */
    private static function injectFeedbackWidget(Request $request, Response $finalResponse): Response
    {
        $contentType = $finalResponse->getContentType() ?? '';
        if (!str_contains($contentType, 'text/html') || $finalResponse->isFile()) {
            return $finalResponse;
        }
        $body = $finalResponse->getBody();
        if (!str_contains($body, '</body>')) {
            return $finalResponse;
        }
        $injected = Feedback::injectFeedbackWidget($request, $body);
        if ($injected !== $body) {
            $finalResponse->setBody($injected);
        }
        return $finalResponse;
    }

    /**
     * Inject the dev toolbar into an HTML response when TINA4_DEBUG is on
     * and the path isn't itself a /__dev internal. Pulled out so 404 / 403
     * / 500 error pages still get the toolbar (was missing before — users
     * hitting an unknown route saw a bare error page and assumed the dev
     * admin had broken).
     */
    private static function injectDevToolbar(Request $request, Response $finalResponse, string $matchedPattern = 'none'): Response
    {
        $isDev = DotEnv::isTruthy(DotEnv::getEnv('TINA4_DEBUG', 'false'));
        if (!$isDev) {
            return $finalResponse;
        }
        if (str_starts_with(DevAdmin::gatePath($request->rawPath), '/__dev')) {
            return $finalResponse;
        }
        $contentType = $finalResponse->getContentType() ?? '';
        if (!str_contains($contentType, 'text/html') || $finalResponse->isFile()) {
            return $finalResponse;
        }
        // Do not inject the toolbar for a viewer the /__dev gate would refuse
        // (#279): otherwise the page carries toolbar markup whose stylesheet and
        // script 403. The static assets are still served (DevAdmin::guardRequest
        // exempts them), but an un-admitted peer simply gets no toolbar.
        if (!DevAdmin::toolbarAllowed($request)) {
            return $finalResponse;
        }
        $requestId = Log::getRequestId() ?? '';
        $toolbar = DevAdmin::renderToolbar(
            method: $request->method,
            path: $request->path,
            matchedPattern: $matchedPattern,
            requestId: $requestId,
            routeCount: self::count(),
        );
        $body = $finalResponse->getBody();
        if (str_contains($body, '</body>')) {
            $finalResponse->setBody(str_replace('</body>', $toolbar . "\n</body>", $body));
        } else {
            $finalResponse->setBody($body . $toolbar);
        }
        return $finalResponse;
    }

    /**
     * Get all registered routes as a flat list for CLI/debug.
     *
     * @return array<int, array{method: string, pattern: string, middleware: int, cache: bool, secure: bool}>
     */
    public static function getRoutes(): array
    {
        $list = [];

        foreach (self::$routes as $method => $routes) {
            foreach ($routes as $route) {
                // Derive handler name and module from the callback
                $handler = '';
                $module = '';
                $cb = $route['callback'];
                if ($cb instanceof \Closure) {
                    $ref = new \ReflectionFunction($cb);
                    $file = $ref->getFileName();
                    $handler = $file ? basename($file) . ':' . $ref->getStartLine() : 'Closure';
                    $module = $file ? dirname($file) : '';
                } elseif (is_string($cb)) {
                    $handler = $cb;
                } elseif (is_array($cb) && count($cb) === 2) {
                    $handler = (is_object($cb[0]) ? get_class($cb[0]) : $cb[0]) . '::' . $cb[1];
                }
                $list[] = [
                    'method' => $method,
                    'pattern' => $route['pattern'],
                    'path' => $route['pattern'],
                    'middleware' => count($route['middleware']),
                    'cache' => $route['cache'],
                    'secure' => $route['secure'],
                    // Expose the fluent ->noAuth() flag so consumers (Swagger) can
                    // honour the write-secure-by-default rule. Without this key the
                    // Swagger generator's empty($route['noAuth']) was always true and
                    // a ->noAuth() write route was still documented as requiring auth.
                    'noAuth' => $route['noAuth'] ?? false,
                    // The gate's own rule (routeNeedsToken): a plain write route is
                    // protected though it is not marked secure, and a guarded route
                    // needs a token even when it is also marked noAuth.
                    'auth_required' => self::routeNeedsToken($route, $method),
                    // What routeNeedsToken() reads besides noAuth / secure, so a
                    // consumer (Swagger) can apply the gate's own rule.
                    'roles' => $route['roles'] ?? [],
                    'perms' => $route['perms'] ?? [],
                    'devAdmin' => $route['devAdmin'] ?? false,
                    'handler' => $handler,
                    'module' => $module,
                    'callback' => $route['callback'],
                    'swagger' => $route['swagger'] ?? [],
                ];
                // The route's shape (ADR-0124), for Swagger. Only a route with
                // one carries the key, so every other entry is what it was.
                if (isset($route['accepts'])) {
                    $list[array_key_last($list)]['accepts'] = $route['accepts'];
                }
            }
        }

        // Include WebSocket routes
        foreach (self::$wsRoutes as $wsRoute) {
            $list[] = [
                'method' => 'WS',
                'pattern' => $wsRoute['path'],
                'path' => $wsRoute['path'],
                'middleware' => 0,
                'cache' => false,
                'secure' => $wsRoute['secure'] ?? false,
                'auth_required' => $wsRoute['auth_required'] ?? ($wsRoute['secure'] ?? false),
                'handler' => '',
                'module' => '',
            ];
        }

        return $list;
    }

    /** Alias for getRoutes(). */
    public static function listRoutes(): array
    {
        return self::getRoutes();
    }

    /**
     * Get the number of registered routes (including WebSocket routes).
     */
    public static function count(): int
    {
        $count = 0;
        foreach (self::$routes as $routes) {
            $count += count($routes);
        }
        $count += count(self::$wsRoutes);
        return $count;
    }

    /** Machine-readable error codes for the negotiated JSON envelope (ERR-DEC-02). */
    private const ERROR_CODE_NAMES = [
        401 => 'UNAUTHORIZED', 403 => 'FORBIDDEN', 404 => 'NOT_FOUND',
        405 => 'METHOD_NOT_ALLOWED', 500 => 'INTERNAL_SERVER_ERROR',
    ];

    /**
     * The ONE JSON error envelope for a negotiated 403/404/405/500 (ERR-DEC-02).
     *
     * Reuses the existing `Response::errorResponse()` envelope
     * (`error: true, code, message, status`) already shared by app-level
     * `$response->error()` calls, plus `request_id` for correlation
     * (feature 43, ERR-404-REQUESTID) - the SAME shape Python/Ruby/Node build.
     *
     * @param int $code HTTP status code
     * @param string $message Human-readable message (never the raw exception - CWE-209)
     * @param string $requestId The request's correlation id
     * @return array The JSON-ready error body
     */
    private static function errorJsonBody(int $code, string $message, string $requestId): array
    {
        $body = Response::errorResponse(self::ERROR_CODE_NAMES[$code] ?? ('HTTP_' . $code), $message, $code);
        $body['request_id'] = $requestId;
        return $body;
    }

    /**
     * Render an error page via Frond templates, negotiated on Accept, with a
     * JSON fallback.
     *
     * ERR-DEC-02 (content negotiation, the ONE shared decision reused by
     * 403/404/405/500 - see {@see Request::wantsJson()}): a JSON API client
     * gets the canonical JSON error envelope directly - no template attempt at
     * all. A browser negotiates the HTML page:
     *   1. User override:    src/templates/errors/{code}.twig
     *   2. Framework default: __DIR__/templates/errors/{code}.twig
     *   3. JSON fallback (defensive only - the framework ships a template for
     *      every code this is called with)
     *
     * @param Response $response The response object
     * @param int $code HTTP status code
     * @param string $message Error message (the CWE-209 guard: the 500 caller
     *                        passes a generic message here, never the real
     *                        exception - see extraData's error_message)
     * @param Request $request The incoming request (path + Accept + request id)
     * @param array $extraData Additional template variables (e.g. the 500
     *                        caller forces error_message='' in production)
     * @return Response
     */
    private static function renderError(Response $response, int $code, string $message, Request $request, array $extraData = []): Response
    {
        $requestId = $extraData['request_id'] ?? (Log::getRequestId() ?? '');

        if ($request->wantsJson()) {
            return $response->json(self::errorJsonBody($code, $message, $requestId), $code);
        }

        $templateFile = "errors/{$code}.twig";
        $data = array_merge(
            ['path' => $request->path, 'error_message' => $message, 'request_id' => $requestId],
            $extraData
        );

        // 1. Try user override in src/templates/
        $userTemplateDir = 'src/templates';
        if (is_file($userTemplateDir . '/' . $templateFile)) {
            try {
                $frond = Response::getFrond();
                $html = $frond->render($templateFile, $data);
                return $response->html($html, $code);
            } catch (\Throwable $e) {
                // Fall through to framework default
            }
        }

        // 2. Try framework default in Tina4/templates/
        $frameworkTemplateDir = __DIR__ . '/templates';
        if (is_file($frameworkTemplateDir . '/' . $templateFile)) {
            try {
                $frond = Response::getFrameworkFrond();
                $html = $frond->render($templateFile, $data);
                return $response->html($html, $code);
            } catch (\Throwable $e) {
                // Fall through to JSON
            }
        }

        // 3. JSON fallback (no template found at all)
        return $response->json(self::errorJsonBody($code, $message, $requestId), $code);
    }

    /**
     * Public negotiated-error renderer for callers outside Router (ERR-DEC-02,
     * #342).
     *
     * {@see renderError()} stays private; this is its one cross-class door, used
     * by {@see Middleware::middleware500()}, which owns no renderer of its own.
     * With a Request it negotiates HTML-vs-JSON exactly like the 403/404/405/500
     * paths; with none (a bare/legacy call) it returns the JSON envelope so the
     * old no-request behaviour still holds.
     *
     * @param Response     $response  The response object
     * @param int          $code      HTTP status code
     * @param string       $message   Generic message (never the real exception)
     * @param Request|null $request   The incoming request, or null for JSON-only
     * @param array        $extraData Additional template variables
     * @return Response
     */
    public static function negotiatedError(Response $response, int $code, string $message, ?Request $request = null, array $extraData = []): Response
    {
        // The error replaces the representation, not the response: the old
        // body's Content-Disposition goes (it would save the error page as the
        // download); every other field set so far - a cookie, the request id,
        // security and CORS headers - stays. Same rule in all four frameworks.
        $response->removeHeader('Content-Disposition');
        if ($request === null) {
            $requestId = $extraData['request_id'] ?? (Log::getRequestId() ?? '');
            return $response->json(self::errorJsonBody($code, $message, $requestId), $code);
        }
        return self::renderError($response, $code, $message, $request, $extraData);
    }

    /**
     * Register a WebSocket route.
     *
     * The handler receives ($connection, $message, $event) where:
     *   - $connection is a WebSocketConnection object with send(), broadcast(), close()
     *   - $message is the message payload (null for open/close events)
     *   - $event is 'open', 'message', or 'close'
     *
     * A WebSocket route is PUBLIC by default (mirrors a GET route). It becomes
     * secured — a valid JWT is required on the upgrade — when either:
     *   (a) the handler carries an `@secured` docblock annotation, OR
     *   (b) it is registered with `$secure = true` (imperative form).
     * Both paths set `auth_required` on the route, which the upgrade entry
     * points (Server::handleWebSocketUpgrade and WebSocket::handleNewConnection)
     * enforce via WebSocket::wsAuthorized(). Mirrors Python's @secured() on a WS
     * handler / route["auth_required"].
     *
     * @param string   $path    WebSocket endpoint path (e.g. '/ws/chat')
     * @param callable $handler Handler function
     * @param bool     $secure  Force-secure the route imperatively (default false)
     */
    public static function websocket(string $path, callable $handler, bool $secure = false): void
    {
        $fullPath = self::$groupPrefix . '/' . ltrim($path, '/');
        $fullPath = '/' . trim($fullPath, '/');
        $fullPath = preg_replace('#/+#', '/', $fullPath);

        // Parse the handler docblock for @secured (mirrors addRoute()'s parsing
        // for HTTP routes). Either the docblock OR the imperative $secure flag
        // marks the route as requiring auth on the upgrade.
        if (!$secure) {
            try {
                $ref = new \ReflectionFunction($handler);
                $doc = $ref->getDocComment();
                if ($doc !== false && preg_match('/@secured\b/i', $doc)) {
                    $secure = true;
                }
            } catch (\Throwable) {
                // Not a closure or reflection failed — leave public.
            }
        }

        // Replace in place when the same path is re-registered (latest wins) so
        // a DevReload re-register doesn't append a stale duplicate.
        $entry = [
            'path' => $fullPath,
            'handler' => $handler,
            'secure' => $secure,
            'auth_required' => $secure,
        ];
        foreach (self::$wsRoutes as $index => $existing) {
            if ($existing['path'] === $fullPath) {
                self::$wsRoutes[$index] = $entry;
                return;
            }
        }
        self::$wsRoutes[] = $entry;
    }

    /**
     * Get all registered WebSocket routes.
     *
     * @return array<int, array{path: string, handler: callable}>
     */
    public static function getWebSocketRoutes(): array
    {
        return self::$wsRoutes;
    }

    /**
     * Match a WebSocket path against registered routes, extracting {param}
     * values. Mirrors Python's Router.match_ws so `/ws/rtc/{room}` and
     * `/ws/chat/{channel}` work on the built-in server (which previously matched
     * WS routes by exact string equality and could not carry path params).
     *
     * @return array{0: ?array, 1: array<string,string>} [route, params]
     */
    public static function matchWebSocket(string $path): array
    {
        $path = self::matchablePath($path);
        foreach (self::$wsRoutes as $route) {
            // Fast path: exact match (no params) — keeps prior behaviour.
            if ($route['path'] === $path) {
                return [$route, []];
            }
            if (!str_contains($route['path'], '{') && !str_contains($route['path'], '*')) {
                continue;
            }
            $compiled = self::compilePath($route['path']);
            if (preg_match($compiled['regex'], $path, $m)) {
                $params = [];
                foreach ($compiled['paramNames'] as $name) {
                    if (isset($m[$name])) {
                        $params[$name] = rawurldecode($m[$name]);
                    }
                }
                return [$route, $params];
            }
        }
        return [null, []];
    }

    /**
     * Reset all routes (for testing).
     */
    public static function clear(): void
    {
        self::$routes = [];
        self::$wsRoutes = [];
        self::$groupPrefix = '';
        self::$groupMiddleware = [];
        self::$lastRouteIndex = null;
        self::$lastRouteMethod = null;
        self::$lastRouteTargets = [];
        self::$basePath = '.';
        self::$resolvedStringMiddleware = [];
    }

    /**
     * Register a route.
     */
    private static function addRoute(string $method, string $path, callable $handler, array $swagger = [], array $middleware = [], ?string $template = null): self
    {
        $fullPath = self::$groupPrefix . '/' . ltrim($path, '/');
        $fullPath = '/' . trim($fullPath, '/');

        // Avoid double slashes
        $fullPath = preg_replace('#/+#', '/', $fullPath);

        // Parse the path into a regex
        $parsed = self::compilePath($fullPath);

        if (!isset(self::$routes[$method])) {
            self::$routes[$method] = [];
        }

        // Parse docblock annotations on the callback for @noauth / @secured /
        // @maxBodySize <bytes>
        $noAuth = false;
        $secure = false;
        $doc = false;
        try {
            $ref = new \ReflectionFunction($handler);
            $doc = $ref->getDocComment();
            if ($doc !== false) {
                if (preg_match('/@noauth\b/i', $doc)) {
                    $noAuth = true;
                }
                if (preg_match('/@secured\b/i', $doc)) {
                    $secure = true;
                }
            }
        } catch (\Throwable) {
            // Not a closure or reflection failed — ignore
        }
        // Outside the try: a bad value is refused at registration, not ignored.
        $maxBodySize = $doc === false ? null : self::docblockBodyLimit($doc);

        $entry = [
            'pattern' => $fullPath,
            'regex' => $parsed['regex'],
            'paramNames' => $parsed['paramNames'],
            'paramTypes' => $parsed['paramTypes'],
            'callback' => $handler,
            'middleware' => array_merge(self::$groupMiddleware, $middleware),
            'cache' => false,
            'secure' => $secure,
            'noAuth' => $noAuth,
            'maxBodySize' => $maxBodySize,
            'devAdmin' => self::$registeringDevAdmin,
            'catchAll' => $parsed['catchAll'],
            'catchAllName' => $parsed['catchAllName'],
            'swagger' => $swagger,
            'template' => $template,
        ];

        // Replace in place when the same (method, path) is registered again —
        // latest wins. Without this, a re-loaded route file (DevReload editing
        // an existing handler) would APPEND a duplicate and matchInTable would
        // keep returning the FIRST (stale) entry, so the edit never takes
        // effect. Distinct paths keep their original slot, so order and
        // first-match behaviour are preserved.
        $existingIndex = null;
        foreach (self::$routes[$method] as $index => $existing) {
            if ($existing['pattern'] === $fullPath) {
                $existingIndex = $index;
                break;
            }
        }

        if ($existingIndex !== null) {
            self::$routes[$method][$existingIndex] = $entry;
            self::$lastRouteIndex = $existingIndex;
        } else {
            self::$routes[$method][] = $entry;
            self::$lastRouteIndex = count(self::$routes[$method]) - 1;
        }

        self::$lastRouteMethod = $method;
        self::$lastRouteTargets = [[$method, self::$lastRouteIndex]];

        return new self();
    }

    /**
     * Compile a route path pattern into a regex.
     *
     * Supports:
     *   {param}     — named parameter (matches one path segment)
     *   {param:.*}  — catch-all parameter (matches remaining path)
     *
     * @return array{regex: string, paramNames: array<string>, catchAll: bool, catchAllName: string|null}
     */
    /**
     * Honour TINA4_TEMPLATE_ROUTING=off|false|0|no|disabled as an explicit
     * kill switch.
     *
     * Default: enabled. Drop a file in src/templates/pages/ and it serves at
     * the matching URL — the zero-config Tina4 convention. Operators who want
     * explicit-only routing can set TINA4_TEMPLATE_ROUTING=off and every URL
     * must be registered via Router::get / Router::post (or be a static file).
     */
    public static function isTemplateAutoRoutingEnabled(): bool
    {
        $val = strtolower(trim((string) DotEnv::getEnv('TINA4_TEMPLATE_ROUTING', 'on')));
        return !in_array($val, ['off', 'false', '0', 'no', 'disabled'], true);
    }

    /**
     * Reset the template cache. Used by tests so each test sees a fresh scan.
     */
    public static function resetTemplateCache(): void
    {
        self::$templateCache = null;
    }

    /**
     * Resolve a URL path to a template file in src/templates/pages/.
     *
     * Only files inside src/templates/pages/ auto-route from a URL. Anything
     * in src/templates/ outside pages/ (partials, layouts, base.twig, errors,
     * components) is never served standalone.
     *
     * Dev mode: checks filesystem every time for live changes.
     * Production: uses a cached lookup built once at startup.
     *
     * The whole feature can be turned off with TINA4_TEMPLATE_ROUTING=off.
     */
    public static function resolveTemplate(string $path): ?string
    {
        if (!self::isTemplateAutoRoutingEnabled()) {
            return null;
        }

        $cleanPath = trim($path, '/');
        if ($cleanPath === '') {
            $cleanPath = 'index';
        }

        // ADR-0082: a "." or ".." segment (or a backslash) could walk out of
        // pages/ - the only directory that auto-routes. Refuse it outright.
        if (str_contains($cleanPath, '\\')) {
            return null;
        }
        foreach (explode('/', $cleanPath) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
        }

        $isDev = DotEnv::isTruthy(DotEnv::getEnv('TINA4_DEBUG', 'false'));

        if ($isDev) {
            // Skip underscore-prefixed segments even within pages/ — they're
            // private by Hugo/Jekyll convention (helpers, fragments) and
            // shouldn't auto-serve.
            foreach (explode('/', $cleanPath) as $segment) {
                if (str_starts_with($segment, '_')) {
                    return null;
                }
            }
            $pagesDir = (self::$basePath ?: getcwd())
                . DIRECTORY_SEPARATOR . 'src'
                . DIRECTORY_SEPARATOR . 'templates'
                . DIRECTORY_SEPARATOR . self::TEMPLATE_PAGES_DIR;
            foreach (['.twig', '.html'] as $ext) {
                if (is_file($pagesDir . DIRECTORY_SEPARATOR . $cleanPath . $ext)) {
                    return self::TEMPLATE_PAGES_DIR . '/' . $cleanPath . $ext;
                }
            }
            return null;
        }

        // Production: use cached lookup
        if (self::$templateCache === null) {
            self::buildTemplateCache();
        }
        return self::$templateCache[$cleanPath] ?? null;
    }

    /**
     * Build the template cache by scanning src/templates/pages/ once.
     *
     * Only files under pages/ are eligible — partials, layouts, base.twig,
     * errors etc remain renderable via $response->render() but never
     * auto-serve from a URL. Files starting with _ are skipped (private).
     *
     * Maps URL paths to template paths relative to src/templates/
     * (e.g. 'about' => 'pages/about.twig').
     */
    public static function buildTemplateCache(): void
    {
        self::$templateCache = [];
        $pagesDir = (self::$basePath ?: getcwd())
            . DIRECTORY_SEPARATOR . 'src'
            . DIRECTORY_SEPARATOR . 'templates'
            . DIRECTORY_SEPARATOR . self::TEMPLATE_PAGES_DIR;
        if (!is_dir($pagesDir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($pagesDir, \RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $ext = $file->getExtension();
            if ($ext !== 'twig' && $ext !== 'html') {
                continue;
            }
            $relInsidePages = ltrim(str_replace($pagesDir, '', $file->getPathname()), DIRECTORY_SEPARATOR);
            $relInsidePages = str_replace(DIRECTORY_SEPARATOR, '/', $relInsidePages);

            // Skip private files even within pages/ (e.g. pages/_helper.twig)
            $skip = false;
            foreach (explode('/', $relInsidePages) as $segment) {
                if (str_starts_with($segment, '_')) {
                    $skip = true;
                    break;
                }
            }
            if ($skip) {
                continue;
            }

            $urlPath = preg_replace('/\.(twig|html)$/', '', $relInsidePages);
            // First match wins (.twig takes priority over .html)
            if (!isset(self::$templateCache[$urlPath])) {
                self::$templateCache[$urlPath] = self::TEMPLATE_PAGES_DIR . '/' . $relInsidePages;
            }
        }
    }

    /**
     * Supported typed-parameter constraints. Keys are the type name written
     * in the route pattern (e.g. ``{id:int}``); values are the regex fragment
     * that the param must match. Mirrored verbatim in tina4-python /
     * tina4-ruby / tina4-nodejs for cross-framework parity.
     *
     * Any type name not in this table raises ``InvalidArgumentException`` at
     * route registration — we never silently fall through to the default
     * matcher, because a typo like ``{id:inetger}`` would otherwise match
     * anything and create a security footgun (see tina4-book#125).
     */
    private const PARAM_TYPE_PATTERNS = [
        'string'  => '[^/]+',                                            // default, any non-slash segment
        'int'     => '\d+',
        'integer' => '\d+',
        'float'   => '[\d.]+',
        'number'  => '[\d.]+',
        'alpha'   => '[A-Za-z]+',                                        // letters only
        'alnum'   => '[A-Za-z0-9]+',                                     // letters + digits
        'slug'    => '[a-z0-9-]+',                                       // URL slug
        'uuid'    => '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}',
        'path'    => '.+',                                               // greedy — matches remaining path
        '.*'      => '.+',
    ];

    private static function compilePath(string $path): array
    {
        $paramNames = [];
        $paramTypes = [];
        $catchAll = false;
        $catchAllName = null;
        $regexParts = [];

        // Segment-by-segment, matching Python's/Ruby's compiler (the fix for
        // tina4-book real-bug audit, 3.13.99): a LITERAL segment is quoted
        // with preg_quote so every character in it -- ( ) . + ? [ { etc. --
        // matches only itself. Before this, the whole $path string was
        // scanned for {param} once and everything else passed through
        // UNESCAPED into the final regex, so a literal regex metacharacter in
        // a path silently changed what the compiled pattern matched: e.g.
        // registering `/blocked-xss(1)` compiled the trailing `(1)` as a
        // capture group, so the exact literal path it was registered for
        // 404'd (`preg_match` required the URL WITHOUT the parens). Only the
        // {name}/{name:type} placeholder syntax below still becomes a regex
        // capture group; every other character, in every other segment, is
        // now matched literally.
        $segments = explode('/', trim($path, '/'));
        foreach ($segments as $segment) {
            // Bare wildcard: matches the remainder of the path. Mirrors
            // Python, which also breaks out on the first bare `*` segment
            // wherever it appears (in practice always the last one).
            if ($segment === '*') {
                $paramNames[] = '*';
                $catchAll = true;
                $catchAllName = '*';
                $regexParts[] = '(?P<__wildcard__>.+)';
                break;
            }

            if (preg_match('#^\{([a-zA-Z_][a-zA-Z0-9_]*)(?::([a-zA-Z.*]+))?\}$#', $segment, $m)) {
                $name = $m[1];
                $type = $m[2] ?? 'string';

                if (!array_key_exists($type, self::PARAM_TYPE_PATTERNS)) {
                    $valid = array_filter(array_keys(self::PARAM_TYPE_PATTERNS), fn($k) => $k !== '.*');
                    sort($valid);
                    throw new \InvalidArgumentException(
                        "Unknown param type '{$type}' in route '{$path}'. " .
                        "Valid types: " . implode(', ', $valid) . "."
                    );
                }

                $paramNames[] = $name;
                $paramTypes[$name] = $type;

                if ($type === 'path' || $type === '.*') {
                    $catchAll = true;
                    $catchAllName = $name;
                }

                $regexParts[] = '(?P<' . $name . '>' . self::PARAM_TYPE_PATTERNS[$type] . ')';
                continue;
            }

            // Literal segment -- quote every regex metacharacter (and the
            // `#` delimiter this class compiles with) so it matches itself
            // only.
            $regexParts[] = preg_quote($segment, '#');
        }

        // D: `$` anchors at the very end only. Without it `$` also matches
        // before a trailing newline, so "/admin<LF>" reached the /admin route.
        $regex = '#^/' . implode('/', $regexParts) . '$#D';

        return [
            'regex' => $regex,
            'paramNames' => $paramNames,
            'paramTypes' => $paramTypes,
            'catchAll' => $catchAll,
            'catchAllName' => $catchAllName,
        ];
    }

    /**
     * Check if the last route was registered via any().
     */
    private function wasAnyRoute(): bool
    {
        if (self::$lastRouteMethod === null || self::$lastRouteIndex === null) {
            return false;
        }

        $pattern = self::$routes[self::$lastRouteMethod][self::$lastRouteIndex]['pattern'];

        // Check if the same pattern exists for all methods
        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            if ($this->findMatchingRoute($method, $pattern) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * Find the index of a route by method and pattern.
     */
    private function findMatchingRoute(string $method, string $pattern): ?int
    {
        if (!isset(self::$routes[$method])) {
            return null;
        }

        foreach (self::$routes[$method] as $idx => $route) {
            if ($route['pattern'] === $pattern) {
                return $idx;
            }
        }

        return null;
    }
}
