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
 * A WebSocket frame is refused when its declared payload length is past
 * TINA4_WS_MAX_FRAME_SIZE (default 1 MiB, as in tina4-python) or has the most
 * significant bit set, which RFC 6455 section 5.2 forbids. The connection is
 * closed and the server keeps serving. Driven against a REAL socket server.
 */
class WebSocketFrameLimitTest extends TestCase
{
    private const ROUTES = <<<'PHP'
<?php
\Tina4\Router::get('/ping', function ($request, $response) {
    return $response->json(['pong' => true]);
});
\Tina4\Router::websocket('/ws', function ($connection, $data, $event) {
    if ($event === 'open') {
        $connection->send('ready');
    }
    if ($event === 'message') {
        $connection->send('echo:' . strlen($data));
    }
});
PHP;

    private const LIMIT = 200;

    private static ?SocketServerApp $server = null;

    public static function setUpBeforeClass(): void
    {
        self::$server = SocketServerApp::boot(self::ROUTES, ['TINA4_WS_MAX_FRAME_SIZE' => (string)self::LIMIT]);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
    }

    /** @return resource An upgraded connection */
    private function open()
    {
        $open = self::$server->webSocketOpen('/ws');
        $this->assertStringContainsString(' 101 ', $open['handshake']);
        $this->assertSame('ready', $open['message']);
        return $open['socket'];
    }

    /** A masked client text frame, in the shortest length form. */
    private static function clientFrame(string $text): string
    {
        $length = strlen($text);
        $head = "\x81" . match (true) {
            $length < 126 => chr(0x80 | $length),
            $length < 65536 => chr(0x80 | 126) . pack('n', $length),
            default => chr(0x80 | 127) . pack('J', $length),
        };
        $mask = random_bytes(4);
        $masked = '';
        for ($i = 0; $i < $length; $i++) {
            $masked .= chr(ord($text[$i]) ^ ord($mask[$i % 4]));
        }
        return $head . $mask . $masked;
    }

    /** A client frame header declaring $length in the 64-bit form, with its mask. */
    private static function header64(int $length): string
    {
        return "\x81\xFF" . pack('J', $length) . 'MASK';
    }

    /** @param resource $socket */
    private static function readMessage($socket): ?string
    {
        $buffer = '';
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $chunk = @fread($socket, 8192);
            if ($chunk !== false && $chunk !== '') {
                $buffer .= $chunk;
                $frame = WebSocket::decodeFrame($buffer);
                if ($frame !== null) {
                    return $frame['payload'];
                }
                continue;
            }
            usleep(5000);
        }
        return null;
    }

    /** @param resource $socket */
    private static function closedWithin($socket, float $seconds): bool
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            $chunk = @fread($socket, 8192);
            if ($chunk === false || feof($socket)) {
                return true;
            }
            usleep(20000);
        }
        return false;
    }

    private function assertServing(): void
    {
        $ping = self::$server->get('/ping');
        $this->assertSame(200, $ping['status'], 'the server stopped answering');
    }

    public function testANegativeSixtyFourBitLengthClosesTheConnection(): void
    {
        $socket = $this->open();
        fwrite($socket, self::header64(-14) . 'abc');
        $this->assertTrue(self::closedWithin($socket, 3.0), 'the connection was left open');
        $this->assertServing();
    }

    public function testALengthPastTheLimitClosesTheConnectionBeforeTheBodyArrives(): void
    {
        $socket = $this->open();
        fwrite($socket, self::header64(self::LIMIT + 1));
        $this->assertTrue(self::closedWithin($socket, 3.0), 'the server waited for an oversized frame');
        $this->assertServing();
    }

    public function testAFrameAtTheLimitIsStillDelivered(): void
    {
        $socket = $this->open();
        fwrite($socket, self::clientFrame(str_repeat('a', self::LIMIT)));
        $this->assertSame('echo:' . self::LIMIT, self::readMessage($socket));
        fwrite($socket, self::clientFrame('hello'));
        $this->assertSame('echo:5', self::readMessage($socket));
    }

    public function testDecodeFrameRefusesANegativeLength(): void
    {
        $this->expectException(\LengthException::class);
        WebSocket::decodeFrame(self::header64(-14) . 'abc', self::LIMIT);
    }

    public function testDecodeFrameRefusesALengthPastTheLimit(): void
    {
        $this->expectException(\LengthException::class);
        WebSocket::decodeFrame(self::header64(self::LIMIT + 1), self::LIMIT);
    }
}
