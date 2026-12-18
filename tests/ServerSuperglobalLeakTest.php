<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


/**
 * Regression tests for the $_SERVER HTTP_* leak across requests under the
 * built-in stream_socket_server (Tina4\Server).
 *
 * Bug: $_SERVER is process-global across the long-running socket server.
 * Prior to 3.11.17, populateSuperglobals only ADDED HTTP_* keys for the
 * current request — it never removed keys from the previous request.
 * Result: an unauthenticated request following an authenticated one would
 * see the previous user's bearer token in $_SERVER['HTTP_AUTHORIZATION'].
 *
 * Reported by: 24now / 24call-agent.
 * Fixed in: 3.11.17 (with v2 backport).
 */

use PHPUnit\Framework\TestCase;
use Tina4\Server;

class ServerSuperglobalLeakTest extends TestCase
{
    protected function setUp(): void
    {
        // Snapshot — we restore in tearDown so we don't bleed state into other tests
        $_SERVER = [];
        $_GET = [];
        $_POST = [];
        $_COOKIE = [];
        $_FILES = [];
    }

    private function populate(array $headers, string $method = 'GET', $body = null, array $query = []): void
    {
        Server::populateSuperglobals(
            method: $method,
            rawPath: '/path',
            queryString: '',
            queryParams: $query,
            parsedBody: $body,
            headers: $headers,
            host: 'localhost',
            port: 7145,
        );
    }

    public function testAuthorizationHeaderDoesNotLeakAcrossRequests(): void
    {
        // Request 1 — authenticated
        $this->populate(['authorization' => 'Bearer leaked-AAA', 'host' => 'localhost:7145']);
        $this->assertSame('Bearer leaked-AAA', $_SERVER['HTTP_AUTHORIZATION']);

        // Request 2 — anonymous, no Authorization header sent
        $this->populate(['host' => 'localhost:7145']);
        $this->assertArrayNotHasKey(
            'HTTP_AUTHORIZATION',
            $_SERVER,
            'Authorization from request 1 leaked into request 2 — security regression'
        );
    }

    public function testCookieHeaderDoesNotLeakAcrossRequests(): void
    {
        $this->populate(['cookie' => 'session=abc123', 'host' => 'localhost:7145']);
        $this->assertSame('session=abc123', $_SERVER['HTTP_COOKIE']);

        $this->populate(['host' => 'localhost:7145']);
        $this->assertArrayNotHasKey('HTTP_COOKIE', $_SERVER);
    }

    public function testIfNoneMatchHeaderDoesNotLeak(): void
    {
        $this->populate(['if-none-match' => '"etag-v1"', 'host' => 'localhost:7145']);
        $this->assertSame('"etag-v1"', $_SERVER['HTTP_IF_NONE_MATCH']);

        $this->populate(['host' => 'localhost:7145']);
        $this->assertArrayNotHasKey('HTTP_IF_NONE_MATCH', $_SERVER);
    }

    public function testCustomHeadersDoNotLeak(): void
    {
        $this->populate([
            'x-api-key'        => 'sk-secret',
            'x-tenant'         => 'acme-corp',
            'x-forwarded-for'  => '203.0.113.42',
            'host'             => 'localhost:7145',
        ]);
        $this->assertSame('sk-secret',     $_SERVER['HTTP_X_API_KEY']);
        $this->assertSame('acme-corp',     $_SERVER['HTTP_X_TENANT']);
        $this->assertSame('203.0.113.42',  $_SERVER['HTTP_X_FORWARDED_FOR']);

        $this->populate(['host' => 'localhost:7145']);
        $this->assertArrayNotHasKey('HTTP_X_API_KEY', $_SERVER);
        $this->assertArrayNotHasKey('HTTP_X_TENANT', $_SERVER);
        $this->assertArrayNotHasKey('HTTP_X_FORWARDED_FOR', $_SERVER);
    }

