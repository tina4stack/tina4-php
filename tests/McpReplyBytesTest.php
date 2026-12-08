<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\McpServer;

/**
 * The MCP HTTP routes send the JSON-RPC text the MCP server encoded, byte for
 * byte, as application/json (ADR-0050). They used to json_decode it and re-send
 * it through the response, so a client-chosen "id" of 2^53+1 failed strict
 * JSON and the client got a 500 instead of its reply.
 *
 * Every route runs on a real Tina4\Server over loopback: an application
 * McpServer (Streamable HTTP POST {path} and the legacy POST {path}/message)
 * and the dev server (POST /__dev/mcp and /__dev/mcp/message).
 */
class McpReplyBytesTest extends TestCase
{
    private const BIG_ID = '9007199254740993';
    private const SMALL_ID = '7';

    private static ?SocketServerApp $server = null;

    private static function server(): SocketServerApp
    {
        return self::$server ??= SocketServerApp::boot(<<<'PHP'
<?php
$mcp = new \Tina4\McpServer('/app-mcp', 'App MCP', '1.0.0');
$mcp->registerRoutes();
PHP, [
            'TINA4_DEBUG' => 'true',
            'TINA4_MCP' => 'true',
            'TINA4_LOG_LEVEL' => 'NONE',
            'TINA4_SERVE_FORK' => 'false',
        ]);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
    }

    /** @return array<string, array{0: string}> */
    public static function routes(): array
    {
        return [
            'app Streamable HTTP' => ['/app-mcp'],
            'app legacy /message' => ['/app-mcp/message'],
            'dev Streamable HTTP' => ['/__dev/mcp'],
            'dev legacy /message' => ['/__dev/mcp/message'],
        ];
    }

    private static function message(string $id): string
    {
        return '{"jsonrpc":"2.0","id":' . $id . ',"method":"ping"}';
    }

    /** What the MCP server itself encodes for the message: the bytes the route must send. */
    private static function encoded(string $id): string
    {
        return (new McpServer('/expected', 'Expected'))->handleMessage(self::message($id));
    }

    #[DataProvider('routes')]
    public function testABigJsonRpcIdComesBackByteForByte(string $path): void
    {
        $reply = self::server()->post($path, self::message(self::BIG_ID), 'application/json');

        $this->assertSame(200, $reply['status'], "{$path}: {$reply['raw']}");
        $this->assertSame(['application/json'], $reply['headers']['content-type'] ?? [], "{$path}: {$reply['raw']}");
        $this->assertStringContainsString('"id":' . self::BIG_ID . ',', $reply['body'], "{$path}: the id must not be rounded");
        $this->assertSame(self::encoded(self::BIG_ID), $reply['body'], "{$path}: the encoded reply, untouched");
    }

    /** Control: an ordinary id is the same reply whether or not anything re-encodes it. */
    #[DataProvider('routes')]
    public function testASmallJsonRpcIdIsTheSameReply(string $path): void
    {
        $reply = self::server()->post($path, self::message(self::SMALL_ID), 'application/json');

        $this->assertSame(200, $reply['status'], "{$path}: {$reply['raw']}");
        $this->assertSame(['application/json'], $reply['headers']['content-type'] ?? [], "{$path}: {$reply['raw']}");
        $this->assertSame(self::encoded(self::SMALL_ID), $reply['body']);
    }

    /** The legacy handshake answers through the response, not an echo the socket server never sees. */
    public function testTheAppSseHandshakeIsOneEndpointEvent(): void
    {
        $reply = self::server()->get('/app-mcp/sse');

        $this->assertSame(200, $reply['status'], $reply['raw']);
        $this->assertSame(['text/event-stream'], $reply['headers']['content-type'] ?? [], $reply['raw']);
        // One endpoint event naming the message sink (absolute, from the request URL).
        $this->assertMatchesRegularExpression('#\Aevent: endpoint\ndata: http://127\.0\.0\.1:\d+/app-mcp/message\n\n\z#', $reply['body']);
    }
}
