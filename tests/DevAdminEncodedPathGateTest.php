<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

require_once __DIR__ . '/../Tina4/DevAdmin.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\DevAdmin;
use Tina4\ErrorTracker;
use Tina4\McpServer;
use Tina4\Middleware;
use Tina4\Request;
use Tina4\Response;
use Tina4\Router;
use Tina4\Server;

/**
 * The /__dev gate classifies the path in the SAME decoded form the router
 * matches on.
 *
 * Routes match the path with every escape decoded except %2F and %25, so
 * "/__d%65v/api/status" and "/%5F%5Fdev/api/status" reach the
 * /__dev/api/status route. The gate (Host allow-list, same-origin, raw-peer
 * loopback - ADR-0082) used to test the path as sent, saw no "/__dev" prefix
 * and let the request through: 200 from a remote peer and with a rebound Host,
 * while the plain "/__dev/api/status" was correctly refused.
 *
 * Every case goes through real dispatch: the in-process cases call the real
 * Router::dispatch() with a controllable raw peer, the socket cases talk HTTP
 * and WebSocket to a real Tina4\Server process.
 */
class DevAdminEncodedPathGateTest extends TestCase
{
    /** Escaped spellings of /__dev/api/status that the router matches. */
    private const ENCODED_STATUS = [
        'escaped letter'           => '/__d%65v/api/status',
        'escaped underscores'      => '/%5F%5Fdev/api/status',
        'lower-case hex'           => '/%5f%5fdev/api/status',
        'mixed escapes'            => '/%5F_d%65%76/api/status',
    ];

