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
 * Rate-limit middleware and service API (ADR-0049): a token bucket per
 * canonical client address.
 *
 * `new RateLimiter()` (no numbers) and the static hook are the GLOBAL policy:
 * they delegate to the process's one coordinator (see RateLimit), so
 * registering one never adds a second quota and a request is never counted
 * twice. `new RateLimiter($limit, $window)` is a limiter of its own: the same
 * bucket algorithm with its own buckets in this process's memory. Both stand
 * down when TINA4_RATE_LIMIT is switched off.
 *
 * The global limiter itself needs no registration: TINA4_RATE_LIMIT turns it
 * on (off by default; true is 240 per 60 seconds), and the router counts every
 * request before route matching and the auth gate. Health and readiness
 * probes and a valid CORS preflight are never counted. The client address is
 * $request->ip, which honours forwarding headers only from
 * TINA4_TRUSTED_PROXIES - list your proxy there, or every client behind it
 * shares one limit.
 */
class RateLimiter
{
    /** Registered globally, run before route matching (Middleware::getPreMatch()). */
    public static bool $preMatch = true;

    private static ?self $shared = null;

    private readonly bool $global;

    private readonly ?int $fixedLimit;

    private readonly int|float|null $fixedWindow;

    private readonly ?MemoryRateLimitStore $store;

    /**
     * Numbers given here make a limiter of its own; none means the global policy.
     *
     * @param int|null $limit Requests per window (capacity), or null for the policy's
     * @param int|float|null $window Seconds for a full refill, or null for the policy's
     * @throws RateLimitConfigError When a number cannot work, or the environment holds a value that cannot work
     */
    public function __construct(?int $limit = null, int|float|null $window = null)
    {
        $policy = RateLimit::policy();
        $this->global = $limit === null && $window === null;
        if ($this->global) {
            $this->fixedLimit = null;
            $this->fixedWindow = null;
            $this->store = null;
            return;
        }
        $limit ??= $policy->limit;
        $window ??= $policy->window;
        if ($limit <= 0 || $limit > RateLimitPolicy::SAFE_INTEGER_MAX) {
            throw new RateLimitConfigError("RateLimiter limit={$limit} is not a positive whole number.");
        }
        if (!is_finite((float)$window) || $window <= 0) {
            throw new RateLimitConfigError("RateLimiter window={$window} is not a number of seconds above zero.");
        }
        $this->fixedLimit = $limit;
        $this->fixedWindow = $window;
        $this->store = new MemoryRateLimitStore();
    }

    /** The global limiter, built on first use. */
    private static function shared(): self
    {
        return self::$shared ??= new self();
    }

    /**
     * Read the policy once (RateLimit::loadPolicy()) and say whether limiting is on.
     *
     * App::start() does this; the router's own stage then counts every
     * request, so nothing needs registering.
     *
     * @return bool True when TINA4_RATE_LIMIT turns limiting on
     * @throws RateLimitConfigError naming a setting that cannot work
     */
    public static function attachFromEnv(): bool
    {
        return RateLimit::loadPolicy()->enabled;
    }

    /**
     * Take one token for an address.
     *
     * X-RateLimit-Reset is the absolute Unix time the bucket is full again;
     * Retry-After (refusals only) is the seconds until the next whole token.
     *
     * @param string $ip The canonical client address
     * @return array{allowed: bool, headers: array<string, string>, status: int}
     */
    public function check(string $ip): array
    {
        $decision = $this->consume(RateLimit::clientKey($ip));
        if ($decision === null) {
            return ['allowed' => true, 'headers' => [], 'status' => 200];
        }
        $headers = [
            'X-RateLimit-Limit' => (string)$decision->limit,
            'X-RateLimit-Remaining' => (string)$decision->remaining,
            'X-RateLimit-Reset' => (string)$decision->reset,
        ];
        if (!$decision->allowed) {
            $headers['Retry-After'] = (string)$decision->retryAfter;
            return ['allowed' => false, 'headers' => $headers, 'status' => 429];
        }
        return ['allowed' => true, 'headers' => $headers, 'status' => 200];
    }

    /** One token for a key: this limiter's own buckets, or the coordinator's (null while its provider is down). */
    private function consume(string $key): ?RateLimitDecision
    {
        if ($this->global) {
            return RateLimit::coordinator()->consume($key);
        }
        return $this->store->consume($key, $this->fixedLimit, $this->fixedWindow);
    }

