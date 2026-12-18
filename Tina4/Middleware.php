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
 * Standardized middleware orchestrator.
 *
 * Middleware classes follow a simple convention:
 *   - Static methods named `before*` run BEFORE the route handler
 *   - Static methods named `after*` run AFTER the route handler
 *   - Each method receives ($request, $response)
 *
 * RETURN-VALUE TABLES (ADR-0045, amended 2026-12-08) - before* and after*
 * hooks read a hook's return value through DIFFERENT tables, at every scope
 * (global, pre-match and per-route) and through both entry points (this
 * orchestrator and Router::dispatch):
 *
 *   BEFORE  | a Response object       | answer with it and stop, at ANY status
 *           | false                   | stop; a response still at its default
 *           |                         | 200/empty becomes the canonical 403
 *           | null                    | continue
 *           | [$request, $response]   | continue. It does NOT rebind: hooks mutate
 *           | (the framework's own)   | the framework request and response in place
 *           | anything else           | protocol error: logged, clean 500, stop
 *
 *   After a null or pair return, a response at 400 or more stops the chain and
 *   is sent as it stands - a documented fail-closed rule.
 *
 *   AFTER   | a Response object       | replaces the current response
 *           | null                    | keeps it
 *           | [$request, $response]   | keeps it, and logs a warning once per hook
 *           | (the framework's own)   |
 *           | anything else (false    | protocol error: logged, clean 500
 *           | included)               |
 *
 *   The after chain never stops: every remaining after* hook still runs, and
 *   there is no status rule (a 4xx is what an after* hook exists to decorate).
 *
 * Ordering rule (deterministic — never alphabetical):
 *
 *   - Across middleware CLASSES: REGISTRATION order — the order they were
 *     attached via Middleware::use() / ->middleware() / Router::group(). This
 *     is just the natural iteration of the middleware list (unchanged).
 *   - Within a single CLASS: DEFINITION order — before* / after* methods run in
 *     the order they appear in the class body.
 *   - Across a class HIERARCHY: BASE FIRST, then the subclass's own hooks, so a
 *     base class's setup cannot be preceded by the subclass code that depends
 *     on it (see {@see discoverMethods()}).
 *
 * before* always runs before the route handler, after* after.
 *
 * Usage:
 *   // Register global middleware (applied to every request)
 *   Middleware::use(CorsMiddleware::class);
 *   Middleware::use(RateLimiter::class);
 *
 *   // Or via Router shorthand
 *   Router::use(CorsMiddleware::class);
 *
 *   // Run middleware programmatically
 *   [$request, $response] = Middleware::runBefore([CorsMiddleware::class], $request, $response);
 *   [$request, $response] = Middleware::runAfter([RequestLogger::class], $request, $response);
 */
class Middleware
{
    /** @var array<string> Fully-qualified class names of global middleware */
    private static array $globalMiddleware = [];

    /** @var array<string, true> After hooks already warned about returning the pair */
    private static array $pairWarned = [];

    /**
     * Register a middleware class to run on every request.
     *
     * @param string $class Fully-qualified class name (e.g. \Tina4\Middleware\CorsMiddleware::class)
     */
    public static function use(string $class): void
    {
        if (!in_array($class, self::$globalMiddleware, true)) {
            self::$globalMiddleware[] = $class;
        }
    }

    /**
     * Run all `before*` methods from the given middleware classes.
     *
     * Methods run in DEFINITION order within a class, BASE class first across a
     * hierarchy, and REGISTRATION order across classes (see
     * {@see discoverMethods()}); before* always runs before the route handler.
     *
     * Return values are read per the BEFORE table on this class
     * ({@see applyBeforeResult()}): a Response ends the chain at any status,
     * `false` ends it with the response as set (403 when still default), null
     * and the framework's own [$request, $response] pair continue, and after
     * those a status of 400 or more ends it. Anything else is a logged 500.
     *
     * A before* method that THROWS is caught, LOGGED, and converted to a
     * clean 500 (see {@see middleware500()}) — it never crashes the worker /
     * leaks an unhandled exception. The throw also short-circuits (handler
     * skipped), exactly like a 4xx short-circuit.
     *
     * @param array<string> $middlewareClasses Fully-qualified class names
     * @param Request $request
     * @param Response $response
     * @param callable|null $renderForbidden Builds the fallback 403 as
     *        fn(Request, Response): Response - see {@see applyBeforeResult()}.
     *        The Router passes its own negotiated error renderer (ERR-DEC-01/
     *        ERR-DEC-02) so a GLOBAL class-based middleware denial looks like
     *        every other error page, same as the per-route/closure path.
     * @return array{0: Request, 1: Response, 2: Response|null} The (possibly
     *         replaced) request and response, plus the response that ended the
     *         chain — null when every hook ran. A caller destructuring
     *         `[$request, $response]` is unaffected; the dispatcher reads the
     *         third element because a 302 or a plain 200 Response is a
     *         short-circuit no status check could recognise.
     */
    public static function runBefore(
        array $middlewareClasses,
        Request $request,
        Response $response,
        ?callable $renderForbidden = null
    ): array {
        foreach ($middlewareClasses as $class) {
            // Fail CLOSED: a registered middleware that cannot be found was
            // meant to guard this request, so the request stops here.
            if (!class_exists($class)) {
                $response = self::missing500($response, $class, $request);
                return [$request, $response, $response];
            }
            if (!self::hasHooks($class)) {
                $response = self::hookless500($response, $class, $request);
                return [$request, $response, $response];
            }
            $methods = self::discoverMethods($class, 'before');

            foreach ($methods as $method) {
                try {
                    $result = $class::$method($request, $response);
                } catch (\Throwable $error) {
                    // Throwing before* → logged clean 500, short-circuit.
                    $response = self::middleware500($response, $class, $method, $error, $request);
                    return [$request, $response, $response];
                }

                $stop = self::applyBeforeResult($result, $request, $response, $class, $method, $renderForbidden);
                if ($stop !== null) {
                    return [$request, $stop, $stop];
                }
            }
        }

        return [$request, $response, null];
    }

    /**
     * Run all `after*` methods from the given middleware classes.
     *
     * Methods run in DEFINITION order within a class, BASE class first across a
     * hierarchy, and REGISTRATION order across classes; after* always runs
     * after the route handler.
     *
     * AFTER-ON-4xx RULE (documented + consistent across all 4 frameworks):
     * after* methods ALWAYS run, even when a before* short-circuited with
     * status >= 400 and the handler was skipped — so after-middleware can
     * still add headers / logging on error responses. Every dispatch path that
     * matched a route finishes through the after pass, short-circuited or not.
     * The legacy ">= 400 ends the chain" path is deliberately NOT applied here:
     * a 4xx response is precisely what an after* hook exists to decorate.
     *
     * Return values are read per the AFTER table on this class
     * ({@see applyAfterResult()}): a returned Response replaces the current
     * one, null keeps it, so does the framework's own pair (with a logged
     * warning), and anything else is a logged 500. None of them ends
     * the after pass.
     *
     * An after* method that THROWS is caught, LOGGED, and converted to a
     * clean 500; the remaining after* methods STILL run (they may add
     * headers/logging), so one broken after* never silences the others.
     *
     * @param array<string> $middlewareClasses Fully-qualified class names
     * @param Request $request
     * @param Response $response
     * @param callable|null $renderForbidden Builds the fallback 403 - see
     *        {@see runBefore()} and {@see applyBeforeResult()}.
     * @return array{0: Request, 1: Response, 2: null} The request and the
     *         (possibly replaced) response; the third element is always null,
     *         because no after* return value ends the pass.
     */
    public static function runAfter(
        array $middlewareClasses,
        Request $request,
        Response $response,
        ?callable $renderForbidden = null
    ): array {
        foreach ($middlewareClasses as $class) {
            $methods = self::discoverMethods($class, 'after');

            foreach ($methods as $method) {
                try {
                    $result = $class::$method($request, $response);
                } catch (\Throwable $error) {
                    // Throwing after* → logged clean 500, keep running the rest.
                    $response = self::middleware500($response, $class, $method, $error, $request);
                    continue;
                }

                $response = self::applyAfterResult($result, $request, $response, $class, $method);
            }
        }

        return [$request, $response, null];
    }

    /**
     * Apply the BEFORE table (ADR-0045, amended) to one before* hook's result.
     *
     * The single place the before table is implemented, so the orchestrator
     * above and the Router's per-route class hooks can never read a hook's
     * return value two different ways.
     *
     * @param mixed         $result          Whatever the hook returned
     * @param Request       $request         The framework request (never rebound)
     * @param Response      $response        The framework response (never rebound)
     * @param string        $class           The middleware class, named in a protocol-error log line
     * @param string        $method          The hook, named in a protocol-error log line
     * @param callable|null $renderForbidden Builds the fallback 403 as
     *        fn(Request, Response): Response. The Router passes its own error
     *        renderer so a middleware 403 looks like every other error page;
     *        the default is the canonical JSON envelope.
     * @return Response|null The response that ends the chain, or null to continue
     */
    public static function applyBeforeResult(
        mixed $result,
        Request $request,
        Response $response,
        string $class,
        string $method,
        ?callable $renderForbidden = null
    ): ?Response {
        if ($result instanceof Response) {
            return $result;
        }
        if ($result === false) {
            return self::refuse($request, $response, $renderForbidden);
        }
        if ($result === null || self::isOwnPair($result, $request, $response)) {
            // Fail closed: a hook that left 400 or more has refused the request.
            return $response->getStatusCode() >= 400 ? $response : null;
        }
        return self::protocolError($response, $class, $method, $result, $request);
    }

    /**
     * Apply the AFTER table (ADR-0045) to one after* hook's result.
     *
     * Nothing here ends the after pass: an after* hook cannot cancel cleanup
     * owed to the other layers, so the remaining hooks always run.
     *
     * @param mixed    $result   Whatever the hook returned
     * @param Request  $request  The framework request, for 500 negotiation
     * @param Response $response The current response
     * @param string   $class    The middleware class, named in a protocol-error log line
     * @param string   $method   The hook, named in a protocol-error log line
     * @return Response The response the remaining after* hooks see
     */
    public static function applyAfterResult(
        mixed $result,
        Request $request,
        Response $response,
        string $class,
        string $method
    ): Response {
        if ($result instanceof Response) {
            return $result;
        }
        if ($result === null) {
            return $response;
        }
        if (self::isOwnPair($result, $request, $response)) {
            // What every after* hook was told to return before 3.13.171. It says
            // the same thing as null, so it keeps the response (ADR-0045,
            // amended 2026-12-18); the log asks for the current form, once.
            self::warnPair($class, $method);
            return $response;
        }
        return self::protocolError($response, $class, $method, $result, $request);
    }

    /**
     * Log the older after-hook return form, once per hook per process.
     *
     * @param string $class  The middleware class
     * @param string $method The after* hook that returned the pair
     */
    private static function warnPair(string $class, string $method): void
    {
        if (isset(self::$pairWarned["{$class}::{$method}"])) {
            return;
        }
        self::$pairWarned["{$class}::{$method}"] = true;
        $short = (new \ReflectionClass($class))->getShortName();
        Log::warning("Middleware {$short}.{$method} returned the request/response pair; the response was kept. "
            . 'An after hook returns null, or a Response to replace it (ADR-0045).');
    }

    /**
     * Whether the dispatcher finds any before* / after* hook on the class.
     *
     * @param string $class Fully-qualified class name
     */
    public static function hasHooks(string $class): bool
    {
        return self::discoverMethods($class, 'before') !== [] || self::discoverMethods($class, 'after') !== [];
    }

    /**
     * Refuse a middleware class that would never run, at boot (ADR-0123).
     *
     * A guard whose hook is misnamed, or not `public static`, is never called, so
     * the route it was attached to was served to everybody. Covers the global
     * middleware and every route's own. A name that resolves to no class keeps its
     * own rule: the request is refused ({@see missing500()}).
     *
     * @throws MiddlewareConfigError Naming the class, where it is used and what it has
     */
    public static function assertHooks(): void
    {
        $used = array_fill_keys(self::$globalMiddleware, 'global') + Router::classMiddlewareInUse();
        foreach ($used as $class => $where) {
            if (class_exists($class) && !self::hasHooks($class)) {
                throw self::hooklessError($class, $where);
            }
        }
    }

    /**
     * The error for a class nothing would ever call, naming what it does have.
     *
     * @param string $class Fully-qualified class name
     * @param string $where The route it is attached to, or "global"; '' when unknown
     */
    private static function hooklessError(string $class, string $where = ''): MiddlewareConfigError
    {
        $found = array_slice(get_class_methods($class), 0, 5);
        return new MiddlewareConfigError(
            'Middleware ' . (new \ReflectionClass($class))->getShortName() . ($where === '' ? '' : " ({$where})")
            . ' has no public static before* or after* hook, so it would never run and would guard nothing. '
            . 'Name a hook such as beforeCheck'
            . ($found === [] ? '.' : '; its methods are: ' . implode(', ', $found) . '.')
        );
    }

    /**
     * Build the 500 for a class without a hook that the boot did not see: one
     * registered later, or dispatched without App::start(). It must not open the
     * route. Same log line and generic body as {@see middleware500()}.
     *
     * @param Response     $response The response to build the 500 on
     * @param string       $class    The middleware class
     * @param Request|null $request  The request, for HTML/JSON negotiation
     */
    public static function hookless500(Response $response, string $class, ?Request $request = null): Response
    {
        return self::middleware500($response, $class, 'before*', self::hooklessError($class), $request);
    }

    /**
     * Apply the legacy two-argument FILTER table to a callable middleware's result.
     *
     * A callable attached to a route (`fn($request, $response) => ...`) is not a
     * class hook, so ADR-0045's tables do not govern it: a Response answers,
     * `false` refuses (403 when the response is still default), a pair rebinds,
     * and anything else (`true` included) continues. The filter form is slated
     * for removal with Feature 33; until then its meaning is unchanged.
     *
     * @param mixed         $result          Whatever the callable returned
     * @param Request       $request         Rebound by the [$request, $response] form
     * @param Response      $response        Rebound by the [$request, $response] form
     * @param callable|null $renderForbidden Builds the fallback 403
     * @return Response|null The response that ends the chain, or null to continue
     */
    public static function applyFilterResult(
        mixed $result,
        Request &$request,
        Response &$response,
        ?callable $renderForbidden = null
    ): ?Response {
        if ($result instanceof Response) {
            return $result;
        }
        if ($result === false) {
            return self::refuse($request, $response, $renderForbidden);
        }
        if (is_array($result) && count($result) >= 2) {
            [$request, $response] = $result;
        }
        return null;
    }

    /**
     * The `false` row: send the response as set, or the 403 a bare "no" means.
     *
     * @param Request       $request         The request, for the 403's negotiation
     * @param Response      $response        The response the middleware left
     * @param callable|null $renderForbidden Builds the fallback 403
     * @return Response The response that ends the chain
     */
    private static function refuse(Request $request, Response $response, ?callable $renderForbidden): Response
    {
        if ($response->getStatusCode() === 200 && $response->getBody() === '') {
            // ERR-DEC-01/ERR-DEC-02: every real caller passes its negotiated
            // renderer (see Router::renderForbidden -> renderError). This
            // canonical-envelope fallback only fires for a caller that
            // supplies none, so even that path matches the agreed
            // {error,code,message,status} shape instead of a bespoke one.
            return $renderForbidden !== null
                ? $renderForbidden($request, $response)
                : $response->json(Response::errorResponse('FORBIDDEN', 'Forbidden', 403), 403);
        }
        return $response;
    }

    /**
     * True for the framework's own [$request, $response] pair.
     *
     * A pair carrying any other object is not a continue: it used to rebind,
     * and silently ignoring a hook that hands back a different response (a 401
     * it built) would send the request on to the handler - fail open.
     *
     * @param mixed    $result   The hook's return value
     * @param Request  $request  The framework request
     * @param Response $response The framework response
     * @return bool True when $result is exactly [$request, $response]
     */
    private static function isOwnPair(mixed $result, Request $request, Response $response): bool
    {
        return is_array($result) && count($result) === 2 && array_is_list($result)
            && $result[0] === $request && $result[1] === $response;
    }

    /**
     * Log a hook return outside its table and answer the negotiated 500.
     *
     * @param Response     $response The response to build the 500 on
     * @param string       $class    The middleware class
     * @param string       $method   The hook that returned the value
     * @param mixed        $result   The value it returned
     * @param Request|null $request  The request, for HTML/JSON negotiation
     * @return Response The 500
     */
    private static function protocolError(Response $response, string $class, string $method, mixed $result, ?Request $request): Response
    {
        $before = str_starts_with($method, 'before');
        $allowed = $before ? 'a Response, false, null or the [$request, $response] pair' : 'a Response or null';
        // A \TypeError, logged by middleware500() as "raised TypeError: middleware
        // protocol error ...". Never thrown to the caller.
        $error = new \TypeError(sprintf(
            'middleware protocol error: returned %s; a %s hook returns %s (ADR-0045)',
            get_debug_type($result),
            $before ? 'before' : 'after',
            $allowed,
        ));
        return self::middleware500($response, $class, $method, $error, $request);
    }

    /**
     * Produce the deterministic, logged clean 500 for a middleware that threw.
     *
     * Logs via Log::error with the class + method + error type/message, then
     * answers a clean 500 through the SAME negotiation every other framework
     * error uses (ERR-DEC-02, #342): errors/500.twig for a browser, the JSON
     * envelope {error, code, message, status, request_id} for an API client —
     * the real exception kept out of the body (CWE-209). It used to return an
     * unconditional {"error":"Internal Server Error","status":500} JSON body, so
     * a browser whose middleware threw got raw JSON instead of the 500 page and
     * no request_id. $request is optional only for backward compatibility; the
     * framework always passes it, and without it the JSON envelope is used.
     * Python's Middleware.middleware_500 is the twin. Public so the Router's
     * per-route middleware dispatch shares the exact same 500 contract.
     *
     * @param string       $class   Middleware class name (or a short label like "Closure")
     * @param string       $method  The before* / after* method that threw
     * @param Request|null $request The incoming request (for Accept negotiation + request id)
     */
    public static function middleware500(Response $response, string $class, string $method, \Throwable $error, ?Request $request = null): Response
    {
        $shortClass = class_exists($class)
            ? (new \ReflectionClass($class))->getShortName()
            : $class;
        $shortError = (new \ReflectionClass($error))->getShortName();
        try {
            Log::error(sprintf(
                'Middleware %s.%s raised %s: %s',
                $shortClass,
                $method,
                $shortError,
                $error->getMessage(),
            ));
        } catch (\Throwable) {
            // Logging must never block the 500 we owe the client.
        }
        // CWE-209: generic message + forced-empty error_message — the real
        // exception stays in the log, never in the body (either representation).
        return Router::negotiatedError($response, 500, 'Internal Server Error', $request, ['error_message' => '']);
    }

    /**
     * Build the 500 for a middleware that is attached but cannot be found.
     *
     * Middleware is attached to guard a request (authentication, CSRF, rate
     * limiting), so a name that resolves to nothing must never let the request
     * through unguarded: the failure is logged as an error and the handler is
     * not run. Same generic body as {@see middleware500()} (CWE-209).
     *
     * @param Response     $response The response to build the 500 on
     * @param string       $name     The middleware name or type that was not found
     * @param Request|null $request  The request, for HTML/JSON negotiation
     * @return Response The 500 response
     */
    public static function missing500(Response $response, string $name, ?Request $request = null): Response
    {
        try {
            Log::error("Middleware not found: {$name}. The request was refused; fix the name or load the class.");
        } catch (\Throwable) {
            // Logging must never block the 500 we owe the client.
        }
        return Router::negotiatedError($response, 500, 'Internal Server Error', $request, ['error_message' => '']);
    }

    /**
     * Get all globally registered middleware class names.
     *
     * @return array<string>
     */
    public static function getGlobal(): array
    {
        return self::$globalMiddleware;
    }

    /**
     * Global middleware that runs BEFORE route matching.
     *
     * A middleware opts in with `public static bool $preMatch = true`.
     * Everything else runs AFTER matching, where the matched route's metadata
     * is readable.
     *
     * This REPLACES a hardcoded `is_a(..., CorsMiddleware::class)` check in the
     * dispatcher, which ran the whole global set before matching and singled
     * CORS out by class name. That only ever worked here because PHP's
     * CsrfMiddleware is attached per-route rather than globally - a placement
     * difference nobody had written down, and one the other three do not share.
     *
     * NOT named `$beforeMatch` - hook discovery treats every `before*` member
     * as a middleware hook.
     *
     * @return array<int, class-string> Middleware to run before matching
     */
    public static function getPreMatch(): array
    {
        return array_values(array_filter(
            self::$globalMiddleware,
            static fn($c) => class_exists($c)
                && (bool) (new \ReflectionClass($c))->getStaticPropertyValue('preMatch', false)
        ));
    }

    /**
     * Global middleware that runs AFTER matching. This is the default.
     *
     * @return array<int, class-string> Middleware to run after matching
     */
    public static function getPostMatch(): array
    {
        // A class that cannot be found stays in this (default) group, where
        // runBefore() refuses the request rather than skipping it.
        return array_values(array_filter(
            self::$globalMiddleware,
            static fn($c) => !class_exists($c)
                || !(bool) (new \ReflectionClass($c))->getStaticPropertyValue('preMatch', false)
        ));
    }

    /**
     * Reset all global middleware (for testing).
     */
    public static function reset(): void
    {
        self::$globalMiddleware = [];
        // The CORS policy App::start() resolved goes with its registration.
        Middleware\CorsPolicy::forget();
    }

    /**
     * Discover public static methods matching the prefix, BASE class first and
     * in source DEFINITION order within each class (never alphabetical).
     *
     * A hook a class inherits runs BEFORE the hooks that class adds, so a base
     * class can establish what its subclasses build on. `get_class_methods()`
     * alone cannot give that order: it lists the class's OWN methods first and
     * the inherited ones after (verified on PHP 8.5.7), which is derived-first
     * — the reverse. The class hierarchy is therefore walked from the most
     * distant ancestor down to the class itself, taking only the methods each
     * class DECLARES, so declaration order survives within a class and the
     * inheritance order is explicit rather than assumed. An override keeps the
     * position of the base declaration it replaces.
     *
     * Sorting is deliberately absent — pre-3.13.38 this sort()ed alphabetically,
     * which made cross-method order surprising and diverged from the order the
     * developer wrote.
     *
     * Public so the live dispatcher, the orchestrator, and the regression
     * tests all share ONE ordering rule (parity with Python's
     * Middleware._discover_methods, which walks a reversed MRO for the same
     * reason).
     *
     * @param string $class Fully-qualified class name
     * @param string $prefix Method name prefix ("before" or "after")
     * @return array<string> Method names, base class first, definition order within each
     */
    public static function discoverMethods(string $class, string $prefix): array
    {
        if (!class_exists($class)) {
            return [];
        }

        $hierarchy = [];
        for ($ancestor = new \ReflectionClass($class); $ancestor !== false; $ancestor = $ancestor->getParentClass()) {
            array_unshift($hierarchy, $ancestor);
        }

        $methods = [];
        foreach ($hierarchy as $ancestor) {
            foreach (get_class_methods($ancestor->getName()) as $name) {
                if (!str_starts_with($name, $prefix) || in_array($name, $methods, true)) {
                    continue;
                }
                $method = $ancestor->getMethod($name);
                if (
                    $method->isPublic()
                    && $method->isStatic()
                    && $method->getDeclaringClass()->getName() === $ancestor->getName()
                ) {
                    $methods[] = $name;
                }
            }
        }

        return $methods;
    }
}
