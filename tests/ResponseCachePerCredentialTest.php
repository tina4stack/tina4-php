<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * A cached response to a request with credentials is served to those credentials only.
 *
 * ADR-0020 rule 1, as amended on 2026-12-05: a response to a request that
 * carried credentials (a Bearer token, the API key, or a session cookie whose
 * session holds a signed-in identity) may still be stored when it says
 * `public`, `s-maxage` or `must-revalidate`, but it is stored under a hash of
 * those credentials. Another caller, anonymous or not, cannot build that key
 * and so never receives it. The raw credential is never part of a key.
 * Responses to anonymous requests keep the old rules, including being served
 * to a caller who happens to hold a token.
 *
 * The cache is attached app-wide (`Middleware::use(ResponseCache::class)`),
 * which runs it ahead of the auth gate. Real dispatch through Router::dispatch
 * by TestClient, real tokens, real sessions, the real cache backend. Case
 * names match tina4-python, tina4-ruby and tina4-nodejs.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Auth;
use Tina4\Middleware;
use Tina4\Middleware\ResponseCache;
use Tina4\Router;
use Tina4\TestClient;
use Tina4\TestResponse;

class ResponseCachePerCredentialTest extends TestCase
{
    private const SECRET = 'response-cache-per-credential-secret-0123456789';
    private const API_KEY = 'per-credential-api-key-0123456789';

    /** @var array<string, string|false> */
    private array $prior = [];

    protected function setUp(): void
    {
        foreach (['TINA4_SECRET' => self::SECRET, 'TINA4_API_KEY' => self::API_KEY] as $name => $value) {
            $this->prior[$name] = getenv($name);
            putenv("{$name}={$value}");
            $_ENV[$name] = $value;
        }
        Router::clear();
        Middleware::reset();
        ResponseCache::clearCache();
        Middleware::use(ResponseCache::class);
    }

    protected function tearDown(): void
    {
        Middleware::reset();
        Router::clear();
        ResponseCache::clearCache();
        foreach ($this->prior as $name => $value) {
            if ($value === false) {
                putenv($name);
                unset($_ENV[$name]);
            } else {
                putenv("{$name}={$value}");
                $_ENV[$name] = $value;
            }
        }
    }

    /** A route whose body names the caller, sent with the given Cache-Control. */
    private function page(string $name, string $cacheControl, bool $secure = true): string
    {
        $path = '/rcpc/' . $name;
        $route = Router::get($path, static function ($request, $response) use ($cacheControl) {
            $who = $request->user['sub'] ?? ($request->bearerToken() !== null ? 'api-key' : 'anonymous');
            $response->header('Cache-Control', $cacheControl);
            return $response->json(['page_for' => $who]);
        });
        $secure ? $route->secure() : $route->noAuth();
        return $path;
    }

    /** @return array<string, string> */
    private function bearer(string $user): array
    {
        return ['Authorization' => 'Bearer ' . Auth::getToken(['sub' => $user], self::SECRET, 600)];
    }

    /**
     * Sign in through a real route and return the session cookie it set.
     *
     * @return array<string, string>
     */
    private function sessionCookie(TestClient $client, string $user): array
    {
        Router::get('/rcpc-login', static function ($request, $response) {
            $user = $request->query['user'] ?? '';
            $request->session->set('token', Auth::getToken(['sub' => $user], self::SECRET, 600));
            return $response->json(['signed_in' => $user]);
        })->noAuth();
        $result = $client->get('/rcpc-login?user=' . $user);
        $this->assertSame(200, $result->status);
        foreach ($result->getList('set-cookie') as $line) {
            return ['Cookie' => explode(';', $line, 2)[0]];
        }
        $this->fail('the sign-in route set no session cookie');
    }

    /** @return array<string, mixed> */
    private function json(TestResponse $result): array
    {
        return (array)json_decode($result->body, true);
    }

    private function xCache(TestResponse $result): ?string
    {
        return $result->headers['X-Cache'] ?? $result->headers['x-cache'] ?? null;
    }

    /** @return array<string, array{0: string}> */
    public static function sharedDirectives(): array
    {
        return ['public' => ['public'], 'must-revalidate' => ['must-revalidate'], 's-maxage' => ['public, s-maxage=60']];
    }

    #[DataProvider('sharedDirectives')]
    public function testResponseCacheDoesNotServeACredentialedPageToAnAnonymousCaller(string $cacheControl): void
    {
        $path = $this->page('anon-' . md5($cacheControl), $cacheControl);
        $client = new TestClient();
        $this->assertSame(['page_for' => 'alice'], $this->json($client->get($path, $this->bearer('alice'))));
        $anonymous = $client->get($path);
        $this->assertSame(401, $anonymous->status);
        $this->assertStringNotContainsString('alice', $anonymous->body);
    }

