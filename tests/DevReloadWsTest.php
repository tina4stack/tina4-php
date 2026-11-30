<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


// MessageLog and the dev-admin classes live in DevAdmin.php but PSR-4 cannot
// autoload the secondary classes individually, so force-include the file.
require_once __DIR__ . '/../Tina4/DevAdmin.php';

use PHPUnit\Framework\TestCase;
use Tina4\DevAdmin;
use Tina4\Request;
use Tina4\Response;
use Tina4\Router;
use Tina4\Server;
use Tina4\WebSocket;

/**
 * Tests for the WebSocket-primary DevReload path (PHP parity).
 *
 * DevReload is WebSocket-primary: POST /__dev/api/reload re-discovers routes
 * in-process and then broadcasts an instant reload message to every browser
 * connected on /__dev_reload. The mtime poll is only a fallback. Mirrors
 * tina4-python tests/test_dev_reload_ws.py:
 *
 *   - The /__dev_reload WS route is registered (debug mode) and matchable.
 *   - POST /__dev/api/reload broadcasts a JSON {type, file, mtime} frame on
 *     /__dev_reload (code -> "reload", css -> "css" on the wire).
 *   - A broadcast failure (or zero clients) never 500s the reload endpoint.
 *   - The injected toolbar client is WebSocket-primary (poll is fallback only).
 */
class DevReloadWsTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // The reload path lazily bootstraps App / Log, which install
        // process-wide error and exception handlers (Tina4/App.php documents
        // this as the reason PHPUnit can flag a test "risky"). Warm the exact
        // path once here, before any per-test risk snapshot is taken.
        // Immediately release the App's handlers and neutralise its __destruct
        // so the warm-up App can't restore a handler at a later GC (which would
        // pop it inside an unrelated test's boundary and flag that test risky).
        // Production behaviour is unchanged.
        $warmupApp = new \Tina4\App();
        AppTestSupport::releaseHandlers($warmupApp);
        unset($warmupApp);
        DevAdmin::register();
        foreach (Router::getRoutes() as $route) {
            if ($route['pattern'] === '/__dev/api/reload' && $route['method'] === 'POST') {
                ($route['callback'])(
                    Request::create('POST', '/__dev/api/reload', null, ['type' => 'code', 'file' => 'warmup.php']),
                    new Response(true),
                );
                break;
            }
        }
    }

    /**
     * The superglobals as they were before the test. A real upgrade fills
     * them from the upgrade request (as the server does for every request),
     * so they are put back afterwards instead of leaking into later tests.
     *
     * @var array<int, array<mixed>>
     */
    private array $savedGlobals = [];

    protected function setUp(): void
    {
        $this->savedGlobals = [$_SERVER, $_GET, $_POST, $_COOKIE, $_FILES];
        Router::clear();
        $this->resetServerInstance(null);
        $this->resetReloadState();
    }

    protected function tearDown(): void
    {
        [$_SERVER, $_GET, $_POST, $_COOKIE, $_FILES] = $this->savedGlobals;
        Router::clear();
        $this->resetServerInstance(null);
    }

    // ── helpers ──────────────────────────────────────────────────────

    private function resetReloadState(): void
    {
        $ref = new \ReflectionClass(DevAdmin::class);
        foreach (['reloadMtime' => 0, 'reloadFile' => '', 'pendingReload' => false] as $name => $value) {
            // setAccessible() is a no-op on PHP 8.1+ (deprecated on 8.5), so
            // we rely on ReflectionProperty being accessible by default here.
            $ref->getProperty($name)->setValue(null, $value);
        }
    }

    private function resetServerInstance(?Server $server): void
    {
        (new \ReflectionClass(Server::class))->getProperty('instance')->setValue(null, $server);
    }

    private function findRouteCallback(string $method, string $pattern): ?callable
    {
        foreach (Router::getRoutes() as $route) {
            if ($route['pattern'] === $pattern && $route['method'] === $method) {
                return $route['callback'];
            }
        }
        return null;
    }

    private function callReloadPost(array $body = []): array
    {
        $callback = $this->findRouteCallback('POST', '/__dev/api/reload');
        $this->assertNotNull($callback, 'Reload route should be registered');
        $request = Request::create('POST', '/__dev/api/reload', null, $body);
        $response = new Response(true);
        $result = $callback($request, $response);
        return json_decode($result->getBody(), true);
    }

    /**
     * Connect a REAL WebSocket client: a real socket pair goes through the
     * server's own upgrade handshake (handleWebSocketUpgrade), so the client is
     * registered exactly as production registers one. Returns the far end,
     * with the 101 response already drained.
     *
     * @return resource
     */
    private function attachWsClient(Server $server, string $path)
    {
        // Server::start() registers /__dev_reload in debug mode; the test never
        // starts the server, so register the route the same way here.
        Router::websocket($path, function ($connection, $data, $event) {
        });
        [$near, $far] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        // Production records the raw peer at accept(); a socket pair has none,
        // so record the loopback peer a local browser would have.
        $peers = new \ReflectionProperty(Server::class, 'peerNames');
        $peers->setValue($server, [(int) $near => '127.0.0.1'] + $peers->getValue($server));

        (new \ReflectionMethod(Server::class, 'handleWebSocketUpgrade'))->invoke($server, $near, [
            '_method' => 'GET',
            '_path' => $path,
            'upgrade' => 'websocket',
            'connection' => 'Upgrade',
            'sec-websocket-key' => 'dGhlIHNhbXBsZSBub25jZQ==',
            'sec-websocket-version' => '13',
        ]);

        stream_set_blocking($far, false);
        $handshake = '';
        $deadline = microtime(true) + 1.0;
        while (!str_contains($handshake, "\r\n\r\n") && microtime(true) < $deadline) {
            $handshake .= (string)@fread($far, 1);
        }
        $this->assertStringContainsString('101 Switching Protocols', $handshake, 'the real upgrade handshake did not complete');

        return $far;
    }

    private function readBroadcastPayload($far): ?array
    {
        $raw = '';
        $deadline = microtime(true) + 1.0;
        // The frame header is at most 10 bytes; read until decodeFrame is happy.
        while (microtime(true) < $deadline) {
            $chunk = @fread($far, 8192);
            if ($chunk !== false && $chunk !== '') {
                $raw .= $chunk;
                $frame = WebSocket::decodeFrame($raw);
                if ($frame !== null) {
                    return json_decode($frame['payload'], true);
                }
            }
            usleep(2000);
        }
        return null;
    }

    // ── Registration: /__dev_reload is a registered WS route ──────────

    public function testDevReloadWsRouteRegisterable(): void
    {
        // Mirrors test_dev_reload_ws_route_registered: registering the route
        // makes it matchable by the upgrade handler (debug mode). PHP already
        // registers it in Server::start(); here we register it directly and
        // assert the registry picks it up by exact path match.
        Router::websocket('/__dev_reload', function ($connection, $data, $event) {
            // no-op — clients connect only to receive reload signals
        });

        $matched = null;
        foreach (Router::getWebSocketRoutes() as $wsRoute) {
            if ($wsRoute['path'] === '/__dev_reload') {
                $matched = $wsRoute;
                break;
            }
        }

        $this->assertNotNull($matched, '/__dev_reload must be a registered WS route');
        $this->assertSame('/__dev_reload', $matched['path']);
    }

    /**
     * Upgrade /__dev_reload through the server's own handshake from a socket
     * whose raw peer is $peer and whose Host header says localhost; return the
     * status line the server answers.
     */
    private function reloadUpgradeStatus(Server $server, string $peer): string
    {
        Router::websocket('/__dev_reload', function ($connection, $data, $event) {
        });
        [$near, $far] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $peers = new \ReflectionProperty(Server::class, 'peerNames');
        $peers->setValue($server, [(int) $near => $peer] + $peers->getValue($server));

        (new \ReflectionMethod(Server::class, 'handleWebSocketUpgrade'))->invoke($server, $near, [
            '_method' => 'GET',
            '_path' => '/__dev_reload',
            'host' => 'localhost:7145',
            'upgrade' => 'websocket',
            'connection' => 'Upgrade',
            'sec-websocket-key' => 'dGhlIHNhbXBsZSBub25jZQ==',
            'sec-websocket-version' => '13',
        ]);

        stream_set_blocking($far, false);
        $line = '';
        $deadline = microtime(true) + 1.0;
        while (!str_contains($line, "\r\n") && microtime(true) < $deadline) {
            $line .= (string)@fread($far, 1);
        }
        fclose($far);
        return trim($line);
    }

    // ── Peer gate: the Host header is the caller's, the raw peer is not ──

    public function testARemotePeerCannotOpenTheReloadSocketByClaimingLocalhost(): void
    {
        $server = new Server('127.0.0.1', 0);
        $this->resetServerInstance($server);

        $this->assertSame('HTTP/1.1 403 Forbidden', $this->reloadUpgradeStatus($server, '203.0.113.9'));
        $this->assertSame('HTTP/1.1 101 Switching Protocols', $this->reloadUpgradeStatus($server, '127.0.0.1'));
    }

    public function testAnAllowedPeerCanStillOpenTheReloadSocket(): void
    {
        $server = new Server('127.0.0.1', 0);
        $this->resetServerInstance($server);

        $_ENV['TINA4_DEV_ALLOWED_PEERS'] = '203.0.113.0/24';
        try {
            $this->assertSame('HTTP/1.1 101 Switching Protocols', $this->reloadUpgradeStatus($server, '203.0.113.9'));
        } finally {
            unset($_ENV['TINA4_DEV_ALLOWED_PEERS']);
        }
    }

    // ── Broadcast: code change -> {type:reload} on /__dev_reload ──────

    public function testReloadPostBroadcastsReloadPayload(): void
    {
        DevAdmin::register();

        $server = new Server('127.0.0.1', 0);
        $this->resetServerInstance($server);
        $far = $this->attachWsClient($server, '/__dev_reload');

        $result = $this->callReloadPost(['type' => 'code', 'file' => 'src/routes/index.php']);
        $this->assertTrue($result['ok']);
        $this->assertSame('code', $result['type']); // HTTP echoes caller's type

        $payload = $this->readBroadcastPayload($far);
        $this->assertNotNull($payload, 'WS client should have received a broadcast frame');
        $this->assertSame('reload', $payload['type']); // code normalised to reload on the wire
        $this->assertSame('src/routes/index.php', $payload['file']);
        $this->assertIsInt($payload['mtime']);

        fclose($far);
    }

    public function testReloadPostBroadcastsCssType(): void
    {
        DevAdmin::register();

        $server = new Server('127.0.0.1', 0);
        $this->resetServerInstance($server);
        $far = $this->attachWsClient($server, '/__dev_reload');

        $this->callReloadPost(['type' => 'css', 'file' => 'src/public/css/app.css']);

        $payload = $this->readBroadcastPayload($far);
        $this->assertNotNull($payload);
        $this->assertSame('css', $payload['type']);
        $this->assertSame('src/public/css/app.css', $payload['file']);

        fclose($far);
    }

    public function testReloadOnlyBroadcastsToDevReloadPath(): void
    {
        // A client on a different WS path must NOT receive the dev-reload frame.
        DevAdmin::register();

        $server = new Server('127.0.0.1', 0);
        $this->resetServerInstance($server);
        $other = $this->attachWsClient($server, '/some/other/ws');

        $this->callReloadPost(['type' => 'code', 'file' => 'src/routes/index.php']);

        $this->assertNull(
            $this->readBroadcastPayload($other),
            'A client on a non-/__dev_reload path must not receive the reload frame'
        );

        fclose($other);
    }

    // ── Resilience: broadcast failure never 500s the endpoint ─────────

    public function testReloadSurvivesNoRunningServer(): void
    {
        // No Server instance set (the common unit-test / CLI case). The
        // endpoint must still return ok and leave $pendingReload set so the
        // idle-tick fallback can broadcast once a server is running.
        DevAdmin::register();
        $this->resetServerInstance(null);

        $result = $this->callReloadPost(['type' => 'code', 'file' => 'src/routes/x.php']);
        $this->assertTrue($result['ok']);
        $this->assertTrue(DevAdmin::$pendingReload, 'pendingReload must remain set when no server broadcast ran');
    }

    public function testReloadClearsPendingAfterDirectBroadcast(): void
    {
        // When the broadcast does run against a live server, the idle-tick
        // flag is cleared so the server doesn't double-fire a payload-less
        // reload a moment later.
        DevAdmin::register();

        $server = new Server('127.0.0.1', 0);
        $this->resetServerInstance($server);
        $far = $this->attachWsClient($server, '/__dev_reload');

        $this->callReloadPost(['type' => 'code', 'file' => 'src/routes/index.php']);
        $this->assertFalse(DevAdmin::$pendingReload, 'pendingReload must clear after a live broadcast');

        fclose($far);
    }

    // ── Injected client: WebSocket-primary, poll is fallback only ─────

    /**
     * The WS-primary reloader logic used to live inline in the injected HTML,
     * so this test asserted every JS marker inside $html. Since the CSP-clean
     * refactor those JS markers live in the external `/__dev/toolbar.js` asset
     * (the HTML now only references it via `<script src>`), so the assertions
     * split cleanly along that boundary: prove the HTML pulls the external
     * asset in, and prove the WS-primary logic is present inside the asset.
     */
    public function testInjectedClientIsWebSocketPrimary(): void
    {
        $oldSuppress = DevAdmin::$suppressReload;
        DevAdmin::$suppressReload = false;
        try {
            $html = DevAdmin::renderToolbar('GET', '/', '/', 'req1', 1);
        } finally {
            DevAdmin::$suppressReload = $oldSuppress;
        }
        // toolbarJs() is a private static helper (its output ships via the
        // /__dev/toolbar.js route). Reflection reads what the route serves
        // without widening the public API just for the test.
        $js = (new \ReflectionMethod(DevAdmin::class, 'toolbarJs'))->invoke(null);

        // The HTML pulls the external CSP-clean asset in and marks the
        // reloader as enabled via data-reload; without either, the JS in the
        // asset would either never load or refuse to connect.
        $this->assertStringContainsString('<script src="/__dev/toolbar.js"></script>', $html);
        $this->assertStringContainsString('data-reload="1"', $html);

        // Opens a WebSocket to /__dev_reload (ws/wss by page protocol).
        $this->assertStringContainsString("/__dev_reload", $js);
        $this->assertStringContainsString("location.protocol === 'https:' ? 'wss' : 'ws'", $js);
        // Stops the poll on socket open; (re)starts it on close.
        $this->assertMatchesRegularExpression('/\bstopPoll\b/', $js);
        $this->assertMatchesRegularExpression('/\bstartPoll\b/', $js);
        // Reconnects after the socket drops (~2s).
        $this->assertStringContainsString('setTimeout(connect, 2000)', $js);
        // Poll uses a null sentinel and reloads when mtime DIFFERS (not just >),
        // so the first change after load is not swallowed.
        $this->assertStringContainsString('mtime === null', $js);
        $this->assertStringContainsString('d.mtime !== mtime', $js);
        $this->assertStringNotContainsString('d.mtime > mt', $js);
        $this->assertStringNotContainsString('d.mtime>mt', $js);
        // CSS swaps stylesheet hrefs; everything else does a full reload.
        $this->assertStringContainsString('location.reload()', $js);
        $this->assertStringContainsString('link[rel="stylesheet"]', $js);
        // The reloader reads the toolbar's data-reload attribute to know
        // whether to activate at all (suppression gate for the AI port).
        $this->assertStringContainsString('data-reload', $js);
    }

    /**
     * The reload client must be gated OFF when suppressed (AI/stable port).
     *
     * Before the CSP-clean refactor this checked that `/__dev_reload` and the
     * client script were absent from the injected HTML; after the refactor the
     * URL lives in the external asset, so those old assertions passed
     * VACUOUSLY regardless of what suppression did. Suppression is now
     * signalled by `data-reload="0"` on the toolbar root, which the external
     * JS reads and early-returns on. Asserting on that attribute is what
     * catches a broken suppression check.
     */
    public function testInjectedClientSuppressedOnAiPort(): void
    {
        $oldSuppress = DevAdmin::$suppressReload;
        DevAdmin::$suppressReload = true;
        try {
            $html = DevAdmin::renderToolbar('GET', '/', '/', 'req1', 1);
        } finally {
            DevAdmin::$suppressReload = $oldSuppress;
        }

        $this->assertStringContainsString('data-reload="0"', $html);
        $this->assertStringNotContainsString('data-reload="1"', $html);
    }
}
