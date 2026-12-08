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
 * Tina4 — The Intelligent Native Application 4ramework
 * Copyright (c) 2026 Code Infinity
 * License: MPL-2.0 https://mozilla.org/MPL/2.0/
 *
 * A route sets its own request body limit (ADR-0121): ->maxBodySize($bytes) on
 * the route chain, or `@maxBodySize <bytes>` in the handler's docblock beside
 * `@noauth`. The PHP runner for the `route-body-limit` invariant of
 * tina4-documentation/plan/v3/fixtures/http_hardening_contract.json.
 *
 * TINA4_MAX_UPLOAD_SIZE was one cap for every route, so an app taking large
 * uploads on one route let every JSON endpoint buffer them too. Now the global
 * value stays small and only the upload routes raise it.
 *
 * NO MOCKS. Every server case boots a real server in a child process and talks
 * to it over a real loopback socket with raw bytes, on both servers tina4-php
 * ships: its own socket server (`tina4 serve`, Tina4\Server) and `php -S` (the
 * fallback App::run() drops to, and the same SAPI shape as PHP-FPM and Apache).
 * Under `php -S` PHP reads the whole body before the app runs, so there the
 * framework checks what it received, and the before-read case can only hold on
 * Tina4\Server (ADR-0121 section 4).
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Router;

final class RouteBodyLimitTest extends TestCase
{
    private const GLOBAL_LIMIT = 65536;     // TINA4_MAX_UPLOAD_SIZE for every server here
    private const UPLOAD_LIMIT = 2097152;   // raised on the upload routes only
    private const TINY_LIMIT = 16;          // lowered on /tiny
    private const REQUEST_BODY_CEILING = 10485760;   // TINA4_MAX_REQUEST_BODY

    private const SECURITY_HEADERS = [
        'x-frame-options' => 'SAMEORIGIN',
        'x-content-type-options' => 'nosniff',
        'referrer-policy' => 'strict-origin-when-cross-origin',
        'x-xss-protection' => '0',
        'permissions-policy' => 'camera=(), microphone=(), geolocation=()',
    ];

    /** One route file per declaration form that can set noAuth. */
    private const ROUTES = <<<'PHP'
<?php
use Tina4\Router;

$size = static fn ($request, $response) => $response->json(['bytes' => strlen($request->rawBody)]);

// No limit of its own: TINA4_MAX_UPLOAD_SIZE.
Router::post('/api/json', $size)->noAuth();

// The chain, raised, lowered, and on a path with a parameter.
Router::post('/upload', $size)->noAuth()->maxBodySize(%UPLOAD%);
Router::post('/tiny', $size)->noAuth()->maxBodySize(%TINY%);
Router::post('/no-body', $size)->noAuth()->maxBodySize(0);
Router::put('/files/{id}', $size)->noAuth()->maxBodySize(%UPLOAD%);

// Same path, two methods: only PUT raises it.
Router::post('/shared', $size)->noAuth();
Router::put('/shared', $size)->noAuth()->maxBodySize(%UPLOAD%);

// The docblock form, beside @noauth.
Router::post('/doc-upload',
    /**
     * @noauth
     * @maxBodySize %UPLOAD%
     */
    function ($request, $response) {
        return $response->json(['bytes' => strlen($request->rawBody)]);
    }
);

// any(): the chain reaches every method it registered...
Router::any('/any-upload', $size)->noAuth()->maxBodySize(%UPLOAD%);
// ...and so does a docblock on its one handler.
Router::any('/any-doc',
    /**
     * @noauth
     * @maxBodySize %UPLOAD%
     */
    function ($request, $response) {
        return $response->json(['bytes' => strlen($request->rawBody)]);
    }
);

// Inside a group.
Router::group('/v1', function () use ($size) {
    Router::post('/upload', $size)->noAuth()->maxBodySize(%UPLOAD%);
});

// A secured route that raises its cap (ADR-0121 section 8).
Router::post('/secure-upload', $size)->maxBodySize(%UPLOAD%);

// Raised past TINA4_MAX_REQUEST_BODY, the socket server's outer ceiling.
Router::post('/huge', $size)->noAuth()->maxBodySize(%HUGE%);
PHP;

