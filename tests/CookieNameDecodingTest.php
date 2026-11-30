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
use Tina4\Response;
use Tina4\Router;
use Tina4\Server;
use Tina4\Session;

/**
 * A cookie NAME is matched byte for byte; it is never percent-decoded.
 *
 * Browsers enforce the `__Host-` and `__Secure-` prefixes on the literal name.
 * A cookie named `%5F%5FHost-x` carries none of those guarantees (any subdomain
 * or plain-HTTP page can set it), so decoding it into `__Host-x` lets an
 * attacker plant a value the application believes is prefix-protected. PHP
 * itself stopped decoding cookie names for exactly this reason; Tina4's own
 * parsers (the socket server's $_COOKIE and Request::$cookies) now agree with
 * it, and with each other:
 *
 *   - names are verbatim; $_COOKIE values are url-decoded (as PHP does),
 *     Request::$cookies values stay as sent (unchanged behaviour);
 *   - when a name repeats, the FIRST pair wins (as PHP does);
 *   - Response never encodes a name, so what it sets is what comes back.
 */
class CookieNameDecodingTest extends TestCase
{
    private const SESSION_NAME = '__Host-tina4sid';

    private const ROUTES = <<<'PHP'
<?php
\Tina4\Router::get('/cookies', function ($request, $response) {
    return $response->json(['superglobal' => $_COOKIE, 'request' => $request->cookies]);
});

\Tina4\Router::get('/login', function ($request, $response) {
    $request->session->set('user', 'alice');
    return $response->json(['ok' => true]);
});

\Tina4\Router::get('/whoami', function ($request, $response) {
    return $response->json(['user' => $request->session?->get('user')]);
});
PHP;

    private static ?SocketServerApp $server = null;

    /**
     * populateSuperglobals() rewrites $_SERVER, $_GET, $_POST, $_COOKIE and
     * $_FILES; all of them are put back so nothing leaks into later tests.
     *
     * @var array<int, array<mixed>>
     */
    private array $savedGlobals = [];

    protected function setUp(): void
    {
        $this->savedGlobals = [$_SERVER, $_GET, $_POST, $_COOKIE, $_FILES];
    }

    protected function tearDown(): void
    {
        [$_SERVER, $_GET, $_POST, $_COOKIE, $_FILES] = $this->savedGlobals;
        putenv('TINA4_SESSION_NAME');
        putenv('TINA4_SESSION_PATH');
        Router::clear();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
    }

    private static function server(): SocketServerApp
    {
        return self::$server ??= SocketServerApp::boot(self::ROUTES, [
            'TINA4_SESSION_NAME' => self::SESSION_NAME,
        ]);
    }

    private function fill(string $cookieHeader): void
    {
        Server::populateSuperglobals('GET', '/', '', [], null, ['cookie' => $cookieHeader, 'host' => 'h'], 'localhost', 7145);
    }

    // ── $_COOKIE under the socket server ───────────────────────────────────

    public function testAnEncodedNameNeverBecomesAPrefixedName(): void
    {
        $this->fill('%5F%5FHost-x=planted');
        $this->assertArrayNotHasKey('__Host-x', $_COOKIE, 'an encoded name was decoded into a __Host- name');
        $this->assertSame('planted', $_COOKIE['%5F%5FHost-x'] ?? null, 'the cookie is kept under its literal name');
    }

    public function testTheRealCookieWinsOverAnEncodedTwinSentAfterIt(): void
    {
        $this->fill('__Host-x=real; %5F%5FHost-x=planted');
        $this->assertSame('real', $_COOKIE['__Host-x']);
    }

    public function testTheFirstOfTwoSameNamedCookiesWins(): void
    {
        $this->fill('pref=first; pref=second');
        $this->assertSame('first', $_COOKIE['pref']);
        $request = new Request(method: 'GET', path: '/', headers: ['cookie' => 'pref=first; pref=second']);
        $this->assertSame('first', $request->cookies['pref']);
    }

    public function testOrdinaryCookiesStillWorkAndValuesAreDecodedLikePhp(): void
    {
        $this->fill('theme=dark; greeting=hello%20world; plus=a+b; empty=');
        $this->assertSame('dark', $_COOKIE['theme']);
        $this->assertSame('hello world', $_COOKIE['greeting']);
        $this->assertSame('a b', $_COOKIE['plus']);
        $this->assertSame('', $_COOKIE['empty']);
    }

    // ── Request::$cookies agrees with $_COOKIE on names ────────────────────

