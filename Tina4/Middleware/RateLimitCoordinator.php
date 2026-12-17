<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

namespace Tina4\Middleware;

use Tina4\Log;

/**
 * The one owner of the global policy's buckets in a process (ADR-0049).
 *
 * The dispatcher's stage, RateLimiter's global hook and RateLimiterMiddleware
 * all consume through it. A provider outage lets the request through (null),
 * logs one error at most every OUTAGE_LOG_INTERVAL seconds and reports itself
 * degraded until the provider answers again; it never falls back to memory.
 */
final class RateLimitCoordinator
{
    /** Seconds between two outage diagnostics, so an outage cannot flood the log. */
    public const OUTAGE_LOG_INTERVAL = 60.0;

    public readonly RateLimitStore $store;

    private bool $degraded = false;

    private float $nextOutageLog = 0.0;

    /**
     * @param RateLimitPolicy $policy The policy whose buckets this owns
     * @param RateLimitStore|null $store The store, or null to build one from the policy's URL
     * @throws RateLimitConfigError When the policy's URL cannot be parsed
     */
    public function __construct(public readonly RateLimitPolicy $policy, ?RateLimitStore $store = null)
    {
        $this->store = $store ?? self::buildStore($policy->url);
    }

    /**
     * The store a TINA4_RATE_LIMIT_URL names.
     *
     * @param string $url memory://, redis://... or valkey://...
     * @return RateLimitStore
     * @throws RateLimitConfigError When the URL cannot be parsed
     */
    public static function buildStore(string $url): RateLimitStore
    {
        $parsed = RateLimitPolicy::parseUrl($url);
        return $parsed['scheme'] === 'memory' ? new MemoryRateLimitStore() : new RedisRateLimitStore($parsed);
    }

    /**
     * Take one token for $key at the policy's numbers (or the given ones).
     *
     * @param string $key The bucket key
     * @param int|null $limit Capacity, or null for the policy's
     * @param int|float|null $window Window, or null for the policy's
     * @return RateLimitDecision|null The decision, or null while the provider is down: let it through
     */
    public function consume(string $key, ?int $limit = null, int|float|null $window = null): ?RateLimitDecision
    {
        try {
            $decision = $this->store->consume($key, $limit ?? $this->policy->limit, $window ?? $this->policy->window);
        } catch (RateLimitProviderUnavailable $error) {
            $this->outage($error);
            return null;
        }
        if ($this->degraded) {
            $this->degraded = false;
            self::log('info', 'Rate-limit provider answered again; limiting resumed.');
        }
        return $decision;
    }

    /**
     * Whether the shared provider is unreachable (a readiness signal).
     *
     * @return bool
     */
    public function isDegraded(): bool
    {
        return $this->degraded;
    }

    /**
     * Release the store.
     *
     * @return void
     */
    public function close(): void
    {
        $this->store->close();
    }

    private function outage(RateLimitProviderUnavailable $error): void
    {
        $this->degraded = true;
        $now = hrtime(true) / 1e9;
        if ($now < $this->nextOutageLog) {
            return;
        }
        $this->nextOutageLog = $now + self::OUTAGE_LOG_INTERVAL;
        self::log('error', 'Rate-limit provider ' . RateLimitPolicy::redactUrl($this->policy->url)
            . " is unavailable ({$error->getMessage()}); requests are allowed until it answers.");
    }

    /** Log without ever breaking a request. */
    public static function log(string $level, string $message): void
    {
        try {
            Log::$level($message);
        } catch (\Throwable) {
            error_log($message);
        }
    }
}
