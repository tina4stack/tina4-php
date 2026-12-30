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
 * Unified cache backend set — memory / file / database / redis / valkey /
 * memcached / mongodb. Mirrors tina4_python tests/test_cache_backends.py +
 * the persistent cross-instance behaviour from tests/test_db_query_cache.py.
 *
 * Network backends SKIP when their service is unreachable, so CI without those
 * services stays green; locally (with the docker harness up) they run for real.
 *
 * Parallel isolation (other agents share these containers): redis/valkey use
 * DB index 1; mongo uses the "tina4_cache_php" collection; memcached uses
 * uniquely-prefixed keys with targeted deletes (never flush_all).
 */

use PHPUnit\Framework\TestCase;
use Tina4\Cache\CacheFactory;
use Tina4\Cache\MongoBackend;
use Tina4\Cache\RedisBackend;
use Tina4\Database\CachedDatabase;
use Tina4\Database\Database;

class CacheBackendsTest extends TestCase
{
    private function reachable(string $host, int $port): bool
    {
        $s = @fsockopen($host, $port, $e, $s2, 1);
        if ($s) {
            fclose($s);
            return true;
        }
        return false;
    }

    /** Standard round-trip contract every backend must satisfy. */
    private function roundtrip(\Tina4\Cache\CacheBackend $be, string $expectName): void
    {
        $be->clear();
        $be->set('k1', ['v' => 1, 'name' => 'Alice'], 60);
        $this->assertSame(['v' => 1, 'name' => 'Alice'], $be->get('k1'));
        $this->assertNull($be->get('missing'));
        $st = $be->stats();
        $this->assertSame($expectName, $st['backend']);
        foreach (['hits', 'misses', 'size'] as $field) {
            $this->assertArrayHasKey($field, $st);
        }
        $this->assertTrue($be->delete('k1'));
        $this->assertNull($be->get('k1'));
    }

    private function clearCacheEnv(): void
    {
        foreach ([
            'TINA4_CACHE_BACKEND', 'TINA4_CACHE_URL', 'TINA4_CACHE_DIR',
            'TINA4_CACHE_USERNAME', 'TINA4_CACHE_PASSWORD', 'TINA4_CACHE_MAX_ENTRIES',
            'TINA4_DB_CACHE', 'TINA4_DB_CACHE_BACKEND', 'TINA4_DB_CACHE_URL',
            'TINA4_AUTO_CACHING',
        ] as $k) {
            unset($_ENV[$k]);
            putenv($k);
        }
        \Tina4\DotEnv::resetEnv();
    }

    protected function setUp(): void
    {
        $this->clearCacheEnv();
    }

    protected function tearDown(): void
    {
        $this->clearCacheEnv();
    }

    // ── Local backends (always available) ──────────────────────────

    public function testMemory(): void
    {
        $this->roundtrip(CacheFactory::create('memory'), 'memory');
    }

    public function testFile(): void
    {
        $dir = sys_get_temp_dir() . '/tina4_cache_test_' . uniqid();
        $be = CacheFactory::create('file', null, null, $dir);
        $this->roundtrip($be, 'file');
        $be->clear();
        @rmdir($dir);
    }

    public function testDatabaseSqlite(): void
    {
        $path = sys_get_temp_dir() . '/tina4_cache_test_' . uniqid() . '.db';
        $be = CacheFactory::create('database', 'sqlite:///' . $path);
        $this->roundtrip($be, 'database');
        @unlink($path);
    }

    public function testCacheBackendUnknownNameRaises(): void
    {
        // An unrecognised TINA4_CACHE_BACKEND raises, naming the valid set. It
        // used to fall through to memory, so a typo (redsi) produced a running
        // app with a per-process cache while the operator believed it was
        // Redis. Same contract the session layer already settled on.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Unknown cache backend 'redsi'");
        CacheFactory::create('redsi');
    }

    public function testCacheBackendKnownNamesDoNotRaise(): void
    {
        // Negative control: every documented spelling still builds.
        $this->assertSame('memory', CacheFactory::create('memory')->name());
        $this->assertSame('memory', CacheFactory::create('MEMORY')->name());
        $this->assertSame('memory', CacheFactory::create(' memory ')->name());
        $this->assertSame('memory', CacheFactory::create('')->name());
    }

    public function testUnavailableBackendFallsBackToFile(): void
    {
        // A configured backend whose service is unreachable degrades to the
        // file backend (a real working cache), not a silent no-op.
        $dir = sys_get_temp_dir() . '/tina4_cache_test_' . uniqid();
        $be = CacheFactory::create('redis', 'redis://localhost:6399', null, $dir); // dead port
        $this->assertSame('file', $be->name());
        $be->set('k', ['v' => 1], 60);
        $this->assertSame(['v' => 1], $be->get('k'));
        $be->clear();
        @rmdir($dir);
    }

