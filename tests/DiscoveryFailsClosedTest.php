<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Tina4\DiscoveryError;
use Tina4\RouteDiscovery;

/**
 * ADR-0112 (tina4-python#336): a file under src/ that fails to load at boot
 * stops a production start instead of the app serving without it.
 *
 * The long-running server (php index.php -> App::run -> Tina4\Server) exits 1
 * and never opens its port. Under a web SAPI (php -S here; FPM and Apache boot
 * the same way) there is no process to stop, so every request answers 500.
 * Debug keeps skip-and-log, TINA4_STRICT_DISCOVER overrides either way, and a
 * re-scan (dev reload) is never strict.
 *
 * NO MOCKS: real files on disk, real php child processes, real HTTP.
 */
final class DiscoveryFailsClosedTest extends TestCase
{
    private const SECRET = 'tina4-php-test-suite-secret-0123456789abcdef';

    private const PING = <<<'PHP'
<?php
\Tina4\Router::get('/ping', function ($request, $response) {
    return $response->json(['ok' => true]);
});
PHP;

    private const GUARD = <<<'PHP'
<?php
// An import-time boot guard: the app must not serve without REQUIRED_SECRET.
if (!getenv('REQUIRED_SECRET')) {
    throw new \RuntimeException('Refusing to boot: REQUIRED_SECRET is not set');
}
PHP;

    /** @var list<resource> */
    private array $procs = [];

    protected function tearDown(): void
    {
        foreach ($this->procs as $proc) {
            if (is_resource($proc)) {
                $status = proc_get_status($proc);
                if ($status['running']) {
                    proc_terminate($proc);
                }
                proc_close($proc);
            }
        }
        $this->procs = [];
    }

    private function project(string $brokenRel = 'src/routes/guard.php', ?string $brokenSource = null): array
    {
        $dir = \TempPath::dir('tina4_discover_336_');
        mkdir($dir . '/src/routes', 0755, true);
        mkdir($dir . '/src/orm', 0755, true);
        file_put_contents($dir . '/src/routes/ping.php', self::PING);
        if ($brokenRel !== '') {
            file_put_contents($dir . '/' . $brokenRel, $brokenSource ?? self::GUARD);
        }
        $port = \FreePort::get();
        $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
        file_put_contents($dir . '/index.php', <<<PHP
<?php
require {$autoload};
\$app = new \\Tina4\\App(__DIR__);
\$app->run('127.0.0.1', {$port});
PHP);
        file_put_contents($dir . '/.env', "TINA4_OVERRIDE_CLIENT=true\nTINA4_NO_BROWSER=true\n");
        return [$dir, $port];
    }

    /** @param list<string> $command */
    private function spawn(array $command, string $dir, array $env): mixed
    {
        $childEnv = getenv();
        unset($childEnv['REQUIRED_SECRET'], $childEnv['TINA4_STRICT_DISCOVER'], $childEnv['TINA4_SERVE_WORKERS']);
        $childEnv = array_merge($childEnv, [
            'TINA4_NO_BROWSER' => 'true',
            'TINA4_SECRET' => self::SECRET,
        ], $env);
        $proc = proc_open($command, [1 => ['file', $dir . '/server.log', 'w'], 2 => ['file', $dir . '/server.log', 'a']], $pipes, $dir, $childEnv);
        $this->assertIsResource($proc);
        $this->procs[] = $proc;
        return $proc;
    }

