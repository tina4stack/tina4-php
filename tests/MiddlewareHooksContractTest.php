<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

use PHPUnit\Framework\TestCase;
use Tina4\Middleware;
use Tina4\Middleware\HookCheck;
use Tina4\MiddlewareConfigError;

/**
 * ADR-0123: a middleware without a hook never opens a route.
 *
 * Case names are plan/v3/fixtures/middleware_hooks_contract.json's. Every case
 * boots the real built-in server in a child process and talks to it over a socket.
 */
class MiddlewareHooksContractTest extends TestCase
{
    /** @var resource|null */
    private $server = null;

    private int $port = 0;

    private string $log = '';

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server, \PosixSignal::KILL);
            proc_close($this->server);
        }
        $this->server = null;
    }

    private function boot(string $mode): void
    {
        $dir = \TempPath::dir('tina4_mw_hooks_');
        $this->port = \FreePort::get();
        $this->log = $dir . '/server.log';
        $this->server = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/middleware_hooks_contract_app.php', (string) $this->port, $dir, $mode],
            [0 => ['file', \Tina4\Shell::nullDevice(), 'r'], 1 => ['file', $this->log, 'a'], 2 => ['file', $this->log, 'a']],
            $pipes,
            $dir,
            array_replace(getenv() ?: [], [
                'TINA4_DEBUG' => 'false',
                'TINA4_SECRET' => 'middleware-hooks-php-secret-0123456789abcdef',
                'TINA4_OVERRIDE_CLIENT' => 'true',
                'TINA4_NO_BROWSER' => 'true',
                'TINA4_SUPPRESS' => 'true',
                'TINA4_AUTO_MIGRATE' => 'false',
            ])
        );
        $this->assertIsResource($this->server);
    }

    private function refusedBoot(string $mode): string
    {
        $this->boot($mode);
        $deadline = microtime(true) + 20;
        do {
            usleep(50000);
            $status = proc_get_status($this->server);
        } while ($status['running'] && microtime(true) < $deadline);
        $output = (string) file_get_contents($this->log);
        $this->assertFalse($status['running'], "the server started although it must refuse to: {$output}");
        $this->assertSame(1, $status['exitcode'], $output);
        return $output;
    }

    /** One GET as an API client, retried while the server boots. */
    private function ask(string $path): string
    {
        $deadline = microtime(true) + 20;
        while (microtime(true) < $deadline) {
            $client = @stream_socket_client("tcp://127.0.0.1:{$this->port}", $errno, $errstr, 0.2);
            if ($client === false) {
                usleep(50000);
                continue;
            }
            fwrite($client, "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1\r\nAccept: application/json\r\nConnection: close\r\n\r\n");
            stream_set_timeout($client, 10);
            $answer = (string) stream_get_contents($client);
            fclose($client);
            return $answer;
        }
        $this->fail('the server never answered: ' . file_get_contents($this->log));
    }

    public function testAGlobalMiddlewareClassWithoutAHookStopsTheBoot(): void
    {
        $output = $this->refusedBoot('global');
        $this->assertStringContainsString('Middleware HookContractGuard (global) has no public static before* or after* hook', $output);
        $this->assertStringContainsString('its methods are: beforeCheck.', $output);
    }

    public function testARouteMiddlewareClassWithoutAHookStopsTheBootAndNamesTheRoute(): void
    {
        $this->assertStringContainsString('Middleware HookContractGuard (GET /admin) has no public static', $this->refusedBoot('route'));
    }

    public function testABeforeHookAnAfterHookOrAnInheritedHookIsEnoughToBoot(): void
    {
        $this->boot('fine');
        $answer = $this->ask('/fine');
        $this->assertStringStartsWith('HTTP/1.1 200', $answer);
        $this->assertMatchesRegularExpression('/^X-After: ran\r$/mi', $answer);
        $this->assertStringEndsWith('fine', $answer);
    }

    public function testAClassWithoutAHookAttachedAfterTheBootRefusesItsRequests(): void
    {
        $this->boot('fine');
        $deadline = microtime(true) + 20;
        do {
            $answer = $this->ask('/late');
        } while (str_starts_with($answer, 'HTTP/1.1 404') && microtime(true) < $deadline);
        $this->assertStringStartsWith('HTTP/1.1 500', $answer);
        $this->assertStringNotContainsString('the page', $answer);
        $this->assertStringContainsString('INTERNAL_SERVER_ERROR', $answer);
    }

    /** The same check in process: what App::start() calls, and what it throws. */
    public function testTheCheckThrowsMiddlewareConfigErrorForAClassWithoutAHook(): void
    {
        $before = Middleware::getGlobal();
        try {
            Middleware::use(\stdClass::class);
            $this->assertFalse(HookCheck::hasHooks(\stdClass::class));
            $this->expectException(MiddlewareConfigError::class);
            $this->expectExceptionMessage('Middleware stdClass (global) has no public static before* or after* hook');
            HookCheck::assertAll();
        } finally {
            Middleware::reset();
            array_map(Middleware::use(...), $before);
        }
    }
}