    // ── Credentials (parsed in the constructor, no live server) ─────

    public function testUrlCredentialsParsed(): void
    {
        $c = (new RedisBackend('redis://alice:s3cret@127.0.0.1:6399'))->_credentials();
        $this->assertSame('alice', $c['username']);
        $this->assertSame('s3cret', $c['password']);
        $this->assertSame('127.0.0.1', $c['host']);
        $this->assertSame(6399, $c['port']);
    }

    public function testPasswordOnlyUrl(): void
    {
        $c = (new RedisBackend('redis://:justpass@127.0.0.1:6399'))->_credentials();
        $this->assertNull($c['username']);
        $this->assertSame('justpass', $c['password']);
    }

    public function testEnvCredentials(): void
    {
        $_ENV['TINA4_CACHE_USERNAME'] = 'bob';
        $_ENV['TINA4_CACHE_PASSWORD'] = 'pw';
        putenv('TINA4_CACHE_USERNAME=bob');
        putenv('TINA4_CACHE_PASSWORD=pw');
        $c = (new RedisBackend('redis://127.0.0.1:6399'))->_credentials();
        $this->assertSame('bob', $c['username']);
        $this->assertSame('pw', $c['password']);
    }

    public function testNoCredentials(): void
    {
        $c = (new RedisBackend('redis://127.0.0.1:6399'))->_credentials();
        $this->assertNull($c['username']);
        $this->assertNull($c['password']);
    }

    public function testDbIndexParsedFromUrl(): void
    {
        $c = (new RedisBackend('redis://127.0.0.1:6399/3'))->_credentials();
        $this->assertSame(3, $c['db']);
    }

    // ── Network backends (skip when unreachable) ────────────────────

    public function testRedisBackend(): void
    {
        if (!\ServiceEnv::reachable(\ServiceEnv::redisUrl())) {
            $this->markTestSkipped('[needs:redis] redis not reachable at ' . \ServiceEnv::redisUrl() . ' (TINA4_TEST_REDIS_URL)');
        }
        // DB index 1 for parallel isolation.
        $this->roundtrip(CacheFactory::create('redis', \ServiceEnv::rebuild(\ServiceEnv::redisUrl(), 'redis', '/1')), 'redis');
    }

    public function testValkeyBackend(): void
    {
        if (!\ServiceEnv::reachable(\ServiceEnv::valkeyUrl())) {
            $this->markTestSkipped('[needs:valkey] valkey not reachable at ' . \ServiceEnv::valkeyUrl() . ' (TINA4_TEST_VALKEY_URL)');
        }
        // DB index 1 for parallel isolation.
        $this->roundtrip(CacheFactory::create('valkey', \ServiceEnv::rebuild(\ServiceEnv::valkeyUrl(), 'valkey', '/1')), 'valkey');
    }

    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testMemcachedBackend(): void
    {
        if (!\ServiceEnv::reachable(\ServiceEnv::memcachedUrl())) {
            $this->markTestSkipped('[needs:memcached] memcached not reachable at ' . \ServiceEnv::memcachedUrl() . ' (TINA4_TEST_MEMCACHED_URL)');
        }
        // Uniquely-prefixed keys + targeted delete (NO flush_all — shared box).
        $be = CacheFactory::create('memcached', \ServiceEnv::memcachedUrl());
        $this->assertSame('memcached', $be->name());
        $key = 'phpcb_' . uniqid();
        $be->set($key, ['v' => 1, 'name' => 'Alice'], 60);
        $this->assertSame(['v' => 1, 'name' => 'Alice'], $be->get($key));
        $this->assertNull($be->get('phpcb_missing_' . uniqid()));
        $st = $be->stats();
        $this->assertSame('memcached', $st['backend']);
        $this->assertTrue($be->delete($key));
        $this->assertNull($be->get($key));
    }

    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testMongodbBackend(): void
    {
        if (!\ServiceEnv::reachable(\ServiceEnv::mongoUri())) {
            $this->markTestSkipped('[needs:mongo] mongodb not reachable at ' . \ServiceEnv::mongoUri() . ' (TINA4_TEST_MONGO_URI)');
        }
        // Dedicated collection for parallel isolation.
        $this->roundtrip(new MongoBackend(\ServiceEnv::mongoUri(), 1000, 'tina4_cache_php'), 'mongodb');
    }

