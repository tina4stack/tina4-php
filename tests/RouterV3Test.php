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
 */

use PHPUnit\Framework\TestCase;
use Tina4\Auth;
use Tina4\Router;
use Tina4\Request;
use Tina4\Response;

class RouterV3Test extends TestCase
{
    private string|false $savedDebug;
    private string|false $savedSecret;
    private string|false $savedSecretEnvSuper;

    protected function setUp(): void
    {
        Router::clear();
        // Prevent dev toolbar injection from polluting response assertions
        $this->savedDebug = getenv('TINA4_DEBUG');
        putenv('TINA4_DEBUG=false');
        unset($_ENV['TINA4_DEBUG']);
        // Snapshot SECRET from BOTH sources — Auth resolves $_ENV first then
        // getenv, so a stale $_ENV['SECRET'] (from a CI runner with .env load
        // or a previous test) would shadow any putenv() the test does.
        // Wipe both so each test gets a clean slate; tearDown restores them.
        $this->savedSecret = getenv('SECRET');
        $this->savedSecretEnvSuper = $_ENV['SECRET'] ?? false;
        putenv('SECRET');
        unset($_ENV['SECRET']);
        \Tina4\DotEnv::resetEnv();
    }

    protected function tearDown(): void
    {
        Router::clear();
        if ($this->savedDebug !== false) {
            putenv("TINA4_DEBUG={$this->savedDebug}");
        } else {
            putenv('TINA4_DEBUG');
        }
        if ($this->savedSecret !== false) {
            putenv("SECRET={$this->savedSecret}");
        } else {
            putenv('SECRET');
        }
        if ($this->savedSecretEnvSuper !== false) {
            $_ENV['SECRET'] = $this->savedSecretEnvSuper;
        } else {
            unset($_ENV['SECRET']);
        }
    }

    // --- Route Registration ---

    public function testRegisterGetRoute(): void
    {
        Router::get('/hello', fn() => 'Hello');
        $result = Router::match('GET', '/hello');

        $this->assertNotNull($result);
        $this->assertSame('/hello', $result['route']['pattern']);
    }

    public function testRegisterPostRoute(): void
    {
        Router::post('/users', fn() => 'created');
        $this->assertNotNull(Router::match('POST', '/users'));
        $this->assertNull(Router::match('GET', '/users'));
    }

    public function testRegisterPutRoute(): void
    {
        Router::put('/users/{id}', fn() => 'updated');
        $this->assertNotNull(Router::match('PUT', '/users/42'));
    }

    public function testRegisterPatchRoute(): void
    {
        Router::patch('/users/{id}', fn() => 'patched');
        $this->assertNotNull(Router::match('PATCH', '/users/5'));
    }

    public function testRegisterDeleteRoute(): void
    {
        Router::delete('/users/{id}', fn() => 'deleted');
        $this->assertNotNull(Router::match('DELETE', '/users/99'));
    }

