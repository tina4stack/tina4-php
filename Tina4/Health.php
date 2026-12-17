<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

namespace Tina4;

/**
 * Health and readiness: the system-route tier (ADR-0046).
 *
 * Liveness (`/__health` + `/health`) and readiness (`/__ready` + `/ready`) are
 * SYSTEM routes. Router::dispatch() answers them before the session load,
 * CORS, rate limiting, every application middleware, the auth gate and route
 * matching, so no application code can turn a probe into a 503 or shadow it
 * with a catch-all. Only framework transport touches them: the request id, the
 * security headers and the request log, none of which can change the status.
 *
 * Liveness answers "can this process serve at all": 200 whenever it runs.
 * Readiness answers "can this instance serve its workload now": it runs every
 * registered {@see Readiness} check against one deadline
 * (TINA4_READINESS_TIMEOUT) and answers 503 if any failed. A failed liveness
 * restarts a pod; a failed readiness only withdraws traffic.
 *
 * The contract is health_contract.json version 3 in tina4-documentation.
 */
final class Health
{
    /** The liveness path used when TINA4_HEALTH_PATH is unset or empty. */
    public const HEALTH_DEFAULT = '/__health';

    /** The liveness path served whatever TINA4_HEALTH_PATH says. */
    public const HEALTH_ALIAS = '/health';

    /** The readiness path used when TINA4_READINESS_PATH is unset or empty. */
    public const READY_DEFAULT = '/__ready';

    /** The readiness path served whatever TINA4_READINESS_PATH says. */
    public const READY_ALIAS = '/ready';

    /** TINA4_READINESS_TIMEOUT when unset or empty, in seconds. */
    public const TIMEOUT_DEFAULT = 5.0;

    /** The methods a system route answers itself, in Allow-header order. */
    public const ALLOW = 'GET, HEAD, OPTIONS';

    private const SEGMENT = '/^[A-Za-z0-9._~-]+\z/';

    /** @var array{health: string, ready: string}|null The paths fixed at bootstrap. */
    private static ?array $paths = null;

    /** The readiness deadline fixed at bootstrap, in seconds. */
    private static ?float $timeout = null;

    /** hrtime(true) at the server instance's start; seeded on first use. */
    private static int|float|null $startedAt = null;

    /** The App was constructed with development: true. */
    private static bool $development = false;

    /** The process's shutdown coordinator, once an App or a Server has one (ADR-0047). */
    private static ?ShutdownLifecycle $shutdown = null;

    /**
     * Return $value when it is a valid literal system path, else throw.
     *
     * Absolute, exactly one leading '/', one or more segments of
     * [A-Za-z0-9._~-], none of them '.' or '..'. Nothing is trimmed or
     * repaired: a value that needs repair is a typo, and a probe pointed at a
     * path nobody serves fails quietly in production.
     *
     * @param string $variable The environment variable the value came from, for the message
     * @param string $value    The configured path
     * @return string The same path
     * @throws SystemRouteError When the path is not a valid literal system path
     */
    public static function validatePath(string $variable, string $value): string
    {
        $valid = str_starts_with($value, '/');
        if ($valid) {
            foreach (explode('/', substr($value, 1)) as $segment) {
                if (preg_match(self::SEGMENT, $segment) !== 1 || $segment === '.' || $segment === '..') {
                    $valid = false;
                    break;
                }
            }
        }
        if (!$valid) {
            throw new SystemRouteError(
                "{$variable}=" . var_export($value, true) . ' is not a valid system path: use an absolute path '
                . 'such as /__health, made of letters, digits and . _ ~ - between single slashes, '
                . 'with no trailing slash, spaces, parameters or query'
            );
        }
        return $value;
    }

    /**
     * Read and validate both system paths. An unset or empty variable selects
     * the default; the aliases /health and /ready are always served as well.
     *
     * @param array<string, string>|null $environ The variables to read, or null for the environment
     * @return array{health: string, ready: string} The primary liveness and readiness paths
     * @throws SystemRouteError When a path is invalid or the two path sets overlap
     */
    public static function resolvePaths(?array $environ = null): array
    {
        $rawHealth = self::read('TINA4_HEALTH_PATH', $environ);
        $rawReady = self::read('TINA4_READINESS_PATH', $environ);
        $health = $rawHealth === '' ? self::HEALTH_DEFAULT : self::validatePath('TINA4_HEALTH_PATH', $rawHealth);
        $ready = $rawReady === '' ? self::READY_DEFAULT : self::validatePath('TINA4_READINESS_PATH', $rawReady);

        $clash = array_values(array_intersect([$health, self::HEALTH_ALIAS], [$ready, self::READY_ALIAS]));
        if ($clash !== []) {
            sort($clash, SORT_STRING);
            throw new SystemRouteError(
                "TINA4_HEALTH_PATH and TINA4_READINESS_PATH both claim {$clash[0]}: liveness "
                . '(' . self::HEALTH_ALIAS . ", {$health}) and readiness (" . self::READY_ALIAS
                . ", {$ready}) must not share a path"
            );
        }
        return ['health' => $health, 'ready' => $ready];
    }

