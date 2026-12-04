<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\App;
use Tina4\Auth;
use Tina4\Log;
use Tina4\Middleware;
use Tina4\Middleware\RateLimiter;
use Tina4\Middleware\RateLimiterMiddleware;
use Tina4\Middleware\RateLimitStore;
use Tina4\Request;
use Tina4\Response;
use Tina4\Router;
use Tina4\TestClient;

/**
 * The rate limiter's default, its off switch, its settings, its place before the auth gate, its
 * size, and its counts under a web server.
 *
 * The rules, the same in tina4-python, tina4-ruby and tina4-nodejs:
 *  - The limiter is on by default after boot: 100 requests per 60 seconds per
 *    client address. TINA4_RATE_LIMIT and TINA4_RATE_WINDOW only change the numbers.
 *  - TINA4_RATE_LIMIT=off (or false, or 0) switches it off, logged once as
 *    "rate limiting disabled".
 *  - Any other limit or window that is not a positive whole number is logged
 *    once and replaced by the default. It never refuses every request and
 *    never switches limiting off.
 *  - A limiter attached to one route counts the requests the auth gate refuses.
 *  - The table of client addresses is bounded and drops addresses whose window passed.
 *  - Under a web server (php -S, php-fpm, Apache) the counts outlive the request.
 *
 * Real dispatch (TestClient, App::start, a real `php -S`), no doubles.
 */
class RateLimiterSettingsTest extends TestCase
{
    private const SECRET = 'rate-limiter-settings-secret-0123456789abcdef';
    private const ENV_KEYS = ['TINA4_RATE_LIMIT', 'TINA4_RATE_WINDOW', 'TINA4_SECRET', 'TINA4_LOG_OUTPUT', 'TINA4_LOG_DIR', 'TINA4_DEBUG'];

    /** @var array<string, string|false> */
    private array $savedEnv = [];
    private string $tempDir;
    private string $cwd;

    protected function setUp(): void
    {
        foreach (self::ENV_KEYS as $key) {
            $this->savedEnv[$key] = getenv($key);
        }
        $this->cwd = getcwd();
        $this->tempDir = sys_get_temp_dir() . '/tina4_ratelimit_' . uniqid();
        mkdir($this->tempDir, 0755, true);
        chdir($this->tempDir);
        $this->setEnv('TINA4_RATE_LIMIT', null);
        $this->setEnv('TINA4_RATE_WINDOW', null);
        $this->setEnv('TINA4_SECRET', self::SECRET);
        Router::clear();
        Middleware::reset();
        RateLimiter::resetStatic();
        RateLimiterMiddleware::reset();
        Log::reset();
        $this->setEnv('TINA4_LOG_OUTPUT', 'file');
        $this->setEnv('TINA4_LOG_DIR', $this->tempDir);
        Log::configure(level: 'warning');
    }

