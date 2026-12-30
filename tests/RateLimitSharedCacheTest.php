<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Cache\CacheBackend;
use Tina4\Cache\CacheFactory;
use Tina4\Middleware\RateLimitConfigError;
use Tina4\Middleware\RateLimitPolicy;
use Tina4\Middleware\RedisRateLimitStore;

/**
 * Where a shared rate-limit quota lives (ADR-0049), and the cache backends'
 * atomic increment.
 *
 * The rate limiter shares one quota between processes only through
 * TINA4_RATE_LIMIT_URL=redis:// or valkey://, one atomic Lua script per
 * consume. It no longer counts in TINA4_CACHE_BACKEND (a fixed window that
 * memcached could share but the database and MongoDB backends could not count
 * atomically), so those schemes are refused at startup. The cache's own
 * increment stays: Redis, Valkey and Memcached add atomically, so four
 * processes counting one key at once lose nothing.
 *
 * Real services (CI provisions Redis, Valkey and Memcached; a skip names the
 * service with [needs:X], so TINA4_REQUIRE_SERVICES turns it into a failure),
 * real processes, no doubles.
 */
class RateLimitSharedCacheTest extends TestCase
{
    /** @return array<string, array{string, string, int, string}> backend, url, default port, service */
    public static function atomicBackends(): array
    {
        return [
            'redis' => ['redis', getenv('TINA4_TEST_REDIS_URL') ?: 'redis://127.0.0.1:6379', 6379, 'redis'],
            'valkey' => ['valkey', getenv('TINA4_TEST_VALKEY_URL') ?: 'valkey://127.0.0.1:6380', 6380, 'valkey'],
            'memcached' => ['memcached', getenv('TINA4_TEST_MEMCACHED_URL') ?: 'memcached://127.0.0.1:11211', 11211, 'memcached'],
        ];
    }

    /** @return array<string, array{string, string, int, string}> */
    public static function rateLimitProviders(): array
    {
        return array_slice(self::atomicBackends(), 0, 2);
    }

    private function requireService(string $url, int $defaultPort, string $service): void
    {
        $parts = parse_url(str_contains($url, '://') ? $url : '//' . $url);
        $host = $parts['host'] ?? '127.0.0.1';
        $port = (int)($parts['port'] ?? $defaultPort);
        $sock = @fsockopen($host, $port, $errno, $errstr, 2);
        if (!$sock) {
            $this->markTestSkipped("[needs:{$service}] {$service} service not reachable at {$host}:{$port}");
        }
        fclose($sock);
    }

    private function backend(string $name, string $url): CacheBackend
    {
        $backend = CacheFactory::create($name, $url);
        $this->assertSame($name, $backend->name(), "{$name} fell back to " . $backend->name());
        return $backend;
    }

    #[DataProvider('rateLimitProviders')]
    public function testTheSharedProviderCountsUpToTheLimit(string $name, string $url, int $port, string $service): void
    {
        $this->requireService($url, $port, $service);
        $rateUrl = $name . substr($url, strpos($url, '://')) . '?prefix=t49-' . bin2hex(random_bytes(4));
        $store = new RedisRateLimitStore(RateLimitPolicy::parseUrl($rateUrl));
        $key = 'ip:203.0.113.' . random_int(1, 254);
        try {
            $seen = ['allowed' => 0, 'refused' => 0];
            for ($i = 0; $i < 8; $i++) {
                $seen[$store->consume($key, 5, 60)->allowed ? 'allowed' : 'refused']++;
            }
            $this->assertSame(['allowed' => 5, 'refused' => 3], $seen);
        } finally {
            $store->reset($key);
            $store->close();
        }
    }

    #[DataProvider('atomicBackends')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testFourProcessesIncrementingAtOnceLoseNothing(string $name, string $url, int $port, string $service): void
    {
        $this->requireService($url, $port, $service);
        $key = 'ratelimit-atomic-' . uniqid();
        $autoload = str_replace('\\', '/', dirname(__DIR__) . '/vendor/autoload.php');
        $code = "require '{$autoload}'; \$b = \\Tina4\\Cache\\CacheFactory::create('{$name}', '{$url}');"
            . " for (\$i = 0; \$i < 25; \$i++) { if (\$b->increment('{$key}', 60) === null) { exit(3); } }";
        $children = [];
        for ($i = 0; $i < 4; $i++) {
            $children[] = proc_open([PHP_BINARY, '-r', $code], [], $pipes);
        }
        foreach ($children as $child) {
            $this->assertSame(0, proc_close($child), 'a child could not increment');
        }
        $this->assertSame(101, $this->backend($name, $url)->increment($key, 60));
    }

    /** @return array<string, array{string}> */
    public static function cacheOnlySchemes(): array
    {
        return [
            'memcached' => ['memcached://127.0.0.1:11211'],
            'database' => ['sqlite:///ratecache.db'],
            'mongodb' => ['mongodb://127.0.0.1:27017'],
        ];
    }

    #[DataProvider('cacheOnlySchemes')]
    public function testACacheWithNoAtomicConsumeIsNotARateLimitProvider(string $url): void
    {
        $this->expectException(RateLimitConfigError::class);
        $this->expectExceptionMessage('TINA4_RATE_LIMIT_URL');
        RateLimitPolicy::parse(['TINA4_RATE_LIMIT' => '5', 'TINA4_RATE_LIMIT_URL' => $url]);
    }

    public function testTheDatabaseCacheHasNoAtomicIncrement(): void
    {
        $file = sys_get_temp_dir() . '/tina4-ratelimit-db-' . uniqid() . '.db';
        try {
            $backend = $this->backend('database', 'sqlite:///' . str_replace('\\', '/', $file));
            $this->assertNull($backend->increment('k-' . uniqid(), 60));
        } finally {
            @unlink($file);
        }
    }
}
