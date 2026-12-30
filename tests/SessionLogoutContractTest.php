<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

namespace Tina4\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Session;
use Tina4\Session\DatabaseSessionHandler;
use Tina4\Session\MemcachedSessionHandler;
use Tina4\Session\MongoSessionHandler;
use Tina4\Session\RedisSessionHandler;
use Tina4\Session\ValkeySessionHandler;

/**
 * A save never brings back a session another process ended.
 *
 * A save read the record and then wrote it. A logout that landed between the two
 * was undone, so a copied cookie outlived the logout for whoever kept requests in
 * flight. NO MOCKS: real processes over every real store
 * (fixtures/session_logout_contract.json, the same file in all four frameworks).
 */
class SessionLogoutContractTest extends TestCase
{
    private const SERVICES = [
        'redis' => ['REDIS', 6379],
        'valkey' => ['VALKEY', 6380],
        'memcached' => ['MEMCACHED', 11211],
        'mongodb' => ['MONGO', 27017],
    ];

    private string $dir = '';

    /** @var array<string, string|false> */
    private array $previous = [];

    protected function setUp(): void
    {
        $this->dir = str_replace('\\', '/', sys_get_temp_dir()) . '/tina4-sess-logout-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/sessions', 0755, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $name => $value) {
            $value === false ? putenv($name) : putenv("$name=$value");
        }
        foreach ([...glob($this->dir . '/sessions/*') ?: [], ...glob($this->dir . '/*') ?: []] as $file) {
            is_file($file) && @unlink($file);
        }
        @rmdir($this->dir . '/sessions');
        @rmdir($this->dir);
    }

    private static function contract(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/session_logout_contract.json'), true);
    }

    /** @return array<string, array{string}> */
    public static function stores(): array
    {
        $stores = self::contract()['stores'];
        return array_combine($stores, array_map(static fn ($store) => [$store], $stores));
    }

    /** What an application would put in .env for this store. */
    private function useStore(string $store): void
    {
        $settings = [
            'TINA4_SESSION_BACKEND' => $store,
            'TINA4_SESSION_TTL' => '3600',
            'TINA4_SESSION_PATH' => $this->dir . '/sessions',
        ];
        if (isset(self::SERVICES[$store])) {
            [$service, $defaultPort] = self::SERVICES[$store];
            $host = getenv("TINA4_TEST_{$service}_HOST") ?: '127.0.0.1';
            $port = (int) (getenv("TINA4_TEST_{$service}_PORT") ?: $defaultPort);
            $probe = @fsockopen($host, $port, $code, $error, 2);
            if ($probe === false) {
                $message = "$store is not reachable at $host:$port";
                if (getenv('TINA4_REQUIRE_SERVICES')) {
                    $this->fail('TINA4_REQUIRE_SERVICES is set but ' . $message);
                }
                $this->markTestSkipped($message);
            }
            fclose($probe);
            $name = strtoupper($store);
            $settings += [
                "TINA4_SESSION_{$name}_HOST" => $host,
                "TINA4_SESSION_{$name}_PORT" => (string) $port,
                'TINA4_SESSION_MONGO_URI' => "mongodb://$host:$port",
                'TINA4_SESSION_MONGO_DB' => 'tina4_session_logout',
            ];
        }
        if ($store === 'database') {
            $settings['TINA4_DATABASE_URL'] = 'sqlite:///' . ltrim($this->dir, '/') . '/sessions.db';
            if ($this->dir[0] === '/') {
                $settings['TINA4_DATABASE_URL'] = 'sqlite:///' . $this->dir . '/sessions.db';
            }
        }
        foreach ($settings as $name => $value) {
            $this->previous[$name] = getenv($name);
            putenv("$name=$value");
        }
    }

    /** @return array{resource, array<int, resource>} */
    private function worker(string|int|float ...$arguments): array
    {
        $command = [PHP_BINARY, __DIR__ . '/fixtures/session_logout_worker.php', ...array_map(strval(...), $arguments)];
        $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, dirname(__DIR__));
        $this->assertIsResource($process);
        return [$process, $pipes];
    }

    private function answer(array $worker): mixed
    {
        [$process, $pipes] = $worker;
        fclose($pipes[0]);
        $output = trim((string) stream_get_contents($pipes[1]));
        $errors = (string) stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($process), $errors . $output);
        $lines = explode("\n", $output);
        return json_decode(end($lines), true);
    }

    #[DataProvider('stores')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testALogoutHoldsWhileOtherProcessesKeepSavingTheSession(string $store): void
    {
        $this->useStore($store);
        $contract = self::contract();
        $ids = $this->answer($this->worker('seed', $contract['sessions']));
        $list = implode(',', $ids);
        $this->assertSame($ids, $this->answer($this->worker('read', $list)), 'precondition: every session is signed in');

        $workers = [];
        foreach ([...array_fill(0, $contract['savers'], 'save'), 'logout'] as $mode) {
            $workers[] = $this->worker($mode, $list, $contract['slot_seconds']);
        }
        foreach ($workers as [, $pipes]) {
            $this->assertSame('READY', trim((string) fgets($pipes[1])));
        }
        $start = sprintf("%.6F\n", microtime(true) + 0.1);
        foreach ($workers as [, $pipes]) {
            fwrite($pipes[0], $start);
        }
        $saves = array_map($this->answer(...), $workers);
        array_pop($saves);

        $this->assertGreaterThan(0, min($saves), 'every saver must have saved, or nothing was raced');
        $this->assertSame([], $this->answer($this->worker('read', $list)), 'a session came back after its logout');
    }

    /** The file store lives in Session itself; the race above and the marker test below cover it. */
    #[DataProvider('stores')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testUpdateWritesAStoredSessionAndRefusesAnEndedOne(string $store): void
    {
        $this->useStore($store);
        $id = bin2hex(random_bytes(16));
        if ($store === 'file') {
            $session = new Session();
            $session->write($id, ['user' => 'alice']);
            $record = glob($this->dir . '/sessions/*.json')[0];
            $kept = file_get_contents($record);
            $holder = new Session();
            $holder->start($id);
            $holder->destroy();
            // A save that was mid-rename puts the record back beside the marker.
            file_put_contents($record, $kept);
            $this->assertNull($session->read($id), 'a record beside its marker is an ended session');
            $session->write($id, ['user' => 'bob']);
            $this->assertSame('bob', $session->read($id)['user'], 'a plain write still creates a session');
            return;
        }
        $handler = match ($store) {
            'redis' => new RedisSessionHandler(),
            'valkey' => new ValkeySessionHandler(),
            'memcached' => new MemcachedSessionHandler(),
            'mongodb' => new MongoSessionHandler(),
            'database' => new DatabaseSessionHandler(),
        };

        $this->assertFalse($handler->update($id, ['user' => 'alice'], 60), 'nothing is stored yet');
        $this->assertEmpty($handler->read($id), 'a refused update must not create the session');

        $handler->write($id, ['user' => 'alice'], 60);
        $this->assertTrue($handler->update($id, ['user' => 'alice', 'n' => 1], 60));
        $this->assertSame(['user' => 'alice', 'n' => 1], $handler->read($id));

        $handler->destroy($id);
        $this->assertFalse($handler->update($id, ['user' => 'alice'], 60));
        $this->assertEmpty($handler->read($id));

        $handler->write($id, ['user' => 'bob'], 60);
        $this->assertSame(['user' => 'bob'], $handler->read($id), 'a plain write still creates a session');
        $handler->destroy($id);
        method_exists($handler, 'close') && $handler->close();
    }

    public function testGcRemovesTheMarkerOfASessionThatEndedLongAgo(): void
    {
        $this->useStore('file');
        $markers = [];
        foreach (['old', 'recent'] as $which) {
            $session = new Session();
            $session->start();
            $session->set('user', 'alice');
            $session->save();
            $session->destroy();
            $markers[$which] = array_values(array_diff(glob($this->dir . '/sessions/*') ?: [], $markers))[0];
        }
        $this->assertCount(2, glob($this->dir . '/sessions/*') ?: [], 'each ended session leaves one marker and no record');
        touch($markers['old'], time() - 7200);

        (new Session())->gc();

        clearstatcache();
        $this->assertSame([$markers['recent']], glob($this->dir . '/sessions/*'));
    }
}
