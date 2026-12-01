<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


use PHPUnit\Framework\TestCase;
use Tina4\HttpResponseHeaders;

/**
 * HttpResponseHeaders::last() returns the header lines of the last stream
 * request on every supported PHP version: through
 * http_get_last_response_headers() on PHP 8.4+, through the caller's
 * $http_response_header on 8.2 and 8.3. Push, S3Client, Sso and the AI skills
 * fetch read their response status this way.
 *
 * A REAL socket server answers; a refused port stands for a request that got
 * no response at all.
 */
class HttpResponseHeadersTest extends TestCase
{
    private const ROUTES = <<<'PHP'
<?php
\Tina4\Router::get('/teapot', function ($request, $response) {
    return $response->json(['short' => 'stout'], 418);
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

    private static function closedPort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        return $port;
    }

    public function testTheHeadersOfAnAnsweredRequestIncludeItsStatusLine(): void
    {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]);
        $body = file_get_contents('http://127.0.0.1:' . self::$server->port . '/teapot', false, $context);

        $headers = HttpResponseHeaders::last($http_response_header ?? null);

        $this->assertSame(['short' => 'stout'], json_decode((string)$body, true));
        $this->assertNotEmpty($headers);
        $this->assertMatchesRegularExpression('#^HTTP/1\.[01] 418\b#', $headers[0]);
        $this->assertContains('content-type: application/json', array_map('strtolower', array_map(
            static fn(string $line): string => preg_replace('/;.*$/', '', $line),
            $headers,
        )));
    }

    /**
     * One request per call, as every framework call site makes it: the
     * legacy local belongs to the calling scope, and PHP 8.4+ resets its
     * process-wide copy on each request.
     *
     * @return array{0: string|false, 1: array<int, string>}
     */
    private static function fetch(string $url): array
    {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]);
        $body = @file_get_contents($url, false, $context);
        return [$body, HttpResponseHeaders::last($http_response_header ?? null)];
    }

    public function testARequestThatGotNoResponseHasNoHeaders(): void
    {
        // An answered request first, so a helper that kept the previous
        // request's headers would be caught here.
        [, $answered] = self::fetch('http://127.0.0.1:' . self::$server->port . '/teapot');
        $this->assertMatchesRegularExpression('#^HTTP/1\.[01] 418\b#', $answered[0] ?? '');

        [$body, $headers] = self::fetch('http://127.0.0.1:' . self::closedPort() . '/');

        $this->assertFalse($body);
        $this->assertSame([], $headers);
    }
}