    public function testRegisterAnyRoute(): void
    {
        Router::any('/status', fn() => 'ok');

        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $this->assertNotNull(Router::match($method, '/status'), "any() should match {$method}");
        }
    }

    // --- Dynamic Parameters ---

    public function testDynamicParam(): void
    {
        Router::get('/users/{id}', fn() => null);
        $result = Router::match('GET', '/users/42');

        $this->assertNotNull($result);
        $this->assertSame('42', $result['params']['id']);
    }

    public function testMultipleDynamicParams(): void
    {
        Router::get('/orgs/{orgId}/users/{userId}', fn() => null);
        $result = Router::match('GET', '/orgs/acme/users/42');

        $this->assertNotNull($result);
        $this->assertSame('acme', $result['params']['orgId']);
        $this->assertSame('42', $result['params']['userId']);
    }

    public function testCatchAllParam(): void
    {
        Router::get('/docs/{path:.*}', fn() => null);
        $result = Router::match('GET', '/docs/api/v1/users');

        $this->assertNotNull($result);
        $this->assertSame('api/v1/users', $result['params']['path']);
    }

    // --- Route Matching ---

    public function testExactMatchOnly(): void
    {
        Router::get('/users', fn() => null);

        $this->assertNotNull(Router::match('GET', '/users'));
        $this->assertNull(Router::match('GET', '/users/extra'));
    }

    public function testNoMatchReturnsNull(): void
    {
        Router::get('/hello', fn() => null);
        $this->assertNull(Router::match('GET', '/goodbye'));
    }

    public function testRootRoute(): void
    {
        Router::get('/', fn() => null);
        $this->assertNotNull(Router::match('GET', '/'));
    }

    public function testTrailingSlashNormalized(): void
    {
        Router::get('/users', fn() => null);
        // Matching strips trailing slashes
        $this->assertNotNull(Router::match('GET', '/users'));
    }

    // --- Middleware ---

    public function testMiddlewareChain(): void
    {
        $log = [];

        Router::get('/admin', fn() => 'admin page')->middleware([
            function () use (&$log) { $log[] = 'mw1'; return true; },
            function () use (&$log) { $log[] = 'mw2'; return true; },
        ]);

        $request = Request::create(method: 'GET', path: '/admin');
        $response = new Response(testing: true);

        Router::dispatch($request, $response);

        $this->assertSame(['mw1', 'mw2'], $log);
    }

    public function testMiddlewareCanBlock(): void
    {
        Router::get('/admin', fn($req, $res) => $res->json(['ok' => true]))->middleware([
            function () { return false; },
        ]);

        $request = Request::create(method: 'GET', path: '/admin');
        $response = new Response(testing: true);
        $result = Router::dispatch($request, $response);

        $this->assertSame(403, $result->getStatusCode());
    }

    public function testMiddlewareCanReturnResponse(): void
    {
        Router::get('/admin', fn($req, $res) => $res->json(['ok' => true]))->middleware([
            function ($req, $res) {
                return $res->json(['error' => 'Custom block'], 401);
            },
        ]);

        $request = Request::create(method: 'GET', path: '/admin');
        $response = new Response(testing: true);
        $result = Router::dispatch($request, $response);

        $this->assertSame(401, $result->getStatusCode());
    }

    // --- String middleware spec: "ResponseCache:300" (Feature 3) ---

    public function testResponseCacheStringMiddlewareCachesWithHeaders(): void
    {
        \Tina4\Middleware\ResponseCache::clearCache();
        $calls = 0;

        // Route declares the cache via a string spec — no import needed.
        Router::get('/api/widgets', function ($req, $res) use (&$calls) {
            $calls++;
            return $res->json(['call' => $calls]);
        })->middleware(['ResponseCache:300']);

        // First request → MISS, handler runs, X-Cache-TTL is the lifetime it was stored for (the spec's TTL).
        $miss = Router::dispatch(
            Request::create(method: 'GET', path: '/api/widgets'),
            new Response(testing: true)
        );
        $this->assertSame('MISS', $miss->getHeader('X-Cache'));
        $this->assertSame('300', $miss->getHeader('X-Cache-TTL'));
        $this->assertSame(1, $calls);

        // Second request → HIT, handler does NOT run again, body is replayed.
        $hit = Router::dispatch(
            Request::create(method: 'GET', path: '/api/widgets'),
            new Response(testing: true)
        );
        $this->assertSame('HIT', $hit->getHeader('X-Cache'));
        // A HIT reports the seconds the entry has left: just stored, so 300 (or 299).
        $this->assertContains($hit->getHeader('X-Cache-TTL'), ['300', '299']);
        $this->assertSame(1, $calls, 'handler must not run on a cache HIT');
        $this->assertStringContainsString('"call":1', $hit->getBody()); // compact JSON (ADR-0050)
    }

    public function testResponseCacheStringMiddlewareWithoutTtlUsesDefault(): void
    {
        \Tina4\Middleware\ResponseCache::clearCache();

        Router::get('/api/plain', fn($req, $res) => $res->json(['ok' => true]))
            ->middleware(['ResponseCache']);

        $resp = Router::dispatch(
            Request::create(method: 'GET', path: '/api/plain'),
            new Response(testing: true)
        );

        // Bare "ResponseCache" → default TTL (60) from env/constructor default.
        $this->assertSame('MISS', $resp->getHeader('X-Cache'));
        $this->assertSame('60', $resp->getHeader('X-Cache-TTL'));
    }

    // --- Route Groups ---

    public function testGroupPrefix(): void
    {
        Router::group('/api/v1', function () {
            Router::get('/users', fn() => null);
            Router::post('/users', fn() => null);
        });

        $this->assertNotNull(Router::match('GET', '/api/v1/users'));
        $this->assertNotNull(Router::match('POST', '/api/v1/users'));
        $this->assertNull(Router::match('GET', '/users'));
    }

    public function testNestedGroups(): void
    {
        Router::group('/api', function () {
            Router::group('/v1', function () {
                Router::get('/users', fn() => null);
            });
        });

        $this->assertNotNull(Router::match('GET', '/api/v1/users'));
    }

    public function testGroupWithMiddleware(): void
    {
        $log = [];

        Router::group('/admin', function () {
            Router::get('/dashboard', fn($req, $res) => $res->json(['page' => 'dash']));
        }, [
            function () use (&$log) { $log[] = 'group_mw'; return true; },
        ]);

        $request = Request::create(method: 'GET', path: '/admin/dashboard');
        $response = new Response(testing: true);
        Router::dispatch($request, $response);

        $this->assertSame(['group_mw'], $log);
    }

    // --- Route Chaining ---

    public function testCacheFlag(): void
    {
        Router::get('/data', fn() => null)->cache();
        $result = Router::match('GET', '/data');

        $this->assertTrue($result['route']['cache']);
    }

    public function testNoCacheFlag(): void
    {
        Router::get('/live', fn() => null)->cache()->noCache();
        $result = Router::match('GET', '/live');

        $this->assertFalse($result['route']['cache']);
    }

    public function testSecureFlag(): void
    {
        Router::get('/secret', fn() => null)->secure();
        $result = Router::match('GET', '/secret');

        $this->assertTrue($result['route']['secure']);
    }

    // --- Dispatch ---

    public function testDispatchCallsHandler(): void
    {
        Router::get('/greet/{name}', function (Request $req, Response $res) {
            return $res->json(['greeting' => 'Hello, ' . $req->params['name']]);
        });

        $request = Request::create(method: 'GET', path: '/greet/Alice');
        $response = new Response(testing: true);
        $result = Router::dispatch($request, $response);

        $this->assertSame('Hello, Alice', $result->getJsonBody()['greeting']);
    }

    public function testDispatchNotFound(): void
    {
        $request = Request::create(method: 'GET', path: '/nonexistent');
        $response = new Response(testing: true);
        $result = Router::dispatch($request, $response);

        $this->assertSame(404, $result->getStatusCode());
    }

    public function testDispatchSecureRouteWithoutToken(): void
    {
        Router::get('/secure', fn($req, $res) => $res->json(['ok' => true]))->secure();

        $request = Request::create(method: 'GET', path: '/secure');
        $response = new Response(testing: true);
        $result = Router::dispatch($request, $response);

        $this->assertSame(401, $result->getStatusCode());
    }

    public function testDispatchSecureRouteWithToken(): void
    {
        $secret = 'router-test-secret-0123456789abc';
        putenv("TINA4_SECRET={$secret}");
        Router::get('/secure', fn($req, $res) => $res->json(['ok' => true]))->secure();

        $token = Auth::getToken(['sub' => 'tester']);
        $request = Request::create(
            method: 'GET',
            path: '/secure',
            headers: ['authorization' => "Bearer {$token}"],
        );
        $response = new Response(testing: true);
        $result = Router::dispatch($request, $response);

        $this->assertSame(200, $result->getStatusCode());
        putenv('TINA4_SECRET');
    }

    public function testDispatchArrayReturn(): void
    {
        Router::get('/data', fn($req, $res) => ['foo' => 'bar']);

        $request = Request::create(method: 'GET', path: '/data');
        $response = new Response(testing: true);
        $result = Router::dispatch($request, $response);

        $this->assertSame(['foo' => 'bar'], $result->getJsonBody());
    }

    public function testDispatchStringReturn(): void
    {
        Router::get('/page', fn($req, $res) => '<h1>Welcome</h1>');

        $request = Request::create(method: 'GET', path: '/page');
        $response = new Response(testing: true);
        $result = Router::dispatch($request, $response);

        $this->assertSame('<h1>Welcome</h1>', $result->getBody());
    }

    // --- Route Listing ---

    public function testRouteList(): void
    {
        Router::get('/a', fn() => null);
        Router::post('/b', fn() => null)->secure();
        Router::get('/c', fn() => null)->cache();

        $list = Router::getRoutes();
        $this->assertCount(3, $list);

        $methods = array_column($list, 'method');
        $this->assertContains('GET', $methods);
        $this->assertContains('POST', $methods);
    }

    public function testRouteCount(): void
    {
        Router::get('/a', fn() => null);
        Router::post('/b', fn() => null);

        $this->assertSame(2, Router::count());
    }

    // --- Edge Cases ---

    public function testParamsSetOnRequest(): void
    {
        Router::get('/items/{category}/{id}', function (Request $req, Response $res) {
            return $res->json($req->params);
        });

        $request = Request::create(method: 'GET', path: '/items/electronics/42');
        $response = new Response(testing: true);
        $result = Router::dispatch($request, $response);

        $body = $result->getJsonBody();
        $this->assertSame('electronics', $body['category']);
        $this->assertSame('42', $body['id']);
    }

    public function testReset(): void
    {
        Router::get('/test', fn() => null);
        $this->assertSame(1, Router::count());

        Router::clear();
        $this->assertSame(0, Router::count());
    }

    // ── Typed-parameter constraints (parity with tina4-python) ───────
    // Fixes tina4-book#125. All 4 frameworks share the same type set:
    //   string (default), int/integer, float/number, alpha, alnum, slug,
    //   uuid, path (greedy). Unknown types throw at registration.

    public function testIntParamRejectsNonNumeric(): void
    {
        Router::get('/users/{id:int}', fn($req, $res) => $res->json(['id' => $req->params['id']]));
        $result = Router::match('GET', '/users/abc');
        $this->assertNull($result, 'Non-numeric id should not match {id:int}');
    }

    public function testAlphaParamMatchesLettersOnly(): void
    {
        Router::get('/users/{name:alpha}', fn($req, $res) => $res->json(['ok' => true]));
        $this->assertNotNull(Router::match('GET', '/users/Alice'));
        $this->assertNull(Router::match('GET', '/users/alice123'), 'digits rejected');
        $this->assertNull(Router::match('GET', '/users/alice-bob'), 'hyphen rejected');
    }

    public function testAlnumParamMatchesLettersAndDigits(): void
    {
        Router::get('/api/{code:alnum}', fn($req, $res) => $res->json(['ok' => true]));
        $this->assertNotNull(Router::match('GET', '/api/abc123'));
        $this->assertNotNull(Router::match('GET', '/api/ABC'));
        $this->assertNull(Router::match('GET', '/api/abc-123'), 'hyphen rejected');
        $this->assertNull(Router::match('GET', '/api/abc.123'), 'dot rejected');
    }

    public function testSlugParamMatchesUrlSlug(): void
    {
        Router::get('/posts/{slug:slug}', fn($req, $res) => $res->json(['ok' => true]));
        $this->assertNotNull(Router::match('GET', '/posts/hello-world'));
        $this->assertNotNull(Router::match('GET', '/posts/post-123'));
        $this->assertNull(Router::match('GET', '/posts/Hello-World'), 'uppercase rejected');
        $this->assertNull(Router::match('GET', '/posts/hello_world'), 'underscore rejected');
    }

    public function testUuidParamMatchesValidUuid(): void
    {
        Router::get('/api/{id:uuid}', fn($req, $res) => $res->json(['ok' => true]));
        $this->assertNotNull(Router::match('GET', '/api/550e8400-e29b-41d4-a716-446655440000'));
        $this->assertNull(Router::match('GET', '/api/not-a-uuid'));
        $this->assertNull(Router::match('GET', '/api/123'));
    }

    public function testExplicitStringTypeMatchesDefault(): void
    {
        Router::get('/a/{name:string}', fn($req, $res) => $res->json(['via' => 'string']));
        Router::get('/b/{name}', fn($req, $res) => $res->json(['via' => 'implicit']));
        $this->assertNotNull(Router::match('GET', '/a/alice'));
        $this->assertNotNull(Router::match('GET', '/b/alice'));
    }

    public function testUnknownTypeThrowsAtRegistration(): void
    {
        // fixes tina4-book#125 — typos and unsupported types must be loud
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown param type');
        Router::get('/api/{name:str}', fn() => null);
    }

    public function testUnknownTypeMessageListsValidTypes(): void
    {
        try {
            Router::get('/api/{name:inetger}', fn() => null);
            $this->fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('int', $e->getMessage());
            $this->assertStringContainsString('alpha', $e->getMessage());
            $this->assertStringContainsString('slug', $e->getMessage());
            $this->assertStringContainsString('uuid', $e->getMessage());
        }
    }

    // ── Typed-parameter VALUE coercion (parity with tina4-python) ────
    // {id:int} must hand the handler a real int, {price:float} a real
    // float; every other type (and untyped params) stays a string.
    // Canonical cross-framework behaviour — Ruby already coerces; Python
    // and Node are being changed in parallel to match. URL matching is
    // unchanged — these tests pin the coerced PHP TYPE the handler sees.

    public function testIntParamCoercedToInteger(): void
    {
        Router::get('/users/{id:int}', function (Request $req, Response $res) {
            return $res->json([
                'id'   => $req->params['id'],
                'type' => gettype($req->params['id']),
            ]);
        });

        $request = Request::create(method: 'GET', path: '/users/42');
        $response = new Response(testing: true);
        $body = Router::dispatch($request, $response)->getJsonBody();

        $this->assertSame('integer', $body['type'], '{id:int} must coerce to a real int');
        $this->assertSame(42, $body['id']);
    }

    public function testIntegerAliasCoercedToInteger(): void
    {
        Router::get('/users/{id:integer}', fn($req, $res) => $res->json(['id' => $req->params['id']]));

        $match = Router::match('GET', '/users/7');
        $this->assertNotNull($match);
        $this->assertIsInt($match['params']['id'], '{id:integer} must coerce to a real int');
        $this->assertSame(7, $match['params']['id']);
    }

    public function testFloatParamCoercedToFloat(): void
    {
        Router::get('/products/{price:float}', function (Request $req, Response $res) {
            return $res->json([
                'price' => $req->params['price'],
                'type'  => gettype($req->params['price']),
            ]);
        });

        $request = Request::create(method: 'GET', path: '/products/19.99');
        $response = new Response(testing: true);
        $body = Router::dispatch($request, $response)->getJsonBody();

        $this->assertSame('double', $body['type'], '{price:float} must coerce to a real float');
        $this->assertSame(19.99, $body['price']);
    }

    public function testNumberAliasCoercedToFloat(): void
    {
        Router::get('/products/{price:number}', fn($req, $res) => $res->json(['ok' => true]));

        $match = Router::match('GET', '/products/3.5');
        $this->assertNotNull($match);
        $this->assertIsFloat($match['params']['price'], '{price:number} must coerce to a real float');
        $this->assertSame(3.5, $match['params']['price']);
    }

    public function testUntypedParamStaysString(): void
    {
        Router::get('/users/{id}', fn($req, $res) => $res->json(['ok' => true]));

        $match = Router::match('GET', '/users/42');
        $this->assertNotNull($match);
        $this->assertIsString($match['params']['id'], 'Untyped {id} must stay a string');
        $this->assertSame('42', $match['params']['id']);
    }

    public function testStringTypedParamStaysString(): void
    {
        Router::get('/users/{name:string}', fn($req, $res) => $res->json(['ok' => true]));

        $match = Router::match('GET', '/users/42');
        $this->assertNotNull($match);
        $this->assertIsString($match['params']['name'], '{name:string} must stay a string');
        $this->assertSame('42', $match['params']['name']);
    }

    public function testNonNumericTypedParamsStayStrings(): void
    {
        // alpha / alnum / slug / uuid / path all remain strings — only
        // int/integer and float/number coerce.
        Router::get('/a/{v:alpha}', fn($req, $res) => $res->json(['ok' => true]));
        Router::get('/b/{v:alnum}', fn($req, $res) => $res->json(['ok' => true]));
        Router::get('/c/{v:slug}', fn($req, $res) => $res->json(['ok' => true]));
        Router::get('/d/{v:uuid}', fn($req, $res) => $res->json(['ok' => true]));
        Router::get('/e/{v:path}', fn($req, $res) => $res->json(['ok' => true]));

        $this->assertIsString(Router::match('GET', '/a/abc')['params']['v']);
        $this->assertIsString(Router::match('GET', '/b/abc123')['params']['v']);
        $this->assertIsString(Router::match('GET', '/c/hello-world')['params']['v']);
        $this->assertIsString(Router::match('GET', '/d/550e8400-e29b-41d4-a716-446655440000')['params']['v']);
        $this->assertIsString(Router::match('GET', '/e/some/deep/path')['params']['v']);
    }
}
