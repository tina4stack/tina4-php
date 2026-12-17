<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * CACHE CONTRACT - a swallowed backend error is logged, not silent.
 *
 * cache_contract.json invariant `a-swallowed-backend-error-is-logged`
 * (ADR-0024 amendment 2026-12-17, per-operation warning, throttled):
 *
 *   A Redis/Valkey cache operation that swallows a backend error to stay
 *   fail-open (get -> miss, set -> no-op, delete -> false, clear -> partial,
 *   stats -> size 0) logs a WARNING naming the operation - get, set, delete,
 *   clear or stats, never the wire command - so a degrading cache is visible.
 *   At most one warning per operation per 60 seconds; the next one carries how
 *   many were held back. Fail-open is unchanged: the operation never throws,
 *   and a genuine miss logs nothing. Building a backend that cannot be reached
 *   logs the factory's fallback line only, never a "serving fail-open" line.
 *
 * Every error here is real and comes from a real server or a real closed port:
 *
 * - WRONGTYPE: a list planted at the cache's own key; the string GET draws it.
 * - NOPERM: the backend signs in as its own ACL user; the test then takes every
 *   command but SELECT away from that user (ACL SETUSER <user> -@all +select).
 *   Redis applies it to the open connection, so every operation on both
 *   transports gets a real NOPERM reply. This is how set, delete, clear and
 *   stats are made to fail on a live server: none of them has a data-dependent
 *   error.
 * - A dropped connection: ACL DELUSER makes the server close the user's
 *   connections, and the reconnect is refused.
 * - An unreachable port: a port bound, read and released, so connect() fails
 *   at the OS level. The backend built there uses the raw transport.
 *
 * Each case runs on every transport this build has: ext-redis when it is
 * loaded (the `cache-driver` CI job), and the zero-dependency raw RESP always.
 *
 * The warning is read from the real log FILE, not output buffering: Tina4's
 * Log writes with fwrite() to the STDOUT stream, which ob_start() does not
 * capture. Every sink setting is passed explicitly, so a TINA4_LOG_* value an
 * earlier test left in the environment cannot send the line somewhere else.
 */

use PHPUnit\Framework\TestCase;
use Tina4\Cache\CacheFactory;
use Tina4\Cache\RedisBackend;

class CacheSwallowedErrorWarningTest extends TestCase
{
    private const PREFIX = 'tina4:cache:';
    private const OPS = ['get', 'set', 'delete', 'clear', 'stats'];

    private string $logDir = '';

    /** @var string[] */
    private array $users = [];

    protected function setUp(): void
    {
        $this->logDir = sys_get_temp_dir() . '/tina4-swallow-' . bin2hex(random_bytes(6));
        mkdir($this->logDir, 0777, true);
        \Tina4\Log::configure(
            logDir: $this->logDir,
            logFile: 'tina4.log',
            level: 'debug',
            fileLevel: 'ALL',
            format: 'text',
            output: 'file',
            strict: false,
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->users as $user) {
            try {
                $this->admin('ACL', 'DELUSER', $user);
            } catch (\Throwable) {
                // already gone
            }
        }
        $this->users = [];
        \Tina4\Log::reset();
        $this->removeTree($this->logDir);
    }

    // -- helpers -----------------------------------------------------------

    private function removeTree(string $path): void
    {
        foreach ((glob($path . '/*') ?: []) as $entry) {
            is_dir($entry) ? $this->removeTree($entry) : @unlink($entry);
        }
        @rmdir($path);
    }

    private function redisUrl(): string
    {
        return getenv('TINA4_TEST_REDIS_URL') ?: 'redis://127.0.0.1:6379';
    }

    /** @return array{host: string, port: int, path: string, auth: string} */
    private function urlParts(): array
    {
        $parts = parse_url($this->redisUrl());
        $auth = '';
        if (isset($parts['pass'])) {
            $auth = ($parts['user'] ?? '') . ':' . $parts['pass'] . '@';
        }
        return [
            'host' => $parts['host'] ?? '127.0.0.1',
            'port' => (int)($parts['port'] ?? 6379),
            'path' => $parts['path'] ?? '',
            'auth' => $auth,
        ];
    }