    // ── Authenticated redis from the harness (redis-auth, port 6381) ─

    public function testRedisAuthRoundtrip(): void
    {
        if (!\ServiceEnv::reachable(\ServiceEnv::redisAuthUrl())) {
            $this->markTestSkipped('[needs:redis] auth redis not reachable at ' . \ServiceEnv::host(\ServiceEnv::redisAuthUrl()) . ':' . \ServiceEnv::port(\ServiceEnv::redisAuthUrl()) . ' (TINA4_TEST_REDIS_AUTH_URL)');
        }
        // Real authenticated round-trip — must connect (not fall back to file).
        $be = CacheFactory::create('redis', \ServiceEnv::rebuild(\ServiceEnv::redisAuthUrl(), 'redis', '/1'));
        $this->assertSame('redis', $be->name());
        $this->roundtrip($be, 'redis');
    }

    public function testRedisWrongPasswordFallsBackToFile(): void
    {
        if (!\ServiceEnv::reachable(\ServiceEnv::redisAuthUrl())) {
            $this->markTestSkipped('[needs:redis] auth redis not reachable at ' . \ServiceEnv::host(\ServiceEnv::redisAuthUrl()) . ':' . \ServiceEnv::port(\ServiceEnv::redisAuthUrl()) . ' (TINA4_TEST_REDIS_AUTH_URL)');
        }
        $dir = sys_get_temp_dir() . '/tina4_cache_test_' . uniqid();
        $be = CacheFactory::create('redis', \ServiceEnv::rebuild(\ServiceEnv::redisAuthUrl(), 'redis', '/1', ':wrongpass'), null, $dir);
        $this->assertSame('file', $be->name()); // bad auth → graceful fallback, not a no-op
        $be->set('k', ['v' => 1], 60);
        $this->assertSame(['v' => 1], $be->get('k'));
        $be->clear();
        @rmdir($dir);
    }

    // ── Persistent DB cache → unified backend (cross-instance) ──────

    public function testPersistentMemoryBackendReconstructsResult(): void
    {
        $_ENV['TINA4_DB_CACHE'] = 'true';
        $_ENV['TINA4_DB_CACHE_BACKEND'] = 'memory';
        putenv('TINA4_DB_CACHE=true');
        putenv('TINA4_DB_CACHE_BACKEND=memory');

        $db = Database::create('sqlite::memory:', autoCommit: true);
        $db->execute('CREATE TABLE t (id INTEGER PRIMARY KEY, n TEXT)');
        $db->execute("INSERT INTO t (n) VALUES ('a')");
        $db->execute("INSERT INTO t (n) VALUES ('b')");
        $db->cacheClear();

        $db->fetch('SELECT * FROM t ORDER BY id');       // miss → populate backend
        $r = $db->fetch('SELECT * FROM t ORDER BY id');  // hit → reconstructed
        $names = array_map(fn($row) => $row['n'], $r->records);
        $this->assertSame(['a', 'b'], $names);
        $stats = $db->cacheStats();
        $this->assertSame('persistent', $stats['mode']);
        $this->assertGreaterThanOrEqual(1, $stats['hits']);
    }

    public function testPersistentRedisBackendSharedAcrossInstances(): void
    {
        if (!\ServiceEnv::reachable(\ServiceEnv::redisUrl())) {
            $this->markTestSkipped('[needs:redis] redis not reachable at ' . \ServiceEnv::redisUrl() . ' (TINA4_TEST_REDIS_URL)');
        }
        // DB index 1 for parallel isolation.
        $cacheUrl = \ServiceEnv::rebuild(\ServiceEnv::redisUrl(), 'redis', '/1');
        $_ENV['TINA4_DB_CACHE'] = 'true';
        $_ENV['TINA4_DB_CACHE_BACKEND'] = 'redis';
        $_ENV['TINA4_DB_CACHE_URL'] = $cacheUrl;
        putenv('TINA4_DB_CACHE=true');
        putenv('TINA4_DB_CACHE_BACKEND=redis');
        putenv('TINA4_DB_CACHE_URL=' . $cacheUrl);

        // File-backed sqlite so a second, separate connection sees the table.
        $path = sys_get_temp_dir() . '/tina4_cache_shared_' . uniqid() . '.db';
        $url = 'sqlite:///' . $path;

        $db1 = Database::create($url, autoCommit: true);
        $db1->execute('CREATE TABLE t (id INTEGER PRIMARY KEY, n TEXT)');
        $db1->execute("INSERT INTO t (n) VALUES ('x')");
        $db1->execute("INSERT INTO t (n) VALUES ('y')");
        $db1->cacheClear();                            // clear the shared redis (DB 1)
        $db1->fetch('SELECT * FROM t ORDER BY id');    // populate shared redis

        $db2 = Database::create($url, autoCommit: true); // separate instance, same redis
        $r = $db2->fetch('SELECT * FROM t ORDER BY id'); // cross-instance hit
        $stats2 = $db2->cacheStats();
        $this->assertGreaterThanOrEqual(1, $stats2['hits']);
        $this->assertSame(0, $stats2['misses']);
        $names = array_map(fn($row) => $row['n'], $r->records);
        $this->assertSame(['x', 'y'], $names);
        $this->assertSame('redis', $stats2['backend']);

        $db1->cacheClear();
        @unlink($path);
    }

