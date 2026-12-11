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
 * CORS - the runner for cors_contract.json (ADR-0018, ADR-0048, ADR-0066).
 *
 * tina4-documentation/plan/v3/fixtures/cors_contract.json names these cases; the
 * Python, Ruby and Node suites carry the same names.
 *
 *  - deny by default: no policy grants nobody; an allow-list grants only its own;
 *  - a same-origin request (Origin equals the request's own scheme + host) is
 *    neither warned about nor granted anything - with or without a policy;
 *  - the warning for a refused origin names it, says how to add THAT origin
 *    and never advises '*';
 *  - refusals are remembered by REASON, never by origin (bounded diagnostics),
 *    and under the forking socket server across request children too;
 *  - ADR-0048 (accepted 2026-12-08): a default app applies the policy with no
 *    Router::use(); '*' with credentials stops startup naming both settings; an
 *    allowed actual response exposes X-Request-ID (configurable), a preflight
 *    and a refusal expose nothing; one policy is resolved after .env loads and
 *    validated, so every policy.invalid vector in the fixture stops boot naming
 *    its key, every policy.valid vector boots and grants as listed, and
 *    changing the environment after startup changes nothing.
 *
 * The app registers NO CORS middleware: App::start() does (ADR-0048). The
 * fixture is a byte-identical copy (tests/fixtures/cors_contract.json); the
 * startup vectors are read from it, not copied into this file.
 *
 * NO MOCKS: every case boots a fresh Tina4 socket server (so the warn-once
 * ledger starts empty), sends real HTTP, reads the server's REAL log output and
 * reads the ledger back from a route running inside that same server.
 */

use PHPUnit\Framework\TestCase;

class CorsContractTest extends TestCase
{
    private const ALLOWED = 'https://allowed.example';
    private const OTHER = 'https://other.example';
    private const REASONS = ['unconfigured', 'denied', 'wildcard-credentials'];

    private const CORS_KEYS = [
        'TINA4_CORS_ORIGINS', 'TINA4_CORS_METHODS', 'TINA4_CORS_HEADERS',
        'TINA4_CORS_EXPOSE_HEADERS', 'TINA4_CORS_CREDENTIALS', 'TINA4_CORS_MAX_AGE',
    ];

    private string $projectDir = '';
    private ?TestServer $server = null;

    /** @return array<string, mixed> the fixture's policy block */
    private static function policy(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/cors_contract.json'), true)['policy'];
    }

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/tina4-cors-contract-' . bin2hex(random_bytes(6));
        mkdir($this->projectDir . '/src/routes', 0777, true);
        $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
        file_put_contents(
            $this->projectDir . '/index.php',
            "<?php\nrequire {$autoload};\n"
            . "(new \\Tina4\\App(basePath: __DIR__))->run('127.0.0.1', (int) \$argv[1]);\n"
        );
        file_put_contents($this->projectDir . '/src/routes/cors_contract.php', <<<'PHP'
<?php
\Tina4\Router::post('/cors-contract/save', function ($request, $response) {
    return $response->json(['saved' => true]);
})->noAuth();
\Tina4\Router::get('/cors-contract/ledger', function ($request, $response) {
    return $response->json([
        'keys' => \Tina4\Middleware\CorsMiddleware::warnedReasons(),
        'shared' => method_exists(\Tina4\Middleware\CorsMiddleware::class, 'sharedLedgerPath')
            ? \Tina4\Middleware\CorsMiddleware::sharedLedgerPath() : null,
        'pid' => getmypid(),
    ]);
});
\Tina4\Router::post('/cors-contract/environ', function ($request, $response) {
    // Rewrites the process environment AFTER startup, every way PHP holds it.
    // The policy must not follow it.
    foreach (['TINA4_CORS_ORIGINS' => 'https://other.example', 'TINA4_CORS_EXPOSE_HEADERS' => 'X-Changed'] as $key => $value) {
        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }
    return $response->json(['changed' => true]);
})->noAuth();
PHP);
    }

    protected function tearDown(): void
    {
        $this->stop();
        if ($this->projectDir !== '' && is_dir($this->projectDir)) {
            exec('rm -rf ' . escapeshellarg($this->projectDir));
        }
    }

    private function stop(): void
    {
        $this->server?->stop();
        $this->server = null;
    }

    /** The environment every child server starts from, with no CORS setting. */
    private static function childEnv(): array
    {
        return [
            ...\ChildEnv::platform(), 'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'TMPDIR' => sys_get_temp_dir(),
            'TINA4_DEBUG' => 'false',
            'TINA4_SECRET' => 'cors-contract-php-secret-0123456789abcdef',
            'TINA4_OVERRIDE_CLIENT' => 'true',
            'TINA4_SUPPRESS' => 'true',
            'TINA4_NO_BROWSER' => 'true',
            'TINA4_AUTO_MIGRATE' => 'false',
            'TINA4_LOG_LEVEL' => 'DEBUG',
            'TINA4_RATE_LIMIT' => '100000',
        ];
    }

    /** Start a fresh server with TINA4_CORS_ORIGINS set (or unset when null). */
    private function serve(?string $origins, array $extra = []): string
    {
        $this->stop();
        $env = self::childEnv();
        if ($origins !== null) {
            $env['TINA4_CORS_ORIGINS'] = $origins;
        }
        $this->server = TestServer::startScript($this->projectDir . '/index.php', [], array_merge($env, $extra), $this->projectDir);
        return $this->server->base();
    }

    /**
     * Start the app with $env and wait for it to stop on its own.
     *
     * @return array{code: ?int, output: string, listened: bool} a server that
     *   starts is a failure of the case, so it is killed after 30 s (code null)
     */
    private function bootExpectingRefusal(array $env): array
    {
        $port = self::freePort();
        $log = tempnam(sys_get_temp_dir(), 'tina4-cors-boot-');
        $childEnv = array_merge(self::childEnv(), $env);
        if (PHP_OS_FAMILY === 'Windows') {
            $childEnv = array_replace(array_diff_key(getenv(), array_flip(self::CORS_KEYS)), $childEnv);
        }
        $proc = proc_open(
            [PHP_BINARY, '-d', 'error_log=', $this->projectDir . '/index.php', (string) $port],
            [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes, $this->projectDir, $childEnv
        );
        $this->assertIsResource($proc);
        $code = null;
        $listened = false;
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline) {
            $client = @stream_socket_client("tcp://127.0.0.1:{$port}", $e1, $e2, 0.1);
            if ($client !== false) {
                fclose($client);
                $listened = true;
            }
            $status = proc_get_status($proc);
            if (!$status['running']) {
                $code = $status['exitcode'];
                break;
            }
            usleep(100_000);
        }
        if ($code === null) {
            proc_terminate($proc, 9);
        }
        proc_close($proc);
        $output = (string) file_get_contents($log);
        @unlink($log);
        return ['code' => $code, 'output' => $output, 'listened' => $listened];
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        return (int) substr((string) strrchr((string) $name, ':'), 1);
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private static function request(string $url, string $method, array $headers = []): array
    {
        $lines = ['Content-Type: application/json', 'Connection: close'];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }
        $context = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $lines), 'content' => $method === 'POST' ? '{}' : '',
            'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 15,
        ]]);
        $body = (string) @file_get_contents($url, false, $context);
        $status = 0;
        $parsed = [];
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];
            } elseif (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $parsed[strtolower(trim($name))] = trim($value);
            }
        }
        return ['status' => $status, 'headers' => $parsed, 'body' => $body];
    }

    private static function post(string $base, string $origin, string $path = '/cors-contract/save'): array
    {
        return self::request($base . $path, 'POST', ['Origin' => $origin]);
    }

    private static function preflight(string $base, string $origin): array
    {
        return self::request($base . '/cors-contract/save', 'OPTIONS', ['Origin' => $origin, 'Access-Control-Request-Method' => 'POST']);
    }

    /** @return list<string> the server's CORS warning lines (every one starts "CORS:") */
    private function corsWarnings(): array
    {
        usleep(200_000);
        return array_values(array_filter(
            preg_split('/\R/', $this->server->log()) ?: [],
            static fn(string $line): bool => str_contains($line, 'CORS:')
        ));
    }

    /** @return list<string> */
    private static function accessControl(array $reply): array
    {
        return array_values(array_filter(array_keys($reply['headers']), static fn(string $name): bool => str_starts_with($name, 'access-control-')));
    }

    public function testACrossOriginRequestIsDeniedByDefault(): void
    {
        $reply = self::post($this->serve(null), self::OTHER);
        $this->assertSame(200, $reply['status'], 'CORS never refuses on the server - the browser enforces it');
        $this->assertArrayNotHasKey('access-control-allow-origin', $reply['headers']);
    }

    public function testOnlyAListedOriginIsGranted(): void
    {
        $base = $this->serve(self::ALLOWED);
        $this->assertSame(self::ALLOWED, self::post($base, self::ALLOWED)['headers']['access-control-allow-origin'] ?? null);
        $this->assertArrayNotHasKey('access-control-allow-origin', self::post($base, self::OTHER)['headers']);
    }

    public function testASameOriginRequestIsNeitherWarnedAboutNorGranted(): void
    {
        foreach ([null, self::ALLOWED] as $policy) {
            $base = $this->serve($policy);
            $reply = self::post($base, $base);
            $this->assertSame(200, $reply['status']);
            $this->assertSame([], self::accessControl($reply), "policy={$policy}: a same-origin request was granted CORS headers");
            $this->assertSame([], $this->corsWarnings(), "policy={$policy}: a same-origin request was warned about");
        }
    }

    public function testADifferentPortOrSchemeIsCrossOrigin(): void
    {
        $base = $this->serve(null);
        $port = (int) parse_url($base, PHP_URL_PORT);
        self::post($base, 'http://127.0.0.1:' . ($port + 1));
        $this->assertCount(1, $this->corsWarnings(), 'an Origin on another port is cross-origin');

        $base = $this->serve(null);
        $port = (int) parse_url($base, PHP_URL_PORT);
        self::post($base, "https://127.0.0.1:{$port}");
        $this->assertCount(1, $this->corsWarnings(), 'an Origin with another scheme is cross-origin');
    }

    public function testARefusedOriginWarningNamesTheOriginAndNeverAdvisesAWildcard(): void
    {
        foreach ([null, self::ALLOWED] as $policy) {
            self::post($this->serve($policy), self::OTHER);
            $warnings = $this->corsWarnings();
            $this->assertCount(1, $warnings, "policy={$policy}");
            $this->assertStringContainsString(self::OTHER, $warnings[0]);
            $this->assertStringContainsString('TINA4_CORS_ORIGINS', $warnings[0]);
            $this->assertStringNotContainsString('*', $warnings[0], "the warning advises a wildcard: {$warnings[0]}");
        }
    }

    /**
     * tina4: "once per process" is literal. Tina4's own socket server forks a
     * child per request by default, and a child starts with an empty ledger, so
     * in that mode every refused request logs its line (the ledger itself still
     * dies with the child and never grows). The property is proven here in ONE
     * serving process (TINA4_SERVE_FORK=false, as a pool worker or PHP-FPM
     * worker serves); testOneReasonLogsOneWarningAcrossForkedRequestChildren
     * proves the forking default.
     */
    public function testManyRefusedOriginsProduceOneWarningPerReasonAndNoPerOriginLedger(): void
    {
        foreach ([null, self::ALLOWED] as $policy) {
            $base = $this->serve($policy, ['TINA4_SERVE_FORK' => 'false']);
            for ($number = 0; $number < 30; $number++) {
                self::post($base, "https://probe{$number}.attacker.example");
            }
            $warnings = $this->corsWarnings();
            $keys = json_decode(self::request($base . '/cors-contract/ledger', 'GET')['body'], true)['keys'] ?? null;
            $this->assertCount(1, $warnings, "policy={$policy}: 30 refused origins logged " . count($warnings) . ' warnings');
            $this->assertIsArray($keys, 'the ledger route did not answer');
            $this->assertSame([], array_values(array_diff($keys, self::REASONS)), "policy={$policy}: the ledger holds more than reasons");
        }
    }

    /**
     * The default socket server forks a child per request (where pcntl exists),
     * and each child starts with an empty in-memory ledger. The children share
     * the serving process's reason ledger, so 30 refusals still log one line,
     * and the shared ledger is gone once the serving process stops. On Windows
     * the server does not fork and this proves the same bound in one process.
     */
    public function testOneReasonLogsOneWarningAcrossForkedRequestChildren(): void
    {
        foreach ([null, self::ALLOWED] as $policy) {
            $base = $this->serve($policy);
            $pids = [];
            for ($number = 0; $number < 30; $number++) {
                self::post($base, "https://probe{$number}.attacker.example");
            }
            $warnings = $this->corsWarnings();
            $ledger = json_decode(self::request($base . '/cors-contract/ledger', 'GET')['body'], true);
            $pids[] = $ledger['pid'] ?? null;
            $pids[] = json_decode(self::request($base . '/cors-contract/ledger', 'GET')['body'], true)['pid'] ?? null;
            if (function_exists('pcntl_fork')) {
                $this->assertNotSame($pids[0], $pids[1], 'the server did not fork per request, so this proved nothing about children');
                $this->assertIsString($ledger['shared'] ?? null, 'a forking server shares no ledger with its children');
            }
            $this->assertCount(1, $warnings, "policy={$policy}: 30 refused origins in forked children logged " . count($warnings) . ' warnings');
            $this->assertSame([], array_values(array_diff($ledger['keys'] ?? ['?'], self::REASONS)), "policy={$policy}: the ledger holds more than reasons");
            $this->stop();
            if (is_string($ledger['shared'] ?? null)) {
                $this->assertDirectoryDoesNotExist($ledger['shared'], 'the shared ledger outlived the serving process');
            }
        }
    }

    // ------------------------------------------------------------- ADR-0048

    public function testADefaultAppAppliesTheCorsPolicyWithoutRegisteringIt(): void
    {
        $routes = (string) file_get_contents($this->projectDir . '/src/routes/cors_contract.php');
        $this->assertStringNotContainsString('use(', $routes, 'the app must register no middleware itself');
        $reply = self::post($this->serve(self::ALLOWED), self::ALLOWED);
        $this->assertSame(self::ALLOWED, $reply['headers']['access-control-allow-origin'] ?? null, 'a default app applied no CORS policy');
    }

    public function testAWildcardOriginWithCredentialsFailsStartupNamingBothSettings(): void
    {
        $boot = $this->bootExpectingRefusal(['TINA4_CORS_ORIGINS' => '*', 'TINA4_CORS_CREDENTIALS' => 'true']);
        $this->assertNotNull($boot['code'], "'*' with credentials started a server:\n{$boot['output']}");
        $this->assertNotSame(0, $boot['code'], "'*' with credentials exited cleanly:\n{$boot['output']}");
        $this->assertFalse($boot['listened'], 'the server listened with a policy that cannot work');
        $this->assertStringContainsString('TINA4_CORS_ORIGINS', $boot['output']);
        $this->assertStringContainsString('TINA4_CORS_CREDENTIALS', $boot['output']);
    }

    public function testAListedOriginWithCredentialsStartsAndGrantsCredentials(): void
    {
        $reply = self::post($this->serve(self::ALLOWED, ['TINA4_CORS_CREDENTIALS' => 'true']), self::ALLOWED);
        $this->assertSame(self::ALLOWED, $reply['headers']['access-control-allow-origin'] ?? null);
        $this->assertSame('true', $reply['headers']['access-control-allow-credentials'] ?? null);
    }

    public function testAnAllowedResponseExposesXRequestIdByDefault(): void
    {
        $listed = self::post($this->serve(self::ALLOWED), self::ALLOWED);
        $wildcard = self::post($this->serve('*'), self::OTHER);
        foreach ([$listed, $wildcard] as $reply) {
            $this->assertSame(self::policy()['expose_headers_default'], $reply['headers']['access-control-expose-headers'] ?? null, json_encode($reply['headers']));
        }
    }

    public function testExposeHeadersIsConfigurable(): void
    {
        $configured = self::policy()['expose_headers_configured'];
        $reply = self::post($this->serve(self::ALLOWED, ['TINA4_CORS_EXPOSE_HEADERS' => $configured['env']]), self::ALLOWED);
        $this->assertSame($configured['header'], $reply['headers']['access-control-expose-headers'] ?? null);
    }

    public function testAPreflightAndARefusedResponseCarryNoExposeHeaders(): void
    {
        $base = $this->serve(self::ALLOWED);
        $preflight = self::preflight($base, self::ALLOWED);
        $refused = self::post($base, self::OTHER);
        $this->assertSame(204, $preflight['status']);
        $this->assertSame(self::ALLOWED, $preflight['headers']['access-control-allow-origin'] ?? null);
        $this->assertArrayNotHasKey('access-control-expose-headers', $preflight['headers'], 'a preflight exposed headers');
        $this->assertArrayNotHasKey('access-control-expose-headers', $refused['headers'], 'a refused origin was told what to read');
    }

    public function testAPolicySetOnlyInDotenvIsApplied(): void
    {
        file_put_contents($this->projectDir . '/.env', "TINA4_CORS_ORIGINS=" . self::ALLOWED . "\nTINA4_CORS_EXPOSE_HEADERS=X-From-Dotenv\n");
        $reply = self::post($this->serve(null), self::ALLOWED);
        $this->assertSame(self::ALLOWED, $reply['headers']['access-control-allow-origin'] ?? null, '.env policy not applied');
        $this->assertSame('X-From-Dotenv', $reply['headers']['access-control-expose-headers'] ?? null);
    }

    public function testAnInvalidCorsSettingFailsStartupNamingTheSetting(): void
    {
        $failures = [];
        foreach (self::policy()['invalid'] as $vector) {
            $boot = $this->bootExpectingRefusal($vector['env']);
            $env = json_encode($vector['env']);
            if ($boot['code'] === null || $boot['code'] === 0 || $boot['listened']) {
                $failures[] = "{$env} started (exit " . var_export($boot['code'], true) . ") - {$vector['why']}";
                continue;
            }
            foreach ($vector['names'] as $name) {
                if (!str_contains($boot['output'], $name)) {
                    $failures[] = "{$env} stopped without naming {$name}: " . substr($boot['output'], -300);
                }
            }
        }
        $this->assertSame([], $failures, implode("\n", $failures));
    }

    public function testAValidCorsSettingStartsAndGrantsAsListed(): void
    {
        foreach (self::policy()['valid'] as $vector) {
            $reply = self::post($this->serve(null, $vector['env']), $vector['origin']);
            $this->assertSame($vector['allow_origin'], $reply['headers']['access-control-allow-origin'] ?? null, json_encode($vector['env']));
            $this->assertSame($vector['allow_credentials'], $reply['headers']['access-control-allow-credentials'] ?? null, json_encode($vector['env']));
        }
    }

    /** One serving process (TINA4_SERVE_FORK=false), so the change outlives the request that made it. */
    public function testThePolicyDoesNotChangeAfterStartup(): void
    {
        $base = $this->serve(self::ALLOWED, ['TINA4_SERVE_FORK' => 'false']);
        self::post($base, self::ALLOWED, '/cors-contract/environ');
        $listed = self::post($base, self::ALLOWED);
        $other = self::post($base, self::OTHER);
        $this->assertSame(self::ALLOWED, $listed['headers']['access-control-allow-origin'] ?? null, 'the policy followed the environment');
        $this->assertSame(self::policy()['expose_headers_default'], $listed['headers']['access-control-expose-headers'] ?? null);
        $this->assertArrayNotHasKey('access-control-allow-origin', $other['headers'], 'an origin set after startup was granted');
    }
}
