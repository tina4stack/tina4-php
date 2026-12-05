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

namespace Tina4\Middleware;

use Tina4\Middleware;
use Tina4\Request;
use Tina4\Response;

/**
 * Sliding-window rate limiter, per client address.
 *
 * App::start() attaches it globally once TINA4_RATE_LIMIT is set (see
 * attachFromEnv()). Registered globally it runs before route matching and the
 * auth gate, so a 404, a static file and a failed sign-in all count.
 * Configuration via environment variables, read once at startup:
 *   TINA4_RATE_LIMIT   — max requests per window (default: 100; `false`, `0`,
 *                        `no` or `off` switches limiting off)
 *   TINA4_RATE_WINDOW  — window duration in seconds (default: 60)
 * Any other value that is not a positive whole number throws a
 * RateLimitConfigError naming the setting. Health and readiness probes are
 * never counted. The client address is $request->ip, which honours forwarding
 * headers only from TINA4_TRUSTED_PROXIES - list your proxy there, or every
 * client behind it shares one limit.
 *
 * The static hook keeps its counts where every process sees them (see
 * RateLimitStore); an instance keeps its own in-memory table, swept once a
 * window.
 */
class RateLimiter
{
    /** Registered globally, run before route matching (Middleware::getPreMatch()). */
    public static bool $preMatch = true;

    /** @var array<string, array<float>> IP => [timestamps] */
    private array $requests = [];

    private float $lastSweep;

    private readonly int $limit;
    private readonly int $window;

    public function __construct(?int $limit = null, ?int $window = null)
    {
        $settings = $limit === null || $window === null ? RateLimitPolicy::parsePolicy() : null;
        $this->limit = $limit ?? $settings['limit'];
        $this->window = $window ?? $settings['window'];
        $this->lastSweep = microtime(true);
    }

    /**
     * Read the policy once and attach the global limiter when TINA4_RATE_LIMIT
     * is set (and not an off value).
     *
     * Called once by App::start(), before the CSRF and security-header
     * middleware, so it is the first framework check a request meets. Skipped
     * when the app already registered RateLimiterMiddleware globally itself.
     *
     * @return bool True when the limiter is attached.
     * @throws RateLimitConfigError naming a setting that cannot work
     */
    public static function attachFromEnv(): bool
    {
        if (!RateLimitPolicy::loadPolicy()['enabled']) {
            return false;
        }
        if (in_array(RateLimiterMiddleware::class, Middleware::getGlobal(), true)) {
            return true;
        }
        Middleware::use(self::class);
        return true;
    }

    /**
     * Check if a request from an IP is allowed.
     *
     * @param string $ip The client IP address
     * @return array{allowed: bool, headers: array<string, string>, status: int}
     */
    public function check(string $ip): array
    {
        $hit = RateLimitStore::memoryHit($this->requests, $this->lastSweep, $ip, $this->limit, $this->window);
        return self::checkResult($hit, $this->limit, $this->window);
    }

    /**
     * Turn a RateLimitStore hit into check()'s result shape.
     *
     * X-RateLimit-Reset is an absolute Unix timestamp (seconds), matching
     * tina4-ruby and tina4-nodejs and the de-facto reading used by GitHub and
     * most public APIs.
     *
     * @param array{allowed: bool, count: int, oldest: float, now: float} $hit
     * @return array{allowed: bool, headers: array<string, string>, status: int}
     */
    private static function checkResult(array $hit, int $limit, int $window): array
    {
        $headers = [
            'X-RateLimit-Limit' => (string)$limit,
            'X-RateLimit-Remaining' => (string)max(0, $limit - $hit['count']),
            'X-RateLimit-Reset' => (string)(int)ceil($hit['oldest'] + $window),
        ];

        if (!$hit['allowed']) {
            $headers['Retry-After'] = (string)max(1, (int)ceil(($hit['oldest'] + $window) - $hit['now']));
            $headers['X-RateLimit-Remaining'] = '0';
            return ['allowed' => false, 'headers' => $headers, 'status' => 429];
        }

        return ['allowed' => true, 'headers' => $headers, 'status' => 200];
    }

