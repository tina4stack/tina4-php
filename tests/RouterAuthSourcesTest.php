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
 * Tests for the three-source auth check in Router::dispatchInner():
 *   Priority 1: Authorization Bearer header
 *   Priority 2: formToken in request body
 *   Priority 3: Session token
 *
 * Also tests FreshToken response header on body-token validation and
 * the add_header() alias on Response.
 *
 * Run: ./vendor/bin/phpunit tests/RouterAuthSourcesTest.php --verbose
 */

use PHPUnit\Framework\TestCase;
use Tina4\Auth;
use Tina4\Request;
use Tina4\Response;
use Tina4\Router;
use Tina4\Session;

class RouterAuthSourcesTest extends TestCase
{
    private string $secret = 'test-auth-sources-secret-0123456';

    protected function setUp(): void
    {
        Router::clear();
        putenv("TINA4_SECRET={$this->secret}");
    }

    protected function tearDown(): void
    {
        Router::clear();
        putenv('TINA4_SECRET');
    }

    // ── Bearer header ────────────────────────────────────────────

    public function testValidBearerHeaderPasses(): void
    {
        Router::post('/api/items', function ($request, $response) {
            return $response->json(['ok' => true]);
        });

        $token = Auth::getToken(['sub' => 'user-1'], $this->secret);
        $request = $this->createRequest('POST', '/api/items', authHeader: "Bearer $token");
        $response = $this->dispatchInner($request, new Response(true));

        $this->assertEquals(200, $response->getStatusCode());
    }

    public function testInvalidBearerHeaderReturns401(): void
    {
        Router::post('/api/items', function ($request, $response) {
            return $response->json(['ok' => true]);
        });

        $request = $this->createRequest('POST', '/api/items', authHeader: 'Bearer garbage.token.here');
        $response = $this->dispatchInner($request, new Response(true));

        $this->assertEquals(401, $response->getStatusCode());
    }

    public function testMissingBearerHeaderAndNoOtherSourceReturns401(): void
    {
        Router::post('/api/items', function ($request, $response) {
            return $response->json(['ok' => true]);
        });

        $request = $this->createRequest('POST', '/api/items');
        $response = $this->dispatchInner($request, new Response(true));

        $this->assertEquals(401, $response->getStatusCode());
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
        $request = $this->createRequest('POST', '/api/items', body: ['formToken' => $token]);
        $response = $this->dispatchInner($request, new Response(true));

        $this->assertEquals(401, $response->getStatusCode());
    }

    public function testInvalidFormTokenInBodyReturns401(): void
    {
        Router::post('/api/items', function ($request, $response) {
            return $response->json(['ok' => true]);
        });

        $request = $this->createRequest('POST', '/api/items', body: ['formToken' => 'bad.token.value']);
        $response = $this->dispatchInner($request, new Response(true));

        $this->assertEquals(401, $response->getStatusCode());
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
        $request = $this->createRequest('POST', '/api/items', body: ['formToken' => $token]);
        $response = $this->dispatchInner($request, new Response(true));

        $this->assertEquals(200, $response->getStatusCode());

        $freshToken = $response->getHeader('FreshToken');
        $this->assertNotNull($freshToken, 'FreshToken header should be set when body token validates');
        $this->assertNotNull(Auth::validToken($freshToken, $this->secret), 'FreshToken should be a valid JWT');
    }

    public function testNoFreshTokenHeaderWhenBearerHeaderUsed(): void
    {
        Router::post('/api/items', function ($request, $response) {
            return $response->json(['ok' => true]);
        });

        $token = Auth::getToken(['sub' => 'user-1'], $this->secret);
        $request = $this->createRequest('POST', '/api/items', authHeader: "Bearer $token");
        $response = $this->dispatchInner($request, new Response(true));

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertNull($response->getHeader('FreshToken'), 'FreshToken should NOT be set for Bearer header auth');
    }

    // ── Session token ────────────────────────────────────────────

    public function testValidSessionTokenPasses(): void
    {
        Router::get('/admin/dashboard', function ($request, $response) {
            return $response->json(['ok' => true]);
        })->secure();

        $token = Auth::getToken(['sub' => 'admin'], $this->secret);
        $session = new Session('file', ['path' => \TempPath::dir('tina4-test-sessions-')]);
        $session->start();
        $session->set('token', $token);

        $request = $this->createRequest('GET', '/admin/dashboard');
        $request->session = $session;

        $response = $this->dispatchInner($request, new Response(true));

        $this->assertEquals(200, $response->getStatusCode());
    }

    public function testInvalidSessionTokenReturns401(): void
    {
        Router::get('/admin/dashboard', function ($request, $response) {
            return $response->json(['ok' => true]);
        })->secure();

        $session = new Session('file', ['path' => \TempPath::dir('tina4-test-sessions-')]);
        $session->start();
        $session->set('token', 'invalid.session.token');

        $request = $this->createRequest('GET', '/admin/dashboard');
        $request->session = $session;

        $response = $this->dispatchInner($request, new Response(true));

        $this->assertEquals(401, $response->getStatusCode());
    }

