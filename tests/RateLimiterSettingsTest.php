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
use Tina4\Middleware\RateLimit;
use Tina4\Middleware\RateLimitConfigError;
use Tina4\Middleware\RateLimiter;
use Tina4\Middleware\RateLimiterMiddleware;
use Tina4\Request;
use Tina4\Response;
use Tina4\Router;
use Tina4\TestClient;

/**
 * The rate limiter's switch, its settings, what it counts, and where its
 * counts live.
 *
 * The rules, the same in tina4-python, tina4-ruby and tina4-nodejs (ADR-0049,
 * rate_limit_contract.json; RateLimitContractTest replays the shared vectors):
 *  - Setting TINA4_RATE_LIMIT alone switches the limiter on at boot; unset
 *    means off. `false`, `0`, `no` or `off` switches every limiter that reads it
 *    off, logged once (ADR-0101's off list).
 *  - A value that cannot work stops startup with a message naming the setting;
 *    under a web server every request answers 500. The policy is read once, at
 *    startup.
 *  - Health and readiness probes are never counted; every other request is,
 *    before route matching (a 404 counts) and before the auth gate (a failed
 *    sign-in counts). A limiter attached to a route shares the global buckets,
 *    runs after the gate and never counts a request twice.
 *  - Buckets that have refilled are swept once a window, and a flood of other
 *    addresses never resets a client's count.
 *  - One process counts in memory. Where more than one process serves (a web
 *    server SAPI, the built-in server's worker pool) memory:// refuses to start
 *    and a shared Redis/Valkey holds the quota; the built-in server's
 *    per-request fork counts in its parent.
 *
 * Real dispatch (TestClient, App::start, a real `php -S`, the real built-in
 * server), no doubles.
 */
class RateLimiterSettingsTest extends TestCase
{
    private const SECRET = 'rate-limiter-settings-secret-0123456789abcdef';
    private const ENV_KEYS = ['TINA4_RATE_LIMIT', 'TINA4_RATE_WINDOW', 'TINA4_RATE_LIMIT_URL', 'TINA4_SECRET', 'TINA4_LOG_OUTPUT', 'TINA4_LOG_DIR', 'TINA4_DEBUG'];

    /** @var array<string, string|false> */
    private array $savedEnv = [];
    private string $tempDir;
    private string $cwd;
    /** @var resource|null */
    private $server = null;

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
        $this->setEnv('TINA4_RATE_LIMIT_URL', null);
        $this->setEnv('TINA4_SECRET', self::SECRET);
        Router::clear();
        Middleware::reset();
        RateLimiter::resetStatic();
        Log::reset();
        $this->setEnv('TINA4_LOG_OUTPUT', 'file');
        $this->setEnv('TINA4_LOG_DIR', $this->tempDir);
        Log::configure(level: 'warning');
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        foreach ($this->redisUrls as $url) {
            $store = new \Tina4\Middleware\RedisRateLimitStore(\Tina4\Middleware\RateLimitPolicy::parseUrl($url));
            $store->reset('ip:127.0.0.1');
            $store->close();
        }
        Router::clear();
        Middleware::reset();
        RateLimiter::resetStatic();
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
    private function statuses(int $count, string $path, array $headers = [], string $method = 'POST'): array
    {
        $client = new TestClient();
        $seen = [];
        for ($i = 0; $i < $count; $i++) {
            $status = $method === 'POST'
                ? $client->post($path, ['password' => (string)$i], null, $headers)->status
                : $client->get($path, $headers)->status;
            $seen[$status] = ($seen[$status] ?? 0) + 1;
        }
        ksort($seen);
        return $seen;
    }

    private function routes(): void
    {
        Router::post('/rl170/login', fn(Request $request, Response $response) => $response->json(['error' => 'wrong password'], 401))->noAuth();
        Router::post('/rl170/orders', fn(Request $request, Response $response) => $response->json(['ok' => true]));
        Router::get('/rl170/page', fn(Request $request, Response $response) => $response->json(['ok' => true]));
    }

    private function logCount(string $needle): int
    {
        $path = $this->tempDir . '/tina4.log';
        return is_file($path) ? substr_count(file_get_contents($path), $needle) : 0;
    }

