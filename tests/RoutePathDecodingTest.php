<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


use PHPUnit\Framework\TestCase;
use Tina4\Router;

/**
 * Routes match the path with every escape decoded EXCEPT %2F and %25; each
 * captured parameter is then rawurldecode()d once.
 *
 * Decoding the whole path before matching let an encoded byte change what the
 * path IS: `%2F` became a segment separator (so one parameter turned into two),
 * `%0A` became a newline that a `$`-anchored pattern let through (so
 * `/admin%0A` reached the `/admin` route), and `+` became a space (path
 * segments are not form data). Keeping %2F / %25 encoded while matching,
 * anchoring with the D modifier and decoding each parameter once afterwards
 * closes all three, and a non-ASCII or spaced literal route stays reachable.
 * Same rule as tina4-python.
 *
 * The socket-server cases run against a REAL server process; the router cases
 * call the real Router in-process.
 */
class RoutePathDecodingTest extends TestCase
{
    private const ROUTES = <<<'PHP'
<?php
\Tina4\Router::get('/admin', function ($request, $response) {
    return $response->json(['route' => 'admin']);
});
\Tina4\Router::get('/f/{x}/{y}', function ($request, $response) {
    return $response->json(['x' => $request->params['x'], 'y' => $request->params['y']]);
});
\Tina4\Router::get('/p/{x}', function ($request, $response) {
    return $response->json(['x' => $request->params['x'], 'path' => $request->path, 'raw' => $request->rawPath, 'url' => $request->url]);
});
\Tina4\Router::get('/n/{id:int}', function ($request, $response) {
    return $response->json(['id' => $request->params['id']]);
});
\Tina4\Router::get('/rest/{tail:path}', function ($request, $response) {
    return $response->json(['tail' => $request->params['tail']]);
});
\Tina4\Router::get('/café', function ($request, $response) {
    return $response->json(['route' => 'cafe']);
});
\Tina4\Router::get('/über', function ($request, $response) {
    return $response->json(['route' => 'uber']);
});
\Tina4\Router::get('/two words', function ($request, $response) {
    return $response->json(['route' => 'two words']);
});
PHP;

    private static ?SocketServerApp $server = null;

