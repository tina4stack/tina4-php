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

use PHPUnit\Framework\TestCase;
use Tina4\App;
use Tina4\Log;

class HealthTest extends TestCase
{
    private string $tempDir;
    private ?App $app = null;
    /** @var string|false|null TINA4_DEBUG before withDebug() changed it; null when untouched. */
    private string|false|null $savedDebug = null;

    /** Pin TINA4_DEBUG for one test; tearDown restores it. */
    private function withDebug(string $value): void
    {
        if ($this->savedDebug === null) {
            $this->savedDebug = getenv('TINA4_DEBUG');
        }
        putenv('TINA4_DEBUG=' . $value);
        $_ENV['TINA4_DEBUG'] = $value;
    }

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/tina4_health_test_' . uniqid();
        mkdir($this->tempDir, 0755, true);
        Log::reset();
    }

    protected function tearDown(): void
    {
        if ($this->savedDebug !== null) {
            if ($this->savedDebug === false) {
                putenv('TINA4_DEBUG');
                unset($_ENV['TINA4_DEBUG']);
            } else {
                putenv('TINA4_DEBUG=' . $this->savedDebug);
                $_ENV['TINA4_DEBUG'] = $this->savedDebug;
            }
            $this->savedDebug = null;
        }
        if ($this->app !== null) {
            // Release the App's global error/exception handlers inside this test's
            // boundary and neutralise its __destruct so the Router-reachable App
            // can't restore them a second time at a later GC (which PHPUnit flags
            // "removed error handlers other than its own").
            AppTestSupport::releaseHandlers($this->app);
            $this->app = null;
        }
        Log::reset();

        // Clean up log files
        $logDir = $this->tempDir . '/logs';
        if (is_dir($logDir)) {
            $files = glob($logDir . '/*');
            if ($files) {
                foreach ($files as $file) {
                    unlink($file);
                }
            }
            rmdir($logDir);
        }

        if (is_dir($this->tempDir)) {
            // Remove any other temp files
            $files = glob($this->tempDir . '/*');
            if ($files) {
                foreach ($files as $file) {
                    if (is_file($file)) {
                        unlink($file);
                    }
                }
            }
            rmdir($this->tempDir);
        }
    }

    public function testHealthDataStructure(): void
    {
        $this->withDebug('false');
        $this->app = new App(basePath: $this->tempDir);

        $health = $this->app->getHealthData();

        $this->assertArrayHasKey('status', $health);
        $this->assertArrayHasKey('uptime', $health);
        $this->assertArrayHasKey('framework', $health);
        // ADR-0078: the version is disclosed in debug mode only.
        $this->assertArrayNotHasKey('version', $health);
    }

    public function testHealthStatusIsOk(): void
    {
        $this->app = new App(basePath: $this->tempDir);

        $health = $this->app->getHealthData();

        $this->assertEquals('ok', $health['status']);
    }

    public function testHealthVersionIs3(): void
    {
        $this->withDebug('true');
        $this->app = new App(basePath: $this->tempDir);

        $health = $this->app->getHealthData();

        $this->assertEquals(App::$VERSION, $health['version']);
    }

    public function testHealthUptimeIsNumeric(): void
    {
        $this->app = new App(basePath: $this->tempDir);

        $health = $this->app->getHealthData();

        $this->assertIsFloat($health['uptime']);
        $this->assertGreaterThanOrEqual(0, $health['uptime']);
    }

    /**
     * ADR-0046: health is a SYSTEM route, answered by the dispatcher before the
     * route table is consulted, so it is no longer an application route that a
     * catch-all or a later registration could shadow.
     */
    public function testHealthIsNotAnApplicationRoute(): void
    {
        $this->app = new App(basePath: $this->tempDir);

        $this->assertArrayNotHasKey('GET', $this->app->getRoutes());
        foreach (\Tina4\Router::getRoutes() as $route) {
            $this->assertNotContains($route['path'], ['/health', '/__health', '/ready', '/__ready']);
        }
    }

    public function testTheDispatcherAnswersHealthWithTheHealthData(): void
    {
        $this->withDebug('true');
        $this->app = new App(basePath: $this->tempDir);

        $response = \Tina4\Router::dispatch(
            new \Tina4\Request(method: 'GET', path: '/health', headers: [], body: '', query: [], ip: '127.0.0.1', remoteIp: '127.0.0.1'),
            new \Tina4\Response()
        );
        $result = json_decode($response->getBody(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertEquals('ok', $result['status']);
        $this->assertEquals(App::$VERSION, $result['version']);
    }

    public function testAppVersion(): void
    {
        $this->assertEquals(App::$VERSION, App::$VERSION);
    }

    public function testAppStartAndStop(): void
    {
        $this->app = new App(basePath: $this->tempDir);

        $this->assertFalse($this->app->isRunning());

        $this->app->start();
        $this->assertTrue($this->app->isRunning());

        $this->app->shutdown();
        $this->assertFalse($this->app->isRunning());
    }

    public function testShutdownCallbacks(): void
    {
        $this->app = new App(basePath: $this->tempDir);
        $called = false;

        $this->app->onShutdown(function () use (&$called) {
            $called = true;
        });

        $this->app->start();
        $this->app->shutdown();

        $this->assertTrue($called);
    }

    public function testShutdownNotCalledWhenNotRunning(): void
    {
        $this->app = new App(basePath: $this->tempDir);
        $called = false;

        $this->app->onShutdown(function () use (&$called) {
            $called = true;
        });

        // Don't start, just shutdown
        $this->app->shutdown();

        $this->assertFalse($called);
    }

    public function testRouteRegistration(): void
    {
        $this->app = new App(basePath: $this->tempDir);

        $this->app->get('/test', fn() => 'get');
        $this->app->post('/test', fn() => 'post');
        $this->app->put('/test', fn() => 'put');
        $this->app->delete('/test', fn() => 'delete');
        $this->app->patch('/test', fn() => 'patch');

        $routes = $this->app->getRoutes();

        $this->assertArrayHasKey('/test', $routes['GET']);
        $this->assertArrayHasKey('/test', $routes['POST']);
        $this->assertArrayHasKey('/test', $routes['PUT']);
        $this->assertArrayHasKey('/test', $routes['DELETE']);
        $this->assertArrayHasKey('/test', $routes['PATCH']);
    }

    public function testMiddlewareRegistration(): void
    {
        $this->app = new App(basePath: $this->tempDir);

        $middleware = fn() => null;
        $this->app->addMiddleware($middleware);

        $this->assertCount(1, $this->app->getMiddleware());
    }

    public function testHealthJsonOutput(): void
    {
        $this->withDebug('true');
        $this->app = new App(basePath: $this->tempDir);

        $health = $this->app->getHealthData();
        $json = json_encode($health);

        $this->assertJson($json);

        $decoded = json_decode($json, true);
        $this->assertEquals('ok', $decoded['status']);
        $this->assertEquals(App::$VERSION, $decoded['version']);
    }
}
