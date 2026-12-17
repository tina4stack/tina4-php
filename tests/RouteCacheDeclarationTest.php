<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


declare(strict_types=1);

/**
 * A route declared cached is response-cached - the runner for
 * cache_contract.json `a-route-declared-cached-is-response-cached`.
 *
 * tests/fixtures/cache_contract.json is a byte-identical copy of
 * tina4-documentation/plan/v3/fixtures/cache_contract.json; the Python, Ruby and
 * Node suites read the same file and carry the same case names.
 *
 * `->cache()` used to set a flag no dispatch path read, so the documented
 * per-route cache did nothing: the handler ran on every request. Every case
 * runs against a REAL Tina4 socket server over real HTTP, and each handler
 * counts its own calls in a file, so a HIT is proven by the handler NOT running.
 */

use PHPUnit\Framework\TestCase;

final class RouteCacheDeclarationTest extends TestCase
{
    /** @var array<string, int> */
    private static array $values = [];

    private static ?TestServer $server = null;

    private static string $projectDir = '';

    public static function setUpBeforeClass(): void
    {
        $fixture = json_decode((string)file_get_contents(__DIR__ . '/fixtures/cache_contract.json'), true, 512, JSON_THROW_ON_ERROR);
        self::$values = $fixture['route_cache_declaration'];
        $ttl = (int)self::$values['declared_ttl'];
        $maxAge = (int)self::$values['response_max_age'];

        self::$projectDir = sys_get_temp_dir() . '/tina4-route-cache-' . bin2hex(random_bytes(6));
        mkdir(self::$projectDir . '/src/routes', 0777, true);
        mkdir(self::$projectDir . '/src/templates', 0777, true);
        mkdir(self::$projectDir . '/calls', 0777, true);
        file_put_contents(self::$projectDir . '/src/templates/form.twig', '{{ form_token_value() }}');
        $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
        file_put_contents(
            self::$projectDir . '/index.php',
            "<?php\nrequire {$autoload};\n"
            . "(new \\Tina4\\App(basePath: __DIR__))->run('127.0.0.1', (int) \$argv[1]);\n"
        );
        $routes = <<<'PHP'
<?php
use Tina4\Router;

function route_cache_count(string $name): int
{
    $file = dirname(__DIR__, 2) . '/calls/' . $name;
    $handle = fopen($file, 'c+');
    flock($handle, LOCK_EX);
    $calls = (int)stream_get_contents($handle) + 1;
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, (string)$calls);
    flock($handle, LOCK_UN);
    fclose($handle);
    return $calls;
}

Router::get('/route-cache/chained', fn ($request, $response) => $response->json(['calls' => route_cache_count('chained')]))
    ->cache(__TTL__);
Router::get('/route-cache/chained-default', fn ($request, $response) => $response->json(['calls' => route_cache_count('chained-default')]))
    ->cache();
Router::get('/route-cache/no-store', function ($request, $response) {
    $response->header('Cache-Control', 'no-store');
    return $response->json(['calls' => route_cache_count('no-store')]);
})->cache(__TTL__);
Router::get('/route-cache/max-age', function ($request, $response) {
    $response->header('Cache-Control', 'max-age=__MAX_AGE__');
    return $response->json(['calls' => route_cache_count('max-age')]);
})->cache(__TTL__);
Router::get('/route-cache/form', fn ($request, $response) => $response->render('form.twig', []))
    ->cache(__TTL__);
Router::get('/route-cache/plain', fn ($request, $response) => $response->json(['calls' => route_cache_count('plain')]));
Router::get('/route-cache/cache-then-listed', fn ($request, $response) => $response->json(['calls' => route_cache_count('cache-then-listed')]))
    ->cache()->middleware(['ResponseCache:3']);
Router::get('/route-cache/listed-then-cache', fn ($request, $response) => $response->json(['calls' => route_cache_count('listed-then-cache')]))
    ->middleware(['ResponseCache:3'])->cache();
Router::get('/route-cache/ttl-clock', fn ($request, $response) => $response->json(['calls' => route_cache_count('ttl-clock')]))
    ->cache(__TTL__);
Router::get('/route-cache/miss-lifetime', function ($request, $response) {
    $response->header('Cache-Control', 'max-age=__MAX_AGE__');
    return $response->json(['calls' => route_cache_count('miss-lifetime')]);
})->cache(__TTL__);
Router::get('/route-cache/middleware-counts', function ($request, $response) {
    $counts = [];
    foreach (Router::getRoutes() as $route) {
        if ($route['method'] === 'GET' && (str_ends_with($route['pattern'], '-then-cache') || str_ends_with($route['pattern'], '-then-listed'))) {
            $counts[$route['pattern']] = $route['middleware'];
        }
    }
    return $response->json($counts);
});
Router::get('/route-cache/uncached', fn ($request, $response) => $response->json(['calls' => route_cache_count('uncached')]))
    ->cache(__TTL__)->noCache();
PHP;
        file_put_contents(
            self::$projectDir . '/src/routes/route_cache_declaration.php',
            str_replace(['__TTL__', '__MAX_AGE__'], [(string)$ttl, (string)$maxAge], $routes)
        );

