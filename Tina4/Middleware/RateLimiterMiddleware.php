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

use Tina4\Request;
use Tina4\Response;

/**
 * Static rate limiter middleware — tracks requests per IP using a sliding window.
 * Config via env, read once at startup: TINA4_RATE_LIMIT (default 100; `false`,
 * `0`, `no` or `off` switches it off), TINA4_RATE_WINDOW (default 60s). A value
 * that cannot work throws a RateLimitConfigError.
 *
 * App::start() attaches the global limiter (RateLimiter) once TINA4_RATE_LIMIT
 * is set; that one counts failed sign-ins. Use this one for a separate count on
 * chosen routes; on a route it runs after the auth gate:
 *   Router::get("/api/data", ...)->middleware([RateLimiterMiddleware::class]);
 *
 * Its counts live in RateLimitStore, so they survive between requests under
 * php-fpm, Apache and `php -S`.
 */
class RateLimiterMiddleware
{
    /** Registered globally, run before route matching (Middleware::getPreMatch()). */
    public static bool $preMatch = true;

    /**
     * Middleware hook — enforces rate limiting before the route handler.
     *
     * @param Request $request
     * @param Response $response
     * @return array{0: Request, 1: Response}
     */
    public static function beforeRateLimit(Request $request, Response $response): array
    {
        return RateLimiter::enforce('route', $request, $response);
    }

    /**
     * Check if an IP is within rate limits without recording a request
     * (reads the in-memory table).
     *
     * @param string $ip
     * @return array{0: bool, 1: array{limit: int, remaining: int, reset: int, window: int}}
     */
    public static function check(string $ip): array
    {
        $settings = RateLimitPolicy::policy();
        $maxRequests = $settings['limit'];
        $windowSeconds = $settings['window'];
        $count = RateLimitStore::countInMemory('route', $ip, $windowSeconds);
        if ($count >= $maxRequests) {
            return [false, ['limit' => $maxRequests, 'remaining' => 0, 'reset' => $windowSeconds, 'window' => $windowSeconds]];
        }
        return [true, ['limit' => $maxRequests, 'remaining' => $maxRequests - $count - 1, 'reset' => $windowSeconds, 'window' => $windowSeconds]];
    }

    /** How many client addresses this middleware is holding in memory. */
    public static function trackedAddresses(): int
    {
        return RateLimitStore::tracked('route');
    }

    /**
     * Reset tracking (for testing).
     */
    public static function reset(): void
    {
        RateLimitStore::reset('route');
    }
}