    public function testNoSessionTokenReturns401(): void
    {
        Router::get('/admin/dashboard', function ($request, $response) {
            return $response->json(['ok' => true]);
        })->secure();

        // No session set at all on the request
        $request = $this->createRequest('GET', '/admin/dashboard');
        $response = $this->dispatchInner($request, new Response(true));

        $this->assertEquals(401, $response->getStatusCode());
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

        $request = $this->createRequest(
            'POST',
            '/api/items',
            authHeader: "Bearer $headerToken",
            body: ['formToken' => $bodyToken]
        );
        $response = $this->dispatchInner($request, new Response(true));

        $this->assertEquals(200, $response->getStatusCode());

        $body = json_decode($response->getBody(), true);
        $this->assertEquals('from-header', $body['sub'], 'Bearer header should take priority over body formToken');

        // No FreshToken header because header source was used, not body
        $this->assertNull($response->getHeader('FreshToken'));
    }

    public function testBodyTokenTakesPriorityOverSessionToken(): void
    {
        Router::post('/api/items', function ($request, $response) {
            $sub = is_array($request->user) ? ($request->user['sub'] ?? 'MISSING') : 'NOT_ARRAY';
            return $response->json(['sub' => $sub]);
        });

        $bodyToken = Auth::getToken(['sub' => 'from-body'], $this->secret);
        $sessionToken = Auth::getToken(['sub' => 'from-session'], $this->secret);

        $session = new Session('file', ['path' => \TempPath::dir('tina4-test-sessions-')]);
        $session->start();
        $session->set('token', $sessionToken);

        $request = $this->createRequest('POST', '/api/items', body: ['formToken' => $bodyToken]);
        $request->session = $session;

        $response = $this->dispatchInner($request, new Response(true));

        $this->assertEquals(200, $response->getStatusCode());

        $body = json_decode($response->getBody(), true);
        $this->assertEquals('from-body', $body['sub'], 'Body formToken should take priority over session token');

        // FreshToken header should be set because body source was used
        $this->assertNotNull($response->getHeader('FreshToken'));
    }

    // ── Response::add_header() ──────────────────────────────────

    public function testAddHeaderAliasWorks(): void
    {
        $response = new Response(true);
        $response->add_header('X-Custom', 'test-value');

        $this->assertEquals('test-value', $response->getHeader('X-Custom'));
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
        $request = $this->createRequest('POST', '/__dev/api/reload');
        $response = $this->dispatchInner($request, new Response(true));

        $this->assertNotEquals(401, $response->getStatusCode(), '/__dev write route must NOT be rejected 401 by the auth gate');
        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals(['reloaded' => true], json_decode($response->getBody(), true));
    }

    public function testGalleryDemoWriteRouteSkipsAuthGateInDebug(): void
    {
        $oldEnv = $_ENV['TINA4_DEBUG'] ?? null;
        $oldValue = getenv('TINA4_DEBUG');
        $_ENV['TINA4_DEBUG'] = 'true';
        putenv('TINA4_DEBUG=true');
        try {
        // A shipped demo (registered through galleryRoutes()) answers without
        // a token in debug mode; an application route under the same path
        // prefix keeps the normal rules.
        Router::galleryRoutes(function (): void {
            Router::post('/api/gallery/deploy', fn($rq, $rs) => $rs->json(['ok' => true]));
        });
        Router::post('/api/gallery/own', fn($rq, $rs) => $rs->json(['ok' => true]));

        $response = $this->dispatchInner($this->createRequest('POST', '/api/gallery/deploy'), new Response(true));
        $this->assertEquals(200, $response->getStatusCode(), 'a gallery demo write route must not be 401 in debug');

        $response = $this->dispatchInner($this->createRequest('POST', '/api/gallery/own'), new Response(true));
        $this->assertEquals(401, $response->getStatusCode(), 'an application route under /api/gallery/ must keep the auth gate');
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

        $request = $this->createRequest('POST', '/api/items');
        $response = $this->dispatchInner($request, new Response(true));

        $this->assertEquals(401, $response->getStatusCode(), 'Non-dev write route with no token must still be 401');
    }

    // ── Helpers ──────────────────────────────────────────────────

    private function createRequest(
        string $method,
        string $path,
        string $authHeader = '',
        array $body = [],
    ): Request {
        $headers = ['content-type' => 'application/json'];
        if ($authHeader !== '') {
            $headers['authorization'] = $authHeader;
        }

        return new Request(
            method: $method,
            path: $path,
            query: [],
            body: $body,
            headers: $headers,
            ip: '127.0.0.1',
        );
    }

    /**
     * Call Router::dispatchInner() via reflection to bypass the
     * Session::save() visibility issue in Router::dispatch().
     */
    private function dispatchInner(Request $request, Response $response): Response
    {
        $method = new \ReflectionMethod(Router::class, 'dispatchInner');
        return $method->invoke(null, $request, $response);
    }
}
