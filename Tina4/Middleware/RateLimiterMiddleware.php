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
 * The global rate limit as middleware (ADR-0049).
 *
 * Delegates to the process's one coordinator: attached to a route, or
 * registered globally, it uses the global buckets and never takes a second
 * token for a request the router already counted; it keeps no store of its
 * own. Config via env, read once at startup: TINA4_RATE_LIMIT (off by
 * default; true is 240 per window, a positive number is the limit; false, 0,
 * no or off stands it down too), TINA4_RATE_WINDOW (default 60s, decimals
 * allowed). A value that cannot work throws a RateLimitConfigError.
 *
 * A route that wants a limit of its own uses `new RateLimiter($limit, $window)`.
 */
class RateLimiterMiddleware
{
    /** Registered globally, run before route matching (Middleware::getPreMatch()). */
    public static bool $preMatch = true;

    /**
     * Middleware hook: enforces the global rate limit before the route handler.
     *
     * @param Request $request
     * @param Response $response
     * @return array{0: Request, 1: Response}
     */
    public static function beforeRateLimit(Request $request, Response $response): array
    {
        return RateLimiter::beforeRateLimit($request, $response);
    }

    /**
     * Take one token for an address from the global buckets.
     *
     * @param string $ip The canonical client address
     * @return array{0: bool, 1: array{allowed?: bool, limit?: int, remaining?: int, reset?: int, retry_after?: int, window?: int|float}}
     *         Allowed, and the decision (empty while the shared provider is down)
     */
    public static function check(string $ip): array
    {
        $decision = RateLimit::coordinator()->consume(RateLimit::clientKey($ip));
        if ($decision === null) {
            return [true, []];
        }
        return [$decision->allowed, $decision->toArray() + ['window' => RateLimit::policy()->window]];
    }

    /**
     * How many client addresses the global limiter holds a bucket for in memory.
     *
     * @return int
     */
    public static function trackedAddresses(): int
    {
        return RateLimiter::trackedAddresses();
    }

    /**
     * Clear the global buckets (for testing).
     *
     * @return void
     */
    public static function reset(): void
    {
        RateLimit::coordinator()->store->reset();
    }
}
