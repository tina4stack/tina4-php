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
 * The rate limiter's settings and its counts.
 *
 * Settings, the same in all four Tina4 frameworks:
 *   TINA4_RATE_LIMIT   requests per window, default 100. Setting it switches the
 *                      global limiter on at boot; `off`, `false` or `0` switches
 *                      every limiter that reads it off (logged once).
 *   TINA4_RATE_WINDOW  window in seconds, default 60.
 * Any other value that is not a positive whole number is logged once and the
 * default is used: a typing mistake never refuses every request and never
 * switches limiting off.
 *
 * Where the counts live depends on how PHP is running:
 *   - one long-lived process (the built-in server without per-request forking
 *     or a worker pool, TestClient, a CLI script): in memory;
 *   - anything that starts each request with fresh PHP state (php-fpm, Apache,
 *     `php -S`) or forks per request (the built-in server on Linux and macOS):
 *     in a store that outlives the request. That is the configured shared cache
 *     (TINA4_CACHE_BACKEND = redis, valkey, memcached, mongodb or database) when
 *     there is one, else one small locked file per client address under the
 *     app's data/ratelimit folder.
 *
 * Every table is bounded: at most MAX_TRACKED client addresses, addresses whose
 * window has passed are dropped, and when full the address seen longest ago goes.
 */
final class RateLimitStore
{
    public const DEFAULT_LIMIT = 100;
    public const DEFAULT_WINDOW = 60;
    public const MAX_TRACKED = 10000;
    private const OFF_VALUES = ['off', 'false', '0'];

    /** Whether App::start() attaches the global limiter when TINA4_RATE_LIMIT is not set at all. */
    public const ON_BY_DEFAULT = false;

    /** @var array<string, array<string, array<float>>> bucket => ip => timestamps */
    private static array $memory = [];

    /** @var array<string, float> bucket => when the memory table was last swept */
    private static array $lastSweep = [];

    /** @var array<string, true> settings already logged, so each is logged once */
    private static array $warned = [];

    private static ?CacheBackend $cache = null;
    private static bool $cacheResolved = false;

    /**
     * The limiter settings from the environment.
     *
     * `enabled`: App::start() attaches the global limiter. `off`: the operator
     * switched limiting off, so a registered limiter stands down too.
     *
     * @return array{enabled: bool, off: bool, limit: int, window: int}
     */
    public static function settings(): array
    {
        $rawLimit = (string)(DotEnv::getEnv('TINA4_RATE_LIMIT') ?? '');
        $rawWindow = (string)(DotEnv::getEnv('TINA4_RATE_WINDOW') ?? '');

        $value = strtolower(trim($rawLimit));
        $off = in_array($value, self::OFF_VALUES, true);
        if ($off) {
            self::logOnce('off', "TINA4_RATE_LIMIT={$rawLimit}: rate limiting disabled.");
            $limit = self::DEFAULT_LIMIT;
        } else {
            $limit = self::positiveInt('TINA4_RATE_LIMIT', $rawLimit, self::DEFAULT_LIMIT);
        }

        return [
            'enabled' => !$off && ($value !== '' || self::ON_BY_DEFAULT),
            'off' => $off,
            'limit' => $limit,
            'window' => self::positiveInt('TINA4_RATE_WINDOW', $rawWindow, self::DEFAULT_WINDOW),
        ];
    }

    /** A positive whole number, or the default (logged once) for anything else. Empty means the default. */
    public static function positiveInt(string $name, string $raw, int $default): int
    {
        $value = trim($raw);
        if ($value === '') {
            return $default;
        }
        if (ctype_digit($value) && (int)$value > 0) {
            return (int)$value;
        }
        self::logOnce("{$name}={$raw}", "{$name}='{$raw}' is not a positive whole number; using the default of {$default}.");
        return $default;
    }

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
     *         (not counting a refused one); oldest is the first of them.
     */
    public static function hit(string $bucket, string $ip, int $limit, int $window): array
    {
        $now = microtime(true);
        if (self::sharesMemoryAcrossRequests()) {
            self::$memory[$bucket] ??= [];
            self::$lastSweep[$bucket] ??= $now;
            return self::memoryHit(self::$memory[$bucket], self::$lastSweep[$bucket], $ip, $limit, $window, $now);
        }

        $cache = self::sharedCache();
        if ($cache !== null) {
            return self::cacheHit($cache, $bucket, $ip, $limit, $window, $now);
        }
        return self::fileHit($bucket, $ip, $limit, $window, $now);
    }