    /**
     * The limit: this limiter's own, or the global policy's.
     *
     * @return int
     */
    public function getLimit(): int
    {
        return $this->fixedLimit ?? RateLimit::policy()->limit;
    }

    /**
     * The window in seconds: this limiter's own, or the global policy's.
     *
     * @return int|float
     */
    public function getWindow(): int|float
    {
        return $this->fixedWindow ?? RateLimit::policy()->window;
    }

    /**
     * Tokens an address has spent and not yet got back (whole tokens).
     *
     * @param string $ip The canonical client address
     * @return int Between 0 and the limit
     */
    public function getRequestCount(string $ip): int
    {
        $store = $this->global ? RateLimit::coordinator()->store : $this->store;
        if (!$store instanceof MemoryRateLimitStore) {
            return 0;
        }
        return $this->getLimit() - $store->available(RateLimit::clientKey($ip), $this->getLimit(), $this->getWindow());
    }

    /**
     * Clear every bucket this limiter holds (the global ones for the global limiter).
     *
     * @return void
     */
    public function reset(): void
    {
        ($this->global ? RateLimit::coordinator()->store : $this->store)->reset();
    }

    /**
     * Drop the buckets that have refilled; a full bucket carries no state.
     *
     * @return void
     */
    public function cleanup(): void
    {
        $store = $this->global ? RateLimit::coordinator()->store : $this->store;
        if ($store instanceof MemoryRateLimitStore) {
            $store->sweep();
        }
    }

    /**
     * How many addresses this limiter holds a bucket for.
     *
     * @return int
     */
    public function size(): int
    {
        $store = $this->global ? RateLimit::coordinator()->store : $this->store;
        return $store instanceof MemoryRateLimitStore ? $store->size() : 0;
    }

    /**
     * Count the request and, over the limit, answer the canonical 429.
     *
     * Health and readiness probes and a valid CORS preflight pass untouched,
     * as does everything while TINA4_RATE_LIMIT is switched off. The global
     * limiter reuses the request's decision when the router already took it.
     *
     * @param Request $request
     * @param Response $response
     * @return array{0: Request, 1: Response}
     */
    public function apply(Request $request, Response $response): array
    {
        $this->enforce($request, $response);
        return [$request, $response];
    }

    /**
     * Route middleware: `->middleware([new RateLimiter(5, 60)])` gives a route
     * a limit of its own (or the global one, with no numbers). It runs after
     * the auth gate, so a refused token never takes one.
     *
     * @param Request $request
     * @param Response $response
     * @param callable $next The rest of the chain
     * @return mixed The canonical 429, or whatever the rest of the chain returns
     */
    public function __invoke(Request $request, Response $response, callable $next): mixed
    {
        $decision = $this->enforce($request, $response);
        if ($decision !== null && !$decision->allowed) {
            return $response;
        }
        return $next($request, $response);
    }

    /** Count the request on $response; the decision, or null when not limited. */
    private function enforce(Request $request, Response $response): ?RateLimitDecision
    {
        $policy = RateLimit::policy();
        if ($policy->off || $policy->isProbe((string)$request->path) || RateLimit::isPreflight($request)) {
            return null;
        }
        $decision = $this->global
            ? RateLimit::decide($request)
            : $this->consume(RateLimit::clientKey((string)$request->ip));
        if ($decision === null) {
            return null;
        }
        if ($decision->allowed) {
            RateLimit::applyHeaders($response, $decision);
        } else {
            RateLimit::writeDenied($response, $decision);
        }
        return $decision;
    }

    /**
     * Middleware hook: enforces the global rate limit before the route handler.
     *
     * Registered globally or on a route, it shares the router's buckets and
     * decision, so a request the router already counted is not counted again.
     *
     * @param Request $request
     * @param Response $response
     * @return array{0: Request, 1: Response}
     */
    public static function beforeRateLimit(Request $request, Response $response): array
    {
        return self::shared()->apply($request, $response);
    }

    /**
     * How many client addresses the global limiter holds a bucket for in memory.
     *
     * @return int
     */
    public static function trackedAddresses(): int
    {
        $store = RateLimit::coordinator()->store;
        return $store instanceof MemoryRateLimitStore ? $store->size() : 0;
    }

    /**
     * Forget the global policy, its buckets and the logged-once ledger (for tests).
     *
     * @return void
     */
    public static function resetStatic(): void
    {
        self::$shared = null;
        RateLimit::reset();
    }
}