    public function testNonHttpServerKeysAreRetained(): void
    {
        // First request seeds CLI-style state
        $_SERVER['SCRIPT_NAME'] = 'index.php';
        $_SERVER['DOCUMENT_ROOT'] = '/app';

        $this->populate(['authorization' => 'Bearer X', 'host' => 'localhost:7145']);

        // Non-HTTP_ keys are NOT wiped — we only target HTTP_*
        $this->assertSame('index.php', $_SERVER['SCRIPT_NAME']);
        $this->assertSame('/app',      $_SERVER['DOCUMENT_ROOT']);
        // And the new request's REQUEST_METHOD / SERVER_NAME ARE set
        $this->assertSame('GET',       $_SERVER['REQUEST_METHOD']);
        $this->assertSame('localhost', $_SERVER['SERVER_NAME']);
    }

    public function testCurrentRequestHeadersOverwritePrevious(): void
    {
        // Both requests send Authorization but with DIFFERENT tokens —
        // request 2's token must win, not be merged with or appended to request 1's.
        $this->populate(['authorization' => 'Bearer user-A', 'host' => 'localhost:7145']);
        $this->assertSame('Bearer user-A', $_SERVER['HTTP_AUTHORIZATION']);

        $this->populate(['authorization' => 'Bearer user-B', 'host' => 'localhost:7145']);
        $this->assertSame('Bearer user-B', $_SERVER['HTTP_AUTHORIZATION']);
    }

    public function testFilesSuperglobalIsResetPerRequest(): void
    {
        // Simulate stale $_FILES (e.g. from a previous SAPI cycle or test pollution)
        $_FILES = [
            'avatar' => ['name' => 'leaked.png', 'tmp_name' => '/tmp/leaked', 'size' => 100],
        ];

        $this->populate(['host' => 'localhost:7145']);

        $this->assertSame([], $_FILES, '$_FILES must be reset on every request');
    }

    public function testGetAndPostFullyReassignedNotMerged(): void
    {
        $this->populate(
            ['host' => 'localhost:7145'],
            method: 'POST',
            body:   ['name' => 'Alice', 'role' => 'admin'],
            query:  ['debug' => '1'],
        );
        $this->assertSame(['debug' => '1'], $_GET);
        $this->assertSame(['name' => 'Alice', 'role' => 'admin'], $_POST);

        // Second request — different shape; verify no fields from prior request remain
        $this->populate(
            ['host' => 'localhost:7145'],
            method: 'POST',
            body:   ['email' => 'bob@example.com'],
            query:  [],
        );
        $this->assertSame([], $_GET);
        $this->assertSame(['email' => 'bob@example.com'], $_POST);
        $this->assertArrayNotHasKey('name', $_POST);
        $this->assertArrayNotHasKey('role', $_POST);
    }

    public function testCookieSuperglobalIsResetWhenHeaderAbsent(): void
    {
        $this->populate(['cookie' => 'a=1; b=2', 'host' => 'localhost:7145']);
        $this->assertSame(['a' => '1', 'b' => '2'], $_COOKIE);

        $this->populate(['host' => 'localhost:7145']);
        $this->assertSame([], $_COOKIE);
    }

    public function testEmptyHeaderKeysAreIgnored(): void
    {
        // Defensive — malformed headers shouldn't blow up populateSuperglobals
        $this->populate([
            ''       => 'should-be-ignored',
            '_path'  => '/internal',
            '_method' => 'GET',
            'host'   => 'localhost:7145',
        ]);
        $this->assertArrayNotHasKey('HTTP_', $_SERVER);
        $this->assertArrayNotHasKey('HTTP__PATH', $_SERVER);
        $this->assertArrayNotHasKey('HTTP__METHOD', $_SERVER);
    }

    /**
     * HTTP_PROXY is the one HTTP_* name that is configuration, not a header:
     * under the CLI SAPI, HTTP clients read $_SERVER['HTTP_PROXY'] as the
     * operator's outgoing proxy. A request must never be able to set it.
     */
    public function testProxyRequestHeaderIsNotMappedToServer(): void
    {
        $this->populate(['proxy' => 'http://127.0.0.1:9', 'host' => 'localhost:7145']);
        $this->assertArrayNotHasKey('HTTP_PROXY', $_SERVER);
    }

