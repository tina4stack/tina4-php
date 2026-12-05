<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

namespace Tina4\Middleware;

use Tina4\Cache\CacheBackend;
use Tina4\Cache\CacheFactory;
use Tina4\DotEnv;
use Tina4\Log;
use Tina4\Router;
use Tina4\Server;

/**
 * The rate limiter's counts. Its policy (TINA4_RATE_LIMIT, TINA4_RATE_WINDOW,
 * the off switch and the probes that are never counted) is RateLimitPolicy.
 *
 * Where the counts live depends on how PHP is running:
 *   - one long-lived process (the built-in server without per-request forking
 *     or a worker pool, TestClient, a CLI script): in memory;
 *   - anything that starts each request with fresh PHP state (php-fpm, Apache,
 *     `php -S`), forks per request, or runs a worker pool: in a store every
 *     process shares. That is the configured shared cache (TINA4_CACHE_BACKEND =
 *     redis, valkey, memcached, mongodb or database) when there is one, else one
 *     small locked file per client address under the app's data/ratelimit
 *     folder. Every fallback (an unreachable cache to files, an unwritable
 *     folder to memory) logs a warning.
 *
 * In the shared cache the count is a fixed window: one counter per client
 * address per window. Redis, Valkey and Memcached add to it with their atomic
 * increment; the database and MongoDB backends have none, so there the count is
 * read and written, and two processes counting the same address at the same
 * moment can both pass.
 *
 * Addresses whose window has passed are swept once a window.
 */
final class RateLimitStore
{
    /** @var array<string, array<string, array<float>>> bucket => ip => timestamps */
    private static array $memory = [];

    /** @var array<string, float> bucket => when the memory table was last swept */
    private static array $lastSweep = [];

    /** @var array<string, true> notices already logged, so each is logged once */
    private static array $warned = [];

    private static ?CacheBackend $cache = null;
    private static bool $cacheResolved = false;

    private static function logOnce(string $key, string $message): void
    {
        if (isset(self::$warned[$key])) {
            return;
        }
        self::$warned[$key] = true;
        try {
            Log::warning($message);
        } catch (\Throwable) {
            // logging must never break a request
        }
    }

    /**
     * Record one request from $ip in $bucket, unless it is over the limit.
     *
     * @return array{allowed: bool, count: int, oldest: float, now: float}
     *         count is the number of requests in the window after this one
     *         (not counting a refused one); oldest is when the window began.
     */
    public static function hit(string $bucket, string $ip, int $limit, int $window): array
    {
        $now = microtime(true);
        if (self::sharesMemoryAcrossRequests()) {
            return self::localHit($bucket, $ip, $limit, $window, $now);
        }

        $cache = self::sharedCache();
        if ($cache !== null) {
            return self::cacheHit($cache, $bucket, $ip, $limit, $window, $now);
        }
        return self::fileHit($bucket, $ip, $limit, $window, $now);
    }

    /** @return array{allowed: bool, count: int, oldest: float, now: float} */
    private static function localHit(string $bucket, string $ip, int $limit, int $window, float $now): array
    {
        self::$memory[$bucket] ??= [];
        self::$lastSweep[$bucket] ??= $now;
        return self::memoryHit(self::$memory[$bucket], self::$lastSweep[$bucket], $ip, $limit, $window, $now);
    }

    /**
     * The sliding window over an in-memory table, swept once a window.
     *
     * @param array<string, array<float>> $table
     * @return array{allowed: bool, count: int, oldest: float, now: float}
     */
    public static function memoryHit(array &$table, float &$lastSweep, string $ip, int $limit, int $window, ?float $now = null): array
    {
        $now ??= microtime(true);
        $cutoff = $now - $window;
        if ($now - $lastSweep >= $window) {
            foreach ($table as $address => $timestamps) {
                if ($timestamps === [] || end($timestamps) <= $cutoff) {
                    unset($table[$address]);
                }
            }
            $lastSweep = $now;
        }

        $timestamps = $table[$ip] ?? [];
        $result = self::decide($timestamps, $limit, $cutoff, $now);
        $table[$ip] = $timestamps;
        return $result;
    }

    /**
     * Apply the sliding window to one address's timestamps (in place).
     *
     * @param array<float> $timestamps
     * @return array{allowed: bool, count: int, oldest: float, now: float}
     */
    private static function decide(array &$timestamps, int $limit, float $cutoff, float $now): array
    {
        $timestamps = array_values(array_filter($timestamps, static fn($ts): bool => is_numeric($ts) && $ts > $cutoff));
        if (count($timestamps) >= $limit) {
            return ['allowed' => false, 'count' => count($timestamps), 'oldest' => (float)$timestamps[0], 'now' => $now];
        }
        $timestamps[] = $now;
        return ['allowed' => true, 'count' => count($timestamps), 'oldest' => (float)$timestamps[0], 'now' => $now];
    }

    /**
     * True when the next request is served by this same PHP process, so an
     * in-memory count survives until it.
     */
    public static function sharesMemoryAcrossRequests(): bool
    {
        if (PHP_SAPI !== 'cli') {
            return false; // php-fpm, Apache, `php -S`: fresh state on every request
        }
        $server = Server::getInstance();
        return $server === null || $server->servesFromOneProcess();
    }