    /** A file-based route (src/routes/conv-upload/post.php): a returned closure. */
    private const CONVENTION_ROUTE = <<<'PHP'
<?php
return
    /**
     * @noauth
     * @maxBodySize %UPLOAD%
     */
    function ($request, $response) {
        return $response->json(['bytes' => strlen($request->rawBody)]);
    };
PHP;

    /** @var array<string, \TestServer> */
    private static array $servers = [];

    public static function tearDownAfterClass(): void
    {
        foreach (self::$servers as $server) {
            $server->stop();
        }
        self::$servers = [];
        Router::clear();
    }

    protected function tearDown(): void
    {
        Router::clear();
    }

    /** @return array<string, array{string}> */
    public static function servers(): array
    {
        return [
            'tina4 serve (Tina4\Server)' => ['builtin'],
            'php -S' => ['php-s'],
        ];
    }

    // ── server plumbing ─────────────────────────────────────────────────────

    private function port(string $kind): int
    {
        if (!isset(self::$servers[$kind])) {
            self::$servers[$kind] = self::boot($kind);
        }
        return self::$servers[$kind]->port;
    }

    private static function boot(string $kind): \TestServer
    {
        $dir = \TempPath::dir('tina4_bodylimit_');
        mkdir($dir . '/src/routes/conv-upload', 0755, true);
        $fill = static fn (string $php): string => strtr($php, [
            '%UPLOAD%' => (string)self::UPLOAD_LIMIT,
            '%TINY%' => (string)self::TINY_LIMIT,
            '%HUGE%' => (string)(self::REQUEST_BODY_CEILING * 4),
        ]);
        file_put_contents($dir . '/src/routes/bodylimit.php', $fill(self::ROUTES));
        file_put_contents($dir . '/src/routes/conv-upload/post.php', $fill(self::CONVENTION_ROUTE));
        file_put_contents($dir . '/.env', "TINA4_OVERRIDE_CLIENT=true\nTINA4_NO_BROWSER=true\n");

        $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
        file_put_contents($dir . '/index.php', $kind === 'builtin'
            ? "<?php\nrequire {$autoload};\n\$app = new \\Tina4\\App(__DIR__);\n\$app->run('127.0.0.1', (int)\$argv[1]);\n"
            : "<?php\nrequire {$autoload};\n\$app = new \\Tina4\\App(basePath: __DIR__);\n\$app->handle();\n");

        // Every limit and header under test is pinned: nothing the lab or the
        // developer exported may move it.
        $env = [
            'TINA4_DEBUG' => 'false',
            'TINA4_SECRET' => 'tina4-php-test-suite-secret-0123456789abcdef',
            'TINA4_MAX_UPLOAD_SIZE' => (string)self::GLOBAL_LIMIT,
            'TINA4_MAX_REQUEST_BODY' => (string)self::REQUEST_BODY_CEILING,
            'TINA4_SERVE_WORKERS' => '1',
            'TINA4_TRAILING_SLASH_REDIRECT' => 'false',
            // Pinned to their defaults: on Windows TestServer adds to the
            // inherited environment, so a value cannot be unset, only set.
            'TINA4_CSP' => "default-src 'self'",
            'TINA4_FRAME_OPTIONS' => 'SAMEORIGIN',
            'TINA4_REFERRER_POLICY' => 'strict-origin-when-cross-origin',
            'TINA4_PERMISSIONS_POLICY' => 'camera=(), microphone=(), geolocation=()',
        ];

        return $kind === 'builtin'
            ? \TestServer::startScript($dir . '/index.php', env: $env, cwd: $dir)
            : \TestServer::start($dir . '/index.php', $env, $dir);
    }

