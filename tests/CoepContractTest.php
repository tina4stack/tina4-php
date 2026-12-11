<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * TINA4_COEP - the Cross-Origin-Embedder-Policy opt-in (ADR-0097).
 *
 * tina4-documentation/plan/v3/fixtures/securityheaders_contract.json names these
 * cases (invariant secheaders-coep-opt-in); the Python, Ruby and Node suites carry
 * the same names.
 *
 *   - unset or blank: no Cross-Origin-Embedder-Policy header at all;
 *   - require-corp, credentialless or unsafe-none: sent exactly as written, on a
 *     routed response, a static file and a 404 alike;
 *   - any other value: no header, one warning naming the value and the three
 *     values that work, and the request is still served;
 *   - a header a route set itself is kept.
 *
 * Every case boots a REAL Tina4 server (App::run, the built-in socket server) in
 * a child process, sends real HTTP and reads the server's real log. NO MOCKS.
 *
 * Mutation-proved: emitting COEP with a default value turns "coep is absent by
 * default" red; sending an unrecognised value verbatim turns "an invalid tina4
 * coep value sends no header and warns" red.
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class CoepContractTest extends TestCase
{
    private const COEP = 'cross-origin-embedder-policy';
    private const VALID = ['require-corp', 'credentialless', 'unsafe-none'];

    private string $projectDir = '';
    private ?TestServer $server = null;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/tina4-coep-contract-' . bin2hex(random_bytes(6));
        mkdir($this->projectDir . '/src/routes', 0777, true);
        mkdir($this->projectDir . '/src/public', 0777, true);
        file_put_contents($this->projectDir . '/src/public/coep.txt', 'static');
        $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
        file_put_contents(
            $this->projectDir . '/index.php',
            "<?php\nrequire {$autoload};\n"
            . "(new \\Tina4\\App(basePath: __DIR__))->run('127.0.0.1', (int) \$argv[1]);\n"
        );
        file_put_contents($this->projectDir . '/src/routes/coep_contract.php', <<<'PHP'
<?php
\Tina4\Router::get('/coep-probe', function ($request, $response) {
    return $response->text('ok');
});
\Tina4\Router::get('/coep-own', function ($request, $response) {
    return $response->header('Cross-Origin-Embedder-Policy', 'credentialless')->text('own');
});
PHP);
    }

    protected function tearDown(): void
    {
        $this->stop();
        if ($this->projectDir !== '' && is_dir($this->projectDir)) {
            self::removeTree($this->projectDir);
        }
    }

    private static function removeTree(string $dir): void
    {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    private function stop(): void
    {
        $this->server?->stop();
        $this->server = null;
    }

    private function serve(?string $coep): string
    {
        $this->stop();
        $env = [
            ...\ChildEnv::platform(), 'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'TMPDIR' => sys_get_temp_dir(),
            'TINA4_DEBUG' => 'false',
            'TINA4_SECRET' => 'coep-contract-php-secret-0123456789abcdef',
            'TINA4_OVERRIDE_CLIENT' => 'true',
            'TINA4_SUPPRESS' => 'true',
            'TINA4_NO_BROWSER' => 'true',
            'TINA4_AUTO_MIGRATE' => 'false',
            'TINA4_LOG_LEVEL' => 'DEBUG',
            'TINA4_RATE_LIMIT' => '100000',
            'TINA4_CSP' => "default-src 'self'",
        ];
        if ($coep !== null) {
            $env['TINA4_COEP'] = $coep;
        }
        $this->server = TestServer::startScript($this->projectDir . '/index.php', [], $env, $this->projectDir);
        return $this->server->base();
    }

    /** @return array{status: int, headers: array<string, string>} */
    private static function get(string $url): array
    {
        $context = stream_context_create(['http' => [
            'method' => 'GET', 'header' => 'Connection: close',
            'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 15,
        ]]);
        @file_get_contents($url, false, $context);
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
        return ['status' => $status, 'headers' => $parsed];
    }

    /** @return list<string> */
    private function coepWarnings(): array
    {
        usleep(200_000);
        return array_values(array_filter(
            preg_split('/\R/', $this->server->log()) ?: [],
            static fn(string $line): bool => str_contains($line, 'TINA4_COEP')
        ));
    }

    public function testCoepIsAbsentByDefault(): void
    {
        foreach ([null, '', '   '] as $setting) {
            $reply = self::get($this->serve($setting) . '/coep-probe');
            $label = var_export($setting, true);
            $this->assertSame(200, $reply['status'], $label);
            $this->assertArrayNotHasKey(self::COEP, $reply['headers'], "TINA4_COEP={$label} sent a header");
            $this->assertSame('same-origin-allow-popups', $reply['headers']['cross-origin-opener-policy'] ?? null);
            $this->assertSame([], $this->coepWarnings(), $label);
        }
    }

    public function testAValidTina4CoepValueIsSentAsWritten(): void
    {
        foreach (self::VALID as $value) {
            $reply = self::get($this->serve($value) . '/coep-probe');
            $this->assertSame(200, $reply['status'], $value);
            $this->assertSame($value, $reply['headers'][self::COEP] ?? null);
            $this->assertSame([], $this->coepWarnings(), $value);
        }
    }

    public function testAnInvalidTina4CoepValueSendsNoHeaderAndWarns(): void
    {
        foreach (['require_corp', 'Require-Corp', 'same-origin'] as $value) {
            $base = $this->serve($value);
            for ($i = 0; $i < 3; $i++) {
                $reply = self::get($base . '/coep-probe');
                $this->assertSame(200, $reply['status'], 'a bad TINA4_COEP must never cost a request');
                $this->assertArrayNotHasKey(self::COEP, $reply['headers'], "TINA4_COEP={$value} was sent anyway");
            }
            $warnings = $this->coepWarnings();
            $this->assertCount(1, $warnings, implode("\n", $warnings));
            $this->assertStringContainsString($value, $warnings[0]);
            foreach (self::VALID as $named) {
                $this->assertStringContainsString($named, $warnings[0]);
            }
        }
    }

    public function testCoepRidesEveryResponse(): void
    {
        $base = $this->serve('require-corp');
        foreach (['/coep-probe' => 200, '/coep.txt' => 200, '/no-such-page' => 404] as $path => $want) {
            $reply = self::get($base . $path);
            $this->assertSame($want, $reply['status'], $path);
            $this->assertSame('require-corp', $reply['headers'][self::COEP] ?? null, $path);
        }
    }

    public function testARouteSetCoepIsNotOverwritten(): void
    {
        $reply = self::get($this->serve('require-corp') . '/coep-own');
        $this->assertSame(200, $reply['status']);
        $this->assertSame('credentialless', $reply['headers'][self::COEP] ?? null);
    }
}
