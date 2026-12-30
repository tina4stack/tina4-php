<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


/**
 * Tina4 — The Intelligent Native Application 4ramework
 * Copyright (c) 2026 Code Infinity
 * License: MPL-2.0 https://mozilla.org/MPL/2.0/
 */

namespace Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tina4\Auth;
use Tina4\Router;

/**
 * ->noAuth() and ->secure() on one route: the LAST call decides.
 *
 * The two used to be independent flags. A write route chained
 * ->noAuth()->secure() stayed public, because the gate asked a write route
 * only about noAuth; a read route chained ->secure()->noAuth() stayed locked,
 * because it asked a read route only about secure. The Python master keeps
 * one auth flag that each call overwrites, so the last call wins.
 *
 * The built-in GraphQL route from GraphQL::register() is public; ->secure()
 * chained on it locks it.
 *
 * Everything runs against tests/fixtures/route_auth_order_server.php: a real
 * App on Tina4's own socket server, answered over real HTTP. No mocks.
 */
class RouteAuthLastCallWinsTest extends TestCase
{
    private const SECRET = 'authorder-test-secret-0123456789abcdef01234567';

    private static string $log = '';

    private static int $port = 0;

    /** @var resource|null the fixture server this test started */
    private static $process = null;

    public static function setUpBeforeClass(): void
    {
        self::$port = \FreePort::get();
        self::$log = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'authorder-' . self::$port . '-' . bin2hex(random_bytes(3)) . '.log';
        $environment = array_filter(getenv(), fn($key) => !str_starts_with($key, 'TINA4_'), ARRAY_FILTER_USE_KEY);
        $environment = array_merge($environment, [
            'TINA4_OVERRIDE_CLIENT' => 'true',
            'TINA4_SECRET' => self::SECRET,
            'TINA4_DEBUG' => 'false',
            'TINA4_AUTO_MIGRATE' => 'false',
            'TINA4_NO_BROWSER' => 'true',
            'TINA4_SUPPRESS' => 'true',
        ]);
        $nullDevice = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        // The array form of proc_open runs php itself, no shell, so the
        // signal in tearDownAfterClass reaches the server and nothing else.
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/route_auth_order_server.php', (string)self::$port],
            [0 => ['file', $nullDevice, 'r'], 1 => ['file', self::$log, 'a'], 2 => ['file', self::$log, 'a']],
            $pipes,
            sys_get_temp_dir(),
            $environment
        );
        if (!is_resource($process)) {
            throw new RuntimeException('could not start the route auth fixture server');
        }
        self::$process = $process;

