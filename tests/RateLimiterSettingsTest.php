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
use Tina4\Middleware\RateLimitConfigError;
use Tina4\Middleware\RateLimiter;
use Tina4\Middleware\RateLimiterMiddleware;
use Tina4\Middleware\RateLimitPolicy;
use Tina4\Middleware\RateLimitStore;
use Tina4\Request;
use Tina4\Response;
use Tina4\Router;
use Tina4\TestClient;

/**
 * The rate limiter's switch, its settings, what it counts, and where its
 * counts live.
 *
 * The rules, the same in tina4-python, tina4-ruby and tina4-nodejs (where the
 * limiter is already on by default):
 *  - Setting TINA4_RATE_LIMIT alone switches the limiter on at boot; unset
 *    means off. `false`, `0`, `no` or `off` switches every limiter that reads it
 *    off, logged once (ADR-0101's off list).
 *  - A limit or window that is not a positive whole number stops startup with a
 *    message naming the setting; under a web server every request answers 500.
 *    The policy is read once, at startup.
 *  - Health and readiness probes are never counted; every other request is,
 *    before route matching (a 404 counts) and before the auth gate (a failed
 *    sign-in counts). A route's own limiter runs after the gate.
 *  - Addresses whose window has passed are swept once a window, and a flood of
 *    other addresses never resets a client's count.
 *  - Under a web server, a per-request fork or a worker pool the counts live
 *    where every process sees them.
 *
 * Real dispatch (TestClient, App::start, a real `php -S`, the real built-in
 * server), no doubles.
 */
class RateLimiterSettingsTest extends TestCase
{
    private const SECRET = 'rate-limiter-settings-secret-0123456789abcdef';
    private const ENV_KEYS = ['TINA4_RATE_LIMIT', 'TINA4_RATE_WINDOW', 'TINA4_SECRET', 'TINA4_LOG_OUTPUT', 'TINA4_LOG_DIR', 'TINA4_DEBUG'];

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
        $this->setEnv('TINA4_SECRET', self::SECRET);
        Router::clear();
        Middleware::reset();
        RateLimitStore::reset();
        RateLimitPolicy::reset();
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
        Router::clear();
        Middleware::reset();
        RateLimitStore::reset();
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
        $this->setEnv('TINA4_RATE_LIMIT', '5');
        Router::post('/rl170/refused', fn(Request $request, Response $response) => $response->json(['ok' => true]))
            ->middleware([$limiter]);

        // The route's limiter runs after the auth gate: eight wrong tokens are
        // eight 401s, never a 429, and none of them uses up the allowance.
        $this->assertSame([401 => 8], $this->statuses(8, '/rl170/refused', ['Authorization' => 'Bearer not-a-token']));
        $token = Auth::getToken(['user_id' => 1]);
        $this->assertSame([200 => 5, 429 => 1], $this->statuses(6, '/rl170/refused', ['Authorization' => "Bearer {$token}"]));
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
        $property = new ReflectionProperty(RateLimiter::class, 'requests');
        $this->assertCount(1, $property->getValue($limiter));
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
        $this->server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", 'front.php'], [1 => $null, 2 => $null], $pipes, $this->tempDir);
        $this->waitForPort($port);
        return $port;
    }

    /** @return array<string, array{array<string, string>, string}> env, where the counts must land */
    public static function sharedStores(): array
    {
        return [
            // No shared cache configured: one locked file per address under data/ratelimit/.
            'file store' => [[], 'files'],
            // The existing cache backend (SQLite here): no files.
            'database cache' => [['TINA4_CACHE_BACKEND' => 'database', 'TINA4_CACHE_URL' => 'sqlite:///ratecache.db'], 'cache'],
            // A configured cache that is unreachable falls back to the files, and says so.
            'unreachable cache' => [['TINA4_CACHE_BACKEND' => 'redis', 'TINA4_CACHE_URL' => 'redis://127.0.0.1:1'], 'files'],
        ];
    }

    #[DataProvider('sharedStores')]
    public function testCountsSurviveBetweenWebServerRequests(array $env, string $where): void
    {
        $port = $this->phpS(['TINA4_RATE_LIMIT' => '5', 'TINA4_DEBUG' => 'false'] + $env);
        // /boot is the global limiter App::start() attaches; /route is a per-route one.
        foreach (['/boot', '/route'] as $path) {
            $seen = [];
            for ($i = 0; $i < 8; $i++) {
                [$status] = $this->httpGet($port, $path);
                $seen[$status] = ($seen[$status] ?? 0) + 1;
            }
            ksort($seen);
            $this->assertSame([200 => 5, 429 => 3], $seen, "php -S {$path}: the counts started empty on every request");
        }
        $files = glob($this->tempDir . '/data/ratelimit/*.json') ?: [];
        $this->assertSame($where === 'files', count($files) > 0, 'counts stored in the wrong place');
        if (isset($env['TINA4_CACHE_URL']) && $where === 'files') {
            $this->assertGreaterThan(0, $this->logCount('Rate limiter: TINA4_CACHE_BACKEND=redis is unreachable'));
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

    #[DataProvider('forkingServers')]
    public function testTheBuiltInServerSharesCountsAcrossProcesses(array $env): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->markTestSkipped('[needs:os=posix] the built-in server forks only where ext-pcntl and ext-posix exist');
        }
        $port = self::freePort();
        $log = $this->tempDir . '/server.log';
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
        $this->server = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/rate_limit_server.php', (string)$port, $this->tempDir],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            dirname(__DIR__),
            $environment
        );
        $this->waitForPort($port);
        $seen = [];
        for ($i = 0; $i < 8; $i++) {
            [$status] = $this->httpGet($port, '/ping');
            $seen[$status] = ($seen[$status] ?? 0) + 1;
        }
        ksort($seen);
        $this->assertSame([200 => 5, 429 => 3], $seen, 'each process counted on its own; log: ' . @file_get_contents($log));
        $this->assertNotEmpty(glob($this->tempDir . '/data/ratelimit/*.json') ?: [], 'the counts were not shared through the file store');
    }
}
