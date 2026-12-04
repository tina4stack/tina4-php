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

/**
 * A client that connects while App::run() is still booting is never accepted
 * and then dropped.
 *
 * App::run() checks its port before binding (findAvailablePort). That check
 * used to open a LISTENING probe socket and close it again, so a client that
 * connected in that moment was accepted into the probe's backlog and then
 * reset: a health check saw "port open", and its request failed with an empty
 * response. Measured on Windows, where PHP boots slowly enough to hit it every
 * time and the dropped connection lingered ~0.4s first. The probe now binds
 * without listening, so a boot-time connect is refused until the real server
 * listens, and every connection that IS accepted gets an answer.
 *
 * NO MOCKS: a real `php index.php` server, real sockets, real HTTP.
 */
final class BootPortProbeTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = \TempPath::dir('tina4_boot_probe_');
        mkdir($this->dir . '/src/routes', 0777, true);
        $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
        file_put_contents(
            $this->dir . '/index.php',
            "<?php\nrequire {$autoload};\n(new \\Tina4\\App(basePath: __DIR__))->run('127.0.0.1', (int) \$argv[1]);\n"
        );
        file_put_contents(
            $this->dir . '/src/routes/ping.php',
            "<?php\n\\Tina4\\Router::get('/ping', fn (\$request, \$response) => \$response('pong'));\n"
        );
    }

    /**
     * The boot probe asks about the host the server binds, not 127.0.0.1.
     *
     * A stale listener on TINA4_HOST (here 127.0.0.2) was invisible to a probe
     * of 127.0.0.1, so the port read as free and the real bind then failed and
     * the server died. With the probe on the right host the server moves to the
     * next port and says so. (Parity: tina4-python's free-port probe.)
     */
    public function testAStaleListenerOnTheBindHostMovesTheServerToTheNextPort(): void
    {
        $holder = @stream_socket_server('tcp://127.0.0.2:0', $errno, $errstr);
        $this->assertNotFalse($holder, "could not listen on 127.0.0.2: {$errstr}");
        $name = (string) stream_socket_get_name($holder, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);

        file_put_contents(
            $this->dir . '/index.php',
            "<?php\nrequire " . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ";\n"
            . "(new \\Tina4\\App(basePath: __DIR__))->run('127.0.0.2', (int) \$argv[1]);\n"
        );
        $log = $this->dir . '/server.log';
        $env = array_replace(getenv() ?: [], [
            'TINA4_DEBUG' => 'false',
            'TINA4_SECRET' => 'boot-probe-php-secret-0123456789abcdef',
            'TINA4_OVERRIDE_CLIENT' => 'true',
            'TINA4_NO_BROWSER' => 'true',
            'TINA4_AUTO_MIGRATE' => 'false',
            'TINA4_NO_TAKEOVER' => 'true',
        ]);
        $proc = proc_open(
            [PHP_BINARY, $this->dir . '/index.php', (string) $port],
            [0 => ['file', \Tina4\Shell::nullDevice(), 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            $this->dir,
            $env
        );
        $this->assertIsResource($proc);

        $response = '';
        try {
            $deadline = microtime(true) + 20;
            $moved = 0;
            while (microtime(true) < $deadline && proc_get_status($proc)['running']) {
                // The server names the port it moved to (the next FREE one,
                // which need not be $port + 1 on a busy machine).
                if ($moved === 0) {
                    if (preg_match('/Port ' . $port . ' is in use, using port (\d+)/', (string) @file_get_contents($log), $m)) {
                        $moved = (int) $m[1];
                    }
                    usleep(50000);
                    continue;
                }
                $client = @stream_socket_client('tcp://127.0.0.2:' . $moved, $errno, $errstr, 0.2);
                if ($client === false) {
                    usleep(50000);
                    continue;
                }
                fwrite($client, "GET /ping HTTP/1.1\r\nHost: 127.0.0.2\r\nConnection: close\r\n\r\n");
                stream_set_timeout($client, 10);
                $response = (string) stream_get_contents($client);
                fclose($client);
                break;
            }
            $running = proc_get_status($proc)['running'];
        } finally {
            proc_terminate($proc, \PosixSignal::KILL);
            proc_close($proc);
            fclose($holder);
        }

        $output = (string) @file_get_contents($log);
        $this->assertTrue($running, "the server died instead of moving port: {$output}");
        $this->assertStringContainsString("Port {$port} is in use, using port ", $output);
        $this->assertStringStartsWith('HTTP/1.1 200', $response, "the server must answer on the next port: {$output}");
    }

    public function testEveryConnectionAcceptedDuringBootIsAnswered(): void
    {
        $port = \FreePort::get();
        $log = $this->dir . '/server.log';
        $env = array_replace(getenv() ?: [], [
            'TINA4_DEBUG' => 'false',
            'TINA4_SECRET' => 'boot-probe-php-secret-0123456789abcdef',
            'TINA4_OVERRIDE_CLIENT' => 'true',
            'TINA4_NO_BROWSER' => 'true',
            'TINA4_SUPPRESS' => 'true',
            'TINA4_AUTO_MIGRATE' => 'false',
        ]);
        $proc = proc_open(
            [PHP_BINARY, $this->dir . '/index.php', (string) $port],
            [0 => ['file', \Tina4\Shell::nullDevice(), 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            $this->dir,
            $env
        );
        $this->assertIsResource($proc);

        $answered = [];
        $dropped = [];
        try {
            // Dial from the moment the process starts until the server has
            // answered five requests (or 20s pass).
            $deadline = microtime(true) + 20;
            while (count($answered) < 5 && microtime(true) < $deadline) {
                $client = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 0.1);
                if ($client === false) {
                    usleep(10000);
                    continue;   // refused: nothing listening yet, which is fine
                }
                fwrite($client, "GET /ping HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
                stream_set_timeout($client, 10);
                $response = (string) stream_get_contents($client);
                fclose($client);
                if (str_starts_with($response, 'HTTP/1.1 200')) {
                    $answered[] = true;
                } else {
                    $dropped[] = $response;
                }
            }
        } finally {
            proc_terminate($proc, \PosixSignal::KILL);
            proc_close($proc);
        }

        $this->assertCount(5, $answered, 'the server never answered: ' . @file_get_contents($log));
        $this->assertSame([], $dropped, 'a connection accepted during boot was dropped without an answer');
    }
}