    /**
     * Send raw bytes, read until the server closes (or $timeout passes), and
     * parse what came back. A server that refuses early may stop reading; the
     * write then fails and the answer it already sent is still read.
     *
     * @return array{status: ?int, headers: array<string, list<string>>, body: string, raw: string}
     */
    private function exchange(int $port, string $raw, float $timeout = 15.0): array
    {
        $sock = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 5);
        $this->assertIsResource($sock, "could not connect: {$errstr}");
        stream_set_timeout($sock, (int)ceil($timeout));
        for ($offset = 0; $offset < strlen($raw);) {
            $wrote = @fwrite($sock, substr($raw, $offset, 65536));
            if ($wrote === false || $wrote === 0) {
                break;
            }
            $offset += $wrote;
        }
        $received = '';
        while (!feof($sock)) {
            $chunk = @fread($sock, 65536);
            if ($chunk === false || ($chunk === '' && (stream_get_meta_data($sock)['timed_out'] ?? false))) {
                break;
            }
            $received .= $chunk;
        }
        fclose($sock);

        $answer = ['status' => null, 'headers' => [], 'body' => '', 'raw' => $received];
        $headEnd = strpos($received, "\r\n\r\n");
        if ($headEnd === false) {
            return $answer;
        }
        $lines = explode("\r\n", substr($received, 0, $headEnd));
        $answer['status'] = (int)(explode(' ', (string)array_shift($lines))[1] ?? 0);
        foreach ($lines as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $answer['headers'][strtolower(trim($name))][] = trim($value);
        }
        $answer['body'] = substr($received, $headEnd + 4);
        return $answer;
    }

    /** @return array{status: ?int, headers: array<string, list<string>>, body: string, raw: string} */
    private function post(string $kind, string $path, int $bytes, string $method = 'POST', string $extraHeaders = ''): array
    {
        return $this->exchange($this->port($kind), "{$method} {$path} HTTP/1.1\r\nHost: 127.0.0.1\r\n"
            . "Content-Type: application/octet-stream\r\nContent-Length: {$bytes}\r\n{$extraHeaders}"
            . "Connection: close\r\n\r\n" . str_repeat('a', $bytes));
    }

    /**
     * A chunked body with no Content-Length: only a running count can stop it.
     *
     * @return array{status: ?int, headers: array<string, list<string>>, body: string, raw: string}
     */
    private function postChunked(string $kind, string $path, int $bytes, int $block = 16384): array
    {
        $raw = "POST {$path} HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Type: application/octet-stream\r\n"
            . "Transfer-Encoding: chunked\r\nConnection: close\r\n\r\n";
        for ($sent = 0; $sent < $bytes; $sent += $size) {
            $size = min($block, $bytes - $sent);
            $raw .= dechex($size) . "\r\n" . str_repeat('a', $size) . "\r\n";
        }
        return $this->exchange($this->port($kind), $raw . "0\r\n\r\n");
    }

    private static function globalRefusal(int $bytes): string
    {
        return '{"error":"Request body (' . $bytes . ' bytes) exceeds TINA4_MAX_UPLOAD_SIZE (' . self::GLOBAL_LIMIT . ' bytes)"}';
    }

    private static function routeRefusal(int $bytes, int $limit): string
    {
        return '{"error":"Request body (' . $bytes . " bytes) exceeds the route's max_body_size (" . $limit . ' bytes)"}';
    }

    /** @param array{status: ?int, headers: array<string, list<string>>, body: string, raw: string} $answer */
    private function assertServed(array $answer, int $bytes, string $what): void
    {
        $this->assertSame(200, $answer['status'], "{$what}: " . substr($answer['raw'], 0, 400));
        $decoded = json_decode($answer['body'], true);
        $this->assertSame(['bytes' => $bytes], $decoded, "{$what}: " . substr($answer['body'], 0, 400));
    }

    /** @param array{status: ?int, headers: array<string, list<string>>, body: string, raw: string} $answer */
    private function assertRefused(array $answer, string $expectedBody, string $what): void
    {
        $this->assertSame(413, $answer['status'], "{$what}: " . substr($answer['raw'], 0, 400));
        $this->assertSame($expectedBody, $answer['body'], $what);
    }

    // ── the contract cases ──────────────────────────────────────────────────

    #[DataProvider('servers')]
    public function testARouteWithoutALimitRefusesABodyOverTheGlobalLimit(string $kind): void
    {
        $bytes = self::GLOBAL_LIMIT * 4;
        $this->assertRefused($this->post($kind, '/api/json', $bytes), self::globalRefusal($bytes), 'POST /api/json');
    }

    #[DataProvider('servers')]
    public function testARouteWithoutALimitServesABodyUnderTheGlobalLimit(string $kind): void
    {
        $this->assertServed($this->post($kind, '/api/json', 1024), 1024, 'POST /api/json');
        $this->assertServed($this->post($kind, '/api/json', self::GLOBAL_LIMIT), self::GLOBAL_LIMIT, 'POST /api/json at the cap');
    }

    #[DataProvider('servers')]
    public function testARouteWithARaisedLimitAcceptsABodyOverTheGlobalLimit(string $kind): void
    {
        $bytes = self::UPLOAD_LIMIT - 1024;   // 32x the global cap
        $this->assertServed($this->post($kind, '/upload', $bytes), $bytes, 'POST /upload');
        $this->assertServed($this->post($kind, '/upload', self::UPLOAD_LIMIT), self::UPLOAD_LIMIT, 'POST /upload at its cap');

        // Found the way the dispatcher finds it: the query string dropped, one
        // trailing slash dropped, a parameter matched, the method kept.
        $over = self::GLOBAL_LIMIT * 4;
        $this->assertServed($this->post($kind, '/upload?name=a.bin&x=1', $over), $over, 'POST /upload?query');
        $this->assertServed($this->post($kind, '/upload/', $over), $over, 'POST /upload/');
        $this->assertServed($this->post($kind, '/files/42', $over, 'PUT'), $over, 'PUT /files/42');
        $this->assertServed($this->post($kind, '/files/caf%C3%A9', $over, 'PUT'), $over, 'PUT /files/caf%C3%A9');
        $this->assertServed($this->post($kind, '/shared', $over, 'PUT'), $over, 'PUT /shared');
        $this->assertRefused($this->post($kind, '/shared', $over), self::globalRefusal($over), 'POST /shared (no limit on POST)');
    }

    #[DataProvider('servers')]
    public function testARouteRefusesADeclaredBodyOverItsOwnLimitBeforeReadingIt(string $kind): void
    {
        $declared = self::UPLOAD_LIMIT + 1;
        $head = "POST /upload HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Type: application/octet-stream\r\n"
            . "Content-Length: {$declared}\r\nConnection: close\r\n\r\n";

        if ($kind === 'php-s') {
            // `php -S` (like PHP-FPM and Apache) reads the whole body before the
            // app runs: nothing in PHP can answer from the head. The framework
            // then refuses what it received, with the same answer.
            $this->assertRefused(
                $this->exchange($this->port($kind), $head . str_repeat('a', $declared)),
                self::routeRefusal($declared, self::UPLOAD_LIMIT),
                'POST /upload over its cap under php -S'
            );
            return;
        }

        // Only the head is sent. Waiting for the body would hang here until the
        // timeout; a dropped connection is not an answer.
        $answer = $this->exchange($this->port($kind), $head, 8.0);
        $this->assertRefused($answer, self::routeRefusal($declared, self::UPLOAD_LIMIT), 'head-only POST /upload');

        // A raised route refuses a declared body over its cap but not one the
        // global cap would have refused: the head is measured against the route.
        $answer = $this->exchange($this->port($kind), str_replace((string)$declared, (string)(self::UPLOAD_LIMIT * 2), $head), 8.0);
        $this->assertRefused($answer, self::routeRefusal(self::UPLOAD_LIMIT * 2, self::UPLOAD_LIMIT), 'head-only POST /upload, 2x');

        // TINA4_MAX_REQUEST_BODY stays the socket server's outer ceiling on a
        // declared length: a route raised past it is still refused there, the
        // way a host's own limit refuses it under php -S, FPM or Apache.
        $declared = self::REQUEST_BODY_CEILING + 1;
        $answer = $this->exchange($this->port($kind), str_replace('/upload', '/huge', str_replace(
            (string)(self::UPLOAD_LIMIT + 1),
            (string)$declared,
            $head
        )), 8.0);
        $this->assertRefused(
            $answer,
            '{"error":"Request body (' . $declared . ' bytes) exceeds TINA4_MAX_REQUEST_BODY (' . self::REQUEST_BODY_CEILING . ' bytes)"}',
            'head-only POST /huge past TINA4_MAX_REQUEST_BODY'
        );
    }

    #[DataProvider('servers')]
    public function testARouteCanLowerTheLimitBelowTheGlobalLimit(string $kind): void
    {
        $this->assertServed($this->post($kind, '/tiny', self::TINY_LIMIT), self::TINY_LIMIT, 'POST /tiny at its cap');
        $this->assertRefused(
            $this->post($kind, '/tiny', self::TINY_LIMIT + 1),
            self::routeRefusal(self::TINY_LIMIT + 1, self::TINY_LIMIT),
            'POST /tiny one byte over'
        );

        // Zero means the route takes no body.
        $this->assertServed($this->post($kind, '/no-body', 0), 0, 'POST /no-body empty');
        $this->assertRefused($this->post($kind, '/no-body', 1), self::routeRefusal(1, 0), 'POST /no-body one byte');
    }

    #[DataProvider('servers')]
    public function testAChunkedBodyIsCountedAgainstTheRouteLimit(string $kind): void
    {
        $over = self::GLOBAL_LIMIT * 4;
        $this->assertServed($this->postChunked($kind, '/upload', $over), $over, 'chunked POST /upload');

        // Over the global cap on a route without a limit: the global wording.
        $answer = $this->postChunked($kind, '/api/json', $over);
        $this->assertSame(413, $answer['status'], substr($answer['raw'], 0, 400));
        $this->assertStringContainsString('exceeds TINA4_MAX_UPLOAD_SIZE (' . self::GLOBAL_LIMIT . ' bytes)', $answer['body']);

        // Over the route's own cap: the route's wording. Tina4\Server refuses on
        // the chunk-size line that crosses it (16 + 16 bytes > 16), so the count
        // it names is that running total; php -S counts the body it received.
        $answer = $this->postChunked($kind, '/tiny', 64, 16);
        $this->assertRefused(
            $answer,
            self::routeRefusal($kind === 'builtin' ? 32 : 64, self::TINY_LIMIT),
            'chunked POST /tiny'
        );

        $answer = $this->postChunked($kind, '/upload', self::UPLOAD_LIMIT + 65536, 65536);
        $this->assertRefused(
            $answer,
            self::routeRefusal(self::UPLOAD_LIMIT + 65536, self::UPLOAD_LIMIT),
            'chunked POST /upload over its cap'
        );
    }

    #[DataProvider('servers')]
    public function testAnUnmatchedPathKeepsTheGlobalLimit(string $kind): void
    {
        $over = self::GLOBAL_LIMIT * 4;
        $this->assertRefused($this->post($kind, '/nowhere', $over), self::globalRefusal($over), 'POST /nowhere');
        // A path that IS a raised route, but for another method.
        $this->assertRefused($this->post($kind, '/files/42', $over), self::globalRefusal($over), 'POST /files/42 (PUT only)');
        // A segment too many is another path, not /upload.
        $this->assertRefused($this->post($kind, '/upload/extra', $over), self::globalRefusal($over), 'POST /upload/extra');
        // Under the cap an unmatched path still reaches the router: 404, not 413.
        $this->assertSame(404, $this->post($kind, '/nowhere', 16)['status']);
    }

    #[DataProvider('servers')]
    public function testThe413OverARouteLimitNamesTheRoutesMaxBodySize(string $kind): void
    {
        $bytes = self::UPLOAD_LIMIT + 1024;
        $answer = $this->post($kind, '/upload', $bytes);
        $this->assertRefused($answer, self::routeRefusal($bytes, self::UPLOAD_LIMIT), 'POST /upload over its cap');
        $this->assertStringNotContainsString('TINA4_MAX_UPLOAD_SIZE', $answer['body']);

        // The ADR-0068 transport shape.
        $this->assertSame(['application/json'], $answer['headers']['content-type'] ?? null);
        $this->assertSame([(string)strlen($answer['body'])], $answer['headers']['content-length'] ?? null);
        foreach (self::SECURITY_HEADERS as $name => $value) {
            $this->assertSame([$value], $answer['headers'][$name] ?? null, "{$name} on the 413");
        }
        $this->assertStringContainsString("default-src 'self'", $answer['headers']['content-security-policy'][0] ?? '');
        if ($kind === 'builtin') {
            $this->assertSame(['close'], $answer['headers']['connection'] ?? null);
        }
    }

    #[DataProvider('servers')]
    public function testEveryRouteDeclarationFormCanSetTheLimit(string $kind): void
    {
        $over = self::GLOBAL_LIMIT * 4;
        $forms = [
            'the chain' => ['POST', '/upload'],
            'the chain inside a group' => ['POST', '/v1/upload'],
            'a docblock @maxBodySize beside @noauth' => ['POST', '/doc-upload'],
            'a docblock in a file-based route (post.php)' => ['POST', '/conv-upload'],
            'the chain after any(), on POST' => ['POST', '/any-upload'],
            'the chain after any(), on PATCH' => ['PATCH', '/any-upload'],
            'a docblock on any(), on PUT' => ['PUT', '/any-doc'],
            'a docblock on any(), on DELETE' => ['DELETE', '/any-doc'],
        ];
        foreach ($forms as $form => [$method, $path]) {
            $this->assertServed($this->post($kind, $path, $over, $method), $over, "{$form}: {$method} {$path}");
            $this->assertRefused(
                $this->post($kind, $path, self::UPLOAD_LIMIT + 1, $method),
                self::routeRefusal(self::UPLOAD_LIMIT + 1, self::UPLOAD_LIMIT),
                "{$form}: {$method} {$path} over its cap"
            );
        }
    }

    public function testAnInvalidLimitIsRefusedAtRegistration(): void
    {
        $handler = static fn ($request, $response) => $response->json([]);

        foreach ([-1, 1.5, '10', '', true, false, null, [10]] as $bad) {
            try {
                Router::post('/bad', $handler)->noAuth()->maxBodySize($bad);
                $this->fail('maxBodySize accepted ' . var_export($bad, true));
            } catch (\InvalidArgumentException $refused) {
                $this->assertStringContainsString('maxBodySize', $refused->getMessage());
            }
        }

        foreach (['-1', '1.5', 'ten', '', '99999999999999999999', 'true'] as $bad) {
            $doc = "/**\n * @noauth\n * @maxBodySize {$bad}\n */";
            $closure = eval("return {$doc} function (\$request, \$response) { return \$response->json([]); };");
            try {
                Router::post('/bad-doc', $closure);
                $this->fail("a docblock @maxBodySize '{$bad}' was accepted");
            } catch (\InvalidArgumentException $refused) {
                $this->assertStringContainsString('maxBodySize', $refused->getMessage());
            }
        }

        // A whole number of zero or more is accepted.
        Router::post('/zero', $handler)->noAuth()->maxBodySize(0);
        Router::post('/big', $handler)->noAuth()->maxBodySize(PHP_INT_MAX);
        $this->assertSame(0, Router::bodyLimitFor('POST', '/zero'));
        $this->assertSame(PHP_INT_MAX, Router::bodyLimitFor('POST', '/big'));
    }

    public function testARefusedBodyIsAPayloadTooLargeThatOldCallersStillCatch(): void
    {
        // A host SAPI hands Request the body it already read. Request refuses it
        // with Tina4\PayloadTooLarge, which App::__invoke turns into the 413;
        // it extends \RuntimeException, which Request threw before, so a caller
        // catching that still catches it.
        $handler = static fn ($request, $response) => $response->json([]);
        Router::post('/small', $handler)->noAuth()->maxBodySize(8);

        try {
            new \Tina4\Request(method: 'POST', path: '/small?x=1', headers: ['content-length' => '9'], rawBody: '');
            $this->fail('a declared length over the route cap was accepted');
        } catch (\RuntimeException $refused) {
            $this->assertInstanceOf(\Tina4\PayloadTooLarge::class, $refused);
            $this->assertSame(\Tina4\BodyLimit::message(9, \Tina4\BodyLimit::ROUTE_SOURCE, 8), $refused->getMessage());
            $this->assertSame("Request body (9 bytes) exceeds the route's max_body_size (8 bytes)", $refused->getMessage());
        } finally {
            http_response_code(200);
        }

        // No Content-Length (chunked under a host SAPI): the received body is measured.
        try {
            new \Tina4\Request(method: 'POST', path: '/small', headers: [], rawBody: str_repeat('a', 12));
            $this->fail('a received body over the route cap was accepted');
        } catch (\Tina4\PayloadTooLarge $refused) {
            $this->assertSame("Request body (12 bytes) exceeds the route's max_body_size (8 bytes)", $refused->getMessage());
        } finally {
            http_response_code(200);
        }

        $accepted = new \Tina4\Request(method: 'POST', path: '/small', headers: ['content-length' => '8'], rawBody: '12345678');
        $this->assertSame('12345678', $accepted->rawBody);
    }

    // ── what the server asks the router ─────────────────────────────────────

    public function testTheRouteIsFoundTheWayTheDispatcherFindsIt(): void
    {
        $handler = static fn ($request, $response) => $response->json([]);
        Router::post('/plain', $handler)->noAuth();
        Router::put('/items/{id:int}', $handler)->noAuth()->maxBodySize(1234);
        Router::get('/docs/{rest:.*}', $handler)->maxBodySize(77);

        $this->assertNull(Router::bodyLimitFor('POST', '/plain'), 'a route without a limit');
        $this->assertNull(Router::bodyLimitFor('POST', '/nowhere'), 'an unmatched path');
        $this->assertSame(1234, Router::bodyLimitFor('PUT', '/items/7'));
        $this->assertSame(1234, Router::bodyLimitFor('put', '/items/7/'));
        $this->assertNull(Router::bodyLimitFor('POST', '/items/7'), 'another method');
        $this->assertNull(Router::bodyLimitFor('PUT', '/items/7/8'), 'another path');
        $this->assertSame(77, Router::bodyLimitFor('GET', '/docs/a/b%2Fc'));
        $this->assertSame(77, Router::bodyLimitFor('HEAD', '/docs/a'), 'HEAD reaches the GET route, as dispatch does');

        // With TINA4_TRAILING_SLASH_REDIRECT on, "/items/7/" is answered with a
        // 301 and served by no route, so it keeps the global cap.
        putenv('TINA4_TRAILING_SLASH_REDIRECT=true');
        $_ENV['TINA4_TRAILING_SLASH_REDIRECT'] = 'true';
        try {
            $this->assertNull(Router::bodyLimitFor('PUT', '/items/7/'));
            $this->assertSame(1234, Router::bodyLimitFor('PUT', '/items/7'));
        } finally {
            putenv('TINA4_TRAILING_SLASH_REDIRECT');
            unset($_ENV['TINA4_TRAILING_SLASH_REDIRECT']);
        }
    }

    #[DataProvider('servers')]
    public function testTheLimitIsAppliedBeforeTheAuthGate(string $kind): void
    {
        // ADR-0121 section 8: the cap is decided from the head, before the
        // dispatcher runs, so a secured route that raises it reads that many
        // bytes from an unauthenticated client before it answers 401.
        $over = self::GLOBAL_LIMIT * 4;
        $this->assertSame(401, $this->post($kind, '/secure-upload', $over)['status']);
        $this->assertRefused(
            $this->post($kind, '/secure-upload', self::UPLOAD_LIMIT + 1),
            self::routeRefusal(self::UPLOAD_LIMIT + 1, self::UPLOAD_LIMIT),
            'POST /secure-upload over its cap, no token'
        );
    }
}