    public static function setUpBeforeClass(): void
    {
        self::$server = SocketServerApp::boot(self::ROUTES);
        $public = self::$server->dir . '/src/public';
        mkdir($public, 0755, true);
        file_put_contents($public . '/my file.txt', 'public-asset');
        file_put_contents($public . '/.env', 'HIDDEN=1');
        file_put_contents(self::$server->dir . '/secret.txt', 'outside-the-public-dir');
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
    private function json(string $target): array
    {
        $answer = self::$server->get($target);
        $this->assertSame(200, $answer['status'], "{$target}: " . substr($answer['raw'], 0, 300));
        return json_decode($answer['body'], true);
    }

    private function statusOf(string $target): ?int
    {
        return self::$server->get($target)['status'];
    }

    // ── The socket server ──────────────────────────────────────────────────

    public function testAnEncodedNewlineDoesNotReachAnAnchoredRoute(): void
    {
        $this->assertSame(['route' => 'admin'], $this->json('/admin'));
        $this->assertSame(404, $this->statusOf('/admin%0A'));
        $this->assertSame(404, $this->statusOf('/admin%0a'));
    }

    public function testAnEncodedSlashIsNotASegmentSeparator(): void
    {
        $this->assertSame(['x' => 'a', 'y' => 'b'], $this->json('/f/a/b'));
        $this->assertSame(404, $this->statusOf('/f/a%2Fb'), '%2F split one parameter into two');
        $this->assertSame('a/b', $this->json('/p/a%2Fb')['x'], 'an encoded slash is part of the parameter');
    }

    public function testAPlusInAPathIsALiteralPlus(): void
    {
        $this->assertSame('a+b', $this->json('/p/a+b')['x']);
    }

    public function testAnEncodedParameterIsStillDecoded(): void
    {
        $this->assertSame('a b', $this->json('/p/a%20b')['x']);
        $this->assertSame('über', $this->json('/p/%C3%BCber')['x']);
        $this->assertSame('a%b', $this->json('/p/a%25b')['x'], 'decoded exactly once');
        $this->assertSame('a%41', $this->json('/p/a%2541')['x'], 'decoded exactly once, never twice');
        $this->assertSame(12, $this->json('/n/12')['id']);
        $this->assertSame('x/y z', $this->json('/rest/x/y%20z')['tail']);
    }

    public function testTheRequestPathIsTheMatchedPathAndTheUrlKeepsTheRawPath(): void
    {
        // $request->path is the path the router matched (decoded once, so a
        // middleware reads what the router reads); rawPath and url keep the
        // path as sent.
        $seen = $this->json('/p/a%3Fb');
        $this->assertSame('a?b', $seen['x']);
        $this->assertSame('/p/a?b', $seen['path']);
        $this->assertSame('/p/a%3Fb', $seen['raw']);
        $this->assertStringEndsWith('/p/a%3Fb', $seen['url']);
    }

    public function testALiteralRouteWithEncodedCharactersStillMatches(): void
    {
        $this->assertSame(['route' => 'uber'], $this->json('/%C3%BCber'));
        $this->assertSame(['route' => 'two words'], $this->json('/two%20words'));
        $this->assertSame(['route' => 'cafe'], $this->json('/caf%C3%A9'));
        $this->assertSame(['route' => 'cafe'], $this->json('/caf%c3%a9'), 'lower-case escapes are escapes too');
        $this->assertSame(['route' => 'cafe'], $this->json('/café'));
    }

    public function testStaticFilesDecodeTheirPathAndStillRefuseTraversal(): void
    {
        $asset = self::$server->get('/my%20file.txt');
        $this->assertSame(200, $asset['status']);
        $this->assertSame('public-asset', $asset['body']);

        foreach ([
            '/..%2Fsecret.txt',
            '/%2e%2e/secret.txt',
            '/%2E%2E%2Fsecret.txt',
            '/..%5Csecret.txt',
            '/%2Eenv',
            '/.env',
            '/my%00file.txt',
        ] as $target) {
            $answer = self::$server->get($target);
            $this->assertSame(404, $answer['status'], "{$target} must be refused");
            $this->assertStringNotContainsString('outside-the-public-dir', $answer['body'], $target);
            $this->assertStringNotContainsString('HIDDEN=1', $answer['body'], $target);
        }
    }

    // ── The router, in-process ─────────────────────────────────────────────

    public function testAnchoredRoutesDoNotMatchATrailingNewline(): void
    {
        Router::get('/admin', fn ($request, $response) => $response->json([]));
        Router::get('/item/{id:int}', fn ($request, $response) => $response->json([]));
        $this->assertNotNull(Router::match('GET', '/admin'));
        $this->assertNull(Router::match('GET', "/admin\n"));
        $this->assertNotNull(Router::match('GET', '/item/1'));
        $this->assertNull(Router::match('GET', "/item/1\n"), 'a typed parameter let a trailing newline through');
    }

    public function testParametersAreRawurldecoded(): void
    {
        Router::get('/q/{x}', fn ($request, $response) => $response->json([]));
        $this->assertSame('a b', Router::match('GET', '/q/a%20b')['params']['x']);
        $this->assertSame('a+b', Router::match('GET', '/q/a+b')['params']['x']);
        $this->assertSame('a/b', Router::match('GET', '/q/a%2Fb')['params']['x']);
        $this->assertSame('a%41', Router::match('GET', '/q/a%2541')['params']['x']);

        Router::get('/two/{x}/{y}', fn ($request, $response) => $response->json([]));
        $this->assertNull(Router::match('GET', '/two/a%2Fb'), '%2F must not split a parameter');
        $this->assertNull(Router::match('GET', '/two/a%2fb'));

        Router::get('/café', fn ($request, $response) => $response->json([]));
        $this->assertNotNull(Router::match('GET', '/caf%C3%A9'));
    }
}