    /** Boot as an index.php does, then run $test; the App's handlers are released after. */
    private function booted(callable $test): void
    {
        $app = new App(basePath: $this->tempDir);
        try {
            $app->start();
            $this->routes();
            $test();
        } finally {
            AppTestSupport::releaseHandlers($app);
        }
    }

    // ── the switch ──────────────────────────────────────────────────────

    public function testWithNoSettingThereIsNoLimitingAfterBoot(): void
    {
        $this->booted(fn() => $this->assertArrayNotHasKey(429, $this->statuses(150, '/rl170/login')));
    }

    public function testTheLimitSettingAloneSwitchesLimitingOnAtBoot(): void
    {
        $this->setEnv('TINA4_RATE_LIMIT', '5');
        $this->booted(fn() => $this->assertSame([401 => 5, 429 => 3], $this->statuses(8, '/rl170/login')));
    }

    /** @return array<string, array{string}> */
    public static function offValues(): array
    {
        return ['false' => ['false'], 'zero' => ['0'], 'no' => ['no'], 'off' => ['off'], 'upper' => ['OFF']];
    }

    #[DataProvider('offValues')]
    public function testTheOffSwitchTurnsLimitingOffAndSaysSoOnce(string $value): void
    {
        $this->setEnv('TINA4_RATE_LIMIT', $value);
        $this->booted(function (): void {
            Router::use(RateLimiterMiddleware::class);
            RateLimiter::attachFromEnv();
            $this->assertArrayNotHasKey(429, $this->statuses(150, '/rl170/login'));
            $this->assertSame(1, $this->logCount('rate limiting disabled'));
        });
    }

    // ── values that cannot work stop startup ───────────────────────────────

    /** @return array<string, array{string, string}> */
    public static function badValues(): array
    {
        return [
            'limit negative' => ['TINA4_RATE_LIMIT', '-1'],
            'limit text' => ['TINA4_RATE_LIMIT', 'abc'],
            'limit decimal' => ['TINA4_RATE_LIMIT', '2.5'],
            'limit trailing text' => ['TINA4_RATE_LIMIT', '5x'],
            'window zero' => ['TINA4_RATE_WINDOW', '0'],
            'window negative' => ['TINA4_RATE_WINDOW', '-1'],
            'window text' => ['TINA4_RATE_WINDOW', 'abc'],
        ];
    }

    #[DataProvider('badValues')]
    public function testAValueThatIsNotAPositiveNumberStopsStartup(string $setting, string $value): void
    {
        $this->setEnv('TINA4_RATE_LIMIT', '3');
        $this->setEnv($setting, $value);
        $app = new App(basePath: $this->tempDir);
        try {
            $app->start();
            $this->fail("{$setting}='{$value}' did not stop startup");
        } catch (RateLimitConfigError $error) {
            $this->assertStringContainsString("{$setting}='{$value}'", $error->getMessage());
        } finally {
            AppTestSupport::releaseHandlers($app);
        }
    }

    public function testTheLimiterClassRefusesTheSameValues(): void
    {
        $this->setEnv('TINA4_RATE_LIMIT', '-1');
        $this->expectException(RateLimitConfigError::class);
        $this->expectExceptionMessage('TINA4_RATE_LIMIT');
        new RateLimiter();
    }

    public function testThePolicyIsReadOnceAtStartup(): void
    {
        $this->setEnv('TINA4_RATE_LIMIT', '5');
        $this->booted(function (): void {
            $this->setEnv('TINA4_RATE_LIMIT', '1000'); // not re-read per request
            $this->assertSame([401 => 5, 429 => 3], $this->statuses(8, '/rl170/login'));
        });
    }

    // ── what is counted ─────────────────────────────────────────────────

    public function testHealthAndReadinessProbesAreNeverCounted(): void
    {
        $this->setEnv('TINA4_RATE_LIMIT', '2');
        $this->booted(function (): void {
            $client = new TestClient();
            foreach (['/__health', '/health', '/__health/', '/__ready', '/ready'] as $path) {
                for ($i = 0; $i < 4; $i++) {
                    $response = $client->get($path);
                    $this->assertNotSame(429, $response->status, "{$path} was counted");
                    $this->assertNull($response->header('x-ratelimit-limit'), "{$path} carried rate-limit headers");
                }
            }
            $this->assertSame([200 => 2, 429 => 1], $this->statuses(3, '/rl170/page', [], 'GET'));
        });
    }

