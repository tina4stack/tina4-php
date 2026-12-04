<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * `auth_required`, as Router::getRoutes() and the dev MCP route_list tool
 * report it, must be what the auth gate actually enforces.
 *
 * They disagreed in opposite directions: route_list read `!noAuth`, so every
 * public GET was reported protected; getRoutes read `secure && !noAuth`, so a
 * plain POST - which the gate refuses without a token - was reported open.
 *
 * Property: for every row, `auth_required` equals whether an anonymous request
 * through TestClient (the same gate as the live server) is refused with 401.
 * Real MCP dispatch, real Router, real gate, no mocks.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\McpServer;
use Tina4\Router;
use Tina4\TestClient;

class RouteListAuthMatchesGateTest extends TestCase
{
    private const ENV = ['TINA4_DEBUG', 'TINA4_MCP', 'TINA4_CSRF', 'TINA4_SECRET', 'TINA4_API_KEY'];
    private array $savedEnv = [];

    protected function setUp(): void
    {
        foreach (self::ENV as $k) {
            $this->savedEnv[$k] = getenv($k) === false ? null : getenv($k);
        }
        $this->setEnv('TINA4_DEBUG', 'true');
        $this->setEnv('TINA4_MCP', 'true');
        $this->setEnv('TINA4_CSRF', 'false');
        $this->setEnv('TINA4_SECRET', 'route-list-auth-secret-0123456789');
        $this->setEnv('TINA4_API_KEY', null);
        Router::clear();
        McpServer::resetDefaultServer();

        $h = fn($req, $res) => $res->json(['ok' => true]);
        Router::get('/get', $h);
        Router::get('/get-secure', $h)->secure();
        Router::get('/get-role', $h)->role('admin');
        Router::post('/post', $h);
        Router::post('/post-noauth', $h)->noAuth();
        Router::put('/put', $h);
        Router::patch('/patch-noauth', $h)->noAuth();
        Router::delete('/delete', $h);
        Router::post('/post-role-noauth', $h)->role('admin')->noAuth();
    }

    protected function tearDown(): void
    {
        Router::clear();
        McpServer::resetDefaultServer();
        foreach ($this->savedEnv as $k => $v) {
            $this->setEnv($k, $v);
        }
    }

    private function setEnv(string $k, ?string $v): void
    {
        if ($v === null) {
            putenv($k);
            unset($_ENV[$k]);
        } else {
            putenv("{$k}={$v}");
            $_ENV[$k] = $v;
        }
    }

    /** What the gate does to an anonymous caller: true when it is refused. */
    private function gateRefusesAnonymous(string $method, string $path): bool
    {
        $client = new TestClient();
        $res = match ($method) {
            'GET' => $client->get($path),
            'POST' => $client->post($path, ['x' => 1]),
            'PUT' => $client->put($path, ['x' => 1]),
            'PATCH' => $client->patch($path, ['x' => 1]),
            'DELETE' => $client->delete($path),
        };
        $this->assertContains($res->status, [200, 401, 403], "$method $path answered {$res->status}");
        return $res->status === 401 || $res->status === 403;
    }

    /** @return array<string, array{0: string, 1: string, 2: bool}> */
    public static function expected(): array
    {
        return [
            'public GET' => ['GET', '/get', false],
            'secure GET' => ['GET', '/get-secure', true],
            'role GET' => ['GET', '/get-role', true],
            'plain POST' => ['POST', '/post', true],
            'noAuth POST' => ['POST', '/post-noauth', false],
            'plain PUT' => ['PUT', '/put', true],
            'noAuth PATCH' => ['PATCH', '/patch-noauth', false],
            'plain DELETE' => ['DELETE', '/delete', true],
            'guarded noAuth POST' => ['POST', '/post-role-noauth', true],
        ];
    }

    #[DataProvider('expected')]
    public function testGateBehavesAsExpected(string $method, string $path, bool $protected): void
    {
        $this->assertSame($protected, $this->gateRefusesAnonymous($method, $path));
    }

    #[DataProvider('expected')]
    public function testRouteListReportsWhatTheGateEnforces(string $method, string $path, bool $protected): void
    {
        $rows = McpServer::getDefaultServer()->callTool('route_list', []);
        $row = null;
        foreach ($rows as $r) {
            if ($r['method'] === $method && $r['path'] === $path) {
                $row = $r;
            }
        }
        $this->assertNotNull($row, "route_list has no $method $path");
        $this->assertSame($this->gateRefusesAnonymous($method, $path), $row['auth_required'], "route_list $method $path");
        $this->assertSame($protected, $row['auth_required']);
    }

    #[DataProvider('expected')]
    public function testGetRoutesReportsWhatTheGateEnforces(string $method, string $path, bool $protected): void
    {
        $row = null;
        foreach (Router::getRoutes() as $r) {
            if ($r['method'] === $method && $r['pattern'] === $path) {
                $row = $r;
            }
        }
        $this->assertNotNull($row, "getRoutes has no $method $path");
        $this->assertSame($this->gateRefusesAnonymous($method, $path), $row['auth_required'], "getRoutes $method $path");
        $this->assertSame($protected, $row['auth_required']);
    }
}
