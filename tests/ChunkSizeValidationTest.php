<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


use PHPUnit\Framework\TestCase;
use Tina4\AI;
use Tina4\AIHTTPError;
use Tina4\Api;
use Tina4\ApiStreamError;

/**
 * The Api and AI clients refuse a chunked response whose chunk-size line is
 * not 1-15 hexadecimal digits, the rule the socket server applies to
 * requests.
 *
 * hexdec() silently skipped non-hex characters (so "zz" read as 0, the end of
 * the body) and turned a size past PHP_INT_MAX into a float; PHP 8.6 also
 * raises a notice for that. Both are now a protocol error. A REAL raw-socket
 * upstream sends the bytes.
 */
class ChunkSizeValidationTest extends TestCase
{
    private static ?TestServer $upstream = null;

    /** @var list<string> PHP diagnostics raised during the call under test */
    private array $diagnostics = [];

    public static function setUpBeforeClass(): void
    {
        self::$upstream = TestServer::startScript(__DIR__ . '/fixtures/chunked_upstream_server.php');
    }

    public static function tearDownAfterClass(): void
    {
        self::$upstream?->stop();
        self::$upstream = null;
    }

    protected function setUp(): void
    {
        foreach (['TINA4_AI_PROVIDER', 'TINA4_AI_KEY'] as $key) {
            putenv($key);
        }
        putenv('TINA4_AI_TIMEOUT=5');
        putenv('TINA4_AI_CONNECT_TIMEOUT=2');
        putenv('TINA4_AI_MAX_RETRIES=0');
        $this->diagnostics = [];
        set_error_handler(function (int $errno, string $message): bool {
            $this->diagnostics[] = $message;
            return true;
        });
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        putenv('TINA4_AI_URL');
        putenv('TINA4_AI_MODEL');
    }

    private function streamApi(string $path): string
    {
        $api = new Api('http://127.0.0.1:' . self::$upstream->port, timeout: 5);
        return implode('', iterator_to_array($api->streamBytes($path), false));
    }

    private function chat(string $path): string
    {
        putenv('TINA4_AI_URL=http://127.0.0.1:' . self::$upstream->port . $path);
        putenv('TINA4_AI_MODEL=fixture-model');
        return AI::chat([['role' => 'user', 'content' => 'hello']])->text;
    }

    /** @return array<string, array{string}> */
    public static function invalidChunkSizes(): array
    {
        return ['past PHP_INT_MAX' => ['/oversized'], 'not hexadecimal' => ['/nonhex']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidChunkSizes')]
    public function testTheApiClientRefusesAnInvalidChunkSize(string $path): void
    {
        try {
            $received = $this->streamApi($path);
            $this->fail('an invalid chunk size was accepted, body: ' . json_encode($received));
        } catch (ApiStreamError $e) {
            $this->assertStringContainsString('chunk size', $e->getMessage());
        }
        $this->assertSame([], $this->diagnostics, 'PHP raised a diagnostic');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidChunkSizes')]
    public function testTheAiClientRefusesAnInvalidChunkSize(string $path): void
    {
        try {
            $text = $this->chat($path);
            $this->fail('an invalid chunk size was accepted, text: ' . json_encode($text));
        } catch (AIHTTPError $e) {
            $this->assertStringContainsString('chunk size', $e->getMessage());
        }
        $this->assertSame([], $this->diagnostics, 'PHP raised a diagnostic');
    }

    public function testAValidChunkedBodyStillReadsThroughBothClients(): void
    {
        $this->assertStringContainsString('hello world', $this->streamApi('/ok'));
        $this->assertSame('hello world', $this->chat('/ok'));
        $this->assertSame([], $this->diagnostics);
    }
}
