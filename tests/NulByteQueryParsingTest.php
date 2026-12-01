<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


use PHPUnit\Framework\TestCase;
use Tina4\Request;
use Tina4\Router;
use Tina4\TestClient;
use Tina4\WebSocket;

/**
 * A NUL byte in a query string or a form body is data, not an error.
 *
 * PHP 8.6 made parse_str() throw ValueError on a string containing a NUL byte;
 * PHP 8.2-8.5 silently cut the string at the NUL and dropped everything after
 * it. Under `tina4 serve` the ValueError escaped the accept loop and ended the
 * server process. Tina4 now parses a raw NUL exactly like its percent-encoded
 * form %00 (the value keeps the byte, later pairs are kept), on every PHP
 * version, which is also what Python's parse_qsl() returns for the same bytes.
 */
class NulByteQueryParsingTest extends TestCase
{
    private const ROUTES = <<<'PHP'
<?php
\Tina4\Router::post('/form', function ($request, $response) {
    return $response->json(['rawBody' => $request->rawBody, 'body' => $request->body]);
})->noAuth()->noCsrf();

\Tina4\Router::get('/ping', function ($request, $response) {
    return $response->json(['pong' => true]);
});
PHP;

    private const EXPECTED = ['a' => "1\0b", 'c' => '2'];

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

    protected function tearDown(): void
    {
        Router::clear();
    }

    /** @return array<string, mixed> */
    private function json(array $answer): array
    {
        $this->assertSame(200, $answer['status'], 'unexpected answer: ' . substr($answer['raw'], 0, 400));
        $decoded = json_decode($answer['body'], true);
        $this->assertIsArray($decoded, 'body is not JSON: ' . substr($answer['body'], 0, 200));
        return $decoded;
    }

    public function testTheServerParsesAFormBodyHoldingANulByte(): void
    {
        $sent = "a=1\0b&c=2";
        $answer = $this->json(self::$server->post('/form', $sent, 'application/x-www-form-urlencoded'));
        $this->assertSame($sent, $answer['rawBody'], 'rawBody must be the exact bytes on the wire');
        $this->assertSame(self::EXPECTED, $answer['body'], 'the pair after the NUL was dropped or the NUL was lost');
    }

    public function testTheServerKeepsServingAfterANulByteFormBody(): void
    {
        self::$server->post('/form', "x=\0", 'application/x-www-form-urlencoded');
        $this->assertSame(['pong' => true], $this->json(self::$server->get('/ping')), 'the server stopped answering');
    }

    public function testARawNulParsesLikeItsPercentEncodedForm(): void
    {
        $raw = $this->json(self::$server->post('/form', "a=1\0b&c=2", 'application/x-www-form-urlencoded'));
        $encoded = $this->json(self::$server->post('/form', 'a=1%00b&c=2', 'application/x-www-form-urlencoded'));
        $this->assertSame($encoded['body'], $raw['body']);
    }

    public function testAFormBodyWithoutANulIsUnchanged(): void
    {
        $answer = $this->json(self::$server->post('/form', 'a=1&b%5B%5D=2&c=x+y', 'application/x-www-form-urlencoded'));
        $this->assertSame(['a' => '1', 'b' => ['2'], 'c' => 'x y'], $answer['body']);
    }

    public function testRequestParsesAFormBodyHoldingANulByte(): void
    {
        // The PHP-FPM / Apache path: Request parses the raw body itself.
        $request = Request::create(
            method: 'POST',
            path: '/form',
            headers: ['content-type' => 'application/x-www-form-urlencoded'],
            rawBody: "a=1\0b&c=2",
        );
        $this->assertSame(self::EXPECTED, $request->body);
    }

    public function testRequestParsesAQueryStringHoldingANulByte(): void
    {
        $request = Request::create(method: 'GET', path: '/q', queryString: "a=1\0b&c=2");
        $this->assertSame(self::EXPECTED, $request->query);
    }

    public function testTestClientParsesAQueryStringHoldingANulByte(): void
    {
        Router::get('/nul-query', fn($req, $res) => $res->json(['query' => $req->query]));
        $response = (new TestClient())->get("/nul-query?a=1\0b&c=2");
        $this->assertSame(200, $response->status, substr($response->body, 0, 300));
        $this->assertSame(['query' => self::EXPECTED], json_decode($response->body, true));
    }

    public function testAWebSocketQueryTokenHoldingANulByteIsReturnedNotFatal(): void
    {
        $this->assertSame("ab\0c", WebSocket::wsToken([], "token=ab\0c&x=1"));
        $this->assertSame('plain', WebSocket::wsToken([], 'token=plain'));
    }
}