    private function portOpen(int $port): bool
    {
        $sock = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 0.2);
        if ($sock === false) {
            return false;
        }
        fclose($sock);
        return true;
    }

    /**
     * Whether OUR app answers on the port (its /ping), not merely whether the
     * port accepts: on Windows a free 127.0.0.1 port can still be held by an
     * orphaned server listening on 0.0.0.0, and a bare connect would count it.
     */
    private function servesOurApp(int $port): bool
    {
        if (!$this->portOpen($port)) {
            return false;
        }
        $sock = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 1);
        if ($sock === false) {
            return false;
        }
        stream_set_timeout($sock, 2);
        fwrite($sock, "GET /ping HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nConnection: close\r\n\r\n");
        $raw = (string)stream_get_contents($sock);
        fclose($sock);
        return str_starts_with($raw, 'HTTP/1.') && str_contains($raw, ' 200 ') && str_contains($raw, '"ok":true');
    }

    /** @return array{0: int, 1: bool} exit code, whether our app ever served */
    private function runToExit(mixed $proc, int $port, float $timeout = 30.0): array
    {
        $served = false;
        $deadline = microtime(true) + $timeout;
        while (microtime(true) < $deadline) {
            $status = proc_get_status($proc);
            if (!$status['running']) {
                return [$status['exitcode'], $served];
            }
            if ($this->servesOurApp($port)) {
                $served = true;
                return [-1, $served];
            }
            usleep(100000);
        }
        return [-2, $served];
    }

    /** @return array{status: int, body: string} */
    private function get(int $port, string $path): array
    {
        $deadline = microtime(true) + 20;
        while (microtime(true) < $deadline) {
            $sock = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 1);
            if ($sock !== false) {
                stream_set_timeout($sock, 10);
                fwrite($sock, "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nConnection: close\r\n\r\n");
                $raw = stream_get_contents($sock);
                fclose($sock);
                if (is_string($raw) && preg_match('#^HTTP/1\.[01] (\d{3})#', $raw, $m)) {
                    $body = explode("\r\n\r\n", $raw, 2)[1] ?? '';
                    return ['status' => (int)$m[1], 'body' => $body];
                }
            }
            usleep(100000);
        }
        $this->fail("no HTTP answer on port {$port}");
    }

    public function testProductionServerRefusesToStartWhenARouteFileFailsToLoad(): void
    {
        [$dir, $port] = $this->project();
        $proc = $this->spawn([PHP_BINARY, 'index.php'], $dir, ['TINA4_DEBUG' => 'false']);

        [$code, $served] = $this->runToExit($proc, $port);
        $log = (string)file_get_contents($dir . '/server.log');

        $this->assertFalse($served, "the server opened its port with a broken route file:\n{$log}");
        $this->assertSame(1, $code, $log);
        $this->assertStringContainsString('guard.php', $log);
        $this->assertStringContainsString('REQUIRED_SECRET is not set', $log);
        $this->assertStringContainsString('TINA4_STRICT_DISCOVER', $log);
    }

    public function testProductionServerRefusesToStartWhenAModelFileFailsToLoad(): void
    {
        [$dir, $port] = $this->project('src/orm/Broken.php');
        $proc = $this->spawn([PHP_BINARY, 'index.php'], $dir, ['TINA4_DEBUG' => 'false']);

        [$code, $served] = $this->runToExit($proc, $port);
        $log = (string)file_get_contents($dir . '/server.log');

        $this->assertFalse($served, $log);
        $this->assertSame(1, $code, $log);
        $this->assertStringContainsString('Broken.php', $log);
    }

    public function testDebugServerKeepsServingAndWritesTheMarker(): void
    {
        [$dir, $port] = $this->project();
        $this->spawn([PHP_BINARY, 'index.php'], $dir, ['TINA4_DEBUG' => 'true']);

        $this->assertSame(200, $this->get($port, '/ping')['status']);
        $markers = glob($dir . '/data/.broken/discover_*guard.php.broken') ?: [];
        $this->assertNotEmpty($markers, 'the broken file left no marker');
    }

    public function testProductionOptOutServesWithoutTheBrokenFile(): void
    {
        [$dir, $port] = $this->project();
        $this->spawn([PHP_BINARY, 'index.php'], $dir, ['TINA4_DEBUG' => 'false', 'TINA4_STRICT_DISCOVER' => 'false']);

        $this->assertSame(200, $this->get($port, '/ping')['status']);
    }

    public function testDebugOptInMakesTheDevBootStrict(): void
    {
        [$dir, $port] = $this->project();
        $proc = $this->spawn([PHP_BINARY, 'index.php'], $dir, ['TINA4_DEBUG' => 'true', 'TINA4_STRICT_DISCOVER' => 'true']);

        [$code, $served] = $this->runToExit($proc, $port);
        $this->assertFalse($served);
        $this->assertSame(1, $code, (string)file_get_contents($dir . '/server.log'));
    }

    public function testAHealthyProjectServesInProduction(): void
    {
        [$dir, $port] = $this->project('');
        $this->spawn([PHP_BINARY, 'index.php'], $dir, ['TINA4_DEBUG' => 'false']);

        $this->assertSame(200, $this->get($port, '/ping')['status']);
    }

    public function testUnderAWebSapiEveryRequestAnswers500InProduction(): void
    {
        [$dir, $port] = $this->project();
        $this->spawn([PHP_BINARY, '-S', "127.0.0.1:{$port}", 'index.php'], $dir, ['TINA4_DEBUG' => 'false']);

        $this->assertSame(500, $this->get($port, '/ping')['status'], 'a route served without the broken file');
        $this->assertSame(500, $this->get($port, '/health')['status']);
    }

    public function testUnderAWebSapiDebugStillServes(): void
    {
        [$dir, $port] = $this->project();
        $this->spawn([PHP_BINARY, '-S', "127.0.0.1:{$port}", 'index.php'], $dir, ['TINA4_DEBUG' => 'true']);

        $this->assertSame(200, $this->get($port, '/ping')['status']);
    }

    public function testARescanIsLenientAndOnlyAStrictScanThrows(): void
    {
        $dir = \TempPath::dir('tina4_discover_336_scan_');
        mkdir($dir . '/routes', 0755, true);
        file_put_contents($dir . '/routes/typo.php', "<?php\nthrow new \\RuntimeException('typo');\n");
        $cwd = getcwd();
        chdir($dir);
        try {
            RouteDiscovery::scan($dir . '/routes');
            $this->assertNotEmpty(glob($dir . '/data/.broken/discover_*typo.php.broken') ?: []);

            // A fresh file: require_once counts a file that threw as included.
            mkdir($dir . '/boot', 0755, true);
            file_put_contents($dir . '/boot/typo.php', "<?php\nthrow new \\RuntimeException('typo');\n");
            try {
                RouteDiscovery::scan($dir . '/boot', true);
                $this->fail('a strict scan swallowed a file that failed to load');
            } catch (DiscoveryError $e) {
                $this->assertStringContainsString('typo.php', $e->getMessage());
                $this->assertInstanceOf(\RuntimeException::class, $e->getPrevious());
                $this->assertSame('typo', $e->getPrevious()->getMessage());
            }
        } finally {
            chdir($cwd);
        }
    }
}
