<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * The shared response cache honours the response's own freshness lifetime.
 *
 * RFC 9111 s4.2.1 reads the lifetime from s-maxage, then max-age, then
 * Expires; s4.2.4 forbids serving a stale response, and must-revalidate
 * (s5.2.2.2) forbids it without revalidation, which this cache cannot do. So a
 * response that is stale on arrival (max-age=0, s-maxage=0, Expires: 0) is
 * never stored, and an entry never outlives the lifetime the response states.
 * ADR-0020's opt-in for a response to an authorised request (public /
 * s-maxage / must-revalidate) is unchanged for a response that is still fresh
 * - the positive control below pins it.
 *
 * Real dispatch through the TestClient front controller, real tokens, the real
 * cache backend. Case names match tina4-python, tina4-ruby and tina4-nodejs.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Auth;
use Tina4\Middleware\ResponseCache;
use Tina4\Router;
use Tina4\TestClient;

class ResponseCacheFreshnessTest extends TestCase
{
    private const SECRET = 'response-cache-freshness-secret-0123456789ab';
    private string|false $priorSecret = false;

    protected function setUp(): void
    {
        $this->priorSecret = getenv('TINA4_SECRET');
        putenv('TINA4_SECRET=' . self::SECRET);
        $_ENV['TINA4_SECRET'] = self::SECRET;
        Router::clear();
        ResponseCache::clearCache();
    }

    protected function tearDown(): void
    {
        Router::clear();
        ResponseCache::clearCache();
        if ($this->priorSecret === false) {
            putenv('TINA4_SECRET');
            unset($_ENV['TINA4_SECRET']);
        } else {
            putenv('TINA4_SECRET=' . $this->priorSecret);
            $_ENV['TINA4_SECRET'] = $this->priorSecret;
        }
    }

    /** A secured, cached route whose body names the caller. */
    private function route(string $name, array $headers): string
    {
        $path = "/rcf/{$name}";
        Router::get($path, function ($req, $res) use ($headers) {
            foreach ($headers as $key => $value) {
                $res->header($key, $value);
            }
            return $res->json(['page_for' => $req->user['sub'] ?? null]);
        })->secure()->middleware([ResponseCache::class]);
        return $path;
    }

    private function as(string $user): array
    {
        return ['Authorization' => 'Bearer ' . Auth::getToken(['sub' => $user], self::SECRET, 600)];
    }

    public static function staleOnArrival(): array
    {
        return [
            'max-age=0 with must-revalidate' => ['max-age-zero-must-revalidate', ['Cache-Control' => 'max-age=0, must-revalidate']],
            'public with max-age=0' => ['public-max-age-zero', ['Cache-Control' => 'public, max-age=0']],
            's-maxage=0' => ['s-maxage-zero', ['Cache-Control' => 's-maxage=0']],
            'public with Expires: 0' => ['public-expires-zero', ['Cache-Control' => 'public', 'Expires' => '0']],
        ];
    }

    #[DataProvider('staleOnArrival')]
    public function testResponseCacheDoesNotStoreAResponseThatIsStaleOnArrival(string $name, array $headers): void
    {
        $path = $this->route($name, $headers);
        $client = new TestClient();
        $this->assertSame(['page_for' => 'alice'], json_decode($client->get($path, $this->as('alice'))->body, true));
        $second = $client->get($path, $this->as('bob'));
        $this->assertSame(200, $second->status);
        $this->assertSame(['page_for' => 'bob'], json_decode($second->body, true));
    }

    public function testResponseCacheKeepsAnEntryNoLongerThanItsOwnLifetime(): void
    {
        $path = $this->route('s-maxage-one', ['Cache-Control' => 'public, s-maxage=1']);
        $client = new TestClient();
        $alice = $this->as('alice');
        $this->assertSame('MISS', $this->xCache($client->get($path, $alice)));
        // Still fresh: the opt-in stands, the stored page is served (to the same
        // credential only, ADR-0020 rule 1 as amended 2026-12-05).
        $this->assertSame('HIT', $this->xCache($client->get($path, $alice)));
        usleep(2_100_000);
        // Past its own lifetime (the configured TTL is 60): never served stale.
        $this->assertSame('MISS', $this->xCache($client->get($path, $alice)));
    }

    public function testResponseCacheStillServesAFreshPublicResponse(): void
    {
        $path = $this->route('public-fresh', ['Cache-Control' => 'public, max-age=60']);
        $client = new TestClient();
        $alice = $this->as('alice');
        $this->assertSame(['page_for' => 'alice'], json_decode($client->get($path, $alice)->body, true));
        $second = $client->get($path, $alice);
        $this->assertSame(['page_for' => 'alice'], json_decode($second->body, true));
        $this->assertSame('HIT', $this->xCache($second));
    }

    private function xCache(object $result): ?string
    {
        return $result->headers['X-Cache'] ?? $result->headers['x-cache'] ?? null;
    }
}
