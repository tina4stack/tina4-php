<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * Only the dev dashboard's own routes skip the auth gate.
 *
 * The gate used to skip any request whose path started with the characters
 * "/__dev", so a write route of the application's own named /__developer/...,
 * /__devices or /__dev/... ran with no token, with debug on or off. A route
 * now skips the gate because DevAdmin registered it, not because of its path.
 *
 * Run: ./vendor/bin/phpunit tests/DevAdminAuthScopeTest.php
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\DevAdmin;
use Tina4\ErrorTracker;
use Tina4\McpServer;
use Tina4\Middleware;
use Tina4\Request;
use Tina4\Response;
use Tina4\Router;

class DevAdminAuthScopeTest extends TestCase
{
    private const KEYS = ['TINA4_DEBUG', 'TINA4_SECRET', 'TINA4_API_KEY', 'TINA4_LOG_LEVEL', 'TINA4_MCP', 'TINA4_AI_URL',
        'TINA4_IMAGE_URL'];

    /** @var array<string,string|false> */
    private array $savedEnv = [];
    private string $origCwd = '';
    private string $projectDir = '';

    protected function setUp(): void
    {
        Router::clear();
        Middleware::reset();
        McpServer::resetDefaultServer();
        foreach (self::KEYS as $k) {
            $this->savedEnv[$k] = getenv($k);
            putenv($k);
            unset($_ENV[$k]);
        }
        $this->origCwd = getcwd() ?: '.';
        $this->projectDir = sys_get_temp_dir() . '/tina4_devauth_' . bin2hex(random_bytes(8));
        mkdir($this->projectDir . '/src/routes', 0700, true);
        chdir($this->projectDir);
        $this->env('TINA4_SECRET', 'dev-admin-auth-scope-secret-0123456789');
        $this->env('TINA4_LOG_LEVEL', 'NONE');
    }

    protected function tearDown(): void
    {
        chdir($this->origCwd);
        Router::clear();
        Middleware::reset();
        McpServer::resetDefaultServer();
        ErrorTracker::reset();
        \Tina4\Log::reset();
        exec('rm -rf ' . escapeshellarg($this->projectDir));
        foreach (self::KEYS as $k) {
            unset($_ENV[$k]);
            $saved = $this->savedEnv[$k] ?? false;
            $saved === false ? putenv($k) : putenv("{$k}={$saved}");
        }
    }

    private function env(string $key, string $value): void
    {
        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
    }

    private function post(string $path): Response
    {
        return $this->send('POST', $path);
    }

    private function send(string $method, string $path): Response
    {
        $request = Request::create(method: $method, path: $path, body: '{}',
            headers: ['content-type' => 'application/json', 'sec-fetch-site' => 'same-origin'], remoteIp: '127.0.0.1');
        return Router::dispatch($request, new Response(true));
    }

    /** Bind a loopback port, learn its number, close it: nothing listens there. */
    private function closedPort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($socket, 'could not bind a probe port');
        $name = (string)stream_socket_get_name($socket, false);
        fclose($socket);
        return (int)substr($name, (int)strrpos($name, ':') + 1);
    }

    /** @return array<string, array{string, string}> */
    public static function applicationRoutes(): array
    {
        $cases = [];
        foreach (['false', 'true'] as $debug) {
            foreach (['/__developer/secret', '/__devices', '/__dev/mine'] as $path) {
                $cases["{$path} debug={$debug}"] = [$path, $debug];
            }
        }
        return $cases;
    }

    #[DataProvider('applicationRoutes')]
    public function testAnApplicationWriteRouteNeedsATokenWhateverItsPath(string $path, string $debug): void
    {
        $this->env('TINA4_DEBUG', $debug);
        if ($debug === 'true') {
            DevAdmin::register();
        }
        Router::post($path, fn($request, $response) => $response->json(['ran' => true]));

        $response = $this->post($path);

        $this->assertSame(401, $response->getStatusCode(), "{$path} ran with no token");
        $this->assertStringNotContainsString('"ran"', $response->getBody());
    }

    public function testEveryDashboardWriteRouteStillSkipsTheGate(): void
    {
        $this->env('TINA4_DEBUG', 'true');
        // The dashboard's AI and image proxies call out; point them at a closed
        // loopback port so they answer at once instead of reaching a real model.
        $closed = $this->closedPort();
        $this->env('TINA4_AI_URL', "http://127.0.0.1:{$closed}/api/chat");
        $this->env('TINA4_IMAGE_URL', "http://127.0.0.1:{$closed}");
        DevAdmin::register();

        // Every write route DevAdmin registered, as the public route list shows them.
        $writes = array_values(array_filter(Router::getRoutes(), static fn(array $route): bool
            => in_array($route['method'], ['POST', 'PUT', 'PATCH', 'DELETE'], true) && !empty($route['devAdmin'])));
        $this->assertGreaterThan(20, count($writes), 'DevAdmin registered no write routes to check');

        // CONTROL: the same tokenless request to an application write route is
        // refused by the gate, so a non-401 below is the gate letting it through.
        Router::post('/__dev/api/not-the-dashboards', fn($request, $response) => $response->json(['ran' => true]));
        $this->assertSame(401, $this->send('POST', '/__dev/api/not-the-dashboards')->getStatusCode());

        foreach ($writes as $route) {
            // A real request with no token, no session and no API key.
            $response = $this->send($route['method'], $route['pattern']);
            $this->assertNotSame(401, $response->getStatusCode(),
                "{$route['method']} {$route['pattern']} was refused by the auth gate: " . $response->getBody());
        }
    }

    public function testADashboardWriteRouteAnswersWithoutAToken(): void
    {
        $this->env('TINA4_DEBUG', 'true');
        DevAdmin::register();

        $this->assertSame(200, $this->post('/__dev/api/messages/clear')->getStatusCode());
    }

    public function testARouteAddedAfterTheDashboardTakesTheNormalRules(): void
    {
        try {
            Router::devAdminRoutes(function (): void {
                Router::post('/__dev/api/inside', fn($request, $response) => $response->json(['ran' => true]));
                throw new \RuntimeException('registration failed');
            });
        } catch (\RuntimeException) {
        }
        Router::post('/__dev/api/after', fn($request, $response) => $response->json(['ran' => true]));

        $this->assertSame(200, $this->post('/__dev/api/inside')->getStatusCode());
        $this->assertSame(401, $this->post('/__dev/api/after')->getStatusCode());
    }
}
