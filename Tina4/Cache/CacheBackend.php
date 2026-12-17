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
 *
 * CacheBackend — abstract pluggable cache backend interface.
 *
 * Mirrors Python's tina4_python.cache._CacheBackend exactly. Backends are
 * selected via the TINA4_CACHE_BACKEND env var and built by CacheFactory:
 *
 *   memory    — in-process array cache (default, zero deps)
 *   file      — JSON files in data/cache/
 *   redis     — Redis (ext-redis or raw RESP over TCP)
 *   valkey    — Valkey (Redis wire-protocol; reuses the redis transport)
 *   memcached — Memcached (zero-dep text protocol over a socket)
 *   mongodb   — MongoDB TTL collection (reuses the session handler transport)
 *   database  — tina4_cache table in any Tina4-supported database
 *
 * Each backend stores/retrieves arbitrary JSON-serialisable values keyed by
 * a string. Network/driver backends report availability via isAvailable() so
 * the factory can gracefully fall back to the file backend when the configured
 * service is unreachable.
 */

namespace Tina4\Cache;

abstract class CacheBackend
{
    /**
     * Get a value from the cache by key. Returns null on miss/expiry.
     */
    abstract public function get(string $key): mixed;

    /**
     * Store a value with a TTL in seconds (ttl <= 0 means no expiry).
     */
    abstract public function set(string $key, mixed $value, int $ttl): void;

    /**
     * Delete a key. Returns true if it existed.
     */
    abstract public function delete(string $key): bool;

    /**
     * Flush all entries and reset stats.
     */
    abstract public function clear(): void;

    /**
     * Return cache statistics.
     *
     * @return array{hits: int, misses: int, size: int, backend: string}
     */
    abstract public function stats(): array;

    /**
     * The backend's reported name (memory|file|redis|valkey|memcached|mongodb|database).
     */
    abstract public function name(): string;

    /**
     * Whether this backend is actually usable (driver present + service
     * reachable). Local backends are always available; network/driver
     * backends override this so the factory can fall back to the file backend.
     */
    public function isAvailable(): bool
    {
        return true;
    }

    /**
     * When the backend is unavailable because a driver is NOT INSTALLED (as
     * opposed to a service that is unreachable), the message naming the driver
     * and its install command; otherwise null. Only the database backend can
     * miss a driver: redis/valkey/memcached/mongodb speak their wire protocol
     * over plain sockets.
     */
    public function missingDriverMessage(): ?string
    {
        return null;
    }

    /**
     * Atomically add one to a counter and return the new value, creating it
     * at 1 with the given TTL (seconds). Two processes incrementing the same
     * key at once both count.
     *
     * Null when this backend has no atomic increment (the database and MongoDB
     * backends, and the in-process ones); a caller that needs a count then has
     * to read and write, which is not atomic across processes.
     */
    public function increment(string $key, int $ttl): ?int
    {
        return null;
    }

    /**
     * Remove expired entries and return the count removed.
     *
     * Network/driver backends (redis/valkey/memcached/mongo/database) expire
     * entries server-side via TTL, so the default is a no-op returning 0.
     * In-process backends (memory/file) override this.
     */
    public function sweep(): int
    {
        return 0;
    }

    /**
     * At most one swallowed-error warning per operation per this many seconds;
     * the next one carries how many were held back (tina4: ADR-0024 amendment
     * 2026-12-17, per-operation warning, throttled). Per instance, not an env
     * var.
     */
    public float $warnInterval = 60.0;

    /** @var array<string, array{0: float, 1: int}> op => [logged at, held back] */
    private array $warnState = [];

    /**
     * Log a backend error this cache swallowed to stay fail-open.
     *
     * The cache never raises a backend failure to the caller - a failed get is
     * a miss, a failed set a no-op, a failed delete a false - but a silent
     * swallow hides a degrading backend. So the first failure of an operation
     * logs one warning naming it (get, set, delete, clear or stats) and the
     * error, and further failures of that operation within $warnInterval
     * seconds are counted instead of logged: an outage costs one line per
     * operation per minute, not one per request. The next warning says how many
     * were held back. A genuine miss raises nothing and never gets here.
     * Logging never breaks the operation.
     *
     * @param string     $op  get, set, delete, clear or stats - never a wire command
     * @param \Throwable $exc The swallowed backend error
     */
    protected function warnSwallowed(string $op, \Throwable $exc): void
    {
        $now = hrtime(true) / 1e9;
        [$loggedAt, $held] = $this->warnState[$op] ?? [null, 0];
        if ($loggedAt !== null && $now - $loggedAt < $this->warnInterval) {
            $this->warnState[$op] = [$loggedAt, $held + 1];
            return;
        }
        $this->warnState[$op] = [$now, 0];
        $message = $held > 0
            ? "Cache {$op} failed; serving fail-open (backend error swallowed; {$held} more not logged since the last warning)"
            : "Cache {$op} failed; serving fail-open (backend error swallowed)";
        try {
            \Tina4\Log::warning($message, ['error' => $exc->getMessage()]);
        } catch (\Throwable) {
            // never let logging break the cache path
        }
    }
}