    #[DataProvider('sharedDirectives')]
    public function testResponseCacheDoesNotServeACredentialedPageToAnotherCredential(string $cacheControl): void
    {
        $path = $this->page('other-' . md5($cacheControl), $cacheControl);
        $client = new TestClient();
        $this->assertSame(['page_for' => 'alice'], $this->json($client->get($path, $this->bearer('alice'))));
        $other = $client->get($path, $this->bearer('bob'));
        $this->assertSame(200, $other->status);
        $this->assertSame(['page_for' => 'bob'], $this->json($other));
        $this->assertSame('MISS', $this->xCache($other));
    }

    #[DataProvider('sharedDirectives')]
    public function testResponseCacheServesACredentialedPageAgainToTheSameCredential(string $cacheControl): void
    {
        $path = $this->page('same-' . md5($cacheControl), $cacheControl);
        $client = new TestClient();
        $alice = $this->bearer('alice');
        $this->assertSame('MISS', $this->xCache($client->get($path, $alice)));
        $client->get($path, $this->bearer('bob'));
        $client->get($path);
        $again = $client->get($path, $alice);
        $this->assertSame(200, $again->status);
        $this->assertSame(['page_for' => 'alice'], $this->json($again));
        $this->assertSame('HIT', $this->xCache($again));
    }

    public function testResponseCachePartitionsASignedInSessionByCredential(): void
    {
        $path = $this->page('session', 'public');
        $client = new TestClient();
        $alice = $this->sessionCookie($client, 'alice');
        $bob = $this->sessionCookie($client, 'bob');
        $this->assertSame(['page_for' => 'alice'], $this->json($client->get($path, $alice)));
        $this->assertSame(401, $client->get($path)->status);
        $other = $client->get($path, $bob);
        $this->assertSame(['page_for' => 'bob'], $this->json($other));
        $this->assertSame('MISS', $this->xCache($other));
        $again = $client->get($path, $alice);
        $this->assertSame(['page_for' => 'alice'], $this->json($again));
        $this->assertSame('HIT', $this->xCache($again));
    }

    public function testResponseCachePartitionsTheApiKeyByCredential(): void
    {
        $path = $this->page('api-key', 'public');
        $client = new TestClient();
        $key = ['Authorization' => 'Bearer ' . self::API_KEY];
        $this->assertSame(['page_for' => 'api-key'], $this->json($client->get($path, $key)));
        $this->assertSame(401, $client->get($path)->status);
        $this->assertSame(['page_for' => 'bob'], $this->json($client->get($path, $this->bearer('bob'))));
        $again = $client->get($path, $key);
        $this->assertSame(['page_for' => 'api-key'], $this->json($again));
        $this->assertSame('HIT', $this->xCache($again));
    }

    public function testResponseCacheStoresOnlyAHashOfTheCredential(): void
    {
        $path = $this->page('hash-only', 'public');
        $client = new TestClient();
        $bearer = $this->bearer('alice');
        $session = $this->sessionCookie($client, 'carol');
        $this->assertSame(200, $client->get($path, $bearer)->status);
        $this->assertSame(200, $client->get($path, $session)->status);

        $backend = (new \ReflectionProperty(ResponseCache::class, 'backendImpl'))->getValue(\Tina4\Middleware\cache_instance());
        $store = (new \ReflectionProperty($backend, 'store'))->getValue($backend);
        $keys = array_values(array_filter(array_keys($store), static fn ($k) => str_contains((string)$k, $path)));
        $this->assertCount(2, $keys, implode(', ', $keys));
        $everything = json_encode(array_intersect_key($store, array_flip($keys)));
        foreach ($keys as $key) {
            $this->assertStringContainsString('#credential=', $key);
        }
        $token = substr($bearer['Authorization'], 7);
        $sessionId = explode('=', $session['Cookie'], 2)[1];
        $this->assertStringNotContainsString($token, $everything);
        $this->assertStringNotContainsString(self::API_KEY, $everything);
        $this->assertStringNotContainsString($sessionId, $everything);
    }

    public function testResponseCacheStillServesAnAnonymousPageToACredentialedCaller(): void
    {
        $path = $this->page('anonymous-page', 'public', secure: false);
        $client = new TestClient();
        $first = $client->get($path);
        $this->assertSame(['page_for' => 'anonymous'], $this->json($first));
        $this->assertSame('MISS', $this->xCache($first));
        $later = $client->get($path, $this->bearer('alice'));
        $this->assertSame(['page_for' => 'anonymous'], $this->json($later));
        $this->assertSame('HIT', $this->xCache($later));
    }
}