    /** The configured shared cache, when TINA4_CACHE_BACKEND names one that every worker sees. */
    private static function sharedCache(): ?CacheBackend
    {
        if (self::$cacheResolved) {
            return self::$cache;
        }
        self::$cacheResolved = true;
        $name = strtolower(trim((string)(DotEnv::getEnv('TINA4_CACHE_BACKEND') ?? '')));
        if (in_array($name, ['', 'memory', 'file'], true)) {
            return null; // memory is per process; the locked file store below is safer than the file cache
        }
        try {
            $backend = CacheFactory::create($name);
        } catch (\Throwable $error) {
            self::logOnce('cache', "Rate limiter: TINA4_CACHE_BACKEND={$name} cannot be used ({$error->getMessage()}); counting in files under " . self::directory() . ' instead.');
            return null;
        }
        if ($backend->name() === 'file') {
            // The factory falls back to its file cache when the service is unreachable.
            self::logOnce('cache', "Rate limiter: TINA4_CACHE_BACKEND={$name} is unreachable; counting in files under " . self::directory() . ' instead.');
            return null;
        }
        return self::$cache = $backend;
    }

    /** The folder the file store lives in. */
    public static function directory(): string
    {
        $base = Router::$basePath !== '' ? Router::$basePath : '.';
        return rtrim($base, '/\\') . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'ratelimit';
    }

    /**
     * A fixed-window count in the shared cache: one counter per address per
     * window, added to with the backend's atomic increment where it has one.
     *
     * @return array{allowed: bool, count: int, oldest: float, now: float}
     */
    public static function cacheHit(CacheBackend $cache, string $bucket, string $ip, int $limit, int $window, ?float $now = null): array
    {
        $now ??= microtime(true);
        $slot = (int)floor($now / $window);
        $windowStart = (float)($slot * $window);
        $key = 'tina4:ratelimit:' . hash('sha256', $bucket . '|' . $ip) . ':' . $slot;

        $count = $cache->increment($key, $window + 1);
        if ($count === null) {
            // No atomic increment (database, MongoDB): read, then write.
            $stored = $cache->get($key);
            $count = (is_numeric($stored) ? (int)$stored : 0) + 1;
            if ($count <= $limit) {
                $cache->set($key, $count, $window + 1);
            }
        }

        return ['allowed' => $count <= $limit, 'count' => min($count, $limit), 'oldest' => $windowStart, 'now' => $now];
    }

    /**
     * One locked JSON file per client address. The lock is the file's own, so
     * two workers counting the same address take turns and different addresses
     * never wait for each other.
     *
     * @return array{allowed: bool, count: int, oldest: float, now: float}
     */
    private static function fileHit(string $bucket, string $ip, int $limit, int $window, float $now): array
    {
        $dir = self::directory();
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            self::logOnce('dir', "Rate limiter cannot create {$dir}; counting in memory for this process only.");
            return self::localHit($bucket, $ip, $limit, $window, $now);
        }
        $handle = @fopen($dir . DIRECTORY_SEPARATOR . hash('sha256', $bucket . '|' . $ip) . '.json', 'c+');
        if ($handle === false) {
            self::logOnce('file', "Rate limiter cannot write in {$dir}; counting in memory for this process only.");
            return self::localHit($bucket, $ip, $limit, $window, $now);
        }

        try {
            flock($handle, LOCK_EX);
            $stored = json_decode((string)stream_get_contents($handle), true);
            $timestamps = is_array($stored) ? $stored : [];
            $result = self::decide($timestamps, $limit, $now - $window, $now);
            if ($result['allowed']) {
                ftruncate($handle, 0);
                rewind($handle);
                fwrite($handle, json_encode($timestamps));
                fflush($handle);
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        self::sweepFiles($dir, $window, $now);
        return $result;
    }

    /**
     * Drop the files of addresses whose window has passed, once a window. A
     * file's mtime is its address's last counted request.
     */
    private static function sweepFiles(string $dir, int $window, float $now): void
    {
        $marker = $dir . DIRECTORY_SEPARATOR . '.swept';
        clearstatcache(true, $marker);
        if (is_file($marker) && $now - (float)filemtime($marker) < $window) {
            return;
        }
        @touch($marker);
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $file) {
            $modified = @filemtime($file);
            if ($modified !== false && $modified <= $now - $window) {
                @unlink($file);
            }
        }
    }

    /** Requests $ip has in an in-memory bucket's current window, without recording one. */
    public static function countInMemory(string $bucket, string $ip, int $window): int
    {
        $cutoff = microtime(true) - $window;
        return count(array_filter(self::$memory[$bucket][$ip] ?? [], static fn($ts): bool => $ts > $cutoff));
    }

    /** How many addresses an in-memory bucket holds (for tests and monitoring). */
    public static function tracked(string $bucket): int
    {
        return count(self::$memory[$bucket] ?? []);
    }

    /** Clear the in-memory counts (one bucket, or all), the policy and the logged-once ledgers. For tests. */
    public static function reset(?string $bucket = null): void
    {
        if ($bucket === null) {
            self::$memory = [];
            self::$lastSweep = [];
            self::$warned = [];
            RateLimitPolicy::reset();
            self::$cache = null;
            self::$cacheResolved = false;
            return;
        }
        unset(self::$memory[$bucket], self::$lastSweep[$bucket]);
    }
}
