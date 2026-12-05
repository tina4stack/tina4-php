<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * SSO configured while the identity provider cannot be reached, the same rule
 * in all four frameworks:
 *
 *   - Start-up: a configuration error, or a discovery document that is wrong
 *     (another issuer), still stops the start. A provider that merely cannot be
 *     reached logs one warning and the application serves.
 *   - Ordinary routes never contact the provider. Under a web server (php -S
 *     here, php-fpm or Apache in production) every request used to fetch the
 *     discovery document, and every page answered 500 while the provider was
 *     down.
 *   - The SSO routes fetch discovery when first used; when that fails they
 *     answer 503 SSO_PROVIDER_UNAVAILABLE, and the fetch is retried at most once
 *     per 60 seconds. Under a web server the document is kept in a file cache
 *     for an hour and served past that when a refetch fails.
 *
 * NO DOUBLES: a real discovery endpoint under `php -S` (stopped and started on
 * the same port), the application under a real `php -S` web SAPI and under
 * App::run()'s own socket server, real HTTP.
 */

use PHPUnit\Framework\TestCase;
use Tina4\Sso;
use Tina4\SsoDiscoveryCache;
use Tina4\SsoError;
use Tina4\SsoProviderUnavailable;

class SsoProviderUnreachableTest extends TestCase
{
    private string $dir = '';
    private ?TestServer $provider = null;
    private ?TestServer $app = null;
    private int $providerPort = 0;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tina4-sso-unreachable-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/app/src/routes', 0777, true);
        file_put_contents($this->dir . '/counter', '0');
        $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
        file_put_contents($this->dir . '/app/index.php', "<?php\nrequire {$autoload};\n"
            . "\\Tina4\\Router::get('/hello', fn (\$request, \$response) => \$response->json(['hello' => true]))->noAuth();\n"
            . "\$app = new \\Tina4\\App(__DIR__);\n"
            . "if (PHP_SAPI === 'cli' && isset(\$argv[1])) {\n    \$app->run('127.0.0.1', (int)\$argv[1]);\n} else {\n    \$app->run();\n}\n");
        $this->providerPort = \FreePort::get();
    }

    protected function tearDown(): void
    {
        $this->app?->stop();
        $this->provider?->stop();
        if ($this->dir !== '' && is_dir($this->dir)) {
            $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($items as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($this->dir);
        }
    }

    private function issuer(): string
    {
        return 'http://127.0.0.1:' . $this->providerPort;
    }

    private function startProvider(?string $publishedIssuer = null): void
    {
        $env = ['SSO_PROVIDER_COUNTER' => $this->dir . '/counter'];
        if ($publishedIssuer !== null) {
            $env['SSO_PROVIDER_ISSUER'] = $publishedIssuer;
        }
        $this->provider = TestServer::start(__DIR__ . '/fixtures/sso_discovery_provider.php', $env, null, $this->providerPort);
    }

    private function hits(): int
    {
        return (int)file_get_contents($this->dir . '/counter');
    }

    /** @return array<string, string> */
    private function appEnv(int $appPort = 7148): array
    {
        return [
            'TINA4_DEBUG' => 'false',
            'TINA4_SUPPRESS' => 'true',
            'TINA4_NO_BROWSER' => 'true',
            'TINA4_OVERRIDE_CLIENT' => 'true',
            'TINA4_AUTO_MIGRATE' => 'false',
            'TINA4_SECRET' => 'sso-unreachable-secret-0123456789abcdef',
            'TINA4_CACHE_DIR' => $this->dir . '/cache',
            'TINA4_SSO_ISSUER' => $this->issuer(),
            'TINA4_SSO_CLIENT_ID' => 'tina4-app',
            'TINA4_SSO_CLIENT_SECRET' => 'tina4-secret',
            'TINA4_SSO_REDIRECT_URI' => "http://127.0.0.1:{$appPort}/auth/callback",
        ];
    }

    /** @return array{status: int, location: ?string, body: string} */
    private static function get(string $url, string $method = 'GET'): array
    {
        $context = stream_context_create(['http' => ['method' => $method, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20,
            'header' => 'Connection: close']]);
        $body = @file_get_contents($url, false, $context);
        $lines = $http_response_header ?? [];
        preg_match('#^HTTP/\S+\s+(\d{3})#', $lines[0] ?? '', $m);
        $location = null;
        foreach ($lines as $line) {
            if (stripos($line, 'Location:') === 0) {
                $location = trim(substr($line, 9));
            }
        }
        return ['status' => (int)($m[1] ?? 0), 'location' => $location, 'body' => (string)$body];
    }

    public function testUnderAWebServerOrdinaryRoutesNeverContactTheProviderAndTheDocumentIsCachedInAFile(): void
    {
        $this->startProvider();
        $this->app = TestServer::start($this->dir . '/app/index.php', $this->appEnv(), $this->dir . '/app');
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(200, self::get($this->app->base() . '/hello')['status']);
        }
        $this->assertSame(0, $this->hits(), 'an ordinary route fetched the discovery document');

        $login = self::get($this->app->base() . '/auth/login');
        $this->assertSame(302, $login['status'], $login['body']);
        $this->assertStringStartsWith($this->issuer() . '/authorize?', (string)$login['location']);
        $this->assertSame(1, $this->hits());
        $this->assertSame(302, self::get($this->app->base() . '/auth/login')['status']);
        $this->assertSame(1, $this->hits(), 'a second request in a new process reused the cached document');

        // Past the cache's hour, with the provider down: the expired document is served.
        $this->provider->stop();
        $files = glob($this->dir . '/cache/' . SsoDiscoveryCache::FILE_PREFIX . '*.json');
        $this->assertCount(1, $files);
        $entry = json_decode((string)file_get_contents($files[0]), true);
        $entry['fetched_at'] = time() - Sso::DISCOVERY_CACHE_SECONDS - 1;
        file_put_contents($files[0], json_encode($entry));
        $this->assertSame(302, self::get($this->app->base() . '/auth/login')['status']);
        $this->assertSame(200, self::get($this->app->base() . '/hello')['status']);
    }

    public function testUnderAWebServerSignInAnswers503WhileTheProviderIsDownAndRetriesAtMostOnceAMinute(): void
    {
        $this->app = TestServer::start($this->dir . '/app/index.php', $this->appEnv(), $this->dir . '/app');
        $this->assertSame(200, self::get($this->app->base() . '/hello')['status']);
        $login = self::get($this->app->base() . '/auth/login');
        $this->assertSame(503, $login['status'], $login['body']);
        $this->assertSame('SSO_PROVIDER_UNAVAILABLE', json_decode($login['body'], true)['code'] ?? null, $login['body']);
        $logout = self::get($this->app->base() . '/auth/logout', 'POST');
        $this->assertSame([302, '/'], [$logout['status'], $logout['location']], 'signing out still returns to the application');

        $this->startProvider();
        $this->assertSame(503, self::get($this->app->base() . '/auth/login')['status']);
        $this->assertSame(0, $this->hits(), 'no new fetch within 60 seconds of a failed one');
        $this->assertSame(200, self::get($this->app->base() . '/hello')['status']);
    }

    public function testTheSocketServerStartsAndServesWhileTheProviderIsDown(): void
    {
        $this->app = TestServer::startScript($this->dir . '/app/index.php', [], $this->appEnv(), $this->dir . '/app');
        // The socket server accepts a moment before it answers: wait for the first answer.
        $deadline = microtime(true) + 15;
        do {
            $hello = self::get($this->app->base() . '/hello');
        } while ($hello['status'] === 0 && microtime(true) < $deadline && usleep(200000) === null);
        $this->assertSame(200, $hello['status'], $this->app->log());
        $this->assertSame(1, substr_count($this->app->log(), 'identity provider could not be reached at start-up'), $this->app->log());

        $this->startProvider();
        $login = self::get($this->app->base() . '/auth/login');
        $this->assertSame(302, $login['status'], $login['body']);
        $this->assertSame(1, $this->hits());
    }

    public function testAFailedFetchIsAProviderUnavailableErrorAndTheNextOneWaits(): void
    {
        $sso = new Sso(['issuer' => $this->issuer(), 'client_id' => 'tina4-app', 'client_secret' => 's',
            'redirect_uri' => 'http://127.0.0.1:7148/auth/callback']);
        try {
            $sso->discover();
            $this->fail('discovery succeeded with nothing listening');
        } catch (SsoProviderUnavailable $e) {
            $this->assertInstanceOf(SsoError::class, $e);
        }
        $this->startProvider();
        $this->expectException(SsoProviderUnavailable::class);
        try {
            $sso->discover();
        } finally {
            $this->assertSame(0, $this->hits(), 'no new fetch within ' . SsoDiscoveryCache::RETRY_SECONDS . ' seconds');
            $this->assertSame($this->issuer(), $sso->discover(true)['issuer'], 'force skips the wait');
        }
    }

    public function testAWrongDiscoveryDocumentStillStopsTheStart(): void
    {
        $this->startProvider('https://another-issuer.example');
        $proc = proc_open([PHP_BINARY, $this->dir . '/app/index.php', (string)\FreePort::get()],
            [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => ['file', $this->dir . '/boot.log', 'a'],
                2 => ['file', $this->dir . '/boot.log', 'a']],
            $pipes, $this->dir . '/app', array_replace(getenv(), $this->appEnv()));
        $deadline = microtime(true) + 30;
        while (proc_get_status($proc)['running'] && microtime(true) < $deadline) {
            usleep(100000);
        }
        $status = proc_get_status($proc);
        if ($status['running']) {
            proc_terminate($proc, 9);
        }
        proc_close($proc);
        $this->assertFalse($status['running'], 'the server started with a discovery document for another issuer');
        $this->assertNotSame(0, $status['exitcode']);
        $this->assertStringContainsString('OIDC discovery issuer does not exactly match configuration',
            (string)file_get_contents($this->dir . '/boot.log'));
        $this->assertSame(1, $this->hits());
    }
}