    /**
     * Regression: `size` reported the WHOLE SERVER's item count.
     *
     * Memcached was the only backend of the seven that leaked: it read the
     * global `curr_items` from `stats`, so cacheStats()['size'] counted every
     * key written by every other application sharing that server. Every other
     * backend is scoped.
     *
     * NO MOCK: a second REAL client writes to the same REAL server, which is
     * exactly the shared-tenant situation being asserted about.
     */
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testNegativeMemcachedSizeIgnoresAnotherTenantsKeys(): void
    {
        $this->skipUnlessMemcached();
        $b = new \Tina4\Cache\MemcachedBackend(\ServiceEnv::memcachedUrl());
        $b->clear();
        $this->assertSame(0, $b->stats()['size']);

        $sock = $this->rawMemcached();
        for ($i = 0; $i < 6; $i++) {
            fwrite($sock, "set other:tenant:{$i} 0 60 5\r\nhello\r\n");
            fgets($sock);
        }
        fclose($sock);

        $this->assertSame(0, $b->stats()['size'], 'size must count OUR entries, not the server\'s');

        $b->set('mine', ['a' => 1], 60);
        $this->assertSame(1, $b->stats()['size'], 'our own entry must be counted');
        $b->clear();
    }

    /**
     * Regression: `clear()` sent `flush_all` and wiped the WHOLE server.
     *
     * cacheClear() is public API. On memcached it destroyed every key on the
     * instance, including every other application sharing it. A shared
     * memcached is the normal deployment, so this was data loss for anyone else
     * on the box.
     */
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testNegativeMemcachedClearDoesNotWipeAnotherTenantsKeys(): void
    {
        $this->skipUnlessMemcached();
        $b = new \Tina4\Cache\MemcachedBackend(\ServiceEnv::memcachedUrl());
        $b->clear();
        $b->set('ours', ['a' => 1], 60);

        $sock = $this->rawMemcached();
        fwrite($sock, "set other:survivor 0 60 5\r\nhello\r\n");
        fgets($sock);
        fclose($sock);

        $b->clear();

        $this->assertNull($b->get('ours'));
        $this->assertSame(0, $b->stats()['size']);

        $sock = $this->rawMemcached();
        fwrite($sock, "get other:survivor\r\n");
        $resp = '';
        while (!str_contains($resp, "END\r\n")) {
            $line = fgets($sock);
            if ($line === false) {
                break;
            }
            $resp .= $line;
        }
        fclose($sock);
        $this->assertStringContainsString('hello', $resp, "clear() destroyed another tenant's key");

        $sock = $this->rawMemcached();
        fwrite($sock, "delete other:survivor\r\n");
        fgets($sock);
        fclose($sock);
    }

    /** A raw second client on the same server — deliberately NOT the backend. */
    private function rawMemcached()
    {
        $sock = @fsockopen(\ServiceEnv::host(\ServiceEnv::memcachedUrl()), \ServiceEnv::port(\ServiceEnv::memcachedUrl()), $e, $s, 3);
        if ($sock === false) {
            $this->markTestSkipped('[needs:memcached] memcached not reachable at ' . \ServiceEnv::memcachedUrl());
        }
        return $sock;
    }

    private function skipUnlessMemcached(): void
    {
        $probe = @fsockopen(\ServiceEnv::host(\ServiceEnv::memcachedUrl()), \ServiceEnv::port(\ServiceEnv::memcachedUrl()), $e, $s, 2);
        if ($probe === false) {
            if (getenv('TINA4_REQUIRE_SERVICES')) {
                $this->fail('TINA4_REQUIRE_SERVICES is set but memcached is unreachable');
            }
            $this->markTestSkipped('[needs:memcached] memcached not reachable at ' . \ServiceEnv::memcachedUrl());
        }
        fclose($probe);
    }
}
