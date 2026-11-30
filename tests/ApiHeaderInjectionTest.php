<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


/**
 * Outbound request headers must not be able to inject header lines or a whole
 * second request.
 *
 * Api built every request header as "{$name}: {$value}" with no checks, on both
 * the stream-wrapper path (get/post/upload/download) and the raw-socket
 * streaming path (streamBytes/streamLines/streamSse). A value such as
 * "ok\r\nInjected: yes\r\n\r\nGET /smuggled" delivered an extra header AND a
 * complete second request to the server. The same held for a header NAME, the
 * bearer token, the body content-type and the HTTP method string.
 *
 * The client now refuses the request before any byte is written: a header name
 * must be an RFC 9110 token, a header value must not contain CR, LF or NUL, and
 * the method must be a token. Ordinary headers - UTF-8 and long values
 * included - still arrive untouched.
 *
 * NO MOCKS - a real TCP listener records the exact bytes each client wrote
 * (fixtures/api_raw_capture_server.php), so "not injected" is asserted on what
 * actually crossed the wire.
 */

use PHPUnit\Framework\TestCase;
use Tina4\Api;
use Tina4\ApiStreamError;

final class ApiHeaderInjectionTest extends TestCase
{
    private const INJECTED_VALUE = "ok\r\nInjected: yes\r\n\r\nGET /smuggled HTTP/1.1\r\nHost: smuggled";

    private static TestServer $server;
    private static string $base;
    private static string $capture;

    public static function setUpBeforeClass(): void
    {
        self::$capture = (string)tempnam(sys_get_temp_dir(), 'tina4-capture-');
        self::$server = TestServer::startScript(__DIR__ . '/fixtures/api_raw_capture_server.php', [self::$capture]);
        self::$base = self::$server->base();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
        @unlink(self::$capture);
    }

    protected function setUp(): void
    {
        file_put_contents(self::$capture, '');
    }

    /** Everything the listener received since setUp(). */
    private function wire(): string
    {
        clearstatcache();
        return (string)file_get_contents(self::$capture);
    }

    /** No injected header, name or smuggled request reached the listener. */
    private function assertNothingInjected(string $label): void
    {
        $wire = $this->wire();
        $this->assertStringNotContainsStringIgnoringCase('injected', $wire, "{$label}: injected header reached the wire");
        $this->assertStringNotContainsStringIgnoringCase('smuggled', $wire, "{$label}: smuggled request reached the wire");
    }

    /** A refused verb call: the normal error result shape, no status, no bytes sent. */
    private function assertRefused(array $result, string $label): void
    {
        $this->assertNull($result['http_code'], "{$label}: request was sent");
        $this->assertIsString($result['error'], "{$label}: no error reported");
        $this->assertStringContainsString('Blocked request', $result['error'], $label);
        $this->assertStringNotContainsStringIgnoringCase('injected', $result['error'], "{$label}: error echoes the value");
        $this->assertSame('', $this->wire(), "{$label}: the listener received a connection");
        $this->assertNothingInjected($label);
    }