    public function testARequestWithNoRouteIsCounted(): void
    {
        $this->setEnv('TINA4_RATE_LIMIT', '3');
        $this->booted(fn() => $this->assertSame([404 => 3, 429 => 2], $this->statuses(5, '/rl170/nowhere', [], 'GET')));
    }

    public function testTheGlobalLimiterCountsFailedSignIns(): void
    {
        $this->setEnv('TINA4_RATE_LIMIT', '5');
        $this->booted(fn() => $this->assertSame(
            [401 => 5, 429 => 3],
            $this->statuses(8, '/rl170/orders', ['Authorization' => 'Bearer wrong-token'])
        ));
    }

    /** @return array<string, array{class-string}> */
    public static function routeLimiters(): array
    {
        return ['RateLimiterMiddleware' => [RateLimiterMiddleware::class], 'RateLimiter' => [RateLimiter::class]];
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

    #[DataProvider('routeLimiters')]
    public function testARouteLimiterDoesNotCountARequestTheAuthGateRefused(string $limiter): void
    {
        // TINA4_RATE_LIMIT unset: the router's own stage is off, and the route's
        // limiter (the global buckets, 240 per window) is the only counter.
        Router::post('/rl170/refused', fn(Request $request, Response $response) => $response->json(['ok' => true]))
            ->middleware([$limiter]);

        // It runs after the auth gate: eight wrong tokens are eight 401s, never a
        // 429, and none of them takes a token.
        $this->assertSame([401 => 8], $this->statuses(8, '/rl170/refused', ['Authorization' => 'Bearer not-a-token']));
        $token = Auth::getToken(['user_id' => 1]);
        $response = (new TestClient())->post('/rl170/refused', ['n' => 1], null, ['Authorization' => "Bearer {$token}"]);
        $this->assertSame(200, $response->status);
        $this->assertSame('240', $response->header('x-ratelimit-limit'));
        $this->assertSame('239', $response->header('x-ratelimit-remaining'));
    }

    public function testALimiterInstanceGivesARouteALimitOfItsOwn(): void
    {
        // TINA4_RATE_LIMIT unset: no global limit, only the route's own three a minute.
        Router::post('/rl170/own', fn(Request $request, Response $response) => $response->json(['ok' => true]))
            ->middleware([new RateLimiter(3, 60)]);
        Router::post('/rl170/other', fn(Request $request, Response $response) => $response->json(['ok' => true]));

        // After the auth gate: refused tokens take nothing.
        $this->assertSame([401 => 4], $this->statuses(4, '/rl170/own', ['Authorization' => 'Bearer not-a-token']));
        $token = ['Authorization' => 'Bearer ' . Auth::getToken(['user_id' => 1])];
        $this->assertSame([200 => 3, 429 => 2], $this->statuses(5, '/rl170/own', $token));
        $refused = (new TestClient())->post('/rl170/own', ['n' => 1], null, $token);
        $this->assertSame(429, $refused->status);
        $this->assertSame('{"error":"Too Many Requests","status":429,"retry_after":' . $refused->header('retry-after') . '}', $refused->body);
        // Its buckets are its own: another route is not limited.
        $this->assertSame([200 => 5], $this->statuses(5, '/rl170/other', $token));
    }

    // ── the table of addresses ─────────────────────────────────────────

    private function hit(string $class, string $address): Response
    {
        [, $response] = $class::beforeRateLimit(new Request(method: 'GET', path: '/', remoteIp: $address), new Response(testing: true));
        return $response;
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
        $this->assertSame(1, $class::trackedAddresses());
    }

    public function testAnInstanceDropsAddressesWhoseWindowHasPassed(): void
    {
        $limiter = new RateLimiter(limit: 5, window: 1);
        for ($i = 0; $i < 500; $i++) {
            $limiter->check('2001:db8::' . dechex($i));
        }
        usleep(1_300_000);
        $limiter->check('203.0.113.9');
        $this->assertSame(1, $limiter->size());
    }

    public function testAFloodOfOtherAddressesNeverResetsACount(): void
    {
        $this->setEnv('TINA4_RATE_LIMIT', '3');
        for ($i = 0; $i < 3; $i++) {
            $this->hit(RateLimiterMiddleware::class, '203.0.113.9');
        }
        for ($i = 0; $i < 12000; $i++) {
            $this->hit(RateLimiterMiddleware::class, '2001:db8::' . dechex($i >> 16) . ':' . dechex($i & 0xffff));
        }
        $this->assertSame(429, $this->hit(RateLimiterMiddleware::class, '203.0.113.9')->getStatusCode());
    }

    // ── under a web server the counts outlive the request ───────────────

    private static function freePort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        return $port;
    }

