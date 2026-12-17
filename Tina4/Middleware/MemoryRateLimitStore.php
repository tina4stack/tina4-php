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
 * One process's token buckets (ADR-0049): O(1) per key, and a bucket that has
 * refilled carries no information, so it is swept - at most once a window.
 *
 * A PHP process runs one request at a time (a Swoole coroutine does not yield
 * inside consume()), so no lock is needed.
 */
final class MemoryRateLimitStore implements RateLimitStore
{
    /** @var array<string, array{0: float, 1: float, 2: float}> key => [tokens, updated, full at] */
    private array $buckets = [];

    private float $nextSweep = 0.0;

    /**
     * One consume on one bucket, in the contract's operation order so the four
     * frameworks round identically (rate_limit_contract.json algorithm.steps).
     *
     * @param array{0: float, 1: float}|null $state [tokens, updated] or null for a full bucket
     * @param int $limit Capacity
     * @param int|float $window Seconds for a full refill
     * @param float $mono Monotonic seconds now
     * @param float $epoch Unix seconds now
     * @return array{0: array{0: float, 1: float}, 1: RateLimitDecision} The new state and the decision
     */
    public static function step(?array $state, int $limit, int|float $window, float $mono, float $epoch): array
    {
        [$tokens, $updated] = $state ?? [(float)$limit, $mono];
        $elapsed = $mono - $updated;
        if ($elapsed < 0) {
            $elapsed = 0.0;
        }
        $tokens = min((float)$limit, $tokens + $elapsed * $limit / $window);
        $allowed = $tokens >= 1;
        if ($allowed) {
            $tokens = $tokens - 1;
        }
        $fullIn = ($limit - $tokens) * $window / $limit;
        $retry = $allowed ? 0 : max(1, (int)ceil((1 - $tokens) * $window / $limit));
        $decision = new RateLimitDecision($allowed, $limit, (int)floor($tokens), (int)ceil($epoch + $fullIn), $retry);
        return [[$tokens, $mono], $decision];
    }

    /**
     * {@inheritDoc}
     */
    public function consume(string $key, int $limit, int|float $window, ?float $mono = null, ?float $epoch = null): RateLimitDecision
    {
        $mono ??= hrtime(true) / 1e9;
        $epoch ??= microtime(true);
        if ($mono >= $this->nextSweep) {
            $this->sweep($mono);
            $this->nextSweep = $mono + (float)$window;
        }
        $held = $this->buckets[$key] ?? null;
        [$state, $decision] = self::step($held === null ? null : [$held[0], $held[1]], $limit, $window, $mono, $epoch);
        $this->buckets[$key] = [$state[0], $state[1], $state[1] + ($limit - $state[0]) * $window / $limit];
        return $decision;
    }

    /**
     * The whole tokens $key would have now, without taking one.
     *
     * @param string $key The bucket key
     * @param int $limit Capacity
     * @param int|float $window Seconds for a full refill
     * @param float|null $mono Monotonic seconds now, or null for the real clock
     * @return int Whole tokens available
     */
    public function available(string $key, int $limit, int|float $window, ?float $mono = null): int
    {
        $held = $this->buckets[$key] ?? null;
        if ($held === null) {
            return $limit;
        }
        $mono ??= hrtime(true) / 1e9;
        $elapsed = max(0.0, $mono - $held[1]);
        return (int)floor(min((float)$limit, $held[0] + $elapsed * $limit / $window));
    }

    /**
     * Drop every bucket that has refilled: a full bucket carries no state.
     *
     * @param float|null $mono Monotonic seconds now, or null for the real clock
     * @return void
     */
    public function sweep(?float $mono = null): void
    {
        $mono ??= hrtime(true) / 1e9;
        foreach ($this->buckets as $key => [, , $fullAt]) {
            if ($fullAt <= $mono) {
                unset($this->buckets[$key]);
            }
        }
    }

    /**
     * {@inheritDoc}
     */
    public function reset(?string $key = null): bool
    {
        if ($key === null) {
            $had = $this->buckets !== [];
            $this->buckets = [];
            return $had;
        }
        $had = isset($this->buckets[$key]);
        unset($this->buckets[$key]);
        return $had;
    }

    /**
     * How many buckets the store holds.
     *
     * @return int
     */
    public function size(): int
    {
        return count($this->buckets);
    }

    /**
     * {@inheritDoc}
     */
    public function ping(): void
    {
    }

    /**
     * {@inheritDoc}
     */
    public function close(): void
    {
        $this->reset();
    }

    /**
     * {@inheritDoc}
     */
    public function scheme(): string
    {
        return 'memory';
    }
}
