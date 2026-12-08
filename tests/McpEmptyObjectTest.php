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
use Tina4\McpProtocol;

/**
 * Every position MCP defines as a JSON object goes out as an object, even when
 * it is empty: a ping result is `{}` and a tool with no parameters lists
 * `"properties":{}`. PHP encodes an empty array as `[]`, which a strict MCP
 * client rejects as the wrong type. Real lists stay lists: tools/list on a
 * server with no tools is still `"tools":[]`.
 *
 * The replies are read off a real Tina4\Server over loopback, byte for byte, so
 * the route must also send the encoded text as it is: decoding it into a PHP
 * array and encoding it again turns `{}` back into `[]`.
 */
class McpEmptyObjectTest extends TestCase
{
    private static ?SocketServerApp $server = null;

    private static function server(): SocketServerApp
    {
        return self::$server ??= SocketServerApp::boot(<<<'PHP'
<?php
$none = new \Tina4\McpServer('/none-mcp', 'No tools', '1.0.0');
$none->registerRoutes();

$tools = new \Tina4\McpServer('/tool-mcp', 'Tools', '1.0.0');
$tools->registerTool('tick', static fn () => 'tock', 'Takes no parameters');
$tools->registerTool('anything', static fn ($value = null) => 'ok', 'One property of any type', [
    'type' => 'object',
    'properties' => ['value' => []],
    'required' => ['value'],
]);
$tools->registerRoutes();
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

    /** @return array{status: int, body: string, type: list<string>, raw: string} */
    private static function call(string $path, string $id, string $method): array
    {
        $reply = self::server()->post($path, '{"jsonrpc":"2.0","id":' . $id . ',"method":"' . $method . '"}', 'application/json');
        return [
            'status' => $reply['status'],
            'body' => $reply['body'],
            'type' => $reply['headers']['content-type'] ?? [],
            'raw' => $reply['raw'],
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function pingRoutes(): array
    {
        return [
            'app Streamable HTTP' => ['/none-mcp'],
            'app legacy /message' => ['/none-mcp/message'],
            'dev Streamable HTTP' => ['/__dev/mcp'],
            'dev legacy /message' => ['/__dev/mcp/message'],
        ];
    }

    #[DataProvider('pingRoutes')]
    public function testPingResultIsAnEmptyObject(string $path): void
    {
        $reply = self::call($path, '1', 'ping');

        $this->assertSame(200, $reply['status'], "{$path}: {$reply['raw']}");
        $this->assertSame(['application/json'], $reply['type'], "{$path}: {$reply['raw']}");
        $this->assertSame('{"jsonrpc":"2.0","id":1,"result":{}}', $reply['body'], $path);
    }

    public function testToolWithNoParametersListsAnEmptyPropertiesObject(): void
    {
        $reply = self::call('/tool-mcp', '2', 'tools/list');

        $this->assertSame(200, $reply['status'], $reply['raw']);
        $this->assertStringContainsString(
            '{"name":"tick","description":"Takes no parameters","inputSchema":{"type":"object","properties":{}}}',
            $reply['body']
        );
        $this->assertStringNotContainsString('"properties":[]', $reply['body']);
    }

    public function testAnEmptyPropertySchemaIsAnObjectAndRequiredStaysAList(): void
    {
        $reply = self::call('/tool-mcp', '3', 'tools/list');

        $this->assertStringContainsString(
            '"inputSchema":{"type":"object","properties":{"value":{}},"required":["value"]}',
            $reply['body'],
            $reply['raw']
        );
    }

    public function testToolsListWithNoToolsStaysAnEmptyList(): void
    {
        $reply = self::call('/none-mcp', '4', 'tools/list');

        $this->assertSame(200, $reply['status'], $reply['raw']);
        $this->assertSame('{"jsonrpc":"2.0","id":4,"result":{"tools":[]}}', $reply['body']);
    }

    public function testANoParameterToolStillValidatesAndRuns(): void
    {
        $reply = self::server()->post(
            '/tool-mcp',
            '{"jsonrpc":"2.0","id":5,"method":"tools/call","params":{"name":"tick","arguments":{}}}',
            'application/json'
        );

        $this->assertSame(200, $reply['status'], $reply['raw']);
        $this->assertSame('{"jsonrpc":"2.0","id":5,"result":{"content":[{"type":"text","text":"tock"}]}}', $reply['body']);
    }

    public function testNotificationParamsAreAnObjectWhenEmptyAndAbsentWhenNull(): void
    {
        $this->assertSame(
            '{"jsonrpc":"2.0","method":"notifications/tools/list_changed","params":{}}',
            McpProtocol::encodeNotification('notifications/tools/list_changed', [])
        );
        $this->assertSame(
            '{"jsonrpc":"2.0","method":"notifications/initialized"}',
            McpProtocol::encodeNotification('notifications/initialized')
        );
    }
}
