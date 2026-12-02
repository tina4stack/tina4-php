<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


use PHPUnit\Framework\TestCase;

/**
 * A WebSocket connection is released when the peer closes its side (parity with
 * tina4-nodejs): a client that ends its TCP side without a close frame has the
 * server close its side too and free the connection's slot, on both server
 * paths - the built-in socket server and the standalone WebSocket server, each
 * a real child process. The slot is observed through TINA4_WS_MAX_CONNECTIONS
 * (cap 2): once the peer's connection is released, a new upgrade is accepted.
 * A connection whose peer stays is kept.
 */
class WebSocketPeerCloseTest extends TestCase
{
    private const ROUTES = <<<'PHP'
<?php
\Tina4\Router::get('/ping', function ($request, $response) {
    return $response->json(['pong' => true]);
});
\Tina4\Router::websocket('/ws/peer', function ($connection, $data, $event) {
});
PHP;

    /** @var array<int, resource> */
    private array $sockets = [];

    /** @var resource|null the standalone server child, started by this test */
    private $standalone = null;

    private ?string $standaloneDir = null;

    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            if (is_resource($socket)) {
                @fclose($socket);
            }
        }
        $this->sockets = [];
        if (is_resource($this->standalone)) {
            proc_terminate($this->standalone);
            proc_close($this->standalone);
        }
        $this->standalone = null;
        if ($this->standaloneDir !== null) {
            @unlink($this->standaloneDir . '/server.php');
            @unlink($this->standaloneDir . '/out.log');
            @rmdir($this->standaloneDir);
        }
    }

    /** Send an upgrade request; returns [status line, socket]. */
    private function upgrade(int $port, string $path): array
    {
        $sock = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 5);
        $this->assertNotFalse($sock, "could not connect: {$errstr}");
        $this->sockets[] = $sock;
        fwrite($sock, "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nUpgrade: websocket\r\n"
            . "Connection: Upgrade\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\n\r\n");
        stream_set_blocking($sock, false);
        $buffer = '';
        $deadline = microtime(true) + 5;
        while (!str_contains($buffer, "\r\n\r\n") && microtime(true) < $deadline) {
            $chunk = @fread($sock, 8192);
            if ($chunk !== false && $chunk !== '') {
                $buffer .= $chunk;
                continue;
            }
            if (feof($sock)) {
                break;
            }
            usleep(5000);
        }
        return [strtok($buffer, "\r\n") ?: '', $sock];
    }

    /** True once the server has closed its side of $sock (EOF) within $seconds. */
    private static function serverClosedItsSide($sock, float $seconds): bool
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            $chunk = @fread($sock, 8192);
            if (($chunk === '' || $chunk === false) && feof($sock)) {
                return true;
            }
            usleep(20000);
        }
        return false;
    }

    private function assertPeerCloseReleases(int $port, string $path): void
    {
        [$status, $stays] = $this->upgrade($port, $path);
        $this->assertStringContainsString(' 101 ', $status . ' ', "first connection refused: {$status}");
        [$status, $leaves] = $this->upgrade($port, $path);
        $this->assertStringContainsString(' 101 ', $status . ' ', "second connection refused: {$status}");
        [$status] = $this->upgrade($port, $path);
        $this->assertSame('HTTP/1.1 503 Service Unavailable', $status, 'the cap of 2 did not hold');

        stream_socket_shutdown($leaves, STREAM_SHUT_WR); // FIN, no close frame
        $this->assertTrue(self::serverClosedItsSide($leaves, 3.0), 'the server kept its side open');

        $freed = '';
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            [$freed] = $this->upgrade($port, $path);
            if (str_contains($freed . ' ', ' 101 ')) {
                break;
            }
            usleep(100000);
        }
        $this->assertStringContainsString(' 101 ', $freed . ' ', "the slot was not freed: {$freed}");
        $this->assertFalse(feof($stays), 'a connection whose peer stays was closed');
    }

    public function testBuiltInServerReleasesAConnectionThePeerClosed(): void
    {
        $server = SocketServerApp::boot(self::ROUTES, ['TINA4_WS_MAX_CONNECTIONS' => '2']);
        try {
            $this->assertPeerCloseReleases($server->port, '/ws/peer');
        } finally {
            $server->stop();
        }
    }

    public function testStandaloneServerReleasesAConnectionThePeerClosed(): void
    {
        $this->standaloneDir = sys_get_temp_dir() . '/tina4-ws-peer-' . bin2hex(random_bytes(4));
        mkdir($this->standaloneDir);
        $port = \FreePort::get();
        $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
        file_put_contents($this->standaloneDir . '/server.php', "<?php\nrequire {$autoload};\n"
            . "(new \\Tina4\\WebSocket({$port}, ['host' => '127.0.0.1']))->start();\n");
        $childEnv = getenv();
        foreach (array_keys($childEnv) as $name) {
            if (str_starts_with($name, 'TINA4_WS_')) {
                unset($childEnv[$name]);
            }
        }
        $childEnv['TINA4_NO_BROWSER'] = 'true';
        $childEnv['TINA4_WS_MAX_CONNECTIONS'] = '2';
        $this->standalone = proc_open([PHP_BINARY, $this->standaloneDir . '/server.php'],
            [1 => ['file', $this->standaloneDir . '/out.log', 'w'], 2 => ['file', $this->standaloneDir . '/out.log', 'a']],
            $pipes, $this->standaloneDir, $childEnv);
        $this->assertIsResource($this->standalone);
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $probe = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 1);
            if ($probe !== false) {
                fclose($probe);
                break;
            }
            usleep(50000);
        }
        usleep(300000);

        $this->assertPeerCloseReleases($port, '/');
    }
}