    /**
     * TINA4_READINESS_TIMEOUT in seconds: a finite number above zero, default 5.
     *
     * @param array<string, string>|null $environ The variables to read, or null for the environment
     * @return float The readiness deadline in seconds
     * @throws SystemRouteError When the value is not a finite number greater than zero
     */
    public static function resolveTimeout(?array $environ = null): float
    {
        $raw = self::read('TINA4_READINESS_TIMEOUT', $environ);
        if ($raw === '') {
            return self::TIMEOUT_DEFAULT;
        }
        $value = is_numeric($raw) ? (float)$raw : NAN;
        if (!is_finite($value) || $value <= 0) {
            throw new SystemRouteError(
                'TINA4_READINESS_TIMEOUT=' . var_export($raw, true) . ' is not valid: set it to a number of '
                . 'seconds greater than zero, such as 5'
            );
        }
        return $value;
    }

    /**
     * Resolve the system paths and the readiness deadline once, at bootstrap.
     *
     * App::start() calls it after dotenv is loaded, so a .env value is
     * honoured and the OS still wins. The result is fixed for the server
     * instance: changing the environment later does not move a probe.
     *
     * @param array<string, string>|null $environ The variables to read, or null for the environment
     * @return void
     * @throws SystemRouteError When a path or the timeout is invalid, or the paths collide
     */
    public static function configure(?array $environ = null): void
    {
        $paths = self::resolvePaths($environ);
        $timeout = self::resolveTimeout($environ);
        self::$paths = $paths;
        self::$timeout = $timeout;
    }

    /**
     * Forget the bootstrap snapshot, so the next read resolves the environment again.
     *
     * @return void
     */
    public static function reset(): void
    {
        self::$paths = null;
        self::$timeout = null;
    }

    /**
     * The primary paths fixed at bootstrap; before bootstrap (a Router::dispatch()
     * with no App) they are read from the environment each time, without being kept.
     *
     * @return array{health: string, ready: string}
     * @throws SystemRouteError When the environment holds an invalid or colliding path
     */
    public static function currentPaths(): array
    {
        return self::$paths ?? self::resolvePaths();
    }

    /**
     * The readiness deadline fixed at bootstrap, or the environment's before it.
     *
     * @return float Seconds
     * @throws SystemRouteError When the environment holds an invalid timeout
     */
    public static function currentTimeout(): float
    {
        return self::$timeout ?? self::resolveTimeout();
    }

    /**
     * The liveness paths: the configured one and the /health alias.
     *
     * @return array<int, string>
     */
    public static function healthPaths(): array
    {
        return array_values(array_unique([self::currentPaths()['health'], self::HEALTH_ALIAS]));
    }

    /**
     * The readiness paths: the configured one and the /ready alias.
     *
     * @return array<int, string>
     */
    public static function readyPaths(): array
    {
        return array_values(array_unique([self::currentPaths()['ready'], self::READY_ALIAS]));
    }

    /**
     * Whether $path is exactly a health or readiness route.
     *
     * The one predicate the rest of the framework asks: the rate limiter never
     * counts a system path and CORS never decorates one (ADR-0048, ADR-0049).
     * An invalid configuration answers false; App::start() refuses it anyway.
     *
     * @param string $path A literal request path
     * @return bool True for a system path
     */
    public static function isSystemPath(string $path): bool
    {
        try {
            return in_array($path, self::healthPaths(), true) || in_array($path, self::readyPaths(), true);
        } catch (SystemRouteError) {
            return false;
        }
    }

    /**
     * The system path a request addresses, or null.
     *
     * The configured paths are strict literals; the REQUEST path is matched the
     * way the router matches it, so `/health/` still reaches `/health`.
     *
     * @param Request $request The incoming request
     * @return string|null The system path, or null when it is not one
     */
    public static function systemPathOf(Request $request): ?string
    {
        $path = rtrim((string)$request->path, '/');
        $path = $path === '' ? '/' : $path;
        return self::isSystemPath($path) ? $path : null;
    }

    /**
     * Refuse to start when an application route claims a reserved path.
     *
     * Any method counts: the system tier answers every method on its paths
     * (405 for the ones it refuses), so an application route there could
     * never run. A parameterised route is not a conflict; the exact system
     * route wins.
     *
     * @return void
     * @throws SystemRouteError Naming every conflicting route as "METHOD /path"
     */
    public static function assertNoReservedConflicts(): void
    {
        $reserved = array_merge(self::healthPaths(), self::readyPaths());
        $conflicts = [];
        foreach (Router::getRoutes() as $route) {
            if (in_array($route['path'], $reserved, true)) {
                $conflicts[] = $route['method'] . ' ' . $route['path'];
            }
        }
        if ($conflicts !== []) {
            throw new SystemRouteError(
                'These routes claim a reserved health/readiness path and can never run: '
                . implode(', ', $conflicts) . '. Move them to another path.'
            );
        }
    }