        $env = [
            ...\ChildEnv::platform(), 'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'TMPDIR' => sys_get_temp_dir(),
            'TINA4_DEBUG' => 'false',
            'TINA4_SECRET' => 'route-cache-declaration-secret-0123456789',
            'TINA4_OVERRIDE_CLIENT' => 'true',
            'TINA4_SUPPRESS' => 'true',
            'TINA4_NO_BROWSER' => 'true',
            'TINA4_AUTO_MIGRATE' => 'false',
            'TINA4_RATE_LIMIT' => '100000',
            'TINA4_SESSION_BACKEND' => 'file',
            'TINA4_SESSION_PATH' => self::$projectDir . '/sessions',
            // The file backend: under tina4 serve on Linux each request may be
            // served by a forked child, so an in-memory cache would never HIT.
            'TINA4_CACHE_BACKEND' => 'file',
            'TINA4_CACHE_DIR' => self::$projectDir . '/cache',
        ];
        self::$server = TestServer::startScript(self::$projectDir . '/index.php', [], $env, self::$projectDir);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
        if (self::$projectDir !== '' && is_dir(self::$projectDir)) {
            exec('rm -rf ' . escapeshellarg(self::$projectDir));
        }
    }

    /** @return array{0: int, 1: array<string, string>, 2: string} */
    private function get(string $path): array
    {
        $context = stream_context_create(['http' => [
            'method' => 'GET', 'header' => 'Connection: close',
            'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 15,
        ]]);
        $body = (string)@file_get_contents(self::$server->base() . $path, false, $context);
        $status = 0;
        $headers = [];
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int)$m[1];
            } elseif (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($name))] = trim($value);
            }
        }
        return [$status, $headers, $body];
    }

    private static function calls(string $body): int
    {
        return (int)(json_decode($body, true)['calls'] ?? -1);
    }

    public function testARouteDeclaredCachedIsServedFromTheResponseCache(): void
    {
        [, $firstHeaders, $first] = $this->get('/route-cache/chained');
        [, $secondHeaders, $second] = $this->get('/route-cache/chained');
        $this->assertSame('MISS', $firstHeaders['x-cache'] ?? null);
        $this->assertSame('HIT', $secondHeaders['x-cache'] ?? null);
        $this->assertSame(1, self::calls($first));
        $this->assertSame(1, self::calls($second), 'the handler ran again');
    }

    public function testARouteDeclaredCachedKeepsItsOwnTtl(): void
    {
        $this->get('/route-cache/chained');
        [, $headers] = $this->get('/route-cache/chained');
        $this->assertSame('HIT', $headers['x-cache'] ?? null);
        $ttl = (int)($headers['x-cache-ttl'] ?? 0);
        $this->assertGreaterThan(self::$values['response_max_age'], $ttl);
        $this->assertLessThanOrEqual(self::$values['declared_ttl'], $ttl);
    }

    public function testARouteDeclaredCachedWithoutATtlUsesTheDefaultTtl(): void
    {
        [, $firstHeaders] = $this->get('/route-cache/chained-default');
        [, $headers, $body] = $this->get('/route-cache/chained-default');
        $this->assertSame((string)self::$values['default_ttl'], $firstHeaders['x-cache-ttl'] ?? null);
        $this->assertSame('HIT', $headers['x-cache'] ?? null);
        $ttl = (int)($headers['x-cache-ttl'] ?? 0);
        $this->assertGreaterThan(self::$values['declared_ttl'], $ttl);
        $this->assertLessThanOrEqual(self::$values['default_ttl'], $ttl);
        $this->assertSame(1, self::calls($body));
    }

    public function testARouteDeclaredCachedNeverStoresANoStoreResponse(): void
    {
        [, , $first] = $this->get('/route-cache/no-store');
        [, $headers, $second] = $this->get('/route-cache/no-store');
        $this->assertNotSame('HIT', $headers['x-cache'] ?? null);
        $this->assertSame(self::calls($first) + 1, self::calls($second));
    }

    public function testARouteDeclaredCachedKeepsAResponseNoLongerThanItsOwnMaxAge(): void
    {
        // X-Cache-TTL reports the entry's own lifetime, and the cap is also
        // observed by the entry expiring: after the response's max-age the
        // handler runs again, long before the route's TTL.
        [, $firstHeaders] = $this->get('/route-cache/max-age');
        [, $headers, $body] = $this->get('/route-cache/max-age');
        $this->assertSame('MISS', $firstHeaders['x-cache'] ?? null);
        $this->assertLessThanOrEqual(self::$values['response_max_age'], (int)($firstHeaders['x-cache-ttl'] ?? 999));
        $this->assertSame('HIT', $headers['x-cache'] ?? null);
        $this->assertLessThanOrEqual(self::$values['response_max_age'], (int)($headers['x-cache-ttl'] ?? 999));
        $this->assertSame(1, self::calls($body));
        sleep((int)self::$values['response_max_age'] + 1);
        [, $laterHeaders, $later] = $this->get('/route-cache/max-age');
        $this->assertNotSame('HIT', $laterHeaders['x-cache'] ?? null, 'the entry outlived the response max-age');
        $this->assertSame(2, self::calls($later));
    }

    public function testARouteDeclaredCachedNeverStoresAPageWithACookieBoundFormToken(): void
    {
        [, $firstHeaders, $first] = $this->get('/route-cache/form');
        [, $secondHeaders, $second] = $this->get('/route-cache/form');
        $this->assertMatchesRegularExpression('/^[\w-]+\.[\w-]+\.[\w-]+$/', trim($first));
        $this->assertSame('no-store', $firstHeaders['cache-control'] ?? null);
        $this->assertNotSame('HIT', $secondHeaders['x-cache'] ?? null);
        $this->assertNotSame(trim($first), trim($second), 'the next visitor must get its own token');
    }

    public function testARouteThatAlsoListsTheResponseCacheRunsItOnce(): void
    {
        // In either order there is one ResponseCache, the listed one (3s): the
        // second request is a HIT with its TTL, and once it expires the handler
        // runs again. A second, default-TTL (60s) cache would still answer HIT.
        $paths = ['/route-cache/cache-then-listed', '/route-cache/listed-then-cache'];
        // The route table the server dispatches from holds one middleware each.
        [, , $counts] = $this->get('/route-cache/middleware-counts');
        $this->assertSame(array_fill_keys($paths, 1), json_decode($counts, true));
        foreach ($paths as $path) {
            $this->get($path);
            [, $headers, $body] = $this->get($path);
            $this->assertSame('HIT', $headers['x-cache'] ?? null, $path);
            $this->assertSame('3', $headers['x-cache-ttl'] ?? null, $path);
            $this->assertSame(1, self::calls($body), $path);
        }
        sleep(4);
        foreach ($paths as $path) {
            [, $headers, $body] = $this->get($path);
            $this->assertNotSame('HIT', $headers['x-cache'] ?? null, "{$path}: a second cache outlived the listed one");
            $this->assertSame(2, self::calls($body), $path);
        }
    }

    public function testAMissReportsTheLifetimeTheEntryWasStoredWith(): void
    {
        [, $headers] = $this->get('/route-cache/miss-lifetime');
        $this->assertSame('MISS', $headers['x-cache'] ?? null);
        $this->assertSame((string)self::$values['response_max_age'], $headers['x-cache-ttl'] ?? null);
    }

    public function testAHitReportsTheSecondsTheEntryHasLeft(): void
    {
        [, $miss] = $this->get('/route-cache/ttl-clock');
        $this->assertSame('MISS', $miss['x-cache'] ?? null);
        $this->assertSame((string)self::$values['declared_ttl'], $miss['x-cache-ttl'] ?? null);
        sleep((int)self::$values['hit_wait_seconds']);
        [, $hit, $body] = $this->get('/route-cache/ttl-clock');
        $this->assertSame('HIT', $hit['x-cache'] ?? null);
        $left = (int)($hit['x-cache-ttl'] ?? -99);
        $expected = (int)self::$values['declared_ttl'] - (int)self::$values['hit_wait_seconds'];
        $this->assertGreaterThanOrEqual($expected - 1, $left);
        $this->assertLessThanOrEqual($expected, $left);
        $this->assertSame(1, self::calls($body));
    }

    public function testAResponseTheCacheDoesNotStoreCarriesNoXCacheHeader(): void
    {
        for ($i = 0; $i < 2; $i++) {
            [, $headers] = $this->get('/route-cache/no-store');
            $this->assertArrayNotHasKey('x-cache', $headers);
            $this->assertArrayNotHasKey('x-cache-ttl', $headers);
        }
    }

    public function testNoCacheTakesTheRouteOffTheResponseCache(): void
    {
        [, , $first] = $this->get('/route-cache/uncached');
        [, $headers, $second] = $this->get('/route-cache/uncached');
        $this->assertArrayNotHasKey('x-cache', $headers);
        $this->assertSame(self::calls($first) + 1, self::calls($second));
    }

    public function testARouteNotDeclaredCachedIsNotCached(): void
    {
        [, , $first] = $this->get('/route-cache/plain');
        [, $headers, $second] = $this->get('/route-cache/plain');
        $this->assertArrayNotHasKey('x-cache', $headers);
        $this->assertSame(self::calls($first) + 1, self::calls($second));
    }
}
