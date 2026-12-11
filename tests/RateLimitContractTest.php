<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

use PHPUnit\Framework\TestCase;
use Tina4\Middleware\MemoryRateLimitStore;
use Tina4\Middleware\RateLimit;
use Tina4\Middleware\RateLimitConfigError;
use Tina4\Middleware\RateLimitCoordinator;
use Tina4\Middleware\RateLimitDecision;
use Tina4\Middleware\RateLimitPolicy;
use Tina4\Middleware\RateLimitProviderUnavailable;
use Tina4\Middleware\RateLimitStore;
use Tina4\Middleware\RedisRateLimitStore;
use Tina4\TrustedProxy;
use Tina4\TrustedProxyConfigError;

/**
 * ADR-0049 rate limiting, against tests/fixtures/rate_limit_contract.json.
 *
 * The fixture bytes are the same in tina4-python, tina4-ruby and tina4-nodejs.
 * Its vectors replay through the REAL policy parser, identity resolver and
 * memory store; the bucket vectors hand the store their recorded clock
 * readings as arguments (time is an input to the algorithm, not a stand-in
 * for anything).
 *
 * Everything else is real: child servers started with App::run() over TCP,
 * the lab's Redis and Valkey for the shared provider (witnessed through an
 * independent RESP socket written here, not the store's code), and a real TCP
 * relay process in front of Redis that the outage test kills and restarts on
 * the same port. No doubles. Case names match the fixture's invariants.
 */
class RateLimitContractTest extends TestCase
{
    private const SECRET = 'hunter2-rate-limit-secret';
    private const RATE_KEYS = ['TINA4_RATE_LIMIT', 'TINA4_RATE_WINDOW', 'TINA4_RATE_LIMIT_URL', 'TINA4_TRUSTED_PROXIES',
        'TINA4_CORS_ORIGINS', 'WEB_CONCURRENCY', 'TINA4_HEALTH_PATH', 'TINA4_READINESS_PATH', 'TINA4_SERVE_WORKERS'];

    private static array $fixture;

    /** @var array<int, array{process: resource, log: string, port: int}> */
    private array $servers = [];

    /** @var array<int, resource> relay processes */
    private array $relays = [];

    /** @var array<int, string> */
    private array $dirs = [];

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    public static function setUpBeforeClass(): void
    {
        self::$fixture = json_decode((string)file_get_contents(__DIR__ . '/fixtures/rate_limit_contract.json'), true);
    }