    private function requireRedis(): void
    {
        $parts = $this->urlParts();
        $sock = @fsockopen($parts['host'], $parts['port'], $errno, $errstr, 2);
        if (!$sock) {
            $this->markTestSkipped("[needs:redis] redis not reachable at {$parts['host']}:{$parts['port']}");
        }
        fclose($sock);
    }

    /**
     * One command as the test's own administrator, on the URL's database and
     * with its password, over the framework's raw RESP session. An error reply
     * throws.
     */
    private function admin(string ...$args): string|array|null
    {
        $admin = new RedisBackend($this->redisUrl());
        $exchange = new ReflectionMethod(RedisBackend::class, 'respExchange');
        return $exchange->invoke($admin, ...$args);
    }

    /** @return string[] */
    private function transports(): array
    {
        return extension_loaded('redis') ? ['raw', 'driver'] : ['raw'];
    }

    /** Select which shipped transport runs. Both open real sockets to the real server. */
    private function backend(string $transport, ?string $url = null): RedisBackend
    {
        $backend = new RedisBackend($url ?? $this->redisUrl());
        $this->assertTrue($backend->isAvailable(), 'the cache could not reach the redis under test');
        $reflection = new ReflectionObject($backend);
        if ($transport === 'raw') {
            $reflection->getProperty('client')->setValue($backend, null);
            $reflection->getProperty('useRaw')->setValue($backend, true);
            return $backend;
        }
        $this->assertNotNull(
            $reflection->getProperty('client')->getValue($backend),
            'ext-redis is loaded but its client never connected'
        );
        $reflection->getProperty('useRaw')->setValue($backend, false);
        return $backend;
    }

    /** A throwaway ACL user with every right; returns [user, url]. */
    private function aclUser(): array
    {
        $parts = $this->urlParts();
        $user = 'tina4_swallow_' . bin2hex(random_bytes(4));
        $password = bin2hex(random_bytes(12));
        $this->admin('ACL', 'SETUSER', $user, 'on', '>' . $password, '~*', '&*', '+@all');
        $this->users[] = $user;
        return [$user, "redis://{$user}:{$password}@{$parts['host']}:{$parts['port']}{$parts['path']}"];
    }