    /**
     * The sliding window over an in-memory table, bounded and swept.
     *
     * @param array<string, array<float>> $table
     * @return array{allowed: bool, count: int, oldest: float, now: float}
     */
    public static function memoryHit(array &$table, float &$lastSweep, string $ip, int $limit, int $window, ?float $now = null): array
    {
        $now ??= microtime(true);
        $cutoff = $now - $window;
        if ($now - $lastSweep > min($window, 60)) {
            self::sweep($table, $cutoff);
            $lastSweep = $now;
        }

        // Taken out and put back on every request, so the table stays in
        // last-seen order and the address seen longest ago is first.
        $timestamps = $table[$ip] ?? [];
        unset($table[$ip]);
        if (count($table) >= self::MAX_TRACKED) {
            self::sweep($table, $cutoff);
            while (count($table) >= self::MAX_TRACKED) {
                unset($table[array_key_first($table)]);
            }
        }

        $result = self::decide($timestamps, $limit, $cutoff, $now);
        $table[$ip] = $timestamps;
        return $result;
    }

    /** @param array<string, array<float>> $table */
    private static function sweep(array &$table, float $cutoff): void
    {
        foreach ($table as $ip => $timestamps) {
            if ($timestamps === [] || end($timestamps) <= $cutoff) {
                unset($table[$ip]);
            }
        }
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
            // The factory falls back to its file cache when the service is
            // unreachable; the locked file store is the better fallback here.
            self::$cache = $backend->name() === 'file' ? null : $backend;
        } catch (\Throwable) {
            self::$cache = null;
        }
        return self::$cache;
    }

    /** The folder the file store and its lock live in. */
    public static function directory(): string
    {
        $base = Router::$basePath !== '' ? Router::$basePath : '.';
        return rtrim($base, '/\\') . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'ratelimit';
    }

    private static function ensureDirectory(): ?string
    {
        $dir = self::directory();
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            self::logOnce('dir', "Rate limiter cannot create {$dir}; counting in memory for this process only.");
            return null;
        }
        return $dir;
    }

    /**
     * Read-modify-write against the shared cache under a host-wide lock.
     *
     * @return array{allowed: bool, count: int, oldest: float, now: float}
     */
    private static function cacheHit(CacheBackend $cache, string $bucket, string $ip, int $limit, int $window, float $now): array
    {
        $dir = self::ensureDirectory();
        $lock = $dir !== null ? @fopen($dir . DIRECTORY_SEPARATOR . '.lock', 'c') : false;
        if ($lock !== false) {
            flock($lock, LOCK_EX);
        }
        try {
            $key = 'tina4:ratelimit:' . hash('sha256', $bucket . '|' . $ip);
            $stored = $cache->get($key);
            $timestamps = is_array($stored) ? $stored : [];
            $result = self::decide($timestamps, $limit, $now - $window, $now);
            if ($result['allowed']) {
                $cache->set($key, $timestamps, $window);
            }
            return $result;
        } finally {
            if ($lock !== false) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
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
        $dir = self::ensureDirectory();
        $handle = $dir !== null ? @fopen($dir . DIRECTORY_SEPARATOR . hash('sha256', $bucket . '|' . $ip) . '.json', 'c+') : false;
        if ($handle === false) {
            self::$memory[$bucket] ??= [];
            self::$lastSweep[$bucket] ??= $now;
            return self::memoryHit(self::$memory[$bucket], self::$lastSweep[$bucket], $ip, $limit, $window, $now);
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
     * Drop the files of addresses whose window has passed, at most once a
     * window (and at least once a minute), and keep the newest MAX_TRACKED.
     * A file's mtime is its address's last counted request.
     */
    private static function sweepFiles(string $dir, int $window, float $now): void
    {
        $marker = $dir . DIRECTORY_SEPARATOR . '.swept';
        clearstatcache(true, $marker);
        if (is_file($marker) && $now - (float)filemtime($marker) < min($window, 60)) {
            return;
        }
        @touch($marker);

        $files = glob($dir . DIRECTORY_SEPARATOR . '*.json') ?: [];
        $live = [];
        foreach ($files as $file) {
            $modified = @filemtime($file);
            if ($modified === false) {
                continue;
            }
            if ($modified <= $now - $window) {
                @unlink($file);
            } else {
                $live[$file] = $modified;
            }
        }
        if (count($live) > self::MAX_TRACKED) {
            asort($live);
            foreach (array_slice(array_keys($live), 0, count($live) - self::MAX_TRACKED) as $file) {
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

    /** Clear the in-memory counts (one bucket, or all) and the logged-once ledger. For tests. */
    public static function reset(?string $bucket = null): void
    {
        if ($bucket === null) {
            self::$memory = [];
            self::$lastSweep = [];
            self::$warned = [];
            self::$cache = null;
            self::$cacheResolved = false;
            return;
        }
        unset(self::$memory[$bucket], self::$lastSweep[$bucket]);
    }
}