    protected function setUp(): void
    {
        foreach (self::RATE_KEYS as $key) {
            $this->savedEnv[$key] = getenv($key);
            $this->setEnv($key, null);
        }
        RateLimit::reset();
        TrustedProxy::reset();
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            $this->stopProcess($server['process']);
        }
        foreach ($this->relays as $relay) {
            $this->stopProcess($relay);
        }
        foreach ($this->savedEnv as $key => $value) {
            $this->setEnv($key, $value === false ? null : $value);
        }
        RateLimit::reset();
        TrustedProxy::reset();
        foreach ($this->dirs as $dir) {
            $this->removeDir($dir);
        }
    }

    // ── helpers ────────────────────────────────────────────────────────

    private function vectors(string $name): array
    {
        return self::$fixture['vectors'][$name];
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

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rl49_' . bin2hex(random_bytes(5));
        mkdir($dir, 0777, true);
        $this->dirs[] = $dir;
        return $dir;
    }

    private static function freePort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        return $port;
    }

    /** Terminate a process this test started (its own handle, never a name or pattern). */
    private function stopProcess($process): void
    {
        if (!is_resource($process)) {
            return;
        }
        if (proc_get_status($process)['running']) {
            proc_terminate($process);
            for ($i = 0; $i < 100 && proc_get_status($process)['running']; $i++) {
                usleep(50_000);
            }
            if (proc_get_status($process)['running']) {
                proc_terminate($process, 9);
            }
        }
        proc_close($process);
    }

    private function serverScript(string $dir): string
    {
        $autoload = var_export(str_replace('\\', '/', dirname(__DIR__) . '/vendor/autoload.php'), true);
        $script = <<<PHP
<?php
require {$autoload};

use Tina4\App;
use Tina4\Middleware;
use Tina4\Middleware\CorsMiddleware;
use Tina4\Middleware\RateLimit;
use Tina4\Request;
use Tina4\Response;
use Tina4\Router;

\$app = new App(basePath: __DIR__);
Router::get('/rl/page', fn(Request \$request, Response \$response) => \$response->json(['ok' => true]));
Router::post('/rl/page', fn(Request \$request, Response \$response) => \$response->json(['ok' => true]))->noAuth();
Router::post('/rl/secured', fn(Request \$request, Response \$response) => \$response->json(['ok' => true]));
Router::get('/rl/spoof', function (Request \$request, Response \$response) {
    \$response->header('X-RateLimit-Limit', '999');
    \$response->header('X-RateLimit-Remaining', '999');
    \$response->header('X-RateLimit-Reset', '1');
    return \$response->json(['ok' => true]);
});
Router::get('/rl/degraded', fn(Request \$request, Response \$response) => \$response->json(['degraded' => RateLimit::isDegraded()]));
if ((string)getenv('TINA4_CORS_ORIGINS') !== '') {
    Middleware::use(CorsMiddleware::class);
}
\$app->run('127.0.0.1', (int)getenv('RL_PORT'));
PHP;
        file_put_contents($dir . '/serve.php', $script);
        return $dir . '/serve.php';
    }

    /** @return array<string, string> */
    private function childEnv(string $dir, int $port, array $extra): array
    {
        $env = getenv();
        foreach (self::RATE_KEYS as $key) {
            unset($env[$key]);
        }
        return array_merge($env, [
            'RL_PORT' => (string)$port,
            'TINA4_DEBUG' => 'false',
            'TINA4_OVERRIDE_CLIENT' => 'true',
            'TINA4_SUPPRESS' => 'true',
            'TINA4_NO_BROWSER' => 'true',
            'TINA4_AUTO_MIGRATE' => 'false',
            'TINA4_LOG_LEVEL' => 'INFO',
            'TINA4_SECRET' => 'rate-limit-contract-secret-0123456789abcdef',
            'TINA4_SESSION_PATH' => $dir . '/sessions',
        ], $extra);
    }

    private function spawn(string $dir, int $port, array $extra, string $log)
    {
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        return proc_open(
            [PHP_BINARY, $this->serverScript($dir)],
            [0 => ['file', $null, 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            $dir,
            $this->childEnv($dir, $port, $extra)
        );
    }

    /** Start a real server and wait until it accepts connections. */
    private function start(array $extra = []): array
    {
        $dir = $this->tempDir();
        $port = self::freePort();
        $log = $dir . '/server-output.log';
        $process = $this->spawn($dir, $port, $extra, $log);
        $this->servers[] = ['process' => $process, 'log' => $log, 'port' => $port];
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline && proc_get_status($process)['running']) {
            $socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 0.5);
            if ($socket !== false) {
                fclose($socket);
                return ['port' => $port, 'log' => $log];
            }
            usleep(100_000);
        }
        $this->fail('child server never became ready: ' . @file_get_contents($log));
    }

    /** Start a real server that must exit before it ever accepts a connection; returns its output. */
    private function bootFails(array $extra): string
    {
        $dir = $this->tempDir();
        $port = self::freePort();
        $log = $dir . '/server-output.log';
        $process = $this->spawn($dir, $port, $extra, $log);
        $accepted = false;
        $deadline = microtime(true) + 60;
        while (microtime(true) < $deadline && proc_get_status($process)['running']) {
            $socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 0.2);
            if ($socket !== false) {
                $accepted = true;
                fclose($socket);
                break;
            }
            usleep(50_000);
        }
        $status = proc_get_status($process);
        $running = $status['running'];
        $this->stopProcess($process);
        $output = (string)@file_get_contents($log);
        $this->assertFalse($accepted, 'the server accepted a connection with ' . json_encode($extra) . ":\n{$output}");
        $this->assertFalse($running, 'the server was still running with ' . json_encode($extra));
        $this->assertNotSame(0, $status['exitcode'], 'the server exited 0 with ' . json_encode($extra) . ":\n{$output}");
        return $output;
    }

    /**
     * One real HTTP/1.1 request over a socket.
     *
     * @return array{0: int, 1: array<string, string>, 2: string} status, lower-cased headers, body
     */
    private function request(int $port, string $method, string $path, array $headers = []): array
    {
        $socket = stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 10);
        $this->assertNotFalse($socket, "connect: {$error}");
        stream_set_timeout($socket, 15);
        $head = "{$method} {$path} HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nConnection: close\r\nContent-Length: 0\r\n";
        foreach ($headers as $name => $value) {
            $head .= "{$name}: {$value}\r\n";
        }
        fwrite($socket, $head . "\r\n");
        $raw = '';
        while (!feof($socket)) {
            $chunk = fread($socket, 65536);
            if ($chunk === false || ($chunk === '' && stream_get_meta_data($socket)['timed_out'])) {
                break;
            }
            $raw .= $chunk;
        }
        fclose($socket);
        [$top, $body] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        $lines = explode("\r\n", $top);
        $status = (int)substr($lines[0] ?? '', 9, 3);
        $parsed = [];
        foreach (array_slice($lines, 1) as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $parsed[strtolower(trim($name))] = trim($value);
        }
        if ($method === 'HEAD') {
            $body = '';
        } elseif (isset($parsed['content-length'])) {
            $body = substr($body, 0, (int)$parsed['content-length']);
        }
        return [$status, $parsed, $body];
    }

    /** @return array<string, string> */
    private static function rateHeaders(array $headers): array
    {
        return array_filter($headers, static fn(string $name): bool => str_starts_with($name, 'x-ratelimit-'), ARRAY_FILTER_USE_KEY);
    }

    private static function ip(int $n): string
    {
        return "198.51.100.{$n}";
    }

    private function lab(string $name): string
    {
        // ServiceEnv resolves the repo's CI coordinates when the variable is unset;
        // an unreachable service is a tagged skip, which TINA4_REQUIRE_SERVICES
        // turns into a failure wherever the job provisions it.
        [$value, $tag] = match ($name) {
            'TINA4_TEST_VALKEY_URL' => [\ServiceEnv::valkeyUrl(), 'valkey'],
            'TINA4_TEST_REDIS_AUTH_URL' => [\ServiceEnv::redisAuthUrl(), 'redis'],
            default => [\ServiceEnv::redisUrl(), 'redis'],
        };
        if (!\ServiceEnv::reachable($value)) {
            $this->markTestSkipped("[needs:{$tag}] {$tag} not reachable at " . \ServiceEnv::host($value) . ':'
                . \ServiceEnv::port($value) . " ({$name})");
        }
        return $value;
    }

    private static function urlFor(string $labUrl, string $scheme = 'redis', ?string $prefix = null): string
    {
        $url = $scheme . substr($labUrl, strpos($labUrl, '://'));
        return $prefix !== null ? "{$url}?prefix={$prefix}" : $url;
    }

    private static function prefix(): string
    {
        return 't49-' . bin2hex(random_bytes(4));
    }

    private static function policyFor(string $url, int $limit, int|float $window = 60): RateLimitPolicy
    {
        return new RateLimitPolicy(true, false, $limit, $window, $url, []);
    }

    /**
     * An independent client on the lab server, for looking at what was stored:
     * its own socket and its own RESP, never the store's code path.
     */
    private function witness(string $labUrl, string ...$command): mixed
    {
        $parts = parse_url($labUrl);
        $socket = stream_socket_client("tcp://{$parts['host']}:{$parts['port']}", $errno, $error, 5);
        $this->assertNotFalse($socket, "witness connect: {$error}");
        stream_set_timeout($socket, 5);
        $commands = [];
        if (isset($parts['pass'])) {
            $commands[] = isset($parts['user']) && $parts['user'] !== '' ? ['AUTH', urldecode($parts['user']), urldecode($parts['pass'])] : ['AUTH', urldecode($parts['pass'])];
        }
        $db = trim($parts['path'] ?? '', '/');
        if ($db !== '' && $db !== '0') {
            $commands[] = ['SELECT', $db];
        }
        $commands[] = $command;
        $reply = null;
        foreach ($commands as $args) {
            $wire = '*' . count($args) . "\r\n";
            foreach ($args as $arg) {
                $wire .= '$' . strlen($arg) . "\r\n{$arg}\r\n";
            }
            fwrite($socket, $wire);
            $reply = self::witnessRead($socket);
        }
        fclose($socket);
        return $reply;
    }

    private static function witnessRead($socket): mixed
    {
        $line = rtrim((string)fgets($socket), "\r\n");
        $body = substr($line, 1);
        return match ($line[0] ?? '') {
            '+' => $body,
            '-' => throw new RuntimeException("witness: {$body}"),
            ':' => (int)$body,
            '$' => (int)$body < 0 ? null : substr((string)stream_get_contents($socket, (int)$body + 2), 0, (int)$body),
            '*' => (int)$body < 0 ? null : self::witnessArray($socket, (int)$body),
            default => throw new RuntimeException("witness: unexpected reply '{$line}'"),
        };
    }

    private static function witnessArray($socket, int $count): array
    {
        return $count === 0 ? [] : array_map(static fn() => self::witnessRead($socket), range(1, $count));
    }

    private function witnessDeletePrefix(string $labUrl, string $prefix): void
    {
        $keys = $this->witness($labUrl, 'KEYS', "{$prefix}:*");
        foreach ((array)$keys as $key) {
            $this->witness($labUrl, 'DEL', $key);
        }
    }

    // ── off-by-default ──────────────────────────────────────────────────

    public function testTheLimiterIsOffByDefault(): void
    {
        $server = $this->start();
        for ($i = 0; $i < 30; $i++) {
            [$status, $headers] = $this->request($server['port'], 'GET', '/rl/page');
            $this->assertSame(200, $status);
            $this->assertSame([], self::rateHeaders($headers));
        }
    }

    public function testAnOffValueKeepsTheLimiterOff(): void
    {
        $server = $this->start(['TINA4_RATE_LIMIT' => 'off', 'TINA4_RATE_WINDOW' => '1']);
        for ($i = 0; $i < 10; $i++) {
            [$status, $headers] = $this->request($server['port'], 'GET', '/rl/page');
            $this->assertSame(200, $status);
            $this->assertSame([], self::rateHeaders($headers));
        }
    }

    // ── policy-vectors ──────────────────────────────────────────────────

    public function testConfigVectorsResolve(): void
    {
        foreach ($this->vectors('config') as $case) {
            if (isset($case['error_names'])) {
                try {
                    RateLimitPolicy::parse($case['env']);
                    $this->fail('no error for ' . json_encode($case));
                } catch (RateLimitConfigError $error) {
                    $this->assertStringContainsString($case['error_names'], $error->getMessage(), json_encode($case));
                }
                continue;
            }
            $policy = RateLimitPolicy::parse($case['env']);
            $got = ['enabled' => $policy->enabled, 'limit' => $policy->limit, 'window' => $policy->window, 'url' => $policy->url];
            $this->assertSame($case['expect'], $got, json_encode($case));
        }
    }

    public function testTrueTurnsTheLimiterOnAt240Per60Seconds(): void
    {
        $server = $this->start(['TINA4_RATE_LIMIT' => 'true']);
        [$status, $headers] = $this->request($server['port'], 'GET', '/rl/page');
        $this->assertSame(200, $status);
        $this->assertSame('240', $headers['x-ratelimit-limit']);
        $this->assertSame('239', $headers['x-ratelimit-remaining']);
        $this->assertGreaterThanOrEqual(0, (int)$headers['x-ratelimit-reset'] - time());
        $this->assertLessThanOrEqual(2, (int)$headers['x-ratelimit-reset'] - time());
    }

    // ── invalid-config-fails-startup ────────────────────────────────────

    public function testARealServerRefusesToBootOnAnInvalidLimit(): void
    {
        $this->assertStringContainsString('TINA4_RATE_LIMIT', $this->bootFails(['TINA4_RATE_LIMIT' => 'banana']));
        $this->assertStringContainsString('TINA4_RATE_WINDOW', $this->bootFails(['TINA4_RATE_WINDOW' => 'oops']));
        $this->assertStringContainsString('TINA4_RATE_LIMIT_URL', $this->bootFails(['TINA4_RATE_LIMIT_URL' => 'memcached://127.0.0.1:11211']));
    }

    public function testAMalformedTrustedProxyEntryStopsTheServer(): void
    {
        $this->assertStringContainsString('TINA4_TRUSTED_PROXIES', $this->bootFails(['TINA4_TRUSTED_PROXIES' => '10.0.0.1,,10.0.0.2']));
    }

    // ── trusted-proxy-vectors ───────────────────────────────────────────

    public function testTrustedProxyVectorsResolve(): void
    {
        foreach ($this->vectors('trusted_proxies') as $case) {
            if (isset($case['error_names'])) {
                try {
                    TrustedProxy::parse($case['raw']);
                    $this->fail('no error for ' . json_encode($case));
                } catch (TrustedProxyConfigError $error) {
                    $this->assertStringContainsString($case['error_names'], $error->getMessage(), json_encode($case));
                }
                try {
                    RateLimitPolicy::parse(['TINA4_TRUSTED_PROXIES' => $case['raw']]);
                    $this->fail('the policy accepted ' . json_encode($case));
                } catch (RateLimitConfigError) {
                    // the policy refuses it too
                }
                continue;
            }
            $this->assertSame($case['expect'], TrustedProxy::parse($case['raw']), json_encode($case));
        }
    }

    // ── client-identity-vectors ─────────────────────────────────────────

    public function testClientIdentityVectorsResolve(): void
    {
        foreach ($this->vectors('identity') as $case) {
            $this->setEnv('TINA4_TRUSTED_PROXIES', $case['trusted']);
            TrustedProxy::reset();
            $request = new \Tina4\Request(method: 'GET', path: '/', headers: $case['headers'], remoteIp: $case['peer']);
            $this->assertSame($case['key'], RateLimit::clientKey($request->ip), json_encode($case));
        }
    }

    public function testAMalformedForwardedChainCannotChooseABucket(): void
    {
        $server = $this->start(['TINA4_RATE_LIMIT' => '2', 'TINA4_TRUSTED_PROXIES' => '127.0.0.1']);
        $statuses = [];
        foreach (['198.51.100.2,not-an-ip', '198.51.100.3:443', '[2001:db8::9]'] as $chain) {
            $statuses[] = $this->request($server['port'], 'GET', '/rl/page', ['X-Forwarded-For' => $chain])[0];
        }
        // Three different malformed chains, one bucket: the socket peer's.
        $this->assertSame([200, 200, 429], $statuses);
        // A valid chain from the same proxy is a different client with its own bucket.
        $this->assertSame(200, $this->request($server['port'], 'GET', '/rl/page', ['X-Forwarded-For' => '198.51.100.2'])[0]);
    }

    // ── token-bucket-vectors ────────────────────────────────────────────

    public function testTokenBucketVectorsReplay(): void
    {
        foreach ($this->vectors('bucket') as $sequence) {
            $store = new MemoryRateLimitStore();
            foreach ($sequence['events'] as $event) {
                $decision = $store->consume($event['key'], $sequence['limit'], $sequence['window'], (float)$event['mono'], (float)$event['epoch']);
                $got = ['allowed' => $decision->allowed, 'remaining' => $decision->remaining,
                    'reset' => $decision->reset, 'retry_after' => $decision->retryAfter];
                $this->assertSame($event['expect'], $got, $sequence['name'] . ' ' . json_encode($event));
                $this->assertSame($sequence['limit'], $decision->limit);
            }
        }
    }

    public function testARejectedAttemptConsumesNoToken(): void
    {
        $server = $this->start(['TINA4_RATE_LIMIT' => '1', 'TINA4_RATE_WINDOW' => '1']);
        $this->assertSame(200, $this->request($server['port'], 'GET', '/rl/page')[0]);
        // Timed from the answer, not the send: the token was taken before it,
        // so a slow (loaded) server cannot make the wait look too short.
        $first = microtime(true);
        $refused = 0;
        while (microtime(true) - $first < 0.6) {
            $this->assertSame(429, $this->request($server['port'], 'GET', '/rl/page')[0]);
            $refused++;
        }
        $this->assertGreaterThanOrEqual(3, $refused);
        usleep((int)max(0, ($first + 1.15 - microtime(true)) * 1e6));
        // One token a second: the refusals took nothing, so the next one is here.
        $this->assertSame(200, $this->request($server['port'], 'GET', '/rl/page')[0]);
    }

    // ── probes-and-preflight-bypass ─────────────────────────────────────

    public function testClassificationVectorsOverARealServer(): void
    {
        $server = $this->start(['TINA4_RATE_LIMIT' => '50', 'TINA4_TRUSTED_PROXIES' => '127.0.0.1',
            'TINA4_CORS_ORIGINS' => 'https://app.example']);
        foreach ($this->vectors('classification') as $n => $case) {
            $client = ['X-Forwarded-For' => self::ip(10 + $n)];
            [$status, $headers] = $this->request($server['port'], $case['method'], $case['path'], $case['headers'] + $client);
            $this->assertNotSame(429, $status, json_encode($case));
            if (!$case['counts']) {
                $this->assertSame([], self::rateHeaders($headers), json_encode($case));
            }
            [, $after] = $this->request($server['port'], 'GET', '/rl/page', $client);
            $this->assertSame((string)(50 - ($case['counts'] ? 2 : 1)), $after['x-ratelimit-remaining'] ?? null, json_encode($case));
        }
    }

    public function testHealthAndReadinessNeverCount(): void
    {
        $server = $this->start(['TINA4_RATE_LIMIT' => '2']);
        $statuses = [];
        for ($i = 0; $i < 3; $i++) {
            $statuses[] = $this->request($server['port'], 'GET', '/rl/page')[0];
        }
        $this->assertSame([200, 200, 429], $statuses);
        foreach (['/__health', '/health', '/__ready', '/ready'] as $path) {
            for ($i = 0; $i < 3; $i++) {
                [$status, $headers] = $this->request($server['port'], 'GET', $path);
                $this->assertNotSame(429, $status, $path);
                $this->assertSame([], self::rateHeaders($headers), $path);
            }
        }
        $this->assertSame(200, $this->request($server['port'], 'GET', '/__health')[0]);
    }

    // ── wire-429 ────────────────────────────────────────────────────────

    public function testThe429HasExactBytesAndHeaders(): void
    {
        $denied = $this->vectors('wire')['denied'];
        $server = $this->start(['TINA4_RATE_LIMIT' => '3']);
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(200, $this->request($server['port'], 'GET', '/rl/page')[0]);
        }
        $before = microtime(true);
        [$status, $headers, $body] = $this->request($server['port'], 'GET', '/rl/page');
        $this->assertSame($denied['status'], $status);
        $this->assertSame($denied['content_type_media'], trim(explode(';', $headers['content-type'])[0]));
        $this->assertSame('no-store', $headers['cache-control']);
        $retry = $headers['retry-after'];
        $this->assertMatchesRegularExpression('/^\d+$/', $retry);
        $this->assertGreaterThanOrEqual(1, (int)$retry);
        $this->assertLessThanOrEqual(20, (int)$retry);
        $this->assertSame(str_replace('<retry_after>', $retry, $denied['body_template']), $body);
        $this->assertSame('3', $headers['x-ratelimit-limit']);
        $this->assertSame('0', $headers['x-ratelimit-remaining']);
        $reset = (int)$headers['x-ratelimit-reset'];
        $this->assertGreaterThanOrEqual($before + 55, $reset, 'X-RateLimit-Reset is the absolute epoch the bucket is full');
        $this->assertLessThanOrEqual($before + 62, $reset);
        // the refusal is a page too: the security headers ride on it
        $this->assertSame('nosniff', $headers['x-content-type-options'] ?? null);
        $example = $denied['example'];
        $decision = new RateLimitDecision(false, $example['limit'], 0, $example['reset'], $example['retry_after']);
        $this->assertSame($example['body'], RateLimit::deniedBody($decision));
    }

    public function testAHead429HasNoBody(): void
    {
        $server = $this->start(['TINA4_RATE_LIMIT' => '1']);
        $this->assertSame(200, $this->request($server['port'], 'HEAD', '/rl/page')[0]);
        $socket = stream_socket_client("tcp://127.0.0.1:{$server['port']}", $errno, $error, 10);
        fwrite($socket, "HEAD /rl/page HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        $raw = (string)stream_get_contents($socket);
        fclose($socket);
        [$top, $body] = explode("\r\n\r\n", $raw, 2);
        $this->assertStringStartsWith('HTTP/1.1 429', $top);
        $this->assertSame('', $body, 'a HEAD 429 carries no body bytes');
        $this->assertMatchesRegularExpression('/\r\nRetry-After: \d+/i', $top);
        $this->assertMatchesRegularExpression('/\r\nCache-Control: no-store/i', $top);
        $this->assertMatchesRegularExpression('/\r\nX-RateLimit-Remaining: 0/i', $top);
    }

    public function testThe429CarriesCorsForAnAllowedOrigin(): void
    {
        $server = $this->start(['TINA4_RATE_LIMIT' => '1', 'TINA4_CORS_ORIGINS' => 'https://app.example']);
        $origin = ['Origin' => 'https://app.example'];
        $this->assertSame(200, $this->request($server['port'], 'GET', '/rl/page', $origin)[0]);
        [$status, $headers] = $this->request($server['port'], 'GET', '/rl/page', $origin);
        $this->assertSame(429, $status);
        $this->assertSame('https://app.example', $headers['access-control-allow-origin'] ?? null);
    }

    // ── allowed-headers-framework-owned ─────────────────────────────────

    public function testAllowedResponsesCarryAnAbsoluteReset(): void
    {
        $server = $this->start(['TINA4_RATE_LIMIT' => '4', 'TINA4_RATE_WINDOW' => '60']);
        $before = microtime(true);
        [, $headers] = $this->request($server['port'], 'GET', '/rl/page');
        $this->assertSame('4', $headers['x-ratelimit-limit']);
        $this->assertSame('3', $headers['x-ratelimit-remaining']);
        // one token spent at 4 per 60s: full again 15 seconds from now, as an epoch
        $this->assertGreaterThanOrEqual($before + 14, (int)$headers['x-ratelimit-reset']);
        $this->assertLessThanOrEqual($before + 17, (int)$headers['x-ratelimit-reset']);
    }

    public function testARouteCannotOverwriteTheRateHeaders(): void
    {
        $server = $this->start(['TINA4_RATE_LIMIT' => '5']);
        [, $headers] = $this->request($server['port'], 'GET', '/rl/spoof');
        $this->assertSame('5', $headers['x-ratelimit-limit']);
        $this->assertSame('4', $headers['x-ratelimit-remaining']);
        $this->assertGreaterThan(time(), (int)$headers['x-ratelimit-reset']);
    }

    // ── memory-multi-worker-fails ───────────────────────────────────────

    public function testTopologyVectorsResolve(): void
    {
        foreach ($this->vectors('topology') as $case) {
            if (isset($case['error_names'])) {
                try {
                    RateLimitPolicy::validateTopology($case['enabled'], $case['url'], $case['workers']);
                    $this->fail('no error for ' . json_encode($case));
                } catch (RateLimitConfigError $error) {
                    $this->assertStringContainsString($case['error_names'], $error->getMessage());
                }
            } else {
                RateLimitPolicy::validateTopology($case['enabled'], $case['url'], $case['workers']);
            }
        }
        // PHP: a SAPI that runs each request in a fresh process is more than one worker.
        foreach (['fpm-fcgi', 'cgi-fcgi', 'apache2handler', 'cli-server'] as $sapi) {
            $this->assertSame(RateLimitPolicy::FRESH_PROCESS, RateLimitPolicy::effectiveWorkers([], $sapi), $sapi);
        }
        $this->assertSame(1, RateLimitPolicy::effectiveWorkers([], 'cli'));
        $this->assertSame(4, RateLimitPolicy::effectiveWorkers(['WEB_CONCURRENCY' => '4'], 'cli'));
        $output = $this->bootFails(['TINA4_RATE_LIMIT' => '10', 'WEB_CONCURRENCY' => '4']);
        $this->assertStringContainsString('TINA4_RATE_LIMIT_URL', $output);
    }

    // ── shared-provider-redis ───────────────────────────────────────────

    public function testTwoCoordinatorsShareOneRedisQuota(): void
    {
        $lab = $this->lab('TINA4_TEST_REDIS_URL');
        $prefix = self::prefix();
        $url = self::urlFor($lab, prefix: $prefix);
        $first = new RateLimitCoordinator(self::policyFor($url, 5));
        $second = new RateLimitCoordinator(self::policyFor($url, 5));
        try {
            $allowed = [];
            for ($n = 0; $n < 8; $n++) {
                $allowed[] = ($n % 2 ? $first : $second)->consume('ip:203.0.113.9')?->allowed;
            }
            $this->assertSame([true, true, true, true, true, false, false, false], $allowed);
            $this->assertSame(1, $this->witness($lab, 'EXISTS', "{$prefix}:ip:203.0.113.9"));
            $ttl = $this->witness($lab, 'PTTL', "{$prefix}:ip:203.0.113.9");
            $this->assertGreaterThan(0, $ttl);
            $this->assertLessThanOrEqual(60000, $ttl);
            $this->assertSame(RedisRateLimitStore::SCRIPT, self::$fixture['algorithm']['redis_script']);
        } finally {
            $first->close();
            $second->close();
            $this->witnessDeletePrefix($lab, $prefix);
        }
    }

    /** $workers real processes, released together, each with its own coordinator; returns how many were allowed. */
    private function contend(string $url, int $limit, int $workers): int
    {
        $autoload = var_export(str_replace('\\', '/', dirname(__DIR__) . '/vendor/autoload.php'), true);
        $code = "require {$autoload};"
            . '$c = new \Tina4\Middleware\RateLimitCoordinator(new \Tina4\Middleware\RateLimitPolicy(true, false, '
            . $limit . ', 60, ' . var_export($url, true) . ', []));'
            . '$c->store->ping(); fwrite(STDOUT, "ready\n"); fflush(STDOUT); fgets(STDIN);'
            . '$d = $c->consume("ip:198.51.100.200"); fwrite(STDOUT, $d === null ? "down\n" : ($d->allowed ? "1\n" : "0\n"));';
        $children = [];
        try {
            for ($i = 0; $i < $workers; $i++) {
                $process = proc_open([PHP_BINARY, '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $this->tempDir() . '/err.log', 'a']], $pipes);
                $children[] = [$process, $pipes];
            }
            foreach ($children as [$process, $pipes]) {
                $this->assertSame("ready\n", fgets($pipes[1]), 'a contender never connected');
            }
            foreach ($children as [, $pipes]) {
                fwrite($pipes[0], "go\n");
                fflush($pipes[0]);
            }
            $allowed = 0;
            foreach ($children as [, $pipes]) {
                $answer = trim((string)fgets($pipes[1]));
                $this->assertContains($answer, ['0', '1'], 'a contender failed');
                $allowed += (int)$answer;
            }
        } finally {
            foreach ($children as [$process, $pipes]) {
                foreach ($pipes as $pipe) {
                    @fclose($pipe);
                }
                $this->stopProcess($process);
            }
        }
        return $allowed;
    }

    public function testConcurrentConsumesNeverExceedTheLimit(): void
    {
        $lab = $this->lab('TINA4_TEST_REDIS_URL');
        $prefix = self::prefix();
        try {
            $this->assertSame(12, $this->contend(self::urlFor($lab, prefix: $prefix), 12, 36));
        } finally {
            $this->witnessDeletePrefix($lab, $prefix);
        }
    }

    public function testValkeySharesAQuotaToo(): void
    {
        $lab = $this->lab('TINA4_TEST_VALKEY_URL');
        $prefix = self::prefix();
        $url = self::urlFor($lab, 'valkey', $prefix);
        try {
            $this->assertSame($url, RateLimitPolicy::parse(['TINA4_RATE_LIMIT_URL' => $url])->url);
            $this->assertSame('valkey', RateLimitCoordinator::buildStore($url)->scheme());
            $this->assertSame(7, $this->contend($url, 7, 25));
            $this->assertSame(1, $this->witness($lab, 'EXISTS', "{$prefix}:ip:198.51.100.200"));
        } finally {
            $this->witnessDeletePrefix($lab, $prefix);
        }
    }

    // ── provider-startup-validation ─────────────────────────────────────

    public function testAnUnreachableProviderStopsStartup(): void
    {
        $dead = self::freePort();
        $output = $this->bootFails(['TINA4_RATE_LIMIT' => '5',
            'TINA4_RATE_LIMIT_URL' => 'redis://:' . self::SECRET . "@127.0.0.1:{$dead}/0"]);
        $this->assertStringContainsString('TINA4_RATE_LIMIT_URL', $output);
        $this->assertStringContainsString('unreachable', $output);
        $this->assertStringNotContainsString(self::SECRET, $output);

        // The store itself reports the dead provider as RateLimitProviderUnavailable,
        // the one error the coordinator turns into fail-open.
        $store = RateLimitCoordinator::buildStore("redis://127.0.0.1:{$dead}/0");
        $this->assertInstanceOf(RateLimitStore::class, $store);
        $this->expectException(RateLimitProviderUnavailable::class);
        $store->consume('ip:203.0.113.9', 5, 60);
    }

    public function testTheProviderPasswordNeverAppearsInErrors(): void
    {
        $dead = self::freePort();
        $this->setEnv('TINA4_RATE_LIMIT', '5');
        foreach (['redis://:' . self::SECRET . "@127.0.0.1:{$dead}/0", 'redis://' . self::SECRET . "@127.0.0.1:{$dead}/0",
                     'redis://user:' . self::SECRET . "@127.0.0.1:{$dead}/0"] as $url) {
            $this->setEnv('TINA4_RATE_LIMIT_URL', $url);
            try {
                RateLimit::loadPolicy();
                $this->fail("an unreachable provider started: {$url}");
            } catch (RateLimitConfigError $error) {
                $this->assertStringContainsString('TINA4_RATE_LIMIT_URL', $error->getMessage());
                $this->assertStringNotContainsString(self::SECRET, $error->getMessage());
            }
        }
        try {
            RateLimitPolicy::parse(['TINA4_RATE_LIMIT_URL' => 'redis://:' . self::SECRET . '@cache:notaport/0']);
            $this->fail('a bad port was accepted');
        } catch (RateLimitConfigError $error) {
            $this->assertStringNotContainsString(self::SECRET, $error->getMessage());
        }
    }

    public function testAPasswordProtectedRedisIsUsedWithTheUrlCredentials(): void
    {
        $lab = $this->lab('TINA4_TEST_REDIS_AUTH_URL');
        $prefix = self::prefix();
        $this->setEnv('TINA4_RATE_LIMIT', '2');
        $this->setEnv('TINA4_RATE_LIMIT_URL', self::urlFor($lab, prefix: $prefix));
        try {
            RateLimit::loadPolicy();
            $allowed = [];
            for ($i = 0; $i < 3; $i++) {
                $allowed[] = RateLimit::coordinator()->consume('ip:203.0.113.1')?->allowed;
            }
            $this->assertSame([true, true, false], $allowed);
            $this->assertSame(1, $this->witness($lab, 'DEL', "{$prefix}:ip:203.0.113.1"));
            $at = strpos($lab, '@');
            $wrong = substr($lab, 0, strpos($lab, '://') + 3) . ':wrong-password' . substr($lab, $at);
            $this->setEnv('TINA4_RATE_LIMIT_URL', self::urlFor($wrong, prefix: $prefix));
            $this->expectException(RateLimitConfigError::class);
            $this->expectExceptionMessage('TINA4_RATE_LIMIT_URL');
            RateLimit::loadPolicy();
        } finally {
            $this->witnessDeletePrefix($lab, $prefix);
        }
    }

    // ── provider-outage-fails-open ──────────────────────────────────────

    /** A real TCP relay process in front of the lab Redis: killing it closes its listener and every live socket. */
    private function relay(string $targetHost, int $targetPort, int $port)
    {
        $code = '$l = stream_socket_server("tcp://127.0.0.1:' . $port . '", $e, $s); if (!$l) { fwrite(STDERR, $s); exit(2); }'
            . 'fwrite(STDOUT, "up\n"); fflush(STDOUT); $pairs = [];'
            . 'while (true) { $r = [$l]; foreach ($pairs as [$a, $b]) { $r[] = $a; $r[] = $b; } $w = null; $x = null;'
            . 'if (@stream_select($r, $w, $x, 1) === false) { continue; }'
            . 'foreach ($r as $sock) { if ($sock === $l) { $c = stream_socket_accept($l); $u = stream_socket_client("tcp://'
            . $targetHost . ':' . $targetPort . '", $e2, $s2, 5); if ($c && $u) { $pairs[(int)$c] = [$c, $u]; } continue; }'
            . 'foreach ($pairs as $k => [$a, $b]) { if ($sock === $a || $sock === $b) { $d = fread($sock, 65536);'
            . 'if ($d === "" || $d === false) { fclose($a); fclose($b); unset($pairs[$k]); } else { fwrite($sock === $a ? $b : $a, $d); } } } } }';
        $errors = $this->tempDir() . '/relay.log';
        $process = proc_open([PHP_BINARY, '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errors, 'a']], $pipes);
        $this->relays[] = $process;
        $up = fgets($pipes[1]);
        $this->assertSame("up\n", $up, 'the relay did not start: ' . @file_get_contents($errors));
        return $process;
    }

    public function testAProviderOutageFailsOpenAndReportsDegraded(): void
    {
        $lab = $this->lab('TINA4_TEST_REDIS_URL');
        $parts = parse_url($lab);
        $db = trim($parts['path'] ?? '', '/') ?: '0';
        $port = self::freePort();
        $relay = $this->relay($parts['host'], (int)$parts['port'], $port);
        $prefix = self::prefix();
        $client = ['X-Forwarded-For' => '198.51.100.50'];
        try {
            $server = $this->start(['TINA4_RATE_LIMIT' => '1', 'TINA4_RATE_WINDOW' => '60', 'TINA4_TRUSTED_PROXIES' => '127.0.0.1',
                'TINA4_RATE_LIMIT_URL' => "redis://127.0.0.1:{$port}/{$db}?prefix={$prefix}"]);
            $degraded = function (int $n) use ($server): bool {
                [$status, , $body] = $this->request($server['port'], 'GET', '/rl/degraded', ['X-Forwarded-For' => self::ip(150 + $n)]);
                $this->assertSame(200, $status);
                return json_decode($body, true)['degraded'];
            };
            [$status, $headers] = $this->request($server['port'], 'GET', '/rl/page', $client);
            $this->assertSame(200, $status);
            $this->assertSame('0', $headers['x-ratelimit-remaining']);
            $this->assertSame(429, $this->request($server['port'], 'GET', '/rl/page', $client)[0]);
            $this->assertFalse($degraded(0));

            $this->stopProcess($relay);
            usleep(200_000);
            for ($i = 0; $i < 3; $i++) {
                [$status, $headers] = $this->request($server['port'], 'GET', '/rl/page', $client);
                $this->assertSame(200, $status, 'an outage must let the request through');
                $this->assertSame([], self::rateHeaders($headers));
            }
            $this->assertTrue($degraded(1));
            $this->assertSame(1, substr_count((string)file_get_contents($server['log']), 'Rate-limit provider'), 'the outage diagnostic is bounded');

            $this->relay($parts['host'], (int)$parts['port'], $port);
            // Back on the same quota in Redis: the bucket is still empty, never a fresh memory one.
            $this->assertSame(429, $this->request($server['port'], 'GET', '/rl/page', $client)[0]);
            $this->assertFalse($degraded(2));
        } finally {
            $this->witnessDeletePrefix($lab, $prefix);
        }
    }
}