    public function testRequestCookiesUseTheSameNamesAsTheSuperglobal(): void
    {
        $header = '__Host-x=real; %5F%5FHost-x=planted; theme=dark';
        $this->fill($header);
        $request = new Request(method: 'GET', path: '/', headers: ['cookie' => $header]);
        $this->assertSame(array_keys($_COOKIE), array_keys($request->cookies));
        $this->assertSame('real', $request->cookies['__Host-x']);
        $this->assertSame('planted', $request->cookies['%5F%5FHost-x']);
    }

    public function testRequestCookieValuesStayAsSent(): void
    {
        $request = new Request(method: 'GET', path: '/', headers: ['cookie' => 'greeting=hello%20world']);
        $this->assertSame('hello%20world', $request->cookies['greeting']);
    }

    // ── Router: the session cookie is read from THIS request ───────────────

    public function testTheSessionIsNotReadFromTheSuperglobalWhenTheRequestSentCookies(): void
    {
        putenv('TINA4_SESSION_NAME=' . self::SESSION_NAME);
        putenv('TINA4_SESSION_PATH=' . \TempPath::dir('tina4_cookie_name_sessions_'));
        $session = new Session();
        $sessionId = $session->start();
        $session->set('user', 'alice');
        $session->save();

        Router::get('/whoami', function ($request, $response) {
            return $response->json(['user' => $request->session?->get('user')]);
        });

        // The request carries its own Cookie header without the session
        // cookie; a value left in $_COOKIE (an earlier request, or a decoded
        // look-alike name) must not resume someone's session.
        $_COOKIE = [self::SESSION_NAME => $sessionId];
        $answer = Router::dispatch(
            new Request(method: 'GET', path: '/whoami', headers: ['cookie' => 'theme=dark']),
            new Response(testing: true)
        );
        $this->assertNull(json_decode($answer->getBody(), true)['user'] ?? null);

        // A request built with no Cookie header at all still falls back.
        $answer = Router::dispatch(
            new Request(method: 'GET', path: '/whoami', headers: []),
            new Response(testing: true)
        );
        $this->assertSame('alice', json_decode($answer->getBody(), true)['user'] ?? null);
    }

    // ── Response: names round-trip unencoded ───────────────────────────────

    public function testResponseWritesTheNameVerbatim(): void
    {
        $response = (new Response())->cookie('a~b', 'v')->cookie('x.y', 'w');
        $lines = $response->cookieHeaderLines();
        $this->assertStringStartsWith('a~b=v;', $lines[0]);
        $this->assertStringStartsWith('x.y=w;', $lines[1]);

        $request = new Request(method: 'GET', path: '/', headers: ['cookie' => 'a~b=v; x.y=w']);
        $this->assertSame('v', $request->cookies['a~b']);
    }

    public function testResponseRefusesANameThatIsNotAToken(): void
    {
        foreach (['a b', 'a=b', 'a;b', 'a,b', 'a"b', ''] as $bad) {
            try {
                (new Response())->cookie($bad, 'v');
                $this->fail('a cookie name that is not a token was accepted: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ── End to end through the real socket server ──────────────────────────

    public function testTheSocketServerKeepsEncodedNamesLiteral(): void
    {
        $answer = self::server()->get('/cookies', ['Cookie: %5F%5FHost-x=planted; theme=dark']);
        $this->assertSame(200, $answer['status'], substr($answer['raw'], 0, 300));
        $seen = json_decode($answer['body'], true);
        $this->assertArrayNotHasKey('__Host-x', $seen['superglobal']);
        $this->assertArrayNotHasKey('__Host-x', $seen['request']);
        $this->assertSame('dark', $seen['superglobal']['theme']);
        $this->assertSame('dark', $seen['request']['theme']);
    }

    public function testAPrefixedSessionCannotBeResumedThroughAnEncodedName(): void
    {
        $login = self::server()->get('/login');
        $this->assertSame(200, $login['status'], substr($login['raw'], 0, 300));
        $sessionId = null;
        foreach ($login['headers']['set-cookie'] ?? [] as $line) {
            if (str_starts_with($line, self::SESSION_NAME . '=')) {
                $sessionId = explode(';', substr($line, strlen(self::SESSION_NAME) + 1), 2)[0];
            }
        }
        $this->assertNotNull($sessionId, 'login did not set the ' . self::SESSION_NAME . ' cookie');

        $real = self::server()->get('/whoami', ['Cookie: ' . self::SESSION_NAME . '=' . $sessionId]);
        $this->assertSame('alice', json_decode($real['body'], true)['user'] ?? null, 'the real cookie resumes the session');

        $encoded = '%5F%5FHost-tina4sid=' . $sessionId;
        $forged = self::server()->get('/whoami', ['Cookie: ' . $encoded]);
        $this->assertNull(
            json_decode($forged['body'], true)['user'] ?? null,
            'an encoded cookie name resumed a __Host- session'
        );
    }
}