    /** @return array<string, array{0: callable(string): array}> */
    public static function verbVectors(): array
    {
        $bad = self::INJECTED_VALUE;
        return [
            'addHeaders value' => [static function (string $base) use ($bad) {
                $api = new Api($base);
                $api->addHeaders(['X-Note' => $bad]);
                return $api->get('/x');
            }],
            'constructor headers value' => [static fn (string $base) => (new Api($base, headers: ['X-Note' => $bad]))->get('/x')],
            'header name carrying CRLF' => [static function (string $base) {
                $api = new Api($base);
                $api->addHeaders(["X-Ok: 1\r\nInjected-Name" => 'yes']);
                return $api->get('/x');
            }],
            'header value carrying NUL' => [static function (string $base) {
                $api = new Api($base);
                $api->addHeaders(['X-Note' => "ok\0Injected: yes"]);
                return $api->get('/x');
            }],
            'bare LF in value' => [static function (string $base) {
                $api = new Api($base);
                $api->addHeaders(['X-Note' => "ok\nInjected: yes"]);
                return $api->get('/x');
            }],
            'bearer token' => [static fn (string $base) => (new Api($base, bearerToken: $bad))->get('/x')],
            'setBearerToken' => [static function (string $base) use ($bad) {
                $api = new Api($base);
                $api->setBearerToken($bad);
                return $api->post('/x', ['a' => 1]);
            }],
            'authHeader' => [static fn (string $base) => (new Api($base, 'Bearer ' . $bad))->get('/x')],
            'contentType' => [static fn (string $base) => (new Api($base))->post('/x', 'body', "text/plain\r\nInjected: yes")],
            'upload per-call header' => [static fn (string $base) => (new Api($base))->upload('/x', headers: ['X-Up' => $bad], fileBytes: 'payload', filename: 'a.txt')],
            'upload per-call header name' => [static fn (string $base) => (new Api($base))->upload('/x', headers: ["X-Up: 1\r\nInjected-Name" => 'yes'], fileBytes: 'payload')],
            'sendRequest method' => [static fn (string $base) => (new Api($base))->sendRequest("GET /smuggled HTTP/1.1\r\nInjected: yes\r\nX-Pad:", '/x')],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('verbVectors')]
    public function testInjectionIsRefusedBeforeAnyByteIsSent(callable $call): void
    {
        $label = (string)$this->dataName();
        $this->assertRefused($call(self::$base), $label);
    }

    public function testNonTokenHeaderNameIsRefused(): void
    {
        foreach (['X Bad', 'X-Bad:', '', "X-T\u{e9}st", 'X(Bad)'] as $i => $name) {
            $api = new Api(self::$base);
            $api->addHeaders([$name => 'v']);
            $this->assertRefused($api->get('/x'), "non-token name #{$i}");
        }
    }

    public function testDownloadRefusesAnInjectedHeader(): void
    {
        $file = (string)tempnam(sys_get_temp_dir(), 'tina4-dl-');
        @unlink($file);
        try {
            $api = new Api(self::$base, headers: ['X-Note' => self::INJECTED_VALUE]);
            $result = $api->download('/x', $file);
            $this->assertNull($result['http_code']);
            $this->assertNull($result['path']);
            $this->assertStringContainsString('Blocked request', (string)$result['error']);
            $this->assertFileDoesNotExist($file);
            $this->assertSame('', $this->wire(), 'download connected despite the injected header');
        } finally {
            @unlink($file);
        }
    }

    /** @return array<string, array{0: string, 1: array}> */
    public static function streamVectors(): array
    {
        $bad = self::INJECTED_VALUE;
        return [
            'per-call header value' => ['', ['headers' => ['X-Note' => $bad]]],
            'per-call header name' => ['', ['headers' => ["X-Ok: 1\r\nInjected-Name" => 'yes']]],
            'method string' => ['', ['method' => "GET /smuggled HTTP/1.1\r\nInjected: yes\r\nX-Pad:"]],
            'content type' => ['', ['method' => 'POST', 'body' => 'payload', 'content_type' => "text/plain\r\nInjected: yes"]],
            'bearer token' => [$bad, []],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('streamVectors')]
    public function testStreamPathRefusesInjection(string $token, array $opts): void
    {
        $api = $token === '' ? new Api(self::$base) : new Api(self::$base, bearerToken: $token);
        try {
            foreach ($api->streamBytes('/x', $opts) as $ignored) {
            }
            $this->fail('the stream was opened despite an injected header');
        } catch (ApiStreamError $error) {
            $this->assertStringContainsString('Blocked request', $error->getMessage());
            $this->assertStringNotContainsStringIgnoringCase('injected', $error->getMessage());
        }
        $this->assertSame('', $this->wire(), 'the stream path connected despite the injected header');
        $this->assertNothingInjected('stream');
    }

    // ── positive controls: ordinary headers still arrive untouched ───────────

    public function testOrdinaryHeadersStillArriveOnTheRequestPath(): void
    {
        $long = str_repeat('abcdefgh', 1024);
        $api = new Api(self::$base, bearerToken: 'synthetic-token', headers: [
            'X-Utf8' => "caf\u{e9} - \u{fc}n\u{ef}c\u{f6}d\u{e9} \u{2713}",
            'X-Long' => $long,
            "X-Token!#$%&'*+.^_`|~" => "tab\tinside",
        ]);
        $result = $api->post('/x', 'payload', 'text/plain; charset=utf-8');

        $this->assertSame(200, $result['http_code'], (string)$result['error']);
        $wire = $this->wire();
        $this->assertStringStartsWith("POST /x HTTP/1.", $wire);
        $this->assertStringContainsString("\r\nX-Utf8: caf\u{e9} - \u{fc}n\u{ef}c\u{f6}d\u{e9} \u{2713}\r\n", $wire);
        $this->assertStringContainsString("\r\nX-Long: {$long}\r\n", $wire);
        $this->assertStringContainsString("\r\nX-Token!#$%&'*+.^_`|~: tab\tinside\r\n", $wire);
        $this->assertStringContainsString("\r\nAuthorization: Bearer synthetic-token\r\n", $wire);
        $this->assertStringContainsString("\r\nContent-Type: text/plain; charset=utf-8\r\n", $wire);
        $this->assertStringEndsWith("\r\n\r\npayload\n--END-OF-CONNECTION--\n", $wire);
    }

    public function testOrdinaryHeadersStillArriveOnUploadAndDownload(): void
    {
        $api = new Api(self::$base);
        $result = $api->upload('/x', headers: ['X-Up' => "\u{e9}t\u{e9}"], fileBytes: 'payload', filename: 'a.txt');
        $this->assertSame(200, $result['http_code'], (string)$result['error']);
        $this->assertStringContainsString("\r\nX-Up: \u{e9}t\u{e9}\r\n", $this->wire());

        file_put_contents(self::$capture, '');
        $file = (string)tempnam(sys_get_temp_dir(), 'tina4-dl-');
        try {
            $api->addHeaders(['X-Down' => 'fine']);
            $download = $api->download('/x', $file);
            $this->assertSame(200, $download['http_code'], (string)$download['error']);
            $this->assertStringContainsString("\r\nX-Down: fine\r\n", $this->wire());
        } finally {
            @unlink($file);
        }
    }

    public function testOrdinaryHeadersStillArriveOnTheStreamPath(): void
    {
        $long = str_repeat('0123456789', 800);
        $api = new Api(self::$base, bearerToken: 'synthetic-token');
        $body = implode('', iterator_to_array($api->streamBytes('/x', [
            'method' => 'PATCH',
            'headers' => ['X-Utf8' => "\u{1f600} ok", 'X-Long' => $long],
        ]), false));

        $this->assertSame('{"ok":true}', $body);
        $wire = $this->wire();
        $this->assertStringStartsWith("PATCH /x HTTP/1.1\r\n", $wire);
        $this->assertStringContainsString("\r\nX-Utf8: \u{1f600} ok\r\n", $wire);
        $this->assertStringContainsString("\r\nX-Long: {$long}\r\n", $wire);
        $this->assertStringContainsString("\r\nAuthorization: Bearer synthetic-token\r\n", $wire);
    }
}
