<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


/**
 * Tina4 — The Intelligent Native Application 4ramework
 * Copyright (c) 2026 Code Infinity
 * License: MPL-2.0 https://mozilla.org/MPL/2.0/
 *
 * Tests for the three-source auth check in the route auth gate:
 *   Priority 1: Authorization Bearer header
 *   Priority 2: formToken in request body
 *   Priority 3: Session token
 *
 * Also tests FreshToken response header on body-token validation and
 * the add_header() alias on Response.
 *
 * Every case sends a REAL request through Router::dispatch (CookieBrowser):
 * real routes, and a real file session the dispatcher starts from the
 * visitor's cookie, filled by a sign-in route during an earlier request.
 * Nothing sets a request's session by hand.
 *
 * Run: ./vendor/bin/phpunit tests/RouterAuthSourcesTest.php --verbose
 */

use PHPUnit\Framework\TestCase;
use Tina4\Auth;
use Tina4\Request;
use Tina4\Response;
use Tina4\Router;
use Tina4\TestResponse;

class RouterAuthSourcesTest extends TestCase
{
    private string $secret = 'test-auth-sources-secret-0123456';

    private const ENV_KEYS = ['TINA4_SECRET', 'TINA4_API_KEY', 'TINA4_CSRF', 'TINA4_SESSION_BACKEND', 'TINA4_SESSION_PATH'];

    /** @var array<string, array{0: string|false, 1: bool, 2: mixed}> */
    private array $savedEnv = [];

    private string $sessionPath;

