<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

namespace Tina4\Middleware;

/**
 * Where a limiter's token buckets live (ADR-0049): process memory
 * (MemoryRateLimitStore) or a shared Redis/Valkey (RedisRateLimitStore).
 */
interface RateLimitStore
{
    /**
     * Take one token for $key from a bucket of $limit refilled every $window seconds.
     *
     * @param string $key The bucket key, "ip:<canonical address>"
     * @param int $limit Capacity
     * @param int|float $window Seconds for a full refill
     * @param float|null $mono Monotonic seconds now, or null for the real clock
     * @param float|null $epoch Unix seconds now, or null for the real clock
     * @return RateLimitDecision
     * @throws RateLimitProviderUnavailable When a shared provider does not answer
     */
    public function consume(string $key, int $limit, int|float $window, ?float $mono = null, ?float $epoch = null): RateLimitDecision;

    /**
     * Forget one bucket, or every bucket this store owns.
     *
     * @param string|null $key The bucket key, or null for all
     * @return bool Whether anything was removed
     * @throws RateLimitProviderUnavailable When a shared provider does not answer
     */
    public function reset(?string $key = null): bool;

    /**
     * Check the store answers.
     *
     * @return void
     * @throws RateLimitProviderUnavailable When a shared provider does not answer
     */
    public function ping(): void;

    /**
     * Release whatever the store holds.
     *
     * @return void
     */
    public function close(): void;

    /**
     * The store's scheme: memory, redis or valkey.
     *
     * @return string
     */
    public function scheme(): string;
}
