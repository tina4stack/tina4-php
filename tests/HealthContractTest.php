<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * Health and readiness (ADR-0046) - the PHP runner for health_contract.json v3.
 *
 * tests/fixtures/health_contract.json is a byte-identical copy of
 * tina4-documentation/plan/v3/fixtures/health_contract.json. Its data sections
 * (paths, path_validation, transport, readiness) drive the cases below; the
 * case names are the fixture's, so scripts/audit-contract-fixtures.py finds them.
 *
 * No doubles. Every behavioural case boots the REAL built-in server in a child
 * process (tests/fixtures/health_contract_app.php) and talks to it over a REAL
 * loopback socket. Readiness probes hit the REAL lab PostgreSQL
 * (TINA4_TEST_PG_URL): a slow check is a real pg_sleep, an unreachable database
 * is a real closed port, and a hanging one is a real TCP listener that accepts
 * and never answers - which is exactly what a blackholed database is. The
 * registry and validator cases call pure functions with the fixture's data.
 *
 * The PostgreSQL bound under test lives in Tina4\Database\PostgresReadinessTrait
 * (libpq's non-blocking connect and query), the MySQL one in
 * MySQLAdapter::readinessProbe() (an async query polled with mysqli::poll()).
 *
 * PHP has no in-process concurrency, so the fixture's readiness-concurrency
 * invariant does not apply here; readiness.execution's single shared deadline
 * is proven instead (a check that would start after it never runs).
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Database\Database;
use Tina4\Health;
use Tina4\Readiness;
use Tina4\SystemRouteError;

class HealthContractTest extends TestCase
{
    private const SECRET = 'health-contract-test-secret-0123456789abcdef0123';
    private const SYSTEM_PATHS = ['/health', '/__health', '/ready', '/__ready'];

    /** @var array<string, mixed> */
    private static array $fixture = [];

    private string $tempDir = '';

    /** @var array<int, resource> Child processes this test started (killed by handle only). */
    private array $processes = [];

    /** @var array<int, resource> Listening sockets this test opened. */
    private array $listeners = [];

    public static function setUpBeforeClass(): void
    {
        self::$fixture = self::fixture();
    }

    /** @return array<string, mixed> */
    private static function fixture(): array
    {
        return json_decode((string)file_get_contents(__DIR__ . '/fixtures/health_contract.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tina4_health_contract_' . getmypid() . '_' . uniqid();
        mkdir($this->tempDir, 0755, true);
        Health::reset();
        Readiness::reset();
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
        $this->processes = [];
        foreach ($this->listeners as $listener) {
            if (is_resource($listener)) {
                fclose($listener);
            }
        }
        $this->listeners = [];
        $this->removeDir($this->tempDir);
        Health::reset();
        Readiness::reset();
    }

    // ── harness ─────────────────────────────────────────────────────────

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            is_dir($path) && !is_link($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private static function freePort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr(strrchr((string)stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        return $port;
    }

    /** A REAL listener that completes the TCP handshake and never answers. */
    private function blackhole(): int
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorString);
        $this->assertNotFalse($listener, "could not open a blackhole listener: {$errorString}");
        $this->listeners[] = $listener;
        return (int)substr(strrchr((string)stream_socket_get_name($listener, false), ':'), 1);
    }

    /** @return array<string, string> The child's environment: the host's basics plus $env. */
    private function childEnv(array $env): array
    {
        $base = [];
        foreach (['PATH', 'SystemRoot', 'SYSTEMROOT', 'WINDIR', 'TEMP', 'TMP', 'TMPDIR', 'HOME', 'USERPROFILE', 'COMSPEC'] as $name) {
            $value = getenv($name);
            if ($value !== false) {
                $base[$name] = $value;
            }
        }
        return array_merge($base, [
            'TINA4_NO_BROWSER' => 'true',
            'TINA4_OVERRIDE_CLIENT' => 'true',
            'TINA4_SUPPRESS' => 'true',
            'TINA4_AUTO_MIGRATE' => 'false',
            'TINA4_DEBUG' => 'false',
            'TINA4_SECRET' => self::SECRET,
            'TEST_HITS_FILE' => $this->hitsFile(),
        ], $env);
    }

    private function hitsFile(): string
    {
        return $this->tempDir . DIRECTORY_SEPARATOR . 'hits.txt';
    }

    /** @return array<int, string> Every record application code wrote. */
    private function hits(): array
    {
        return array_values(array_filter(explode("\n", (string)@file_get_contents($this->hitsFile()))));
    }

    /**
     * Boot the fixture app on the real built-in server and wait for it.
     *
     * @param array<string, string> $env Extra environment for the child
     * @return int The port it serves on
     */
    private function serve(array $env = []): int
    {
        $port = self::freePort();
        $log = $this->tempDir . DIRECTORY_SEPARATOR . 'server-' . $port . '.log';
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/health_contract_app.php', (string)$port, $this->tempDir],
            [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            dirname(__DIR__),
            $this->childEnv($env)
        );
        $this->assertIsResource($process, 'could not start the server');
        $this->processes[] = $process;
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline) {
            $socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $errorNumber, $errorString, 0.2);
            if ($socket !== false) {
                fclose($socket);
                return $port;
            }
            if (!proc_get_status($process)['running']) {
                break;
            }
            usleep(50000);
        }
        $this->fail("the server did not come up on {$port}:\n" . @file_get_contents($log));
    }

    /**
     * Run the app and require it to REFUSE to start; return what it printed.
     *
     * @param array<string, string> $env Extra environment for the child
     */
    private function bootMustFail(array $env): string
    {
        $port = self::freePort();
        $log = $this->tempDir . DIRECTORY_SEPARATOR . 'refused-' . $port . '.log';
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/health_contract_app.php', (string)$port, $this->tempDir],
            [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            dirname(__DIR__),
            $this->childEnv($env)
        );
        $this->assertIsResource($process);
        $deadline = microtime(true) + 30;
        $status = proc_get_status($process);
        while ($status['running'] && microtime(true) < $deadline) {
            usleep(50000);
            $status = proc_get_status($process);
        }
        if ($status['running']) {
            proc_terminate($process);
            proc_close($process);
            $this->fail('the server started although it must refuse to: ' . @file_get_contents($log));
        }
        proc_close($process);
        $output = (string)@file_get_contents($log);
        $this->assertNotSame(0, $status['exitcode'], "the boot did not fail:\n{$output}");
        return $output;
    }

    /**
     * One real HTTP/1.1 exchange over a fresh loopback connection.
     *
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function request(int $port, string $method, string $path, array $headers = [], float $timeout = 20): array
    {
        $socket = stream_socket_client("tcp://127.0.0.1:{$port}", $errorNumber, $errorString, 5);
        $this->assertNotFalse($socket, "connect to {$port} failed: {$errorString}");
        stream_set_timeout($socket, (int)$timeout);
        $head = "{$method} {$path} HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nConnection: close\r\nAccept: application/json\r\n";
        foreach ($headers as $name => $value) {
            $head .= "{$name}: {$value}\r\n";
        }
        $body = in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true) ? '{}' : '';
        if ($body !== '') {
            $head .= "Content-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\n";
        }
        fwrite($socket, $head . "\r\n" . $body);
        $raw = '';
        while (!feof($socket)) {
            $chunk = fread($socket, 65536);
            if ($chunk === false || ($chunk === '' && stream_get_meta_data($socket)['timed_out'])) {
                break;
            }
            $raw .= $chunk;
        }
        fclose($socket);
        [$rawHead, $rawBody] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        $lines = explode("\r\n", $rawHead);
        $this->assertMatchesRegularExpression('#^HTTP/\S+ \d{3}#', $lines[0] ?? '', "no HTTP answer from {$method} {$path}: {$raw}");
        $status = (int)substr($lines[0], 9, 3);
        $parsed = [];
        foreach (array_slice($lines, 1) as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $parsed[strtolower(trim($name))] = trim($value);
        }
        if (str_contains(strtolower($parsed['transfer-encoding'] ?? ''), 'chunked')) {
            $decoded = '';
            while ($rawBody !== '') {
                [$size, $rest] = array_pad(explode("\r\n", $rawBody, 2), 2, '');
                $length = hexdec(trim($size));
                if ($length === 0) {
                    break;
                }
                $decoded .= substr($rest, 0, $length);
                $rawBody = substr($rest, $length + 2);
            }
            $rawBody = $decoded;
        }
        return ['status' => $status, 'headers' => $parsed, 'body' => $rawBody];
    }

    /** @return array{0: int, 1: array<string, mixed>, 2: string} status, decoded body, raw body */
    private function ready(int $port, string $path = '/__ready'): array
    {
        $response = $this->request($port, 'GET', $path);
        $body = json_decode($response['body'], true);
        $this->assertIsArray($body, "{$path} answered no JSON object: {$response['body']}");
        return [$response['status'], $body, $response['body']];
    }

    private function pgUrl(): string
    {
        $url = getenv('TINA4_TEST_PG_URL');
        if ($url === false || $url === '') {
            $this->markTestSkipped('[needs:postgres] TINA4_TEST_PG_URL is not set');
        }
        return $url;
    }

    public function testTheRunnerReadsFixtureVersion3(): void
    {
        $this->assertSame(3, self::$fixture['version']);
        $this->assertSame('ADR-0046', self::$fixture['adr']);
    }

    // ── system-route-tier ───────────────────────────────────────────────

    public function testABlockingGlobalMiddlewareDoesNotRunOnHealthOrReady(): void
    {
        $port = $this->serve(['TEST_BLOCKING_MW' => '1']);
        // The middleware is live: an application path IS refused by it.
        $this->assertSame(503, $this->request($port, 'GET', '/some-page')['status']);
        $before = $this->hits();
        $this->assertContains('pre /some-page', $before);
        foreach (self::SYSTEM_PATHS as $path) {
            $response = $this->request($port, 'GET', $path);
            $this->assertSame(200, $response['status'], "{$path}: {$response['body']}");
        }
        $this->assertSame($before, $this->hits(), 'application middleware ran on a system route');
    }

    /** @return array<string, array{string}> */
    public static function conflicts(): array
    {
        return ['GET /health' => ['GET:/health'], 'POST /__ready' => ['POST:/__ready'], 'ANY /ready' => ['ANY:/ready']];
    }

    #[DataProvider('conflicts')]
    public function testAnExactApplicationRouteOnAReservedPathFailsStartup(string $conflict): void
    {
        $output = $this->bootMustFail(['TEST_CONFLICT' => $conflict]);
        $this->assertStringContainsString(explode(':', $conflict, 2)[1], $output);
        $this->assertStringContainsString('reserved', $output);
    }

    public function testAParameterisedCatchAllDoesNotShadowHealth(): void
    {
        $port = $this->serve();
        $this->assertSame('cms page about', $this->request($port, 'GET', '/about')['body']);
        foreach (['/health', '/__health', '/health/'] as $path) {
            $response = $this->request($port, 'GET', $path);
            $this->assertSame(200, $response['status'], $path);
            $this->assertSame('ok', json_decode($response['body'], true)['status'] ?? null, $response['body']);
        }
        $this->assertSame([], $this->ready($port, '/ready')[1]['checks']);
    }

    /**
     * The release job reads the version with a bare `require "Tina4/App.php"`
     * and no autoloader, so App's class constants may not reach into Health.
     */
    public function testAppPhpLoadsWithoutTheAutoloader(): void
    {
        $this->assertSame(Health::HEALTH_ALIAS, \Tina4\App::HEALTH_LEGACY_PATH);
        $this->assertSame(Health::HEALTH_DEFAULT, \Tina4\App::HEALTH_DEFAULT_PATH);
        $code = 'require ' . var_export(dirname(__DIR__) . '/Tina4/App.php', true) . '; echo \Tina4\App::$VERSION;';
        $process = proc_open([PHP_BINARY, '-n', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($process), $out . $err);
        $this->assertSame(\Tina4\App::$VERSION, $out);
    }

    // ── strict-path-validation ──────────────────────────────────────────

    public function testEveryInvalidPathInTheFixtureIsRefused(): void
    {
        foreach (['TINA4_HEALTH_PATH', 'TINA4_READINESS_PATH'] as $variable) {
            foreach (self::$fixture['path_validation']['invalid'] as $value) {
                try {
                    Health::resolvePaths([$variable => $value]);
                    $this->fail("{$variable}=" . var_export($value, true) . ' was accepted');
                } catch (SystemRouteError $error) {
                    $this->assertStringContainsString($variable, $error->getMessage());
                }
            }
        }
    }

    public function testEveryValidPathInTheFixtureIsAccepted(): void
    {
        foreach (self::$fixture['path_validation']['valid'] as $value) {
            $this->assertSame($value, Health::resolvePaths(['TINA4_HEALTH_PATH' => $value])['health']);
            if ($value !== Health::HEALTH_DEFAULT) {
                $this->assertSame($value, Health::resolvePaths(['TINA4_READINESS_PATH' => $value])['ready']);
            }
        }
        $this->assertSame(
            ['health' => '/__health', 'ready' => '/__ready'],
            Health::resolvePaths(['TINA4_HEALTH_PATH' => '', 'TINA4_READINESS_PATH' => '']),
            'an EMPTY variable selects the default'
        );
    }

    public function testACollidingReadinessPathIsRefused(): void
    {
        foreach (self::$fixture['path_validation']['collisions'] as $env) {
            try {
                Health::resolvePaths($env);
                $this->fail('a colliding configuration was accepted: ' . json_encode($env));
            } catch (SystemRouteError $error) {
                $this->assertMatchesRegularExpression('/TINA4_(HEALTH|READINESS)_PATH/', $error->getMessage());
            }
        }
    }

    public function testAnAliasNamedAsItsOwnPrimaryIsAllowed(): void
    {
        foreach (self::$fixture['path_validation']['allowed_overlaps'] as $env) {
            $paths = Health::resolvePaths($env);
            $this->assertSame($env['TINA4_HEALTH_PATH'] ?? '/__health', $paths['health']);
            $this->assertSame($env['TINA4_READINESS_PATH'] ?? '/__ready', $paths['ready']);
        }
    }

    public function testAnInvalidHealthPathFailsStartup(): void
    {
        $this->assertStringContainsString('TINA4_HEALTH_PATH', $this->bootMustFail(['TINA4_HEALTH_PATH' => '/health/']));
        $this->assertStringContainsString('TINA4_READINESS_PATH', $this->bootMustFail(['TINA4_READINESS_PATH' => 'ready']));
        $this->assertStringContainsString('TINA4_HEALTH_PATH', $this->bootMustFail(['TINA4_HEALTH_PATH' => '/ready']));
    }

    public function testADotenvHealthPathIsHonoured(): void
    {
        file_put_contents($this->tempDir . '/.env', "TINA4_HEALTH_PATH=/from-dotenv\nTINA4_READINESS_PATH=/ready-from-dotenv\n");
        $port = $this->serve();
        $response = $this->request($port, 'GET', '/from-dotenv');
        $this->assertSame(200, $response['status'], $response['body']);
        $this->assertSame('ok', json_decode($response['body'], true)['status']);
        $this->assertSame(200, $this->ready($port, '/ready-from-dotenv')[0]);
        // The default primary path is no longer a system path: the app's
        // catch-all answers it. The aliases survive.
        $this->assertSame('cms page __health', $this->request($port, 'GET', '/__health')['body']);
        $this->assertSame(200, $this->request($port, 'GET', '/health')['status']);
        $this->assertSame(200, $this->ready($port, '/ready')[0]);
    }

    public function testTheOperatingSystemWinsOverDotenv(): void
    {
        file_put_contents($this->tempDir . '/.env', "TINA4_HEALTH_PATH=/from-dotenv\n");
        $port = $this->serve(['TINA4_HEALTH_PATH' => '/from-os']);
        $this->assertSame(200, $this->request($port, 'GET', '/from-os')['status']);
        $this->assertSame('cms page from-dotenv', $this->request($port, 'GET', '/from-dotenv')['body']);
    }

    // ── transport-headers-and-methods ───────────────────────────────────

    public function testGetAndHeadCarryNoStoreAndNoValidators(): void
    {
        $transport = self::$fixture['transport'];
        $port = $this->serve(['TEST_BLOCKING_MW' => '1']);
        foreach (self::SYSTEM_PATHS as $path) {
            foreach ($transport['success_methods'] as $method) {
                // An If-None-Match a cache might send must never turn into a 304.
                $response = $this->request($port, $method, $path, ['If-None-Match' => '*']);
                $this->assertSame(200, $response['status'], "{$method} {$path}");
                foreach ($transport['required_headers'] as $name => $value) {
                    $this->assertSame($value, $response['headers'][strtolower($name)] ?? null, "{$method} {$path}");
                }
                foreach ($transport['forbidden_headers'] as $name) {
                    $this->assertArrayNotHasKey(strtolower($name), $response['headers'], "{$method} {$path}");
                }
                $this->assertStringStartsWith($transport['content_type'], $response['headers']['content-type'] ?? '');
                // Framework transport still applies: the request id and the security headers.
                $this->assertNotEmpty($response['headers']['x-request-id'] ?? '');
                $this->assertSame('nosniff', $response['headers']['x-content-type-options'] ?? null);
            }
        }
    }

    /**
     * The guard behind the system routes' missing validator, on an application
     * route: the response cache must never revalidate what it may not keep.
     */
    public function testTheAutoEtagSkipsAnyNoStoreResponse(): void
    {
        $port = $this->serve();
        $stored = $this->request($port, 'GET', '/etag/stored');
        $this->assertSame(200, $stored['status'], $stored['body']);
        $this->assertNotEmpty($stored['headers']['etag'] ?? '', 'the control lost its ETag, so this case proves nothing');
        $this->assertSame(304, $this->request($port, 'GET', '/etag/stored', ['If-None-Match' => $stored['headers']['etag']])['status']);

        foreach ([[], ['If-None-Match' => '*'], ['If-None-Match' => $stored['headers']['etag']]] as $headers) {
            $noStore = $this->request($port, 'GET', '/etag/no-store', $headers);
            $this->assertSame(200, $noStore['status'], json_encode($headers));
            $this->assertSame('no-store', $noStore['headers']['cache-control'] ?? null);
            $this->assertArrayNotHasKey('etag', $noStore['headers'], json_encode($headers));
            $this->assertSame($stored['body'], $noStore['body']);
        }
    }

    public function testHeadHasNoBody(): void
    {
        $port = $this->serve();
        foreach (self::SYSTEM_PATHS as $path) {
            $get = $this->request($port, 'GET', $path);
            $head = $this->request($port, 'HEAD', $path);
            $this->assertSame($get['status'], $head['status'], $path);
            $this->assertSame('', $head['body'], $path);
            $this->assertSame($get['headers']['content-type'], $head['headers']['content-type'] ?? null, $path);
        }
    }

    public function testOptionsAnswers204WithAllow(): void
    {
        $expected = self::$fixture['transport']['options'];
        $port = $this->serve(['TEST_BLOCKING_MW' => '1']);
        foreach (self::SYSTEM_PATHS as $path) {
            $response = $this->request($port, 'OPTIONS', $path);
            $this->assertSame($expected['status'], $response['status'], $path);
            $this->assertSame($expected['allow'], $response['headers']['allow'] ?? null, $path);
        }
        $this->assertSame([], $this->hits(), 'OPTIONS reached application middleware');
    }

    public function testOtherMethodsAnswer405WithAllow(): void
    {
        $transport = self::$fixture['transport'];
        // No blocking middleware, so a fall-through would reach the ANY catch-all and answer 200.
        $port = $this->serve();
        foreach (self::SYSTEM_PATHS as $path) {
            foreach ($transport['refused_methods'] as $method) {
                $response = $this->request($port, $method, $path);
                $this->assertSame($transport['refused_status'], $response['status'], "{$method} {$path}: {$response['body']}");
                $this->assertSame($transport['options']['allow'], $response['headers']['allow'] ?? null);
                $this->assertStringNotContainsString('cms page', $response['body'], "{$method} {$path} fell through to the application");
                $this->assertSame('METHOD_NOT_ALLOWED', json_decode($response['body'], true)['code'] ?? null, $response['body']);
            }
        }
    }

    // ── monotonic-uptime ────────────────────────────────────────────────

    public function testUptimeNeverDecreasesAcrossRequests(): void
    {
        $port = $this->serve();
        $seen = [];
        for ($round = 0; $round < 3; $round++) {
            foreach (['/health', '/__ready', '/__health', '/ready'] as $path) {
                $uptime = json_decode($this->request($port, 'GET', $path)['body'], true)['uptime'];
                $this->assertGreaterThanOrEqual(0, $uptime);
                $this->assertEquals(round($uptime, 2), $uptime, 'uptime is rounded to 2 decimals');
                $seen[] = $uptime;
            }
        }
        sleep(1);
        usleep(100000);
        $seen[] = json_decode($this->request($port, 'GET', '/health')['body'], true)['uptime'];
        $sorted = $seen;
        sort($sorted);
        $this->assertSame($sorted, $seen, 'uptime went backwards: ' . json_encode($seen));
        $this->assertGreaterThanOrEqual(1.0, end($seen) - $seen[0], 'uptime did not advance with real time: ' . json_encode($seen));
    }

    public function testRegisteringRoutesDoesNotResetUptime(): void
    {
        // Served in-process (no fork per request), so the routes registered by
        // one request are really in the table the next request is served from.
        $port = $this->serve(['TINA4_SERVE_FORK' => 'false']);
        sleep(1);
        usleep(200000);
        $before = json_decode($this->request($port, 'GET', '/health')['body'], true)['uptime'];
        $this->assertSame('registered', $this->request($port, 'GET', '/register-more')['body']);
        $this->assertSame('late', $this->request($port, 'GET', '/late/4')['body'], 'the runtime registration did not reach the serving process');
        $after = json_decode($this->request($port, 'GET', '/health')['body'], true)['uptime'];
        $this->assertGreaterThanOrEqual(1.0, $before);
        $this->assertGreaterThanOrEqual($before, $after);
    }

    // ── readiness-endpoint ──────────────────────────────────────────────

    public function testNoChecksIsReadyWithAnEmptyChecksObject(): void
    {
        $port = $this->serve();
        [$status, $body, $raw] = $this->ready($port);
        $this->assertSame(200, $status);
        $this->assertSame(self::$fixture['readiness_body']['keys'], array_keys($body));
        $this->assertSame('ok', $body['status']);
        $this->assertStringContainsString('"checks":{}', $raw, 'an empty checks must be the JSON object {}');
        $this->assertSame(self::$fixture['body']['framework']['php'], $body['framework']);
    }

    public function testAPassingCheckIsReady(): void
    {
        $port = $this->serve(['TEST_READY_MODES' => 'pass']);
        [$status, $body] = $this->ready($port);
        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame('ok', $body['status']);
        $this->assertSame(['alpha' => 'ok'], array_map(static fn(array $c) => $c['status'], $body['checks']));
    }

    public function testAFailingCheckIsNotReady(): void
    {
        $port = $this->serve(['TEST_READY_MODES' => 'pass,fail']);
        [$status, $body] = $this->ready($port);
        $this->assertSame(503, $status);
        $this->assertSame('error', $body['status']);
        $this->assertSame('error', $body['checks']['beta']['status']);
        $this->assertSame('ok', $body['checks']['alpha']['status']);
    }

    public function testAThrowingCheckIsNotReady(): void
    {
        $port = $this->serve(['TEST_READY_MODES' => 'throw']);
        [$status, $body] = $this->ready($port);
        $this->assertSame(503, $status);
        $this->assertSame('error', $body['checks']['gamma']['status']);
    }

    public function testAMalformedResultIsNotReady(): void
    {
        $port = $this->serve(['TEST_READY_MODES' => 'malformed,nullish']);
        [$status, $body] = $this->ready($port);
        $this->assertSame(503, $status);
        $this->assertSame('error', $body['checks']['delta']['status'], 'a string result passed');
        $this->assertSame('error', $body['checks']['epsilon']['status'], 'a null result passed');
    }

    public function testTheReadinessBodyIsExactSortedAndRedacted(): void
    {
        $port = $this->serve(['TEST_READY_MODES' => 'throw,malformed,fail,pass']);
        [$status, $body, $raw] = $this->ready($port);
        $this->assertSame(503, $status);
        $this->assertSame(self::$fixture['readiness_body']['keys'], array_keys($body));
        $this->assertSame(['alpha', 'beta', 'delta', 'gamma'], array_keys($body['checks']), $raw);
        foreach ($body['checks'] as $name => $check) {
            $this->assertSame(self::$fixture['readiness_body']['check_keys'], array_keys($check), $name);
            $this->assertContains($check['status'], self::$fixture['readiness_body']['check_status_values']);
            $this->assertIsInt($check['latency_ms']);
            $this->assertGreaterThanOrEqual(0, $check['latency_ms']);
        }
        foreach (['hunter2', 'db.internal', 'RuntimeException', 'Stack trace', '.php'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw, "readiness leaked {$secret}");
        }
    }

    public function testAFailedReadinessLeavesLivenessAt200(): void
    {
        $port = $this->serve(['TEST_READY_MODES' => 'fail,throw']);
        $this->assertSame(503, $this->ready($port)[0]);
        foreach (['/health', '/__health'] as $path) {
            $response = $this->request($port, 'GET', $path);
            $this->assertSame(200, $response['status']);
            $this->assertSame('ok', json_decode($response['body'], true)['status']);
        }
    }

    public function testTheCustomReadinessPathAndReadyAliasBothAnswer(): void
    {
        $port = $this->serve(['TINA4_READINESS_PATH' => '/ops/ready', 'TEST_READY_MODES' => 'fail']);
        foreach (['/ops/ready', '/ready'] as $path) {
            [$status, $body] = $this->ready($port, $path);
            $this->assertSame(503, $status, $path);
            $this->assertSame('error', $body['checks']['beta']['status'], $path);
        }
        $this->assertSame('cms page __ready', $this->request($port, 'GET', '/__ready')['body']);
    }

    public function testTheProductionAndDebugBodiesFollowAdr0078(): void
    {
        $port = $this->serve();
        $this->assertSame(self::$fixture['body']['keys'], array_keys(json_decode($this->request($port, 'GET', '/health')['body'], true)));
        $this->assertSame(self::$fixture['readiness_body']['keys'], array_keys($this->ready($port)[1]));

        $debugPort = $this->serve(['TINA4_DEBUG' => 'true', 'TINA4_SERVE_FORK' => 'false']);
        $health = json_decode($this->request($debugPort, 'GET', '/health')['body'], true);
        $this->assertSame(self::$fixture['body']['debug_keys'], array_keys($health));
        $this->assertSame(\Tina4\App::$VERSION, $health['version']);
        $this->assertSame(self::$fixture['readiness_body']['debug_keys'], array_keys($this->ready($debugPort)[1]));
    }

    // ── readiness-registry (the registry itself; no I/O to double) ──────

    public function testADuplicateNameFailsRegistration(): void
    {
        Readiness::register('database', static fn() => true);
        try {
            Readiness::register('database', static fn() => false);
            $this->fail('a duplicate name replaced the first check');
        } catch (\InvalidArgumentException $error) {
            $this->assertStringContainsString('already registered', $error->getMessage());
        }
        [$ready] = Readiness::run(1.0);
        $this->assertTrue($ready, 'the first check must still stand');
    }

    public function testAnInvalidNameFailsRegistration(): void
    {
        foreach (self::$fixture['readiness']['invalid_names'] as $name) {
            try {
                Readiness::register($name, static fn() => true);
                $this->fail('an invalid name was accepted: ' . var_export($name, true));
            } catch (\InvalidArgumentException) {
                // refused, as it must be
            }
        }
        foreach (self::$fixture['readiness']['valid_names'] as $name) {
            Readiness::register($name, static fn() => true);
        }
        $names = self::$fixture['readiness']['valid_names'];
        sort($names, SORT_STRING);
        $this->assertSame($names, array_column(Readiness::list(), 'name'));
    }

    public function testUnregisterDowngradesACheck(): void
    {
        Readiness::registerFramework('database', static fn() => true);
        $this->assertTrue(Readiness::unregister('database'));
        Readiness::registerFramework('database', static fn() => true);
        $this->assertSame([], Readiness::list(), 'a downgraded framework check came back');
        $this->assertFalse(Readiness::unregister('database'));

        Readiness::register('payments', static fn() => true);
        $this->assertTrue(Readiness::unregister('payments'));
        Readiness::register('payments', static fn() => true);
        $this->assertSame([['name' => 'payments', 'owner' => 'application']], Readiness::list());
    }

    public function testClearingApplicationChecksKeepsFrameworkChecks(): void
    {
        Readiness::registerFramework('database', static fn() => true);
        Readiness::register('payments', static fn() => true);
        Readiness::clearApplicationChecks();
        $this->assertSame([['name' => 'database', 'owner' => 'framework']], Readiness::list());
    }

    public function testAnUnregisteredDeadDatabaseNoLongerWithdrawsTraffic(): void
    {
        $this->pgUrl();
        $port = $this->serve([
            'TEST_READY_MODES' => 'dead_db,unregister_db',
            'TEST_DEAD_URL' => 'postgres://tina4:tina4@127.0.0.1:' . self::freePort() . '/gone',
        ]);
        [$status, $body] = $this->ready($port);
        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame([], $body['checks']);
    }

    // ── readiness-deadline ──────────────────────────────────────────────

    /**
     * The engines whose driver lets the probe bound a connect into a blackhole,
     * each gated on the lab variable that says its driver is provisioned.
     *
     * @return array<string, array{string, string}>
     */
    public static function blackholedEngines(): array
    {
        return ['postgres' => ['postgres', 'TINA4_TEST_PG_URL'], 'mysql' => ['mysql', 'TINA4_TEST_MYSQL_URL']];
    }

    /** The framework database check against a REAL listener that never answers. */
    #[DataProvider('blackholedEngines')]
    public function testAHangingCheckIsBoundedByTheReadinessTimeout(string $scheme, string $gate): void
    {
        $url = getenv($gate);
        if ($url === false || $url === '') {
            $this->markTestSkipped("[needs:{$scheme}] {$gate} is not set");
        }
        $hole = $this->blackhole();
        $port = $this->serve([
            'TEST_READY_MODES' => 'dead_db',
            'TINA4_READINESS_TIMEOUT' => '1.5',
            'TEST_DEAD_URL' => "{$scheme}://tina4:tina4@127.0.0.1:{$hole}/hangs",
        ]);
        $started = microtime(true);
        [$status, $body] = $this->ready($port);
        $elapsed = microtime(true) - $started;
        $this->assertSame(503, $status, json_encode($body));
        $this->assertSame('error', $body['checks']['database']['status']);
        $this->assertGreaterThanOrEqual(1.3, $elapsed, 'the probe gave up before the deadline');
        $this->assertLessThan(3.0, $elapsed, sprintf('a blackholed database held readiness for %.2fs against a 1.5s deadline: %s', $elapsed, json_encode($body)));
        $this->assertGreaterThanOrEqual(1300, $body['checks']['database']['latency_ms']);
        $this->assertSame(200, $this->request($port, 'GET', '/health', [], 5)['status']);
    }

    /**
     * An ESTABLISHED connection whose server then stops answering (a real TCP
     * proxy that freezes): the probe's statement is bounded, not only its connect.
     */
    #[DataProvider('blackholedEngines')]
    public function testAnEstablishedConnectionThatStopsAnsweringIsBounded(string $scheme, string $gate): void
    {
        $url = getenv($gate);
        if ($url === false || $url === '') {
            $this->markTestSkipped("[needs:{$scheme}] {$gate} is not set");
        }
        $target = parse_url($url);
        $proxyPort = self::freePort();
        $freeze = $this->tempDir . DIRECTORY_SEPARATOR . 'freeze';
        $proxy = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/tcp_freeze_proxy.php', (string)$proxyPort, $target['host'], (string)$target['port'], $freeze],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($proxy);
        $this->processes[] = $proxy;
        $this->assertSame("listening\n", fgets($pipes[1]), 'the proxy did not start');

        $proxied = sprintf('%s://%s:%s@127.0.0.1:%d%s', $scheme, $target['user'], $target['pass'], $proxyPort, $target['path']);
        // No fork per request, so the probe reuses the connection the app opened at boot.
        $port = $this->serve(['TEST_READY_MODES' => 'live_db', 'TEST_LIVE_URL' => $proxied, 'TINA4_READINESS_TIMEOUT' => '1.5', 'TINA4_SERVE_FORK' => 'false']);
        $this->assertSame(200, $this->ready($port)[0], 'the database was not reachable through the proxy');

        touch($freeze);
        usleep(400000);
        $started = microtime(true);
        [$status, $body] = $this->ready($port);
        $elapsed = microtime(true) - $started;
        $this->assertSame(503, $status, json_encode($body));
        $this->assertSame('error', $body['checks']['database']['status']);
        $this->assertLessThan(3.0, $elapsed, sprintf('a frozen connection held readiness for %.2fs against a 1.5s deadline', $elapsed));
        // The next probe opens a fresh connection into the same blackhole: bounded too.
        $started = microtime(true);
        [$status, $body] = $this->ready($port);
        $elapsed = microtime(true) - $started;
        $this->assertSame(503, $status);
        $this->assertLessThan(3.0, $elapsed, sprintf('a fresh connection into the frozen proxy held readiness for %.2fs: %s', $elapsed, json_encode($body)));
        $this->assertSame(200, $this->request($port, 'GET', '/health', [], 5)['status']);
    }

    /**
     * readiness.execution: one deadline for the whole run. A real pg_sleep(2)
     * overruns a 1.5s deadline, and the checks after it never start.
     */
    public function testACheckThatWouldStartAfterTheDeadlineDoesNotRun(): void
    {
        $port = $this->serve([
            'TEST_READY_MODES' => 'pg_sleep',
            'TEST_PG_URL' => $this->pgUrl(),
            'TINA4_READINESS_TIMEOUT' => '1.5',
        ]);
        $started = microtime(true);
        [$status, $body] = $this->ready($port);
        $elapsed = microtime(true) - $started;
        $this->assertSame(503, $status, json_encode($body));
        $this->assertSame(['a_slow', 'b_after', 'database'], array_keys($body['checks']));
        $this->assertSame('error', $body['checks']['a_slow']['status'], 'a check that finished after the deadline passed');
        $this->assertGreaterThanOrEqual(1900, $body['checks']['a_slow']['latency_ms']);
        $this->assertSame(['status' => 'error', 'latency_ms' => 0], $body['checks']['b_after']);
        $this->assertSame(['status' => 'error', 'latency_ms' => 0], $body['checks']['database']);
        $this->assertNotContains('b_after ran', $this->hits(), 'a check started after the deadline');
        $this->assertLessThan(3.5, $elapsed, sprintf("%.2fs: %s", $elapsed, json_encode($body)));
    }

    public function testEveryInvalidTimeoutInTheFixtureIsRefused(): void
    {
        foreach (self::$fixture['readiness']['timeout_invalid'] as $value) {
            try {
                Health::resolveTimeout(['TINA4_READINESS_TIMEOUT' => $value]);
                $this->fail("TINA4_READINESS_TIMEOUT={$value} was accepted");
            } catch (SystemRouteError $error) {
                $this->assertStringContainsString('TINA4_READINESS_TIMEOUT', $error->getMessage());
            }
        }
    }

    public function testEveryValidTimeoutInTheFixtureIsAccepted(): void
    {
        foreach (self::$fixture['readiness']['timeout_valid'] as $value) {
            $this->assertSame((float)$value, Health::resolveTimeout(['TINA4_READINESS_TIMEOUT' => $value]));
        }
        $this->assertSame((float)self::$fixture['readiness']['timeout_default_seconds'], Health::resolveTimeout([]));
    }

    public function testAnInvalidReadinessTimeoutFailsStartup(): void
    {
        $this->assertStringContainsString('TINA4_READINESS_TIMEOUT', $this->bootMustFail(['TINA4_READINESS_TIMEOUT' => 'abc']));
        $this->assertStringContainsString('TINA4_READINESS_TIMEOUT', $this->bootMustFail(['TINA4_READINESS_TIMEOUT' => '0']));
    }

    // ── readiness-database ──────────────────────────────────────────────

    public function testAnOpenDatabaseRegistersADatabaseCheck(): void
    {
        $this->assertSame([], Readiness::list());
        $database = Database::create('sqlite::memory:');
        try {
            $this->assertSame([['name' => 'database', 'owner' => 'framework']], Readiness::list());
            [$ready, $checks] = Readiness::run(5.0);
            $this->assertTrue($ready);
            $this->assertSame('ok', $checks['database']['status']);
        } finally {
            $database->close();
        }
    }

    public function testAReachableDatabaseIsReady(): void
    {
        $port = $this->serve(['TEST_READY_MODES' => 'live_db', 'TEST_LIVE_URL' => $this->pgUrl()]);
        [$status, $body] = $this->ready($port);
        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame(['database'], array_keys($body['checks']));
        $this->assertSame('ok', $body['checks']['database']['status']);
        // A second probe reuses the connection and is just as healthy.
        $this->assertSame(200, $this->ready($port)[0]);
    }

    public function testAnUnreachableDatabaseIsNotReady(): void
    {
        $this->pgUrl();
        $port = $this->serve([
            'TEST_READY_MODES' => 'dead_db',
            'TEST_DEAD_URL' => 'postgres://tina4:tina4@127.0.0.1:' . self::freePort() . '/gone',
        ]);
        [$status, $body, $raw] = $this->ready($port);
        $this->assertSame(503, $status, $raw);
        $this->assertSame('error', $body['checks']['database']['status']);
        foreach (['127.0.0.1', 'gone', 'tina4:tina4'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
        }
        // Liveness is not readiness: a dead database never restarts the pod.
        $this->assertSame(200, $this->request($port, 'GET', '/health')['status']);
    }

    public function testAClosedDatabaseIsNotProbed(): void
    {
        $this->pgUrl();
        // A pool connects lazily, so this opens against a port nobody listens on.
        $dead = Database::create('postgres://tina4:tina4@127.0.0.1:' . self::freePort() . '/gone', pool: 1);
        [$ready, $checks] = Readiness::run(5.0);
        $this->assertFalse($ready, 'the control: an open dead database must fail the probe');
        $this->assertSame('error', $checks['database']['status']);

        $dead->close();
        [$ready, $checks] = Readiness::run(5.0);
        $this->assertTrue($ready, 'a closed database was probed');
        $this->assertSame('ok', $checks['database']['status']);
    }

    // ── readiness-during-shutdown ───────────────────────────────────────

    /**
     * Send one keep-alive request on an open connection and read exactly its answer.
     *
     * @param resource $socket
     * @return array{status: int, body: string} An empty body and status 0 when the connection closed unanswered
     */
    private function exchange($socket, string $path): array
    {
        fwrite($socket, "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: keep-alive\r\nAccept: application/json\r\n\r\n");
        $raw = '';
        while (!str_contains($raw, "\r\n\r\n")) {
            $chunk = fread($socket, 65536);
            if ($chunk === false || $chunk === '') {
                return ['status' => 0, 'body' => $raw];
            }
            $raw .= $chunk;
        }
        [$head, $body] = explode("\r\n\r\n", $raw, 2);
        $this->assertSame(1, preg_match('/^content-length:\s*(\d+)/mi', $head, $length), "no Content-Length: {$head}");
        while (strlen($body) < (int)$length[1]) {
            $chunk = fread($socket, 65536);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $body .= $chunk;
        }
        return ['status' => (int)substr($head, 9, 3), 'body' => $body];
    }

    /**
     * ADR-0047 x ADR-0046: from the moment a graceful shutdown starts, readiness
     * answers 503 with no checks run while an in-flight request still drains, and
     * liveness stays 200.
     *
     * The listener closes at QUIESCING, so the probe rides a connection the
     * server accepted BEFORE the signal - how a load balancer's pooled
     * health-check connection meets a draining instance. Only the fork-per-request
     * server can show it: there the in-flight request runs in a child while the
     * server process answers the probe. A serial server is busy inside the very
     * request it drains, and PHP has no second thread to answer on, so its
     * listener's refusal is what withdraws it (readiness.draining allows both).
     */
    public function testReadinessIsNotReadyWhileShutdownDrains(): void
    {
        if (!function_exists('posix_kill') || !function_exists('pcntl_fork')) {
            $this->markTestSkipped('[needs:os=posix] only the fork-per-request server can answer a probe while a request '
                . 'drains, and it needs pcntl_fork() and a real SIGTERM, which Windows does not have');
        }
        $port = $this->serve(['TEST_READY_MODES' => 'pass', 'TINA4_SHUTDOWN_TIMEOUT' => '20', 'TINA4_SERVE_FORK' => 'true']);
        $process = end($this->processes);
        [$status, $body] = $this->ready($port);
        $this->assertSame(200, $status, 'the control: a running instance with a passing check is ready');
        $this->assertSame(['alpha'], array_keys($body['checks']));

        // Two connections the server accepts before the signal, idle until after it.
        $probe = stream_socket_client("tcp://127.0.0.1:{$port}", $errorNumber, $errorString, 5);
        $live = stream_socket_client("tcp://127.0.0.1:{$port}", $errorNumber, $errorString, 5);
        $this->assertNotFalse($probe, $errorString);
        $this->assertNotFalse($live, $errorString);
        stream_set_timeout($probe, 10);
        stream_set_timeout($live, 10);

        $slow = stream_socket_client("tcp://127.0.0.1:{$port}", $errorNumber, $errorString, 5);
        $this->assertNotFalse($slow, $errorString);
        fwrite($slow, "GET /slow HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
        $deadline = microtime(true) + 10;
        while (!in_array('slow started', $this->hits(), true) && microtime(true) < $deadline) {
            usleep(20000);
        }
        $this->assertContains('slow started', $this->hits(), 'the slow request never reached its handler');

        $pid = (int)proc_get_status($process)['pid'];
        $this->assertTrue(posix_kill($pid, \PosixSignal::TERM), "could not SIGTERM pid {$pid}");
        usleep(500000);
        $this->assertFalse(
            @stream_socket_client("tcp://127.0.0.1:{$port}", $errorNumber, $errorString, 1),
            'the listener must stop accepting at the signal'
        );

        $during = $this->exchange($probe, '/__ready');
        $this->assertSame(503, $during['status'], 'a draining instance must not be ready: ' . $during['body']);
        $this->assertSame(self::$fixture['readiness_body']['keys'], array_keys(json_decode($during['body'], true)));
        $this->assertStringContainsString('"status":"error"', $during['body']);
        $this->assertStringContainsString('"checks":{}', $during['body'], 'the checks must not run while draining');
        $this->assertSame(503, $this->exchange($probe, '/ready')['status'], 'the same connection answers the next probe');
        $this->assertSame(200, $this->exchange($live, '/health')['status'], 'a draining process is still alive');

        stream_set_blocking($slow, false);
        $this->assertSame('', (string)fread($slow, 65536), 'the probe must be answered while the request is still in flight');
        $this->assertFalse(feof($slow));
        stream_set_blocking($slow, true);
        stream_set_timeout($slow, 30);
        $answer = stream_get_contents($slow);
        $this->assertStringStartsWith('HTTP/1.1 200', (string)$answer);
        $this->assertStringEndsWith('drained', (string)$answer, 'the in-flight request must drain');
        fclose($slow);
        fclose($probe);
        fclose($live);

        $deadline = microtime(true) + 30;
        while (($state = proc_get_status($process))['running'] && microtime(true) < $deadline) {
            usleep(50000);
        }
        $this->assertFalse($state['running'], 'the server did not exit after the drain');
        $this->assertSame(0, $state['exitcode']);
    }

    // ── readiness-rate-limit ────────────────────────────────────────────

    /**
     * ADR-0046 decision D x ADR-0049: a shared rate-limit provider is an activated
     * dependency. While it is unreachable the limiter fails open and reports
     * degraded, and readiness withdraws the instance. The outage is REAL: the lab
     * Redis sits behind a real TCP relay process, and the relay is terminated. The
     * check reads the flag only, so the probe answers at once.
     */
    public function testADegradedRateLimitProviderIsNotReady(): void
    {
        $lab = \ServiceEnv::redisUrl();
        if (!\ServiceEnv::reachable($lab)) {
            $this->markTestSkipped('[needs:redis] redis not reachable at ' . \ServiceEnv::host($lab) . ':'
                . \ServiceEnv::port($lab) . ' (TINA4_TEST_REDIS_URL)');
        }
        $parts = parse_url($lab);
        $db = trim($parts['path'] ?? '', '/') ?: '0';
        $relayPort = self::freePort();
        [$relay, $up] = \TcpRelay::start($parts['host'], (int)$parts['port'], $relayPort, $this->tempDir . '/relay.log');
        $this->assertIsResource($relay, 'the relay did not start');
        $this->processes[] = $relay;
        $this->assertSame("up\n", $up, 'the relay did not start: ' . @file_get_contents($this->tempDir . '/relay.log'));

        $port = $this->serve(['TINA4_RATE_LIMIT' => '1000', 'TINA4_RATE_WINDOW' => '60',
            'TINA4_RATE_LIMIT_URL' => "redis://127.0.0.1:{$relayPort}/{$db}?prefix=t46-" . bin2hex(random_bytes(4))]);
        [$status, $body] = $this->ready($port);
        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame('ok', $body['checks']['rate_limit']['status'] ?? null, json_encode($body));
        $this->assertSame(200, $this->request($port, 'GET', '/a-page')['status']);

        proc_terminate($relay);
        proc_close($relay);
        usleep(200000);
        $this->assertSame(200, $this->request($port, 'GET', '/a-page')['status'], 'the limiter fails open');
        $started = microtime(true);
        [$status, $body, $raw] = $this->ready($port);
        $elapsed = microtime(true) - $started;
        $this->assertSame(503, $status, $raw);
        $this->assertSame('error', $body['checks']['rate_limit']['status'] ?? null, $raw);
        $this->assertLessThan(1.0, $elapsed, 'the rate_limit check made a network call');
        $this->assertStringNotContainsString((string)$relayPort, $raw);
        $this->assertSame(200, $this->request($port, 'GET', '/health')['status'], 'a degraded limiter never restarts the pod');
    }

    // ── dockerfile-healthcheck ──────────────────────────────────────────

    /**
     * The Dockerfiles that run a server, and the template `tina4php init`
     * writes. The dockers/* toolchain images run no server (no EXPOSE, no
     * CMD); a /health probe there could only ever fail, so they carry none,
     * and the moment one starts serving this case demands its HEALTHCHECK.
     *
     * @return array<string, array{string}>
     */
    public static function shippedDockerfiles(): array
    {
        $root = dirname(__DIR__);
        $cases = [];
        foreach (array_merge([$root . '/Dockerfile', $root . '/example/Dockerfile'], glob($root . '/dockers/*/Dockerfile') ?: []) as $file) {
            $cases[substr($file, strlen($root) + 1)] = [(string)file_get_contents($file)];
        }
        $cli = (string)file_get_contents($root . '/bin/tina4php');
        preg_match("/<<<'DOCKERFILE'\n(.*?)\nDOCKERFILE;/s", $cli, $match);
        $cases['bin/tina4php init template'] = [$match[1] ?? ''];
        return $cases;
    }

    #[DataProvider('shippedDockerfiles')]
    public function testEveryShippedDockerfileHasOneHealthcheckOnHealth(string $dockerfile): void
    {
        // Instructions, with backslash continuations joined into one logical line.
        $lines = array_map('trim', explode("\n", str_replace(["\\\r\n", "\\\n"], ' ', $dockerfile)));
        $instructions = array_values(array_filter($lines, static fn(string $l) => $l !== '' && $l[0] !== '#'));
        $checks = array_values(array_filter($instructions, static fn(string $l) => stripos($l, 'HEALTHCHECK') === 0));
        $serves = (bool)array_filter($instructions, static fn(string $l) => preg_match('/^(EXPOSE|CMD)\b/i', $l) === 1);
        if (!$serves) {
            $this->assertCount(0, $checks, 'an image that runs no server cannot pass a /health probe');
            $this->assertNotSame('', $dockerfile);
            return;
        }
        $this->assertCount(1, $checks, 'exactly one HEALTHCHECK');
        $check = $checks[0];
        foreach (['--interval=30s', '--timeout=3s', '--start-period=10s', '--retries=3'] as $option) {
            $this->assertStringContainsString($option, $check);
        }
        $this->assertStringNotContainsString('curl', $check, 'the runtime-native probe needs no extra tool');
        $this->assertStringNotContainsString('wget', $check);
        $this->assertStringContainsString('/health ', $check);
        $this->assertStringNotContainsString('/__health', $check);
        preg_match('/^EXPOSE\s+(\d+)/mi', $dockerfile, $expose);
        $this->assertNotEmpty($expose, 'a serving image declares its port');
        $this->assertStringContainsString("'127.0.0.1',{$expose[1]},", $check, 'the probe targets the image port on loopback');

        // The probe is exec-form JSON whose PHP accepts only a 2xx status line.
        $this->assertSame(1, preg_match('/CMD\s+(\[.*\])\s*$/', $check, $exec));
        $argv = json_decode($exec[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['php', '-r'], array_slice($argv, 0, 2));
        $this->assertSame(1, preg_match("/preg_match\\('(#[^']+#)'/", $argv[2], $pattern));
        $this->assertSame(1, preg_match($pattern[1], "HTTP/1.1 200 OK\r\n"));
        $this->assertSame(1, preg_match($pattern[1], "HTTP/1.0 204 No Content\r\n"));
        foreach (["HTTP/1.1 404 Not Found\r\n", "HTTP/1.1 503 Service Unavailable\r\n", "HTTP/1.1 301 Moved\r\n", ''] as $line) {
            $this->assertSame(0, preg_match($pattern[1], $line), "the probe accepted '{$line}'");
        }
        // A hard client bound below Docker's 3s: 1s connect plus a 1.5s read.
        $this->assertStringContainsString(',1);', $argv[2]);
        $this->assertStringContainsString('stream_set_timeout($s,1,500000)', $argv[2]);
    }
}