    protected function setUp(): void
    {
        foreach (self::ENV_KEYS as $key) {
            $this->savedEnv[$key] = [getenv($key), array_key_exists($key, $_ENV), $_ENV[$key] ?? null];
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        Router::clear();
        $this->sessionPath = \TempPath::dir('tina4-auth-sources-sessions-');
        $this->setEnv('TINA4_SECRET', $this->secret);
        $this->setEnv('TINA4_API_KEY', null);
        $this->setEnv('TINA4_CSRF', null);
        $this->setEnv('TINA4_SESSION_BACKEND', 'file');
        $this->setEnv('TINA4_SESSION_PATH', $this->sessionPath);

        // Sign-in: stores the token the test names in the visitor's session.
        Router::get('/sign-in', function (Request $request, Response $response) {
            $request->session->set('token', (string)($request->query['token'] ?? ''));
            return $response->json(['signed_in' => true]);
        })->noAuth();
    }

    protected function tearDown(): void
    {
        Router::clear();
        foreach ($this->savedEnv as $key => [$value, $hadEnv, $envValue]) {
            $value === false ? putenv($key) : putenv("{$key}={$value}");
            if ($hadEnv) {
                $_ENV[$key] = $envValue;
            } else {
                unset($_ENV[$key]);
            }
        }
    }

    // ── Bearer header ────────────────────────────────────────────

    public function testValidBearerHeaderPasses(): void
    {
        Router::post('/api/items', function ($request, $response) {
            return $response->json(['ok' => true]);
        });

        $token = Auth::getToken(['sub' => 'user-1'], $this->secret);
        $response = $this->browser()->post('/api/items', [], ['Authorization' => "Bearer $token"]);

        $this->assertEquals(200, $response->status);
    }

    public function testInvalidBearerHeaderReturns401(): void
    {
        Router::post('/api/items', function ($request, $response) {
            return $response->json(['ok' => true]);
        });

        $response = $this->browser()->post('/api/items', [], ['Authorization' => 'Bearer garbage.token.here']);

        $this->assertEquals(401, $response->status);
    }

    public function testMissingBearerHeaderAndNoOtherSourceReturns401(): void
    {
        Router::post('/api/items', function ($request, $response) {
            return $response->json(['ok' => true]);
        });

        $response = $this->browser()->post('/api/items', []);

        $this->assertEquals(401, $response->status);
    }

    // ── Body formToken ───────────────────────────────────────────

    public function testLoneFormTokenInBodyDoesNotAuthenticate(): void
    {
        // ADR-0079 s1: a Frond form token ("type": "form") proves where a write
        // came from, never who the caller is, so it is NOT an identity. A write
        // route whose ONLY auth source is a body form token must be refused 401.
        // (A logged-in user posting a rendered form is authenticated by the
        // session that rides alongside the form token — see AuthTokenContractTest.)
        Router::post('/api/items', function ($request, $response) {
            return $response->json(['ok' => true]);
        });

        $token = Auth::getToken(['type' => 'form'], $this->secret);
        $response = $this->browser()->post('/api/items', ['formToken' => $token]);

        $this->assertEquals(401, $response->status);
    }

    public function testInvalidFormTokenInBodyReturns401(): void
    {
        Router::post('/api/items', function ($request, $response) {
            return $response->json(['ok' => true]);
        });

        $response = $this->browser()->post('/api/items', ['formToken' => 'bad.token.value']);

        $this->assertEquals(401, $response->status);
    }

    public function testFreshTokenHeaderReturnedWhenBodyTokenValidates(): void
    {
        // An IDENTITY token carried in the body formToken field still
        // authenticates (it names a caller) and, because the body is the source
        // that decided, earns a FreshToken so frond.js can move it to the
        // Authorization header on the next request (ADR-0079 s1: identity, not
        // a form token). A form token in the same slot would be skipped.
        Router::post('/api/items', function ($request, $response) {
            return $response->json(['ok' => true]);
        });

        $token = Auth::getToken(['sub' => 'user-1'], $this->secret);
        $response = $this->browser()->post('/api/items', ['formToken' => $token]);

        $this->assertEquals(200, $response->status);

        $freshToken = $response->header('FreshToken');
        $this->assertNotNull($freshToken, 'FreshToken header should be set when body token validates');
        $this->assertNotNull(Auth::validToken($freshToken, $this->secret), 'FreshToken should be a valid JWT');
    }

    public function testNoFreshTokenHeaderWhenBearerHeaderUsed(): void
    {
        Router::post('/api/items', function ($request, $response) {
            return $response->json(['ok' => true]);
        });

        $token = Auth::getToken(['sub' => 'user-1'], $this->secret);
        $response = $this->browser()->post('/api/items', [], ['Authorization' => "Bearer $token"]);

        $this->assertEquals(200, $response->status);
        $this->assertNull($response->header('FreshToken'), 'FreshToken should NOT be set for Bearer header auth');
    }

    // ── Session token ────────────────────────────────────────────

    public function testValidSessionTokenPasses(): void
    {
        Router::get('/admin/dashboard', function ($request, $response) {
            return $response->json(['sub' => $request->user['sub'] ?? null]);
        })->secure();

        $browser = $this->signedIn(Auth::getToken(['sub' => 'admin'], $this->secret));
        $response = $browser->get('/admin/dashboard');

        $this->assertEquals(200, $response->status);
        $this->assertSame(['sub' => 'admin'], $response->json());
        // The session belongs to that visitor only.
        $this->assertEquals(401, $this->browser()->get('/admin/dashboard')->status);
    }

    public function testInvalidSessionTokenReturns401(): void
    {
        Router::get('/admin/dashboard', function ($request, $response) {
            return $response->json(['ok' => true]);
        })->secure();

        $response = $this->signedIn('invalid.session.token')->get('/admin/dashboard');

        $this->assertEquals(401, $response->status);
    }

    public function testNoSessionTokenReturns401(): void
    {
        Router::get('/admin/dashboard', function ($request, $response) {
            return $response->json(['ok' => true]);
        })->secure();

        // A visitor with no session cookie at all.
        $response = $this->browser()->get('/admin/dashboard');

        $this->assertEquals(401, $response->status);
    }

    // ── Priority chain (header > body > session) ─────────────────

    public function testBearerHeaderTakesPriorityOverBodyToken(): void
    {
        Router::post('/api/items', function ($request, $response) {
            $sub = is_array($request->user) ? ($request->user['sub'] ?? 'MISSING') : 'NOT_ARRAY';
            return $response->json(['sub' => $sub]);
        });

        $headerToken = Auth::getToken(['sub' => 'from-header'], $this->secret);
        $bodyToken = Auth::getToken(['sub' => 'from-body'], $this->secret);

        $response = $this->browser()->post('/api/items', ['formToken' => $bodyToken],
            ['Authorization' => "Bearer $headerToken"]);

        $this->assertEquals(200, $response->status);

        $body = $response->json();
        $this->assertEquals('from-header', $body['sub'], 'Bearer header should take priority over body formToken');

        // No FreshToken header because header source was used, not body
        $this->assertNull($response->header('FreshToken'));
    }

    public function testBodyTokenTakesPriorityOverSessionToken(): void
    {
        Router::post('/api/items', function ($request, $response) {
            $sub = is_array($request->user) ? ($request->user['sub'] ?? 'MISSING') : 'NOT_ARRAY';
            return $response->json(['sub' => $sub]);
        });

        $bodyToken = Auth::getToken(['sub' => 'from-body'], $this->secret);
        $browser = $this->signedIn(Auth::getToken(['sub' => 'from-session'], $this->secret));

        $response = $browser->post('/api/items', ['formToken' => $bodyToken]);

        $this->assertEquals(200, $response->status);

        $body = $response->json();
        $this->assertEquals('from-body', $body['sub'], 'Body formToken should take priority over session token');

        // FreshToken header should be set because body source was used
        $this->assertNotNull($response->header('FreshToken'));

        // CONTROL: without the body token the same visitor is the session's user.
        $this->assertSame(['sub' => 'from-session'], $browser->post('/api/items', [])->json());
    }

    public function testAFailedBearerIsNotRescuedByAValidSession(): void
    {
        // A token that is presented and fails is a failure: the signed-in
        // session behind it does not rescue the request.
        Router::get('/admin/dashboard', function ($request, $response) {
            return $response->json(['ok' => true]);
        })->secure();

        $browser = $this->signedIn(Auth::getToken(['sub' => 'admin'], $this->secret));
        $this->assertEquals(200, $browser->get('/admin/dashboard')->status, 'CONTROL: the session alone signs in');

        $response = $browser->get('/admin/dashboard', ['Authorization' => 'Bearer garbage.token.here']);

        $this->assertEquals(401, $response->status);
    }

    // ── Response::add_header() ──────────────────────────────────

    public function testAddHeaderAliasWorks(): void
    {
        Router::get('/with-header', function ($request, $response) {
            $response->add_header('X-Custom', 'test-value');
            return $response->json(['ok' => true]);
        });

        $this->assertEquals('test-value', $this->browser()->get('/with-header')->header('X-Custom'));
    }

    // ── Dev dashboard auth bypass ────────────────────────────────
    // The dashboard's own routes are always public — the DevReload CLI
    // POSTs /__dev/api/reload with no token. A route is the dashboard's
    // when it is registered through Router::devAdminRoutes() (as
    // DevAdmin::register() does), not when its path starts with "/__dev";
    // see DevAdminAuthScopeTest.

    public function testDevWriteRouteBypassesAuthGate(): void
    {
        // Registered WITHOUT ->noAuth(): a POST is secure-by-default, so
        // if the dashboard bypass doesn't fire this 401s.
        Router::devAdminRoutes(function (): void {
            Router::post('/__dev/api/reload', function ($request, $response) {
                return $response->json(['reloaded' => true]);
            });
        });

        // No Authorization header, no formToken, no session token.
        $response = $this->browser()->post('/__dev/api/reload', []);

        $this->assertNotEquals(401, $response->status, '/__dev write route must NOT be rejected 401 by the auth gate');
        $this->assertEquals(200, $response->status);
        $this->assertEquals(['reloaded' => true], $response->json());
    }

    public function testAWriteRouteUnderTheGalleryPathKeepsTheAuthGateInDebug(): void
    {
        $oldEnv = $_ENV['TINA4_DEBUG'] ?? null;
        $oldValue = getenv('TINA4_DEBUG');
        $_ENV['TINA4_DEBUG'] = 'true';
        putenv('TINA4_DEBUG=true');
        try {
            // No route is opened by debug mode because of its path: the old
            // gallery prefix takes the normal rules like any other.
            Router::post('/api/gallery/deploy', fn($rq, $rs) => $rs->json(['ok' => true]));

            $response = $this->browser()->post('/api/gallery/deploy', []);
            $this->assertEquals(401, $response->status, 'a write route under /api/gallery/ must keep the auth gate in debug');
        } finally {
            if ($oldEnv === null) unset($_ENV['TINA4_DEBUG']); else $_ENV['TINA4_DEBUG'] = $oldEnv;
            putenv($oldValue === false ? 'TINA4_DEBUG' : 'TINA4_DEBUG=' . $oldValue);
        }
    }

    public function testNonDevWriteRouteStillRequiresAuth(): void
    {
        // Control: a normal write route with no token still 401s — the
        // dashboard bypass must not accidentally open everything.
        Router::post('/api/items', fn($rq, $rs) => $rs->json(['ok' => true]));

        $response = $this->browser()->post('/api/items', []);

        $this->assertEquals(401, $response->status, 'Non-dev write route with no token must still be 401');
    }

    // ── Helpers ──────────────────────────────────────────────────

    private function setEnv(string $key, ?string $value): void
    {
        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
            return;
        }
        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
    }

    private function browser(): \CookieBrowser
    {
        return new \CookieBrowser();
    }

    /** A visitor whose session holds $token, stored by the sign-in route. */
    private function signedIn(string $token): \CookieBrowser
    {
        $browser = $this->browser();
        $response = $browser->get('/sign-in?token=' . rawurlencode($token));
        $this->assertSame(200, $response->status);
        $this->assertArrayHasKey('tina4_session', $browser->cookies, 'sign-in must leave a session cookie');
        return $browser;
    }
}