    public function testOtherProxyNamedHeadersAreStillMapped(): void
    {
        $this->populate([
            'proxy-authorization' => 'Basic abc',
            'x-proxy' => 'edge-1',
            'host' => 'localhost:7145',
        ]);
        $this->assertSame('Basic abc', $_SERVER['HTTP_PROXY_AUTHORIZATION']);
        $this->assertSame('edge-1', $_SERVER['HTTP_X_PROXY']);
    }

    /**
     * The same rule on the real built-in server: App::run() in a child process,
     * asked over a socket, with the operator's own HTTP_PROXY in its environment.
     */
    public function testRealServerNeverTakesItsProxyFromARequest(): void
    {
        $dir = \TempPath::dir('tina4_server_globals_');
        file_put_contents(
            $dir . '/index.php',
            "<?php\nrequire " . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ";\n"
            . "\\Tina4\\Router::get('/globals', fn(\$request, \$response) => \$response->json([\n"
            . "    'server' => \$_SERVER['HTTP_PROXY'] ?? null,\n"
            . "    'env' => getenv('HTTP_PROXY'),\n"
            . "    'header' => \$request->headers['proxy'] ?? null,\n"
            . "    'custom' => \$_SERVER['HTTP_X_CUSTOM'] ?? null,\n"
            . "]));\n"
            . "(new \\Tina4\\App(basePath: __DIR__))->run('127.0.0.1', (int) \$argv[1]);\n"
        );
        $port = \FreePort::get();
        $log = $dir . '/server.log';
        $proc = proc_open(
            [PHP_BINARY, $dir . '/index.php', (string) $port],
            [0 => ['file', \Tina4\Shell::nullDevice(), 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            $dir,
            array_replace(getenv() ?: [], [
                'HTTP_PROXY' => 'http://operator.test:3128',
                'TINA4_DEBUG' => 'false',
                'TINA4_SECRET' => 'server-globals-php-secret-0123456789abcdef',
                'TINA4_OVERRIDE_CLIENT' => 'true',
                'TINA4_NO_BROWSER' => 'true',
                'TINA4_SUPPRESS' => 'true',
                'TINA4_AUTO_MIGRATE' => 'false',
            ])
        );
        $this->assertIsResource($proc);

        $answers = [];
        try {
            foreach (['Proxy', 'proxy', 'PROXY'] as $name) {
                $answers[$name] = $this->askServer($port, "{$name}: http://127.0.0.1:9\r\nX-Custom: kept\r\n");
            }
        } finally {
            proc_terminate($proc, \PosixSignal::KILL);
            proc_close($proc);
            $output = (string) @file_get_contents($log);
        }

        foreach ($answers as $name => $answer) {
            $this->assertIsArray($answer, "no JSON answer for {$name}: {$output}");
            $this->assertNotSame('http://127.0.0.1:9', $answer['server'], "{$name} reached \$_SERVER['HTTP_PROXY']");
            $this->assertSame('http://operator.test:3128', $answer['env'], "{$name} changed the process environment");
            // The header itself stays readable where request data belongs.
            $this->assertSame('http://127.0.0.1:9', $answer['header']);
            $this->assertSame('kept', $answer['custom']);
        }
    }

    /** Send one GET /globals, retrying while the server boots, and decode its JSON body. */
    private function askServer(int $port, string $headers): mixed
    {
        $deadline = microtime(true) + 20;
        while (microtime(true) < $deadline) {
            $client = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 0.2);
            if ($client === false) {
                usleep(50000);
                continue;
            }
            fwrite($client, "GET /globals HTTP/1.1\r\nHost: 127.0.0.1\r\n{$headers}Connection: close\r\n\r\n");
            stream_set_timeout($client, 10);
            $response = (string) stream_get_contents($client);
            fclose($client);
            return json_decode((string) strstr($response, '{'), true);
        }
        return null;
    }
}