    /**
     * Get the configured rate limit.
     */
    public function getLimit(): int
    {
        return $this->limit;
    }

    /**
     * Get the configured window duration in seconds.
     */
    public function getWindow(): int
    {
        return $this->window;
    }

    /**
     * Get the current request count for an IP.
     */
    public function getRequestCount(string $ip): int
    {
        if (!isset($this->requests[$ip])) {
            return 0;
        }

        $windowStart = microtime(true) - $this->window;
        return count(array_filter($this->requests[$ip], fn(float $ts): bool => $ts > $windowStart));
    }

    /**
     * Reset all tracking data (useful for testing).
     */
    public function reset(): void
    {
        $this->requests = [];
    }

    /**
     * Clean up expired entries across all IPs to prevent memory leaks.
     */
    public function cleanup(): void
    {
        $windowStart = microtime(true) - $this->window;

        foreach ($this->requests as $ip => $timestamps) {
            $this->requests[$ip] = array_values(
                array_filter($timestamps, fn(float $ts): bool => $ts > $windowStart)
            );

            if (empty($this->requests[$ip])) {
                unset($this->requests[$ip]);
            }
        }
    }

    /**
     * Apply rate limiting to a request/response pair.
     *
     * Checks the IP, sets headers, returns 429 if over limit.
     *
     * @param Request $request
     * @param Response $response
     * @return array{0: Request, 1: Response}
     */
    public function apply(Request $request, Response $response): array
    {
        $ip = $request->ip ?? 'unknown';
        $result = $this->check($ip);

        // check() returns ['allowed', 'headers', 'status'] and the headers are
        // already complete, including Retry-After when the limit is exceeded.
        // This method used to read $info['limit'] / ['remaining'] / ['reset'],
        // keys check() has never returned, so it emitted three EMPTY headers
        // plus three PHP warnings - and then called Response::setStatusCode(),
        // which does not exist, so the over-limit path was a hard fatal. It
        // could never have worked; nothing tested it. ADR-0019.
        foreach ($result['headers'] as $name => $value) {
            $response->header($name, $value);
        }

        if (!$result['allowed']) {
            $response->status(429)->json(['error' => 'Too Many Requests']);
        }

        return [$request, $response];
    }

    /**
     * Standardized middleware hook — enforces per-IP rate limiting before the route handler.
     *
     * Reads TINA4_RATE_LIMIT / TINA4_RATE_WINDOW (see the class comment). Its
     * counts live in RateLimitStore, so they survive between requests under
     * php-fpm, Apache and `php -S` too. Attached to a single route, it runs
     * after the auth gate (owner decision, 3.13.170), so it counts only
     * requests that passed auth; a wrong token is refused 401 and not counted.
     * The global limiter App::start() attaches runs before route matching and
     * does count failed sign-ins.
     *
     * Returns a 429 response if the limit is exceeded, causing a short-circuit.
     *
     * @param Request $request
     * @param Response $response
     * @return array{0: Request, 1: Response}
     */
    public static function beforeRateLimit(Request $request, Response $response): array
    {
        return self::enforce('global', $request, $response);
    }

    /**
     * The shared hook body for RateLimiter and RateLimiterMiddleware.
     *
     * @return array{0: Request, 1: Response}
     */
    public static function enforce(string $bucket, Request $request, Response $response): array
    {
        $settings = RateLimitPolicy::policy();
        if ($settings['off'] || RateLimitPolicy::isProbe((string)$request->path)) {
            return [$request, $response];
        }

        $hit = RateLimitStore::hit($bucket, $request->ip ?? 'unknown', $settings['limit'], $settings['window']);
        foreach (self::checkResult($hit, $settings['limit'], $settings['window'])['headers'] as $name => $value) {
            $response->header($name, $value);
        }
        if (!$hit['allowed']) {
            return [$request, $response->status(429)->json(['error' => 'Too Many Requests'])];
        }
        return [$request, $response];
    }

    /** How many client addresses the static hook is holding in memory. */
    public static function trackedAddresses(): int
    {
        return RateLimitStore::tracked('global');
    }

    /**
     * Reset the static request tracking (for testing).
     */
    public static function resetStatic(): void
    {
        RateLimitStore::reset();
    }
}
