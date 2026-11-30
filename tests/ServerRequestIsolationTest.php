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

/**
 * One request must never see another request's query string or body.
 *
 * The built-in socket server (Tina4\Server, `tina4 serve`) is ONE long-lived
 * process, so $_SERVER survives from one request to the next. The Request for
 * a new request has to be built from that request alone: its query string, URL
 * and raw body come from the bytes read off the socket, never from whatever the
 * superglobals still hold.
 *
 * Every case drives a REAL socket server process over real TCP: the defect
 * lives in the order the server does things, which nothing in-process shows.
 */
class ServerRequestIsolationTest extends TestCase
{
    private const ROUTES = <<<'PHP'
<?php
\Tina4\Router::get('/echo', function ($request, $response) {
    return $response->json([
        'queryString' => $request->queryString,
        'url' => $request->url,
        'query' => $request->query,
    ]);
});

\Tina4\Router::get('/p/{x}', function ($request, $response) {
    return $response->json([
        'x' => $request->params['x'],
        'queryString' => $request->queryString,
        'query' => $request->query,
    ]);
});

\Tina4\Router::post('/raw', function ($request, $response) {
    return $response->json(['rawBody' => $request->rawBody, 'body' => $request->body]);
})->noAuth();

\Tina4\Router::get('/cached', function ($request, $response) {
    return $response->json(['token' => $request->query['token'] ?? null]);
})->middleware(['ResponseCache:300']);
PHP;

    private static ?SocketServerApp $server = null;

    public static function setUpBeforeClass(): void
    {
        $cacheDir = \TempPath::dir('tina4_isolation_cache_');
        // A file cache, so a forked request child and the parent share entries
        // (the in-memory store dies with each child on Linux/macOS).
        self::$server = SocketServerApp::boot(self::ROUTES, [
            'TINA4_CACHE_BACKEND' => 'file',
            'TINA4_CACHE_DIR' => $cacheDir,
        ]);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
    }

    /** @return array<string, mixed> */
    private function json(array $answer): array
    {
        $this->assertSame(200, $answer['status'], 'unexpected answer: ' . substr($answer['raw'], 0, 400));
        $decoded = json_decode($answer['body'], true);
        $this->assertIsArray($decoded, 'body is not JSON: ' . substr($answer['body'], 0, 200));
        return $decoded;
    }

    public function testAQueryStringDoesNotCarryIntoTheNextRequest(): void
    {
        $first = $this->json(self::$server->get('/echo?token=first-request-value'));
        $this->assertSame('token=first-request-value', $first['queryString']);
        $this->assertSame(['token' => 'first-request-value'], $first['query']);

        $second = $this->json(self::$server->get('/echo'));
        $this->assertSame('', $second['queryString'], 'request B saw request A\'s query string');
        $this->assertSame([], $second['query']);
        $this->assertStringNotContainsString('?', $second['url'], 'request B\'s URL carries request A\'s query');
        $this->assertStringEndsWith('/echo', $second['url']);
    }

    public function testEachRequestKeepsItsOwnQueryString(): void
    {
        $this->json(self::$server->get('/echo?a=1'));
        $answer = $this->json(self::$server->get('/echo?b=2'));
        $this->assertSame('b=2', $answer['queryString']);
        $this->assertStringEndsWith('/echo?b=2', $answer['url']);
    }

    public function testAnEncodedQuestionMarkInThePathNeverStartsAQuery(): void
    {
        $answer = $this->json(self::$server->get('/p/a%3Fb=1'));
        $this->assertSame('a?b=1', $answer['x'], 'the encoded ? belongs to the path parameter');
        $this->assertSame('', $answer['queryString'], 'an encoded ? in the path created a query string');
        $this->assertSame([], $answer['query']);
    }

    public function testTheRawBodyOfAJsonPostIsTheBytesSent(): void
    {
        $sent = '{"event":"paid","amount":10,"note":"a b"}';
        $answer = $this->json(self::$server->post('/raw', $sent, 'application/json'));
        $this->assertSame($sent, $answer['rawBody'], 'rawBody must be the exact JSON on the wire');
        $this->assertSame(['event' => 'paid', 'amount' => 10, 'note' => 'a b'], $answer['body']);
    }

    public function testTheRawBodyOfAFormPostIsTheBytesSent(): void
    {
        $sent = 'name=Alice+Smith&role=admin';
        $answer = $this->json(self::$server->post('/raw', $sent, 'application/x-www-form-urlencoded'));
        $this->assertSame($sent, $answer['rawBody']);
        $this->assertSame(['name' => 'Alice Smith', 'role' => 'admin'], $answer['body']);
    }

    public function testACachedResponseIsNotServedForADifferentQuery(): void
    {
        // The cache key is built from $request->url, so a URL carrying another
        // request's query would both miss real hits and serve one request's
        // cached answer to another.
        $first = self::$server->get('/cached?token=first');
        $this->assertSame(['token' => 'first'], $this->json($first));
        $repeat = self::$server->get('/cached?token=first');
        $this->assertSame(['token' => 'first'], $this->json($repeat));
        $this->assertSame('HIT', $repeat['headers']['x-cache'][0] ?? null, 'the same URL must hit the cache');

        $second = self::$server->get('/cached');
        $this->assertSame(
            ['token' => null],
            $this->json($second),
            'the response cached for /cached?token=first was served for /cached'
        );
        $this->assertSame('MISS', $second['headers']['x-cache'][0] ?? null);
    }

    // ── Request: explicit arguments win over the superglobals ──────────────

    public function testAnExplicitQueryStringIgnoresTheSuperglobal(): void
    {
        $saved = $_SERVER['QUERY_STRING'] ?? null;
        $_SERVER['QUERY_STRING'] = 'stale=1';
        try {
            $request = new Request(method: 'GET', path: '/x', query: [], headers: ['host' => 'h'], queryString: '');
            $this->assertSame('', $request->queryString);
            $this->assertSame('http://h/x', $request->url);

            $withQuery = new Request(method: 'GET', path: '/x', headers: ['host' => 'h'], queryString: 'a=1');
            $this->assertSame('a=1', $withQuery->queryString);
            $this->assertSame(['a' => '1'], $withQuery->query);
            $this->assertSame('http://h/x?a=1', $withQuery->url);
        } finally {
            if ($saved === null) {
                unset($_SERVER['QUERY_STRING']);
            } else {
                $_SERVER['QUERY_STRING'] = $saved;
            }
        }
    }

    public function testAnExplicitPathWithoutAQueryDoesNotReadTheSuperglobal(): void
    {
        $saved = $_SERVER['QUERY_STRING'] ?? null;
        $_SERVER['QUERY_STRING'] = 'stale=1';
        try {
            $request = new Request(method: 'GET', path: '/x', headers: ['host' => 'h']);
            $this->assertSame('', $request->queryString);
            $this->assertSame([], $request->query);
        } finally {
            if ($saved === null) {
                unset($_SERVER['QUERY_STRING']);
            } else {
                $_SERVER['QUERY_STRING'] = $saved;
            }
        }
    }

    public function testAnExplicitRawBodyIsKeptBesideAParsedBody(): void
    {
        $request = new Request(
            method: 'POST',
            path: '/x',
            body: ['a' => 1],
            headers: ['host' => 'h', 'content-type' => 'application/json'],
            rawBody: '{"a":1}',
        );
        $this->assertSame('{"a":1}', $request->rawBody);
        $this->assertSame(['a' => 1], $request->body);
    }
}
