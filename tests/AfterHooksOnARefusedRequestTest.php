<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * After-hooks on a request the auth gate refuses.
 *
 * The after pass covers exactly the middleware whose before pass was reached.
 * On a refused request that is the application-wide middleware (it runs before
 * the gate) and never the route's own middleware (it runs after the gate).
 * Before, a refused request ran no after-hook at all, so an application-wide
 * acquire/release pair leaked one slot per refused request.
 *
 * Real dispatch through the TestClient front controller; the trace is the
 * hooks' own side effect. Case names match tina4-python, tina4-ruby and
 * tina4-nodejs.
 */

use PHPUnit\Framework\TestCase;
use Tina4\Auth;
use Tina4\Middleware;
use Tina4\Router;
use Tina4\TestClient;

class AhrAppWidePair
{
    /** @var string[] */
    public static array $trace = [];

    public static function beforeAppWide($request, $response)
    {
        self::$trace[] = 'app before';
        return [$request, $response];
    }

    public static function afterAppWide($request, $response)
    {
        self::$trace[] = 'app after';
        return [$request, $response];
    }
}

class AhrRoutePair
{
    public static function beforeRoutePair($request, $response)
    {
        AhrAppWidePair::$trace[] = 'route before';
        return [$request, $response];
    }

    public static function afterRoutePair($request, $response)
    {
        AhrAppWidePair::$trace[] = 'route after';
        return [$request, $response];
    }
}

class AfterHooksOnARefusedRequestTest extends TestCase
{
    private const SECRET = 'after-hooks-refused-secret-0123456789abcdef';
    private string|false $priorSecret = false;

    protected function setUp(): void
    {
        $this->priorSecret = getenv('TINA4_SECRET');
        putenv('TINA4_SECRET=' . self::SECRET);
        $_ENV['TINA4_SECRET'] = self::SECRET;
        Router::clear();
        Middleware::reset();
        AhrAppWidePair::$trace = [];
        Router::get('/ahr/guarded', function ($req, $res) {
            AhrAppWidePair::$trace[] = 'handler';
            return $res->json(['ok' => true]);
        })->secure()->middleware([AhrRoutePair::class]);
        Middleware::use(AhrAppWidePair::class);
    }

    protected function tearDown(): void
    {
        Router::clear();
        Middleware::reset();
        if ($this->priorSecret === false) {
            putenv('TINA4_SECRET');
            unset($_ENV['TINA4_SECRET']);
        } else {
            putenv('TINA4_SECRET=' . $this->priorSecret);
            $_ENV['TINA4_SECRET'] = $this->priorSecret;
        }
    }

    public function testARefusedRequestRunsTheAppWideAfterHooks(): void
    {
        $this->assertSame(401, (new TestClient())->get('/ahr/guarded')->status);
        $this->assertContains('app after', AhrAppWidePair::$trace);
    }

    public function testARefusedRequestDoesNotRunTheRoutesOwnAfterHooks(): void
    {
        $this->assertSame(401, (new TestClient())->get('/ahr/guarded')->status);
        $this->assertSame(['app before', 'app after'], AhrAppWidePair::$trace);
    }

    public function testAnAllowedRequestRunsEveryHookPair(): void
    {
        $token = Auth::getToken(['sub' => 'ahr-user'], self::SECRET, 600);
        $r = (new TestClient())->get('/ahr/guarded', ['Authorization' => "Bearer {$token}"]);
        $this->assertSame(200, $r->status);
        $this->assertSame(['app before', 'route before', 'handler', 'app after', 'route after'], AhrAppWidePair::$trace);
    }
}