        $deadline = microtime(true) + 20.0;
        while (microtime(true) < $deadline) {
            if (!proc_get_status($process)['running']) {
                throw new RuntimeException('the fixture server exited: ' . @file_get_contents(self::$log));
            }
            if (str_starts_with(self::raw("GET /order/get/secure-noauth HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n", 2.0), 'HTTP/')) {
                return;
            }
            usleep(50000);
        }
        throw new RuntimeException('the fixture server never answered: ' . @file_get_contents(self::$log));
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$process)) {
            proc_terminate(self::$process, 15);
            $wait = microtime(true) + 5;
            while (proc_get_status(self::$process)['running'] && microtime(true) < $wait) {
                usleep(50000);
            }
            if (proc_get_status(self::$process)['running']) {
                proc_terminate(self::$process, 9);
            }
            proc_close(self::$process);
        }
        self::$process = null;
        @unlink(self::$log);
    }

    /** @return array<string, array{string, string, int}> method, path, status with no token */
    public static function chains(): array
    {
        return [
            'POST ->noAuth()->secure() needs a token' => ['POST', '/order/post/noauth-secure', 401],
            'POST ->secure()->noAuth() is public' => ['POST', '/order/post/secure-noauth', 200],
            'GET ->noAuth()->secure() needs a token' => ['GET', '/order/get/noauth-secure', 401],
            'GET ->secure()->noAuth() is public' => ['GET', '/order/get/secure-noauth', 200],
            'any() POST ->noAuth()->secure() needs a token' => ['POST', '/order/any/noauth-secure', 401],
            'any() GET ->noAuth()->secure() needs a token' => ['GET', '/order/any/noauth-secure', 401],
            'any() POST ->secure()->noAuth() is public' => ['POST', '/order/any/secure-noauth', 200],
            'any() GET ->secure()->noAuth() is public' => ['GET', '/order/any/secure-noauth', 200],
            'a role guard needs a token after ->noAuth()' => ['GET', '/order/role-noauth', 401],
        ];
    }

    #[DataProvider('chains')]
    public function testTheLastAuthCallDecidesWithNoToken(string $method, string $path, int $status): void
    {
        $answer = $this->request($method, $path);
        $this->assertSame($status, $answer['status'], "{$method} {$path}: " . $answer['body']);
        if ($status === 200) {
            $this->assertSame(['ok' => true], json_decode($answer['body'], true));
        }
    }

    /** @return array<string, array{string, string}> the chains that end in ->secure() */
    public static function securedChains(): array
    {
        return [
            'POST ->noAuth()->secure()' => ['POST', '/order/post/noauth-secure'],
            'GET ->noAuth()->secure()' => ['GET', '/order/get/noauth-secure'],
            'any() POST ->noAuth()->secure()' => ['POST', '/order/any/noauth-secure'],
        ];
    }

    #[DataProvider('securedChains')]
    public function testARouteSecuredLastAnswersAValidToken(string $method, string $path): void
    {
        $answer = $this->request($method, $path, token: Auth::getToken(['sub' => 'authorder'], self::SECRET));
        $this->assertSame(200, $answer['status'], "{$method} {$path}: " . $answer['body']);
        $this->assertSame(['ok' => true], json_decode($answer['body'], true));
    }

    public function testTheBuiltInGraphqlRouteIsPublicByDefault(): void
    {
        $answer = $this->graphql('/order/graphql/public');
        $this->assertSame(200, $answer['status'], $answer['body']);
        $this->assertSame(['data' => ['ping' => 'pong']], json_decode($answer['body'], true));
    }

    public function testTheBuiltInGraphqlRouteWithSecureChainedNeedsAToken(): void
    {
        $answer = $this->graphql('/order/graphql/secure');
        $this->assertSame(401, $answer['status'], $answer['body']);
        $this->assertStringNotContainsString('pong', $answer['body']);
    }

    public function testTheBuiltInGraphqlRouteWithSecureChainedAnswersAValidToken(): void
    {
        $answer = $this->graphql('/order/graphql/secure', Auth::getToken(['sub' => 'authorder'], self::SECRET));
        $this->assertSame(200, $answer['status'], $answer['body']);
        $this->assertSame(['data' => ['ping' => 'pong']], json_decode($answer['body'], true));
    }

    public function testTheBuiltInGraphqlRouteHandsResolversTheVerifiedCaller(): void
    {
        $token = Auth::getToken(['sub' => 'authorder'], self::SECRET);
        $answer = $this->request('POST', '/order/graphql/secure', (string)json_encode(['query' => '{ caller }']), $token);
        $this->assertSame(200, $answer['status'], $answer['body']);
        $this->assertSame(['data' => ['caller' => 'authorder']], json_decode($answer['body'], true));
    }

    public function testTheBuiltInGraphqlRouteReopenedWithNoAuthIsPublic(): void
    {
        $answer = $this->graphql('/order/graphql/reopened');
        $this->assertSame(200, $answer['status'], $answer['body']);
        $this->assertSame(['data' => ['ping' => 'pong']], json_decode($answer['body'], true));
    }

    /**
     * The route list (and the Swagger document read from it) reports the same
     * auth state the gate enforces, last call included; a role guard keeps a
     * route marked secure after ->noAuth().
     */
    public function testTheRouteListReportsTheLastAuthCall(): void
    {
        $ok = fn($request, $response) => $response(['ok' => true]);
        Router::clear();
        try {
            Router::post('/list/post/noauth-secure', $ok)->noAuth()->secure();
            Router::get('/list/get/secure-noauth', $ok)->secure()->noAuth();
            Router::get('/list/role-noauth', $ok)->role('admin')->noAuth();
            $listed = [];
            foreach (Router::getRoutes() as $route) {
                $listed[$route['method'] . ' ' . $route['path']] = [$route['secure'], $route['noAuth'], $route['auth_required']];
            }
        } finally {
            Router::clear();
        }
        $this->assertSame([true, false, true], $listed['POST /list/post/noauth-secure']);
        $this->assertSame([false, true, false], $listed['GET /list/get/secure-noauth']);
        $this->assertSame([true, true, true], $listed['GET /list/role-noauth']);
    }

    /** @return array{status: int, body: string} */
    private function graphql(string $path, ?string $token = null): array
    {
        return $this->request('POST', $path, (string)json_encode(['query' => '{ ping }']), $token);
    }

    /**
     * One real HTTP/1.1 request on a raw socket.
     *
     * @return array{status: int, body: string}
     */
    private function request(string $method, string $path, string $body = '{}', ?string $token = null): array
    {
        $request = "{$method} {$path} HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n";
        if ($token !== null) {
            $request .= "Authorization: Bearer {$token}\r\n";
        }
        if ($method === 'POST') {
            $request .= "Content-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\n\r\n{$body}";
        } else {
            $request .= "\r\n";
        }
        $raw = self::raw($request, 10.0);
        $this->assertNotSame('', $raw, "no answer from the fixture server for {$method} {$path}: " . @file_get_contents(self::$log));
        [$head, $responseBody] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        preg_match('#^HTTP/1\.1 (\d{3})#', $head, $status);
        return ['status' => isset($status[1]) ? (int)$status[1] : 0, 'body' => $responseBody];
    }

    private static function raw(string $request, float $timeout): string
    {
        $client = @stream_socket_client('tcp://127.0.0.1:' . self::$port, $errno, $errstr, $timeout);
        if (!is_resource($client)) {
            return '';
        }
        stream_set_timeout($client, (int)ceil($timeout));
        fwrite($client, $request);
        $response = '';
        $deadline = microtime(true) + $timeout;
        while (!feof($client) && microtime(true) < $deadline) {
            $chunk = fread($client, 65536);
            if ($chunk === false) {
                break;
            }
            $response .= $chunk;
            if ($chunk === '' && (stream_get_meta_data($client)['timed_out'] ?? false)) {
                break;
            }
        }
        fclose($client);
        return $response;
    }
}
