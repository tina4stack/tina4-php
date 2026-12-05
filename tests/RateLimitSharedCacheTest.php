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
use Tina4\Middleware\RateLimitStore;

/**
 * The rate limiter's counts in a shared cache (php-fpm, Apache, `php -S`, a
 * forking server): one counter per client address per window.
 *
 * Redis, Valkey and Memcached add to it with their atomic increment, so four
 * processes counting the same key at once lose nothing. The database backend
 * has no atomic increment; there the count is read and written.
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

    /** @return array<string, int> status => count, for $count hits of one address */
    private function hits(CacheBackend $backend, int $count, int $limit): array
    {
        $ip = '203.0.113.' . random_int(1, 254) . '-' . uniqid();
        $seen = ['allowed' => 0, 'refused' => 0];
        for ($i = 0; $i < $count; $i++) {
            $seen[RateLimitStore::cacheHit($backend, 'test', $ip, $limit, 60)['allowed'] ? 'allowed' : 'refused']++;
        }
        return $seen;
    }

    #[DataProvider('atomicBackends')]
    public function testTheSharedCacheCountsUpToTheLimit(string $name, string $url, int $port, string $service): void
    {
        $this->requireService($url, $port, $service);
        $this->assertSame(['allowed' => 5, 'refused' => 3], $this->hits($this->backend($name, $url), 8, 5));
    }

    #[DataProvider('atomicBackends')]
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

    public function testTheDatabaseCacheHasNoAtomicIncrementAndStillCounts(): void
    {
        $file = sys_get_temp_dir() . '/tina4-ratelimit-db-' . uniqid() . '.db';
        try {
            $backend = $this->backend('database', 'sqlite:///' . str_replace('\\', '/', $file));
            $this->assertNull($backend->increment('k-' . uniqid(), 60));
            $this->assertSame(['allowed' => 5, 'refused' => 3], $this->hits($backend, 8, 5));
        } finally {
            @unlink($file);
        }
    }
}