    /** @return array{0: int, 1: string} status and body */
    private function httpGet(int $port, string $path): array
    {
        $body = @file_get_contents("http://127.0.0.1:{$port}{$path}", false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]));
        return [(int)substr($http_response_header[0] ?? '', 9, 3), (string)$body];
    }

    private function waitForPort(int $port): void
    {
        for ($i = 0; $i < 200 && !@fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2); $i++) {
            usleep(50_000);
        }
    }

    /** Serve front.php with `php -S`; $env is set inside the front controller. */
    private function phpS(array $env): int
    {
        $autoload = str_replace('\\', '/', dirname(__DIR__) . '/vendor/autoload.php');
        $logDir = str_replace('\\', '/', $this->tempDir);
        $settings = '';
        foreach ($env + ['TINA4_LOG_OUTPUT' => 'file', 'TINA4_LOG_DIR' => $logDir] as $name => $value) {
            $settings .= "putenv('{$name}={$value}');\n";
        }
        $front = <<<PHP
<?php
require '{$autoload}';
putenv('TINA4_SECRET=' . str_repeat('k', 48));
putenv('TINA4_NO_BROWSER=true');
{$settings}
use Tina4\Router;
use Tina4\Request;
use Tina4\Response;
\$path = parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (\$path === '/boot') {
    // A real boot, as an app's index.php does: no Router::use, only the default.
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
        $port = self::freePort();
        $null = ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'a'];
        // display_errors on whatever the host's php.ini says: the bare-router case
        // reads the uncaught RateLimitConfigError from the response body (CI's
        // production ini turns it off, a developer's usually leaves it on).
        $this->server = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-S', "127.0.0.1:{$port}", 'front.php'],
            [1 => $null, 2 => $null], $pipes, $this->tempDir);
        $this->waitForPort($port);
        return $port;
    }

    /** @var array<int, string> Redis URLs whose bucket for 127.0.0.1 is deleted after the test. */
    private array $redisUrls = [];

    private function labRedis(): string
    {
        $url = \ServiceEnv::redisUrl();
        if (!\ServiceEnv::reachable($url)) {
            $this->markTestSkipped('[needs:redis] redis not reachable at ' . \ServiceEnv::host($url) . ':'
                . \ServiceEnv::port($url) . ' (TINA4_TEST_REDIS_URL)');
        }
        return $this->redisUrls[] = $url . '?prefix=t49-' . bin2hex(random_bytes(4));
    }

    public function testMemoryRefusesToServeWhereEveryRequestIsAFreshProcess(): void
    {
        // `php -S` (like php-fpm and Apache) starts every request with fresh PHP
        // state, so a memory:// count could never reach the next request: limiting
        // on with memory:// answers 500 naming the setting instead of never limiting.
        $port = $this->phpS(['TINA4_RATE_LIMIT' => '5', 'TINA4_DEBUG' => 'true']);
        // Through App (the shipped index.php): the boot refusal is a 500.
        [$status, $body] = $this->httpGet($port, '/boot');
        $this->assertSame(500, $status, 'php -S /boot served with a per-request memory store');
        $this->assertStringContainsString('TINA4_RATE_LIMIT_URL', $body);
        // A bare Router::dispatch() front controller: the limiter refuses before the
        // route runs (RateLimitConfigError, uncaught there as nothing installed a handler).
        [, $body] = $this->httpGet($port, '/route');
        $this->assertStringContainsString('TINA4_RATE_LIMIT_URL', $body);
        $this->assertStringNotContainsString('"ok":true', $body, 'php -S /route served with a per-request memory store');
    }

    public function testCountsSurviveBetweenWebServerRequestsInRedis(): void
    {
        $port = $this->phpS(['TINA4_RATE_LIMIT' => '5', 'TINA4_DEBUG' => 'false', 'TINA4_RATE_LIMIT_URL' => $this->labRedis()]);
        // /boot is the router's stage after App::start(); /route is a limiter
        // attached to a route with no App::start(). Both share the Redis quota.
        foreach (['/boot', '/route'] as $n => $path) {
            $seen = [];
            for ($i = 0; $i < ($n === 0 ? 8 : 1); $i++) {
                [$status] = $this->httpGet($port, $path);
                $seen[$status] = ($seen[$status] ?? 0) + 1;
            }
            ksort($seen);
            $this->assertSame($n === 0 ? [200 => 5, 429 => 3] : [429 => 1], $seen, "php -S {$path}: the counts started empty on every request");
        }
    }

    public function testABadValueUnderAWebServerAnswers500NamingTheSetting(): void
    {
        $port = $this->phpS(['TINA4_RATE_LIMIT' => 'banana', 'TINA4_DEBUG' => 'true']);
        [$status, $body] = $this->httpGet($port, '/boot');
        $this->assertSame(500, $status);
        $this->assertStringContainsString("TINA4_RATE_LIMIT='banana'", $body);
    }

    // ── the built-in server: per-request fork and worker pool ─────────────

    /** @return array<string, array{array<string, string>}> */
    public static function forkingServers(): array
    {
        return ['fork per request' => [[]], 'worker pool' => [['TINA4_SERVE_WORKERS' => '2']]];
    }

    /** Start the built-in server with $env; returns its port and log path. */
    private function builtInServer(array $env): array
    {
        $port = self::freePort();
        $log = $this->tempDir . '/server-' . $port . '.log';
        $environment = $env + [
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'HOME' => getenv('HOME') ?: sys_get_temp_dir(),
            'TINA4_NO_BROWSER' => 'true',
            'TINA4_OVERRIDE_CLIENT' => 'true',
            'TINA4_SUPPRESS' => 'true',
            'TINA4_AUTO_MIGRATE' => 'false',
            'TINA4_DEBUG' => 'false',
            'TINA4_SECRET' => self::SECRET,
            'TINA4_RATE_LIMIT' => '5',
        ];
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        $this->server = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/rate_limit_server.php', (string)$port, $this->tempDir],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            dirname(__DIR__),
            $environment
        );
        $this->waitForPort($port);
        return [$port, $log];
    }

    /** @return array<int, int> status => count for eight GET /ping */
    private function eightPings(int $port): array
    {
        $seen = [];
        for ($i = 0; $i < 8; $i++) {
            [$status] = $this->httpGet($port, '/ping');
            $seen[$status] = ($seen[$status] ?? 0) + 1;
        }
        ksort($seen);
        return $seen;
    }

    #[DataProvider('forkingServers')]
    public function testTheBuiltInServerSharesCountsAcrossProcesses(array $env): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->markTestSkipped('[needs:os=posix] the built-in server forks only where ext-pcntl and ext-posix exist');
        }
        if (isset($env['TINA4_SERVE_WORKERS'])) {
            // A pool of long-lived workers cannot share memory: memory:// refuses to start...
            [$port, $log] = $this->builtInServer($env);
            for ($i = 0; $i < 100 && proc_get_status($this->server)['running']; $i++) {
                usleep(50_000);
            }
            $this->assertFalse(proc_get_status($this->server)['running'], 'a worker pool started on memory://');
            $this->assertStringContainsString('TINA4_RATE_LIMIT_URL', (string)file_get_contents($log));
            // ...and a shared Redis holds one quota for the whole pool.
            $env['TINA4_RATE_LIMIT_URL'] = $this->labRedis();
        }
        [$port, $log] = $this->builtInServer($env);
        // The per-request fork takes the decision in the parent, so memory:// counts there.
        $this->assertSame([200 => 5, 429 => 3], $this->eightPings($port), 'each process counted on its own; log: ' . @file_get_contents($log));
    }
}