    private function closedPort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($server, 'could not bind an ephemeral port');
        $name = stream_socket_get_name($server, false);
        fclose($server);
        return (int)substr($name, strrpos($name, ':') + 1);
    }

    /** Everything logged so far; reading it empties the file. */
    private function logged(): string
    {
        $file = $this->logDir . '/tina4.log';
        $text = is_file($file) ? (string)file_get_contents($file) : '';
        @file_put_contents($file, '');
        return $text;
    }

    /** @return string[] */
    private function lines(string $text, string $op): array
    {
        return array_values(array_filter(
            explode("\n", $text),
            fn (string $line) => str_contains($line, "Cache {$op} failed")
        ));
    }

    private function assertOneLinePerOp(string $text, string $context): void
    {
        foreach (self::OPS as $op) {
            $this->assertCount(
                1,
                $this->lines($text, $op),
                "{$context}: expected exactly one '{$op}' warning; logged: {$text}"
            );
        }
        foreach (['setex', 'del ', 'scan', 'ping'] as $wire) {
            $this->assertStringNotContainsStringIgnoringCase("Cache {$wire}", $text, "{$context}: a wire command named the op");
        }
    }

    private function runEveryOp(RedisBackend $backend, string $context): void
    {
        $this->assertNull($backend->get('swallowed'), "{$context}: get is a miss");
        $backend->set('swallowed', ['v' => 1], 60);
        $this->assertFalse($backend->delete('swallowed'), "{$context}: delete is false");
        $backend->clear();
        $this->assertSame(0, $backend->stats()['size'], "{$context}: stats size is 0");
    }

    // -- cases --------------------------------------------------------------

    /** A real WRONGTYPE on get stays a miss (fail-open) and logs a warning. */
    public function testASwallowedBackendErrorIsLogged(): void
    {
        $this->requireRedis();
        foreach ($this->transports() as $transport) {
            $backend = $this->backend($transport);
            $key = 'p07_err_' . $transport;
            $this->admin('DEL', self::PREFIX . $key);
            $this->admin('RPUSH', self::PREFIX . $key, 'a', 'b');
            $this->logged();
            try {
                $this->assertNull($backend->get($key), "{$transport}: a backend error on get must stay a miss");
                $text = $this->logged();
                $this->assertCount(1, $this->lines($text, 'get'), "{$transport}: one get warning; logged: {$text}");
                $this->assertStringContainsString('fail-open', $text);
                $this->assertStringContainsString('WRONGTYPE', $text);
            } finally {
                $this->admin('DEL', self::PREFIX . $key);
            }
        }
    }

    /** NEGATIVE: a clean miss and healthy operations log nothing. */
    public function testAGenuineMissLogsNothing(): void
    {
        $this->requireRedis();
        foreach ($this->transports() as $transport) {
            $backend = $this->backend($transport);
            $key = 'p07_absent_' . $transport;
            $this->admin('DEL', self::PREFIX . $key);
            $this->logged();

            $this->assertNull($backend->get($key), 'an absent key is a miss');
            $backend->set($key, 1, 60);
            $backend->delete($key);
            $backend->stats();

            $text = $this->logged();
            $this->assertStringNotContainsString('fail-open', $text, "{$transport}: a healthy cache must log nothing");
        }
    }

    /** Fail-open regression: a backend error never reaches the caller. */
    public function testASwallowedOpNeverRaises(): void
    {
        $this->requireRedis();
        foreach ($this->transports() as $transport) {
            $backend = $this->backend($transport);
            $key = 'p07_noraise_' . $transport;
            $this->admin('DEL', self::PREFIX . $key);
            $this->admin('RPUSH', self::PREFIX . $key, 'a', 'b');
            try {
                $this->assertNull($backend->get($key));
            } finally {
                $this->admin('DEL', self::PREFIX . $key);
            }
        }
    }

    /** Each operation logs one warning under its own name when the live server refuses it (NOPERM). */
    public function testEveryOperationLogsItsOwnSwallowedError(): void
    {
        $this->requireRedis();
        foreach ($this->transports() as $transport) {
            [$user, $url] = $this->aclUser();
            $backend = $this->backend($transport, $url);
            $backend->set('swallowed', 1, 60);  // live and permitted first
            $this->admin('ACL', 'SETUSER', $user, '-@all', '+select');
            $this->logged();

            $this->runEveryOp($backend, $transport);

            $text = $this->logged();
            $this->assertOneLinePerOp($text, $transport);
            $this->assertStringContainsStringIgnoringCase('no permissions', $text, "{$transport}: the server's own error is logged");
        }
    }

    /** The server closes the connection mid-life and refuses the reconnect. */
    public function testADroppedConnectionIsLogged(): void
    {
        $this->requireRedis();
        foreach ($this->transports() as $transport) {
            [$user, $url] = $this->aclUser();
            $backend = $this->backend($transport, $url);
            $this->assertNull($backend->get('dropped'), 'a clean miss while live');
            $this->admin('ACL', 'DELUSER', $user);
            $this->logged();

            $this->assertNull($backend->get('dropped'));

            $text = $this->logged();
            $this->assertCount(1, $this->lines($text, 'get'), "{$transport}: a lost connection logs one warning; logged: {$text}");
            if ($transport === 'raw') {
                $this->assertStringNotContainsString('unreachable', $text, 'a refused AUTH is not an unreachable server');
            }
        }
    }

    /**
     * NEGATIVE: the start-up probe is not a swallowed operation. Building a
     * backend at a closed port logs the factory's fallback line, never
     * "serving fail-open".
     */
    public function testBuildingAnUnreachableBackendLogsNoFailOpenLine(): void
    {
        $url = 'redis://127.0.0.1:' . $this->closedPort();
        $backend = new RedisBackend($url);
        $fallback = CacheFactory::create('redis', $url, cacheDir: $this->logDir . '/fallback-cache');

        $text = $this->logged();
        $this->assertFalse($backend->isAvailable());
        $this->assertSame('file', $fallback->name());
        $this->assertStringContainsStringIgnoringCase('unavailable', $text, "the fallback must still be logged; logged: {$text}");
        $this->assertStringNotContainsString('fail-open', $text, "building a backend must not claim fail-open; logged: {$text}");
    }

    /** A real connection error (closed port) on every operation. */
    public function testAnUnreachableBackendLogsEachOperation(): void
    {
        $backend = new RedisBackend('redis://127.0.0.1:' . $this->closedPort());
        $this->logged();

        $this->runEveryOp($backend, 'unreachable');

        $this->assertOneLinePerOp($this->logged(), 'unreachable');
    }

    /** During a real outage: one warning per operation per window, and the next says how many were held back. */
    public function testTheWarningIsThrottledPerOperation(): void
    {
        $backend = new RedisBackend('redis://127.0.0.1:' . $this->closedPort());
        $this->logged();

        for ($i = 0; $i < 5; $i++) {
            $backend->get('outage');
        }
        $backend->set('outage', 1, 60);
        $text = $this->logged();
        $this->assertCount(1, $this->lines($text, 'get'), "five failed gets inside the window log once; logged: {$text}");
        $this->assertCount(1, $this->lines($text, 'set'), "the window is per operation; logged: {$text}");
        $this->assertStringNotContainsString('not logged', $text);

        // The window is 60 seconds; shorten it on this instance and wait it out.
        $backend->warnInterval = 0.2;
        usleep(300_000);
        $backend->get('outage');
        $text = $this->logged();
        $held = $this->lines($text, 'get');
        $this->assertCount(1, $held, "the window reopens with one line; logged: {$text}");
        $this->assertStringContainsString('4 more not logged since the last warning', $held[0]);

        // A new window starts at that line, and the count starts again from zero.
        $backend->warnInterval = 60.0;
        $backend->get('outage');
        $backend->get('outage');
        $this->assertSame([], $this->lines($this->logged(), 'get'), 'a new window holds the next failures back');
    }

    /** A SELECT the server refuses is not swallowed: the factory falls back instead of serving database 0. */
    public function testARejectedSelectFallsBackToFile(): void
    {
        $this->requireRedis();
        $parts = $this->urlParts();
        $url = "redis://{$parts['auth']}{$parts['host']}:{$parts['port']}/99999";
        $backend = CacheFactory::create('redis', $url, cacheDir: $this->logDir . '/select-cache');

        $this->assertSame('file', $backend->name(), 'a rejected SELECT must not leave the cache on database 0');
        $this->assertStringNotContainsString('fail-open', $this->logged());
    }

    /**
     * PHP-only: increment() (an atomic counter the other three frameworks do
     * not have) fails open like every other operation and logs under its own
     * name. A real WRONGTYPE: INCR on a list planted at the key, on each
     * transport. A plain count on a healthy key logs nothing.
     */
    public function testASwallowedIncrementIsLogged(): void
    {
        $this->requireRedis();
        foreach ($this->transports() as $transport) {
            $backend = $this->backend($transport);
            $key = 'p07_incr_' . $transport;
            $this->admin('DEL', self::PREFIX . $key);
            $this->logged();

            $this->assertSame(1, $backend->increment($key, 60), "{$transport}: a healthy count");
            $this->assertSame(2, $backend->increment($key, 60), "{$transport}: a healthy count");
            $this->assertStringNotContainsString('fail-open', $this->logged(), "{$transport}: a healthy count logs nothing");

            $this->admin('DEL', self::PREFIX . $key);
            $this->admin('RPUSH', self::PREFIX . $key, 'a', 'b');
            try {
                $this->assertNull($backend->increment($key, 60), "{$transport}: a failed count is null (fail-open)");
                $text = $this->logged();
                $this->assertCount(1, $this->lines($text, 'increment'), "{$transport}: one increment warning; logged: {$text}");
                $this->assertStringContainsString('WRONGTYPE', $text, "{$transport}: the server's own error is logged");
            } finally {
                $this->admin('DEL', self::PREFIX . $key);
            }
        }
    }

    /** PHP-only: increment() at a closed port is a real connection error, logged once under its own name. */
    public function testAnUnreachableIncrementIsLogged(): void
    {
        $backend = new RedisBackend('redis://127.0.0.1:' . $this->closedPort());
        $this->logged();

        $this->assertNull($backend->increment('outage', 60));
        $this->assertNull($backend->increment('outage', 60));

        $text = $this->logged();
        $this->assertCount(1, $this->lines($text, 'increment'), "two failures inside the window log once; logged: {$text}");
        $this->assertStringNotContainsString('Cache incr ', $text, 'the wire command never names the op');
    }
}
