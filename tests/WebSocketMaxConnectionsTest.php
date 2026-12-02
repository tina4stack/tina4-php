<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


use PHPUnit\Framework\TestCase;
use Tina4\WebSocket;

/**
 * TINA4_WS_MAX_CONNECTIONS (parity with tina4-python): once a server holds that
 * many open WebSocket connections (default 10000), the next upgrade is answered
 * "HTTP/1.1 503 Service Unavailable" before the handshake; a connection that
 * closes frees its slot. Driven against REAL servers on real sockets: the
 * built-in socket server and the standalone WebSocket server, each a child
 * process.
 */
class WebSocketMaxConnectionsTest extends TestCase
{
    private const CAP = 3;

    private const ROUTES = <<<'PHP'
<?php
\Tina4\Router::get('/ping', function ($request, $response) {
    return $response->json(['pong' => true]);
});
\Tina4\Router::websocket('/ws/cap', function ($connection, $data, $event) {
    if ($event === 'open') {
        $connection->send('ready');
    }
});
PHP;

    /** @var array<int, resource> sockets opened by the current test, closed in tearDown */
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
            @rmdir($this->standaloneDir);
        }
        putenv('TINA4_WS_MAX_CONNECTIONS');
        unset($_ENV['TINA4_WS_MAX_CONNECTIONS']);
    }

    /**
     * Send an upgrade request; returns [status line, socket]. The socket is closed
     * in tearDown. A connection closed before any status line arrived is retried:
     * this test is about the answer to the upgrade (101 or 503), not the accept.
     */
    private function upgrade(int $port, string $path): array
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            [$status, $sock] = $this->upgradeOnce($port, $path);
            if ($status !== '' || !feof($sock)) {
                return [$status, $sock];
            }
            usleep(50000);
        }
        return [$status, $sock];
    }

    private function upgradeOnce(int $port, string $path): array
    {
        $sock = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 5);
        $this->assertNotFalse($sock, "could not connect: {$errstr}");
        $this->sockets[] = $sock;
        fwrite($sock, "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nUpgrade: websocket\r\n"
            . "Connection: Upgrade\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\n\r\n");
        stream_set_blocking($sock, false);
        $buffer = '';
        $deadline = microtime(true) + 5;
        while (!str_contains($buffer, "\r\n") && microtime(true) < $deadline) {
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

    /** Open CAP connections, the next is refused 503, closing one frees a slot (counted once). */
    private function assertCapHolds(int $port, string $path): void
    {
        $held = [];
        for ($i = 1; $i <= self::CAP; $i++) {
            [$status, $sock] = $this->upgrade($port, $path);
            $this->assertStringContainsString(' 101 ', $status . ' ', "connection {$i} of " . self::CAP . " was refused: {$status}");
            $held[] = $sock;
        }

        [$status] = $this->upgrade($port, $path);
        $this->assertSame('HTTP/1.1 503 Service Unavailable', $status, 'an upgrade past the cap was accepted');

        fclose(array_pop($held));
        // The server notices the close on its next loop pass.
        $freed = '';
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            [$freed] = $this->upgrade($port, $path);
            if (str_contains($freed . ' ', ' 101 ')) {
                break;
            }
            usleep(100000);
        }
        $this->assertStringContainsString(' 101 ', $freed . ' ', "a closed connection did not free its slot: {$freed}");

        [$status] = $this->upgrade($port, $path);
        $this->assertSame('HTTP/1.1 503 Service Unavailable', $status, 'the freed slot was counted twice');
    }

    /** Start the standalone WebSocket server in a child process; returns its port. */
    private function startStandalone(array $env): int
    {
        $this->standaloneDir = sys_get_temp_dir() . '/tina4-ws-cap-' . bin2hex(random_bytes(4));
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
        $childEnv = array_merge($childEnv, ['TINA4_NO_BROWSER' => 'true'], $env);
        $this->standalone = proc_open([PHP_BINARY, $this->standaloneDir . '/server.php'],
            [1 => ['file', $this->standaloneDir . '/out.log', 'w'], 2 => ['file', $this->standaloneDir . '/out.log', 'a']],
            $pipes, $this->standaloneDir, $childEnv);
        $this->assertIsResource($this->standalone, 'could not start the standalone server');

        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $probe = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 1);
            if ($probe !== false) {
                fclose($probe);
                return $port;
            }
            usleep(50000);
        }
        $this->fail('the standalone WebSocket server never accepted: ' . @file_get_contents($this->standaloneDir . '/out.log'));
    }

    // ── WebSocket::maxConnections() ──────────────────────────────────────────

    public function testTheDefaultIsTenThousand(): void
    {
        putenv('TINA4_WS_MAX_CONNECTIONS');
        unset($_ENV['TINA4_WS_MAX_CONNECTIONS']);
        $this->assertSame(10000, WebSocket::maxConnections());
        $this->assertSame(10000, WebSocket::DEFAULT_MAX_CONNECTIONS);
    }

    public function testAPositiveWholeNumberIsRead(): void
    {
        putenv('TINA4_WS_MAX_CONNECTIONS= 25 ');
        $this->assertSame(25, WebSocket::maxConnections());
        $this->assertTrue(WebSocket::atConnectionCap(25));
        $this->assertFalse(WebSocket::atConnectionCap(24));
    }

    public function testAnythingElseFallsBackToTheDefault(): void
    {
        foreach (['0', '-5', 'abc', '1.5', ''] as $value) {
            putenv("TINA4_WS_MAX_CONNECTIONS={$value}");
            $this->assertSame(10000, WebSocket::maxConnections(), "'{$value}' was accepted");
        }
    }

    // ── Built-in socket server (Server::handleWebSocketUpgrade) ─────────────

    public function testBuiltInServerRefusesTheUpgradePastTheCapAndAClosedConnectionFreesASlot(): void
    {
        $server = SocketServerApp::boot(self::ROUTES, ['TINA4_WS_MAX_CONNECTIONS' => (string)self::CAP]);
        try {
            $this->assertCapHolds($server->port, '/ws/cap');
        } finally {
            $server->stop();
        }
    }

    public function testBuiltInServerAcceptsUpgradesUnderTheDefaultCap(): void
    {
        $server = SocketServerApp::boot(self::ROUTES);
        try {
            for ($i = 0; $i < self::CAP + 2; $i++) {
                [$status] = $this->upgrade($server->port, '/ws/cap');
                $this->assertStringContainsString(' 101 ', $status . ' ');
            }
        } finally {
            $server->stop();
        }
    }

    // ── Standalone WebSocket server (WebSocket::handleNewConnection) ────────

    public function testStandaloneServerRefusesTheUpgradePastTheCapAndAClosedConnectionFreesASlot(): void
    {
        $port = $this->startStandalone(['TINA4_WS_MAX_CONNECTIONS' => (string)self::CAP]);
        $this->assertCapHolds($port, '/');
    }

    public function testStandaloneServerAcceptsUpgradesUnderTheDefaultCap(): void
    {
        $port = $this->startStandalone([]);
        for ($i = 0; $i < self::CAP + 2; $i++) {
            [$status] = $this->upgrade($port, '/');
            $this->assertStringContainsString(' 101 ', $status . ' ');
        }
    }
}