    /**
     * Capture this server instance's monotonic start point and, when given, the
     * process's shutdown coordinator: from the moment its graceful shutdown
     * begins (ADR-0047), readiness answers 503 without running its checks.
     *
     * @param ShutdownLifecycle|null $shutdown The process's shutdown coordinator, or null to keep the current one
     * @return void
     */
    public static function markStarted(?ShutdownLifecycle $shutdown = null): void
    {
        self::$startedAt = hrtime(true);
        self::$shutdown = $shutdown ?? self::$shutdown;
    }

    /**
     * Record whether the App was built with development: true, which adds the
     * version to the bodies as TINA4_DEBUG does.
     *
     * @param bool $development The App's constructor flag
     * @return void
     */
    public static function setDevelopment(bool $development): void
    {
        self::$development = $development;
    }

    /**
     * Seconds since the instance started on the monotonic clock, to 2 decimals.
     *
     * The wall clock jumps when NTP corrects it or an operator sets it, which
     * made uptime go backwards; hrtime cannot.
     *
     * @return float Non-negative seconds
     */
    public static function uptime(): float
    {
        self::$startedAt ??= hrtime(true);
        return round(max(0, hrtime(true) - self::$startedAt) / 1e9, 2);
    }

    /**
     * `{status, uptime, framework}`, plus `version` in debug only (ADR-0078).
     *
     * @param bool|null $debug Whether to add the version; null reads the debug setting
     * @return array<string, mixed>
     */
    public static function livenessBody(?bool $debug = null): array
    {
        $body = ['status' => 'ok', 'uptime' => self::uptime(), 'framework' => 'tina4-php'];
        if ($debug ?? self::isDebug()) {
            $body['version'] = App::$VERSION;
        }
        return $body;
    }

    /**
     * Run the readiness checks and build `{status, uptime, framework, checks}`,
     * plus `version` in debug only.
     *
     * A draining instance is not ready, whatever its checks would say: the
     * orchestrator must stop sending it traffic the moment shutdown starts,
     * while in-flight requests finish (ADR-0047). Its checks are not run.
     *
     * @return array{0: int, 1: array<string, mixed>} The HTTP status (200 or 503) and the body
     * @throws SystemRouteError When the environment holds an invalid timeout and none was configured
     */
    public static function readinessBody(): array
    {
        [$ready, $checks] = self::$shutdown?->shuttingDown() === true ? [false, []] : Readiness::run();
        $body = [
            'status' => $ready ? 'ok' : 'error',
            'uptime' => self::uptime(),
            'framework' => 'tina4-php',
            // An object even when empty: `checks: {}`, never `[]`.
            'checks' => (object)$checks,
        ];
        if (self::isDebug()) {
            $body['version'] = App::$VERSION;
        }
        return [$ready ? 200 : 503, $body];
    }

    /**
     * Answer a system-route request, or return null when the path is not one.
     *
     * GET and HEAD carry `Cache-Control: no-store` and no validator: a cached
     * or revalidated probe answer is a healthy answer for the wrong moment.
     * OPTIONS answers 204 with Allow; anything else answers the canonical 405
     * with Allow and never falls through to an application route.
     *
     * @param Request  $request  The incoming request
     * @param Response $response The response to fill
     * @return Response|null The answer, or null when the request is not for a system path
     */
    public static function answer(Request $request, Response $response): ?Response
    {
        $path = self::systemPathOf($request);
        if ($path === null) {
            return null;
        }
        $method = strtoupper((string)$request->method);
        if ($method === 'OPTIONS') {
            return $response->header('Allow', self::ALLOW)->status(204);
        }
        if ($method !== 'GET' && $method !== 'HEAD') {
            return Router::negotiatedError($response, 405, 'Method Not Allowed', $request)
                ->header('Allow', self::ALLOW);
        }
        if (in_array($path, self::healthPaths(), true)) {
            $response->json(self::livenessBody(), 200);
        } else {
            [$status, $body] = self::readinessBody();
            $response->json($body, $status);
        }
        return $response->header('Allow', self::ALLOW)->header('Cache-Control', 'no-store');
    }

    private static function isDebug(): bool
    {
        return self::$development || DotEnv::isTruthy(DotEnv::getEnv('TINA4_DEBUG', 'false'));
    }

    /** A variable from $environ, or from the environment; '' when unset. */
    private static function read(string $name, ?array $environ): string
    {
        if ($environ !== null) {
            return (string)($environ[$name] ?? '');
        }
        return (string)(DotEnv::getEnv($name) ?? '');
    }
}
