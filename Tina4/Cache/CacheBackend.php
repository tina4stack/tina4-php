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
     * Log a warning for a live backend error this cache swallowed to stay
     * fail-open.
     *
     * A cache operation that hides a backend/service error to keep serving
     * (get -> miss, set -> no-op, delete -> false, clear -> partial) must still
     * leave a trace, so a silently-degrading cache is VISIBLE in the logs
     * (idea 07 - the per-operation twin of ADR-0024's construction-time
     * fallback). Fail-open itself is unchanged; this only adds the line. A
     * genuine miss (no error) never reaches here. Never lets logging break the
     * cache path.
     *
     * @param string     $op  The operation whose error was swallowed (get/set/delete/clear).
     * @param \Throwable $exc The swallowed backend error.
     * @return void
     */
    protected function warnSwallowed(string $op, \Throwable $exc): void
    {
        if (!class_exists('\Tina4\Log')) {
            return;
        }
        try {
            \Tina4\Log::warning(
                "Cache {$op} failed; serving fail-open (backend error swallowed)",
                ['error' => $exc->getMessage()]
            );
        } catch (\Throwable) {
            // never let logging break the cache path
        }
    }
}
