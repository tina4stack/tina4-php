<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * CACHE CONTRACT - a swallowed backend error is logged, not silent (idea 07).
 *
 * cache_contract.json invariant `a-swallowed-backend-error-is-logged`:
 *
 *   A Redis/Valkey cache operation that swallows a LIVE backend error to stay
 *   fail-open (get -> miss, set -> no-op, delete -> false, clear -> partial)
 *   FIRST logs a warning naming the operation, so a silently-degrading cache is
 *   visible in the logs. Fail-open itself is UNCHANGED (the op never raises),
 *   and a genuine miss (no error) logs nothing.
 *
 *   Owner-approved (idea 07): fail-open is already the behaviour; what was added
 *   is a warning for each swallowed error, so a silently-degrading cache no
 *   longer passes without a word.
 *
 * REAL BACKEND, REAL ERROR. No mocks. A raw RESP write plants a LIST at the
 * cache's own (prefixed) key; the cache's string GET then draws a genuine
 * WRONGTYPE reply from the live server - a real backend error the cache
 * swallows to a miss. Redis itself raises it; nothing stands in for Redis. (A
 * WRONGTYPE, unlike a dropped connection, is deterministic and immediate, so
 * the proof needs no flaky partition.)
 *
 * The warning is read from the real log FILE, not output buffering: Tina4's Log
 * writes with fwrite() to the STDOUT stream, which ob_start() does not capture,
 * so an assertion built on it would pass or fail for the wrong reason (the same
 * reason CacheProviderSelectionTest gives).
 */

use PHPUnit\Framework\TestCase;
use Tina4\Cache\RedisBackend;

class CacheSwallowedErrorWarningTest extends TestCase
{
    private const PREFIX = 'tina4:cache:';

    /** @var string[] */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        \Tina4\Log::configure(logDir: 'logs', level: 'info');
        foreach ($this->tempDirs as $dir) {
            foreach ((glob($dir . '/*') ?: []) as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
        $this->tempDirs = [];
    }

    private function redisUrl(): string
    {
        return getenv('TINA4_TEST_REDIS_URL') ?: 'redis://127.0.0.1:6379';
    }

    private function hostPort(): array
    {
        $parts = parse_url($this->redisUrl());
        return [$parts['host'] ?? '127.0.0.1', (int)($parts['port'] ?? 6379)];
    }

    private function requireRedis(): void
    {
        [$host, $port] = $this->hostPort();
        $sock = @fsockopen($host, $port, $errno, $errstr, 2);
        if (!$sock) {
            $this->markTestSkipped("[needs:redis] redis not reachable at {$host}:{$port}");
        }
        fclose($sock);
    }

    /**
     * Run one raw RESP command against the live server and return nothing - used
     * only to PLANT test state (a list) and to clean it up. Uses the backend's
     * own public RESP codec so the wire format cannot drift from production.
     */
    private function rawCommand(string ...$args): void
    {
        [$host, $port] = $this->hostPort();
        $sock = @fsockopen($host, $port, $errno, $errstr, 2);
        if (!$sock) {
            return;
        }
        fwrite($sock, RedisBackend::respEncode(...$args));
        fgets($sock); // consume the reply line
        fclose($sock);
    }

    private function plantList(string $fullKey): void
    {
        $this->rawCommand('DEL', $fullKey);
        $this->rawCommand('RPUSH', $fullKey, 'a', 'b');
    }

    private function tempLogDir(): string
    {
        $dir = sys_get_temp_dir() . '/tina4-swallow-' . bin2hex(random_bytes(6));
        @mkdir($dir, 0777, true);
        $this->tempDirs[] = $dir;
        \Tina4\Log::configure(logDir: $dir, level: 'debug', output: 'both');
        return $dir;
    }

    private function loggedText(string $dir): string
    {
        $logged = '';
        foreach ((glob($dir . '/*.log') ?: []) as $file) {
            $logged .= strtolower((string)file_get_contents($file));
        }
        return $logged;
    }

    public function testASwallowedBackendErrorIsLogged(): void
    {
        $this->requireRedis();
        $key = 'p07_err';
        $fullKey = self::PREFIX . $key;
        $this->plantList($fullKey);

        $dir = $this->tempLogDir();
        $backend = new RedisBackend($this->redisUrl());

        $this->assertNull($backend->get($key), 'a backend error on get must stay a miss (fail-open)');

        $logged = $this->loggedText($dir);
        foreach (['cache', 'get', 'fail-open'] as $needle) {
            $this->assertStringContainsString(
                $needle,
                $logged,
                "a swallowed backend error must log a warning naming the op (missing '{$needle}'); captured: {$logged}"
            );
        }

        $this->rawCommand('DEL', $fullKey);
    }

    public function testAGenuineMissLogsNothing(): void
    {
        $this->requireRedis();
        $key = 'p07_absent';
        $this->rawCommand('DEL', self::PREFIX . $key);

        $dir = $this->tempLogDir();
        $backend = new RedisBackend($this->redisUrl());

        $this->assertNull($backend->get($key), 'an absent key is a miss');

        $logged = $this->loggedText($dir);
        $this->assertStringNotContainsString(
            'fail-open',
            $logged,
            "a clean cache miss must log nothing; captured: {$logged}"
        );
    }

    public function testASwallowedOpNeverRaises(): void
    {
        $this->requireRedis();
        $key = 'p07_noraise';
        $fullKey = self::PREFIX . $key;
        $this->plantList($fullKey);

        $backend = new RedisBackend($this->redisUrl());
        // Must return the fail-open value, never raise, whatever the server said.
        $this->assertNull($backend->get($key));

        $this->rawCommand('DEL', $fullKey);
    }
}
