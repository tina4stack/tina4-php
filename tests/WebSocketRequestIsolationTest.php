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
 * A WebSocket handler sees ITS OWN upgrade request, never the last HTTP one.
 *
 * The socket server fills $_COOKIE / $_SERVER for every HTTP request. The
 * upgrade path used to return before doing so, so an `open` (or `message`)
 * handler read whatever the previous HTTP request left behind: another
 * client's cookies and headers. It also gave the connection an empty `ip`.
 *
 * Driven end to end: a REAL socket server process, a real HTTP request, then a
 * real WebSocket handshake over TCP.
 */
class WebSocketRequestIsolationTest extends TestCase
{
    private const ROUTES = <<<'PHP'
<?php
\Tina4\Router::get('/plain', function ($request, $response) {
    return $response->json(['cookie' => $_COOKIE['who'] ?? null]);
});

\Tina4\Router::websocket('/ws', function ($connection, $data, $event) {
    if ($event === 'open') {
        $connection->send(json_encode([
            'cookie' => $_COOKIE['who'] ?? null,
            'headerCookie' => $_SERVER['HTTP_COOKIE'] ?? null,
            'marker' => $_SERVER['HTTP_X_MARKER'] ?? null,
            'uri' => $_SERVER['REQUEST_URI'] ?? null,
            'query' => $_GET,
            'remoteAddr' => $_SERVER['REMOTE_ADDR'] ?? null,
            'ip' => $connection->ip,
        ]));
    }
    if ($event === 'message') {
        $connection->send(json_encode([
            'cookie' => $_COOKIE['who'] ?? null,
            'marker' => $_SERVER['HTTP_X_MARKER'] ?? null,
        ]));
    }
});
PHP;

    private static ?SocketServerApp $server = null;

    public static function setUpBeforeClass(): void
    {
        self::$server = SocketServerApp::boot(self::ROUTES);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
    }

    /** @return array<string, mixed> */
    private function open(string $target, array $headers): array
    {
        $ws = self::$server->webSocketFirstMessage($target, $headers);
        $this->assertStringContainsString(' 101 ', $ws['handshake'], 'the upgrade was refused: ' . $ws['handshake']);
        $this->assertNotNull($ws['message'], 'the open handler sent nothing');
        $seen = json_decode($ws['message'], true);
        $this->assertIsArray($seen);
        return $seen;
    }

    public function testTheOpenHandlerSeesTheUpgradeRequestsCookiesNotTheLastHttpRequests(): void
    {
        $plain = self::$server->get('/plain', ['Cookie: who=alice', 'X-Marker: from-http']);
        $this->assertSame(200, $plain['status']);
        $this->assertSame(['cookie' => 'alice'], json_decode($plain['body'], true));

        $seen = $this->open('/ws?room=7', ['Cookie: who=bob']);
        $this->assertSame('bob', $seen['cookie'], 'the WebSocket handler saw the previous HTTP request\'s cookie');
        $this->assertSame('who=bob', $seen['headerCookie']);
        $this->assertNull($seen['marker'], 'a header from the previous HTTP request leaked into the WebSocket handler');
        $this->assertSame('/ws?room=7', $seen['uri']);
        $this->assertSame(['room' => '7'], $seen['query']);
    }

    public function testAnUpgradeWithNoCookiesSeesNone(): void
    {
        self::$server->get('/plain', ['Cookie: who=alice']);
        $seen = $this->open('/ws', []);
        $this->assertNull($seen['cookie'], 'an upgrade without cookies saw the previous request\'s cookie');
        $this->assertNull($seen['headerCookie']);
    }

    public function testAMessageHandlerSeesItsOwnConnectionAfterAnotherHttpRequest(): void
    {
        $ws = self::$server->webSocketOpen('/ws', ['Cookie: who=bob']);
        try {
            $this->assertStringContainsString(' 101 ', $ws['handshake']);
            // Another client's HTTP request lands between the upgrade and the
            // message; the message handler must still see bob's connection.
            self::$server->get('/plain', ['Cookie: who=alice', 'X-Marker: from-http']);
            $reply = self::$server->webSocketSend($ws['socket'], 'ping');
            $this->assertNotNull($reply, 'the message handler sent nothing');
            $seen = json_decode($reply, true);
            $this->assertSame('bob', $seen['cookie'], "the message handler saw another request's cookie");
            $this->assertNull($seen['marker'], "the message handler saw another request's header");
        } finally {
            fclose($ws['socket']);
        }
    }

    public function testTheConnectionCarriesTheRealPeerAddress(): void
    {
        $seen = $this->open('/ws', []);
        $this->assertSame('127.0.0.1', $seen['ip'], 'the connection ip must be the TCP peer');
        $this->assertSame('127.0.0.1', $seen['remoteAddr']);
    }
}
