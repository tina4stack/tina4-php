<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


use PHPUnit\Framework\TestCase;
use Tina4\Middleware;
use Tina4\Router;
use Tina4\TestClient;

/**
 * Middleware that guards a route but cannot be found must stop the request.
 *
 * A misspelt or unloaded middleware name used to be logged as a warning and
 * SKIPPED, so the handler it was meant to protect (an auth or CSRF check, say)
 * ran unguarded. A global middleware class that did not exist either crashed
 * the dispatch or was silently ignored. Now both fail CLOSED: the error is
 * logged and the client gets a 500; the handler never runs.
 *
 * Real Router dispatch through TestClient; no doubles.
 */
class RouteMiddlewareFailClosedTest extends TestCase
{
    public static int $handlerRuns = 0;

    protected function setUp(): void
    {
        Router::clear();
        Middleware::reset();
        self::$handlerRuns = 0;
    }

    protected function tearDown(): void
    {
        Router::clear();
        Middleware::reset();
    }

    private static function handler(): \Closure
    {
        return static function ($request, $response) {
            RouteMiddlewareFailClosedTest::$handlerRuns++;
            return $response->json(['ran' => true]);
        };
    }

    private static function header(\Tina4\TestResponse $answer, string $name): ?string
    {
        foreach ($answer->headers as $key => $value) {
            if (strcasecmp((string)$key, $name) === 0) {
                return is_array($value) ? (string)reset($value) : (string)$value;
            }
        }
        return null;
    }

    public function testAnUnknownRouteMiddlewareNameAnswers500AndSkipsTheHandler(): void
    {
        Router::get('/guarded', self::handler())->middleware(['NoSuchFailClosedMiddleware']);
        $answer = (new TestClient())->get('/guarded');
        $this->assertSame(500, $answer->status);
        $this->assertSame(0, self::$handlerRuns, 'the handler ran behind a middleware that does not exist');
    }

    public function testANonCallableRouteMiddlewareAnswers500AndSkipsTheHandler(): void
    {
        Router::get('/guarded', self::handler())->middleware([42]);
        $answer = (new TestClient())->get('/guarded');
        $this->assertSame(500, $answer->status);
        $this->assertSame(0, self::$handlerRuns);
    }

    public function testARealMiddlewareClassStillRuns(): void
    {
        Router::get('/guarded', self::handler())->middleware([FailClosedProbeMiddleware::class]);
        $answer = (new TestClient())->get('/guarded');
        $this->assertSame(200, $answer->status);
        $this->assertSame(1, self::$handlerRuns);
        $this->assertSame('yes', self::header($answer, 'X-Probe'));
    }

    public function testACallableMiddlewareStillRuns(): void
    {
        Router::get('/guarded', self::handler())->middleware([
            static fn ($request, $response) => null,
        ]);
        $this->assertSame(200, (new TestClient())->get('/guarded')->status);
        $this->assertSame(1, self::$handlerRuns);
    }

    public function testAResponseCacheSpecStillResolves(): void
    {
        Router::get('/guarded', self::handler())->middleware(['ResponseCache:300']);
        $answer = (new TestClient())->get('/guarded');
        $this->assertSame(200, $answer->status);
        $this->assertSame(1, self::$handlerRuns);
        $this->assertNotNull(self::header($answer, 'X-Cache'), 'ResponseCache did not run');
    }

    public function testAnUnknownGlobalMiddlewareAnswers500AndSkipsTheHandler(): void
    {
        Router::get('/open', self::handler());
        Middleware::use('NoSuchGlobalFailClosedMiddleware');
        $answer = (new TestClient())->get('/open');
        $this->assertSame(500, $answer->status);
        $this->assertSame(0, self::$handlerRuns, 'the handler ran behind a global middleware that does not exist');
    }

    public function testAKnownGlobalMiddlewareStillRuns(): void
    {
        Router::get('/open', self::handler());
        Middleware::use(FailClosedProbeMiddleware::class);
        $answer = (new TestClient())->get('/open');
        $this->assertSame(200, $answer->status);
        $this->assertSame(1, self::$handlerRuns);
        $this->assertSame('yes', self::header($answer, 'X-Probe'));
    }
}

/** A real middleware class: stamps a header and lets the request through. */
class FailClosedProbeMiddleware
{
    public static function beforeProbe($request, $response)
    {
        $response->header('X-Probe', 'yes');
        return null;
    }
}
