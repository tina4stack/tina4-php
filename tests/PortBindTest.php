<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Tina4\PortBind;

/**
 * A port another socket is LISTENING on is busy, on every OS.
 *
 * On Windows PHP's stream_socket_server() (always SO_REUSEADDR) bound a port
 * another listener held: the boot probe called a busy port free, and a second
 * server bound on top of the first and silently shared its traffic. Every case
 * here uses a REAL second listener, opened the way any PHP server opens one
 * (a default stream_socket_server()). These cases were red on Windows against
 * the plain-bind implementation and are green with the exclusive bind; on
 * Linux the OS already refused, and they are green either way.
 */
final class PortBindTest extends TestCase
{
    /** @var list<resource> */
    private array $held = [];

    protected function tearDown(): void
    {
        foreach ($this->held as $socket) {
            if (is_resource($socket)) {
                fclose($socket);
            }
        }
        $this->held = [];
    }

    /** A real listener, opened the way any PHP server opens one. Returns its port. */
    private function listenOn(string $host, int $port = 0): int
    {
        $socket = stream_socket_server("tcp://{$host}:{$port}", $errno, $errstr);
        $this->assertNotFalse($socket, "could not listen on {$host}:{$port}: {$errstr}");
        $this->held[] = $socket;
        $name = (string) stream_socket_get_name($socket, false);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    public function testAPortSomeoneListensOnIsNotFree(): void
    {
        $port = $this->listenOn('127.0.0.1');

        $this->assertFalse(PortBind::isFree('127.0.0.1', $port), 'a held port must not read as free');
    }

    public function testAWildcardListenerMakesTheLoopbackPortBusy(): void
    {
        $port = $this->listenOn('0.0.0.0');

        $this->assertFalse(PortBind::isFree('127.0.0.1', $port), 'a 0.0.0.0 listener also holds 127.0.0.1');
    }

    public function testAReleasedPortIsFreeAgain(): void
    {
        $port = $this->listenOn('127.0.0.1');
        fclose(array_pop($this->held));

        $this->assertTrue(PortBind::isFree('127.0.0.1', $port), 'the control: a released port is free');
    }

    public function testAServerCannotListenOnTopOfAnotherListener(): void
    {
        $port = $this->listenOn('127.0.0.1');

        $second = PortBind::listen('127.0.0.1', $port, ['backlog' => 16], $error);

        $this->assertFalse($second, 'a second server must be refused a port another one listens on');
        $this->assertNotSame('', (string) $error);
    }

    public function testNoServerCanListenOnTopOfAPortBindListener(): void
    {
        $first = PortBind::listen('127.0.0.1', 0, ['backlog' => 16]);
        $this->assertNotFalse($first);
        $this->held[] = $first;
        $name = (string) stream_socket_get_name($first, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);

        $intruder = @stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $errstr);

        $this->assertFalse($intruder, 'a default bind must not land on top of our listener');
    }

    public function testAPortBindListenerAcceptsRealConnections(): void
    {
        $server = PortBind::listen('127.0.0.1', 0, ['backlog' => 16]);
        $this->assertNotFalse($server);
        $this->held[] = $server;
        $name = (string) stream_socket_get_name($server, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);

        $client = stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 2);
        $this->assertNotFalse($client, $errstr);
        $accepted = stream_socket_accept($server, 2);
        $this->assertNotFalse($accepted);
        fwrite($client, 'ping');
        $this->assertSame('ping', fread($accepted, 4));
        fclose($client);
        fclose($accepted);
    }
}