    private const REMOTE_PEER = '203.0.113.9';
    private const FOREIGN_HOST = 'rebind.evil.example';
    private const KEYS = ['TINA4_DEBUG', 'TINA4_HOST', 'TINA4_DEV_ALLOWED_PEERS', 'TINA4_LOG_LEVEL', 'TINA4_MCP'];

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    private static ?SocketServerApp $server = null;

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
    }

    protected function setUp(): void
    {
        foreach (self::KEYS as $k) {
            $this->savedEnv[$k] = getenv($k);
            putenv($k);
            unset($_ENV[$k]);
        }
        $this->env('TINA4_DEBUG', 'true');
        $this->env('TINA4_LOG_LEVEL', 'NONE');
        Router::clear();
        Middleware::reset();
        McpServer::resetDefaultServer();
        DevAdmin::register();
    }

    protected function tearDown(): void
    {
        Router::clear();
        Middleware::reset();
        McpServer::resetDefaultServer();
        ErrorTracker::reset();
        foreach (self::KEYS as $k) {
            unset($_ENV[$k]);
            $saved = $this->savedEnv[$k] ?? false;
            $saved === false ? putenv($k) : putenv("{$k}={$saved}");
        }
    }

    private function env(string $key, string $value): void
    {
        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
    }

    private function dispatchStatus(string $path, string $peer, string $host, string $method = 'GET'): int
    {
        $request = Request::create(method: $method, path: $path, headers: ['host' => $host], remoteIp: $peer);
        return Router::dispatch($request, new Response(true))->getStatusCode();
    }

    /** @return array<string, array{0: string}> */
    public static function encodedStatusPaths(): array
    {
        $cases = [];
        foreach (self::ENCODED_STATUS as $label => $path) {
            $cases[$label] = [$path];
        }
        return $cases;
    }

    // ── Router::dispatch, real raw peer ───────────────────────────────────────

    public function testThePlainDevPathIsGatedAndServedLocally(): void
    {
        $this->assertSame(403, $this->dispatchStatus('/__dev/api/status', self::REMOTE_PEER, 'localhost'));
        $this->assertSame(403, $this->dispatchStatus('/__dev/api/status', '127.0.0.1', self::FOREIGN_HOST));
        $this->assertSame(200, $this->dispatchStatus('/__dev/api/status', '127.0.0.1', 'localhost'));
    }

    #[DataProvider('encodedStatusPaths')]
    public function testAnEscapedDevPathFromARemotePeerIsRefused(string $path): void
    {
        $this->assertSame(403, $this->dispatchStatus($path, self::REMOTE_PEER, 'localhost'),
            "{$path} reaches /__dev/api/status, so a non-loopback peer must be refused");
    }

    #[DataProvider('encodedStatusPaths')]
    public function testAnEscapedDevPathWithAForeignHostIsRefused(string $path): void
    {
        $this->assertSame(403, $this->dispatchStatus($path, '127.0.0.1', self::FOREIGN_HOST),
            "{$path} reaches /__dev/api/status, so a rebound Host must be refused");
    }

    #[DataProvider('encodedStatusPaths')]
    public function testAnEscapedDevPathFromTheLocalMachineStillWorks(string $path): void
    {
        $this->assertSame(200, $this->dispatchStatus($path, '127.0.0.1', 'localhost'),
            'the router still matches the escaped path; the gate admits the local developer');
    }

    public function testAnEscapedDevRouteOutsideDevIsRefusedToo(): void
    {
        // /ai is a dev-admin probe that lives outside /__dev (DEV_EXTRA_PATHS).
        $this->assertSame(403, $this->dispatchStatus('/%61i', self::REMOTE_PEER, 'localhost'));
        $this->assertSame(403, $this->dispatchStatus('/%61i', '127.0.0.1', self::FOREIGN_HOST));
        $this->assertSame(200, $this->dispatchStatus('/%61i', '127.0.0.1', 'localhost'));
    }

    public function testADoubleEncodedPathIsDecodedOnceAndIsNotTheDevSurface(): void
    {
        // %25 stays encoded while matching, so "/__d%2565v" is never "/__dev":
        // the router does not reach a dev route and the gate does not claim it.
        $this->assertSame(404, $this->dispatchStatus('/__d%2565v/api/status', self::REMOTE_PEER, 'localhost'));
        $this->assertSame(404, $this->dispatchStatus('/__d%2565v/api/status', '127.0.0.1', self::FOREIGN_HOST));
    }

    public function testAnEncodedSlashNeverOpensADevRouteToAnOutsider(): void
    {
        // %2F stays encoded for the router AND the gate. After the prefix the
        // path is still /__dev, so it is gated; before or inside the prefix
        // neither the router nor the gate sees /__dev at all.
        $this->assertSame(403, $this->dispatchStatus('/__dev%2Fapi%2Fstatus', self::REMOTE_PEER, 'localhost'));
        $this->assertSame(403, $this->dispatchStatus('/__dev%2Fapi%2Fstatus', '127.0.0.1', self::FOREIGN_HOST));
        $this->assertSame(404, $this->dispatchStatus('/%2F__dev/api/status', self::REMOTE_PEER, 'localhost'));
        $this->assertSame(404, $this->dispatchStatus('/__d%2Fev/api/status', '127.0.0.1', self::FOREIGN_HOST));
    }

    /**
     * An escaped spelling of a dev path gets exactly the answer its plain
     * spelling gets, for every viewer: the static toolbar assets stay open to
     * any peer, the MCP surface keeps its own 404 gate for a remote peer, and
     * the rest is refused. The gate and the router see the same path.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function plainAndEscaped(): array
    {
        return [
            'status'        => ['GET', '/__dev/api/status', '/__d%65v/api/status'],
            'toolbar asset' => ['GET', '/__dev/toolbar.css', '/%5F%5Fdev/toolbar%2Ecss'],
            'mcp endpoint'  => ['POST', '/__dev/mcp', '/__dev/m%63p'],
            'mcp api'       => ['GET', '/__dev/api/mcp/tools', '/__dev/api/m%63p/tools'],
            'ai probe'      => ['GET', '/ai', '/%61i'],
        ];
    }

    #[DataProvider('plainAndEscaped')]
    public function testAnEscapedPathIsAnsweredExactlyLikeItsPlainSpelling(string $method, string $plain, string $escaped): void
    {
        $this->env('TINA4_MCP', 'true');
        Router::clear();
        Middleware::reset();
        McpServer::resetDefaultServer();
        DevAdmin::register();
        $viewers = [
            'local'        => ['127.0.0.1', 'localhost'],
            'remote peer'  => [self::REMOTE_PEER, 'localhost'],
            'foreign host' => ['127.0.0.1', self::FOREIGN_HOST],
        ];
        foreach ($viewers as $label => [$peer, $host]) {
            $this->assertSame(
                $this->dispatchStatus($plain, $peer, $host, $method),
                $this->dispatchStatus($escaped, $peer, $host, $method),
                "{$label}: {$escaped} must be answered like {$plain}"
            );
        }
    }

    public function testTheToolbarIsNotInjectedIntoAnEscapedDashboardPage(): void
    {
        $request = Request::create(method: 'GET', path: '/__d%65v', headers: ['host' => 'localhost'], remoteIp: '127.0.0.1');
        $response = Router::dispatch($request, new Response(true));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringNotContainsString('id="tina4-dev-toolbar"', (string) $response->getBody(),
            'the dashboard is a /__dev page however it is spelt, so it carries no injected toolbar');
    }

    public function testAnEscapedDevRequestIsServedInTheServerProcessNotAForkedChild(): void
    {
        // /__dev reads and writes the server's own state (the pending reload
        // flag), so it is never forked; the escaped spelling is the same route.
        $server = new Server('127.0.0.1', 0);
        (new \ReflectionProperty(Server::class, 'forkPerRequest'))->setValue($server, true);
        $shouldFork = new \ReflectionMethod(Server::class, 'shouldForkRequest');
        $this->assertFalse($shouldFork->invoke($server, '/__dev/api/reload'));
        $this->assertFalse($shouldFork->invoke($server, '/__d%65v/api/reload'));
        $this->assertTrue($shouldFork->invoke($server, '/hello'));
    }

    // ── A real Tina4\Server over the wire ────────────────────────────────────

    private static function server(): SocketServerApp
    {
        // Bound to every interface so a test can also arrive from a
        // non-loopback address of this machine (a genuine non-loopback peer).
        return self::$server ??= SocketServerApp::boot("<?php\n", [
            'TINA4_DEBUG' => 'true',
            'TINA4_LOG_LEVEL' => 'NONE',
            'TINA4_SERVE_FORK' => 'false',
        ], '0.0.0.0');
    }

    /**
     * @return array{status: ?int, headers: array<string, list<string>>, body: string, raw: string}
     */
    private function wire(string $target, string $host, array $extra = [], string $address = '127.0.0.1'): array
    {
        $server = self::server();
        $lines = array_merge(["GET {$target} HTTP/1.1", "Host: {$host}"], $extra, ['Connection: close']);
        return $server->exchange(implode("\r\n", $lines) . "\r\n\r\n", $address);
    }

    private function localHost(): string
    {
        return '127.0.0.1:' . self::server()->port;
    }

    public function testTheSocketServerRefusesAnEscapedDevPathWithAForeignHost(): void
    {
        foreach (array_merge(['plain' => '/__dev/api/status'], self::ENCODED_STATUS) as $label => $path) {
            $this->assertSame(403, $this->wire($path, self::FOREIGN_HOST)['status'], "{$label}: {$path}");
            $this->assertSame(200, $this->wire($path, $this->localHost())['status'], "{$label} (local): {$path}");
        }
        $this->assertSame(404, $this->wire('/__d%2565v/api/status', self::FOREIGN_HOST)['status'],
            'a double-encoded path is decoded once and is not the dev surface');
    }

    public function testTheSocketServerRefusesAnEscapedReloadSocketWithAForeignHost(): void
    {
        $upgrade = ['Upgrade: websocket', 'Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==', 'Sec-WebSocket-Version: 13'];
        foreach (['/__dev_reload', '/__d%65v_reload', '/%5F%5Fdev_reload'] as $path) {
            $answer = $this->wire($path, self::FOREIGN_HOST, $upgrade);
            $this->assertSame(403, $answer['status'], "{$path}: " . strtok($answer['raw'], "\r\n"));
        }
        $this->assertSame('HTTP/1.1 101 Switching Protocols',
            $this->upgradeStatusLine(self::server()->port, '/__d%65v_reload'), 'the local reload socket still opens');
    }

    public function testTheSocketServerRefusesAnEscapedDevPathFromANonLoopbackPeer(): void
    {
        $address = $this->nonLoopbackIpv4();
        if ($address === null) {
            $this->markTestSkipped('this host has no non-loopback IPv4 address');
        }
        $host = 'localhost:' . self::server()->port;
        $upgrade = ['Upgrade: websocket', 'Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==', 'Sec-WebSocket-Version: 13'];
        foreach (array_merge(['plain' => '/__dev/api/status'], self::ENCODED_STATUS) as $label => $path) {
            $this->assertSame(403, $this->wire($path, $host, [], $address)['status'], "{$label}: {$path}");
        }
        foreach (['/__dev_reload', '/__d%65v_reload'] as $path) {
            $this->assertSame(403, $this->wire($path, $host, $upgrade, $address)['status'], "reload socket {$path}");
        }
    }

    public function testTheAiPortRefusesTheReloadSocketHoweverItIsSpelt(): void
    {
        // In debug the server also listens on port + 1000, the stable test
        // port that never serves the live-reload socket.
        $aiPort = self::server()->port + 1000;
        $probe = @stream_socket_client("tcp://127.0.0.1:{$aiPort}", $errno, $errstr, 2);
        if ($probe === false) {
            $this->fail("the AI test port {$aiPort} is not open (the server reserves a port whose +1000 companion is free)");
        }
        fclose($probe);
        foreach (['/__dev_reload', '/__d%65v_reload', '/%5F%5Fdev_reload', '/__dev_reload?x=1'] as $path) {
            $this->assertSame('HTTP/1.1 404 Not Found', $this->upgradeStatusLine($aiPort, $path), $path);
        }
    }

    /** Send a WebSocket upgrade to $port and return the status line answered. */
    private function upgradeStatusLine(int $port, string $target): string
    {
        $sock = stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 5);
        $this->assertNotFalse($sock, "could not connect to {$port}: {$errstr}");
        stream_set_timeout($sock, 5);
        fwrite($sock, implode("\r\n", [
            "GET {$target} HTTP/1.1", "Host: 127.0.0.1:{$port}", 'Upgrade: websocket', 'Connection: Upgrade',
            'Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==', 'Sec-WebSocket-Version: 13',
        ]) . "\r\n\r\n");
        $line = (string) fgets($sock);
        fclose($sock);
        return trim($line);
    }

    /** The address this machine routes from, when it is not loopback. */
    private function nonLoopbackIpv4(): ?string
    {
        // A UDP "connect" sends nothing; it only picks the local source address.
        $sock = @stream_socket_client('udp://192.0.2.1:9', $errno, $errstr, 1);
        if ($sock === false) {
            return null;
        }
        $name = (string) @stream_socket_get_name($sock, false);
        fclose($sock);
        $addr = substr($name, 0, (int) strrpos($name, ':'));
        if ($addr === '' || str_starts_with($addr, '127.') || $addr === '0.0.0.0') {
            return null;
        }
        return $addr;
    }
}