    protected function tearDown(): void
    {
        Router::clear();
        Middleware::reset();
        RateLimiter::resetStatic();
        RateLimiterMiddleware::reset();
        Log::reset();
        chdir($this->cwd);
        foreach ($this->savedEnv as $key => $value) {
            $this->setEnv($key, $value === false ? null : $value);
        }
        $this->removeDir($this->tempDir);
    }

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

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($dir);
    }

    /** @return array<int, int> status => count */
    private function statuses(int $count, string $path, array $headers = []): array
    {
        $client = new TestClient();
        $seen = [];
        for ($i = 0; $i < $count; $i++) {
            $status = $client->post($path, ['password' => (string)$i], null, $headers)->status;
            $seen[$status] = ($seen[$status] ?? 0) + 1;
        }
        ksort($seen);
        return $seen;
    }

    private function loginRoute(): void
    {
        Router::post('/rl170/login', fn(Request $request, Response $response) => $response->json(['error' => 'wrong password'], 401))->noAuth();
    }

    private function logCount(string $needle): int
    {
        $path = $this->tempDir . '/tina4.log';
        return is_file($path) ? substr_count(file_get_contents($path), $needle) : 0;
    }

    private function bootApp(): App
    {
        $app = new App(basePath: $this->tempDir);
        $app->start();
        return $app;
    }

    // ── on by default, off only when asked ───────────────────────────────

    public function testWithNoSettingTheDefaultLimitAppliesAfterBoot(): void
    {
        $app = $this->bootApp();
        try {
            $this->loginRoute();
            $this->assertSame([401 => 100, 429 => 5], $this->statuses(105, '/rl170/login'));
        } finally {
            AppTestSupport::releaseHandlers($app);
        }
    }

    public function testTheLimitSettingChangesTheNumberAfterBoot(): void
    {
        $this->setEnv('TINA4_RATE_LIMIT', '5');
        $app = $this->bootApp();
        try {
            $this->loginRoute();
            $this->assertSame([401 => 5, 429 => 3], $this->statuses(8, '/rl170/login'));
        } finally {
            AppTestSupport::releaseHandlers($app);
        }
    }

    /** @return array<string, array{string}> */
    public static function offValues(): array
    {
        return ['off' => ['off'], 'false' => ['false'], 'zero' => ['0'], 'upper' => ['OFF']];
    }

    #[DataProvider('offValues')]
    public function testTheOffSwitchTurnsLimitingOffAndSaysSoOnce(string $value): void
    {
        $this->setEnv('TINA4_RATE_LIMIT', $value);
        $app = $this->bootApp();
        try {
            $this->loginRoute();
            Router::use(RateLimiterMiddleware::class);
            $this->assertArrayNotHasKey(429, $this->statuses(150, '/rl170/login'));
            $this->assertSame(1, $this->logCount('rate limiting disabled'));
        } finally {
            AppTestSupport::releaseHandlers($app);
        }
    }

    // ── values that cannot work fall back to the default, logged once ─────

    /** @return array<string, array{string}> */
    public static function badLimits(): array
    {
        return ['negative' => ['-1'], 'text' => ['abc'], 'decimal' => ['2.5'], 'empty' => ['']];
    }

    #[DataProvider('badLimits')]
    public function testALimitThatIsNotAPositiveNumberUsesTheDefault(string $value): void
    {
        $this->setEnv('TINA4_RATE_LIMIT', $value);
        Router::use(RateLimiterMiddleware::class);
        $this->loginRoute();

        $first = (new TestClient())->post('/rl170/login', []);
        $this->assertSame(401, $first->status, "TINA4_RATE_LIMIT='{$value}' refused the first request");
        $this->assertSame('100', $first->header('x-ratelimit-limit'));
        $this->assertSame([401 => 99, 429 => 1], $this->statuses(100, '/rl170/login'));
        $this->assertSame($value === '' ? 0 : 1, $this->logCount('TINA4_RATE_LIMIT'), "TINA4_RATE_LIMIT='{$value}' must be logged exactly once");
    }

    /** @return array<string, array{string}> */
    public static function badWindows(): array
    {
        return ['zero' => ['0'], 'negative' => ['-1'], 'text' => ['abc']];
    }

    #[DataProvider('badWindows')]
    public function testAWindowThatIsNotAPositiveNumberUsesTheDefault(string $value): void
    {
        $this->setEnv('TINA4_RATE_LIMIT', '3');
        $this->setEnv('TINA4_RATE_WINDOW', $value);
        Router::use(RateLimiterMiddleware::class);
        $this->loginRoute();

        $this->assertSame([401 => 3, 429 => 2], $this->statuses(5, '/rl170/login'), "TINA4_RATE_WINDOW='{$value}' switched limiting off");
        $this->assertSame(1, $this->logCount('TINA4_RATE_WINDOW'));
    }

    public function testTheGlobalLimiterClassAppliesTheSameRule(): void
    {
        $this->setEnv('TINA4_RATE_LIMIT', 'abc');
        $this->setEnv('TINA4_RATE_WINDOW', '0');
        Router::use(RateLimiter::class);
        $this->loginRoute();
        $this->assertSame([401 => 100, 429 => 1], $this->statuses(101, '/rl170/login'));

        $limiter = new RateLimiter();
        $this->assertSame([100, 60], [$limiter->getLimit(), $limiter->getWindow()]);
    }

    // ── a route limiter counts the requests the auth gate refuses ──────────

    /** @return array<string, array{class-string}> */
    public static function routeLimiters(): array
    {
        return ['RateLimiterMiddleware' => [RateLimiterMiddleware::class], 'RateLimiter' => [RateLimiter::class]];
    }

    #[DataProvider('routeLimiters')]
    public function testARouteLimiterCountsRequestsThatFailAuth(string $limiter): void
    {
        $this->setEnv('TINA4_RATE_LIMIT', '5');
        Router::post('/rl170/orders', fn(Request $request, Response $response) => $response->json(['ok' => true]))
            ->middleware([$limiter]);

        $this->assertSame([401 => 5, 429 => 3], $this->statuses(8, '/rl170/orders', ['Authorization' => 'Bearer wrong-token']));
    }

    #[DataProvider('routeLimiters')]
    public function testARouteLimiterCountsOncePerRequestThatPassesAuth(string $limiter): void
    {
        $this->setEnv('TINA4_RATE_LIMIT', '5');
        Router::post('/rl170/orders', fn(Request $request, Response $response) => $response->json(['ok' => true]))
            ->middleware([$limiter]);

        $token = Auth::getToken(['user_id' => 1]);
        $this->assertSame([200 => 5, 429 => 3], $this->statuses(8, '/rl170/orders', ['Authorization' => "Bearer {$token}"]));
    }

    // ── the table of addresses is bounded ──────────────────────────────────

    /** How many addresses a limiter class is holding. */
    private function tracked(string $class): int
    {
        if (method_exists($class, 'trackedAddresses')) {
            return $class::trackedAddresses();
        }
        $property = new ReflectionProperty($class, $class === RateLimiter::class ? 'staticRequests' : 'store');
        return count($property->getValue());
    }

    private function hit(string $class, string $address): void
    {
        $class::beforeRateLimit(new Request(method: 'GET', path: '/', remoteIp: $address), new Response(testing: true));
    }

    #[DataProvider('routeLimiters')]
    public function testAddressesWhoseWindowHasPassedAreDropped(string $class): void
    {
        $this->setEnv('TINA4_RATE_LIMIT', '5');
        $this->setEnv('TINA4_RATE_WINDOW', '1');
        for ($i = 0; $i < 500; $i++) {
            $this->hit($class, '2001:db8::' . dechex($i));
        }
        usleep(1_300_000);
        $this->hit($class, '203.0.113.9');
        $this->assertSame(1, $this->tracked($class));
    }

    #[DataProvider('routeLimiters')]
    public function testTheTableOfAddressesHasAnUpperBound(string $class): void
    {
        $this->setEnv('TINA4_RATE_LIMIT', '5');
        $cap = RateLimitStore::MAX_TRACKED;
        for ($i = 0; $i < $cap + 50; $i++) {
            $this->hit($class, '2001:db8::' . dechex($i >> 16) . ':' . dechex($i & 0xffff));
        }
        $this->assertLessThanOrEqual($cap, $this->tracked($class));
    }

    public function testAnInstanceTableHasTheSameBound(): void
    {
        $limiter = new RateLimiter(limit: 5, window: 1);
        for ($i = 0; $i < 500; $i++) {
            $limiter->check('2001:db8::' . dechex($i));
        }
        usleep(1_300_000);
        $limiter->check('203.0.113.9');
        $property = new ReflectionProperty(RateLimiter::class, 'requests');
        $this->assertCount(1, $property->getValue($limiter));
    }

    // ── under a web server the counts outlive the request ───────────────────

    /** @return array<string, array{string}> */
    public static function sharedStores(): array
    {
        // '' = no shared cache configured: one locked file per address under
        // data/ratelimit/. 'database' = the existing cache backend (SQLite here).
        return ['file store' => [''], 'database cache' => ['database']];
    }

    #[DataProvider('sharedStores')]
    public function testCountsSurviveBetweenWebServerRequests(string $cacheBackend): void
    {
        $autoload = str_replace('\\', '/', dirname(__DIR__) . '/vendor/autoload.php');
        $cacheEnv = $cacheBackend === ''
            ? ''
            : "putenv('TINA4_CACHE_BACKEND={$cacheBackend}'); putenv('TINA4_CACHE_URL=sqlite:///ratecache.db');";
        $front = <<<PHP
<?php
require '{$autoload}';
putenv('TINA4_SECRET=' . str_repeat('k', 48));
putenv('TINA4_RATE_LIMIT=5');
{$cacheEnv}
use Tina4\Router;
use Tina4\Request;
use Tina4\Response;
\$path = parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (\$path === '/boot') {
    // A real boot, as an app's index.php does: no Router::use, only the default.
    putenv('TINA4_DEBUG=false');
    (new \Tina4\App(__DIR__))->start();
    Router::get('/boot', fn(\$request, \$response) => \$response->json(['ok' => true]));
} else {
    Router::get('/route', fn(\$request, \$response) => \$response->json(['ok' => true]))
        ->middleware([\Tina4\Middleware\RateLimiterMiddleware::class]);
}
\$response = Router::dispatch(Request::fromGlobals(), new Response());
http_response_code(\$response->getStatusCode());
echo \$response->getBody();
PHP;
        file_put_contents($this->tempDir . '/front.php', $front);

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $null = ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'a'];
        $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", 'front.php'], [1 => $null, 2 => $null], $pipes, $this->tempDir);
        try {
            for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2); $i++) {
                usleep(100_000);
            }
            // /boot is the global limiter App::start() attaches; /route is a per-route one.
            foreach (['/boot', '/route'] as $path) {
                $seen = [];
                for ($i = 0; $i < 8; $i++) {
                    @file_get_contents("http://127.0.0.1:{$port}{$path}", false, stream_context_create(['http' => ['ignore_errors' => true]]));
                    $status = (int)substr($http_response_header[0] ?? '', 9, 3);
                    $seen[$status] = ($seen[$status] ?? 0) + 1;
                }
                ksort($seen);
                $this->assertSame([200 => 5, 429 => 3], $seen, "php -S {$path}: the counts started empty on every request");
            }
            // The counts went where they should: files without a shared cache, none with one.
            $files = glob($this->tempDir . '/data/ratelimit/*.json') ?: [];
            $this->assertSame($cacheBackend === '', count($files) > 0, 'counts stored in the wrong place');
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }
}
