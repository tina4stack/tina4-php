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
 * Tina4\App turns PHP warnings into ErrorException (so a route's try/catch
 * sees them and an unhandled one is a 500). It used to do that by REPLACING
 * whatever error handler the application had installed before it built the
 * App, so that handler never saw another error until shutdown.
 *
 * The contract pinned here: App CHAINS. Every error goes to the handler that
 * was installed before the App first. If that handler returns true, the error
 * is handled and App leaves it alone. Otherwise App behaves exactly as
 * before: warnings and user errors become ErrorException, notices and
 * deprecations are logged, and the @ operator / error_reporting() still
 * silence an error.
 *
 * Driven through a real Tina4\App, a real route, a real PHP warning and the
 * real front controller (Tina4\TestClient -> Router::dispatch). No mocks.
 */

use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use PHPUnit\Framework\TestCase;
use Tina4\App;
use Tina4\DotEnv;
use Tina4\Middleware;
use Tina4\Router;
use Tina4\TestClient;
use Tina4\TestResponse;

class AppErrorHandlerChainTest extends TestCase
{
    /** @var list<array{int, string}> Errors the application's own handler saw. */
    private array $seen = [];

    private string $projectDir = '';

    private int $errorReporting = 0;

    protected function setUp(): void
    {
        // PHPUnit narrows error_reporting() to the unhandleable levels while a
        // test runs, which would make App ignore every warning here. Run under
        // E_ALL, as a production php.ini does.
        $this->errorReporting = error_reporting(E_ALL);
        Router::clear();
        Middleware::reset();
        putenv('TINA4_DEBUG=false');
        $_ENV['TINA4_DEBUG'] = 'false';
        DotEnv::resetEnv();
        $this->seen = [];
        $this->projectDir = sys_get_temp_dir() . '/tina4_errchain_' . getmypid() . '_' . uniqid();
        mkdir($this->projectDir, 0755, true);
    }

    protected function tearDown(): void
    {
        error_reporting($this->errorReporting);
        Router::clear();
        Middleware::reset();
        putenv('TINA4_DEBUG');
        unset($_ENV['TINA4_DEBUG']);
        DotEnv::resetEnv();
        if (is_dir($this->projectDir)) {
            @rmdir($this->projectDir);
        }
    }

    /**
     * Install the application's own error handler, THEN build a real App (the
     * order a real index.php uses when it sets a handler before booting), add
     * one route, and GET it through the real front controller.
     *
     * @param mixed $priorReturns What the application's handler returns.
     */
    private function getWithPriorHandler(mixed $priorReturns, callable $route): TestResponse
    {
        set_error_handler(function (int $severity, string $message) use ($priorReturns): mixed {
            $this->seen[] = [$severity, $message];
            return $priorReturns;
        });
        try {
            return $this->bootAndGet($route);
        } finally {
            restore_error_handler();
        }
    }

    private function bootAndGet(callable $route): TestResponse
    {
        $app = new App(basePath: $this->projectDir);
        try {
            Router::get('/probe', $route);
            return (new TestClient())->get('/probe');
        } finally {
            AppTestSupport::releaseHandlers($app);
        }
    }

    /** A route whose body raises a real E_WARNING (undefined array key). */
    private static function warningRoute(): callable
    {
        return static function ($request, $response) {
            $values = [];
            $missing = $values['missing'];
            return $response->html('ROUTE-SURVIVED:' . var_export($missing, true));
        };
    }

    private static function currentErrorHandler(): ?callable
    {
        $current = set_error_handler(null);
        restore_error_handler();
        return $current;
    }

    private function sawWarning(): bool
    {
        foreach ($this->seen as [$severity, $message]) {
            if ($severity === E_WARNING && str_contains($message, 'Undefined array key')) {
                return true;
            }
        }
        return false;
    }

    // ------------------------------------------------ the prior handler wins

    public function testAPriorHandlerThatHandlesAWarningKeepsTheRouteAlive(): void
    {
        $r = $this->getWithPriorHandler(true, self::warningRoute());

        $this->assertTrue($this->sawWarning(), 'the application handler installed before App must see the warning');
        $this->assertSame(200, $r->status, 'a warning the application handled must not become a 500');
        $this->assertStringContainsString('ROUTE-SURVIVED:NULL', $r->body);
    }

    // ------------------------------- the framework's conversion is unchanged

    public function testAPriorHandlerThatDeclinesIsStillCalledAndTheWarningIsStillA500(): void
    {
        $r = $this->getWithPriorHandler(false, self::warningRoute());

        $this->assertTrue($this->sawWarning(), 'a declining handler is still chained, not replaced');
        $this->assertSame(500, $r->status, 'an unhandled warning still becomes ErrorException and a 500');
        $this->assertStringNotContainsString('ROUTE-SURVIVED', $r->body);
    }

    public function testOnlyAnExplicitTrueCountsAsHandled(): void
    {
        // A logging-only handler that returns nothing is not opting out of
        // the framework's conversion.
        $r = $this->getWithPriorHandler(null, self::warningRoute());

        $this->assertTrue($this->sawWarning());
        $this->assertSame(500, $r->status);
    }

    /**
     * PHPUnit's own error handler is switched off here, so the App finds no
     * handler at all to chain to - the plain production case.
     */
    #[WithoutErrorHandler]
    public function testWithoutAnApplicationHandlerAWarningIsStillA500(): void
    {
        $this->assertNull(self::currentErrorHandler(), 'precondition: nothing installed before the App');

        $r = $this->bootAndGet(self::warningRoute());

        $this->assertSame(500, $r->status);
        $this->assertStringNotContainsString('ROUTE-SURVIVED', $r->body);
    }

    public function testAWarningSilencedWithTheAtOperatorIsNotConverted(): void
    {
        $r = $this->getWithPriorHandler(false, static function ($request, $response) {
            $values = [];
            $missing = @$values['missing'];
            return $response->html('ROUTE-SURVIVED:' . var_export($missing, true));
        });

        $this->assertSame(200, $r->status, '@ still silences the conversion');
        $this->assertStringContainsString('ROUTE-SURVIVED:NULL', $r->body);
    }

    public function testANoticeIsLoggedNotConverted(): void
    {
        $r = $this->getWithPriorHandler(false, static function ($request, $response) {
            trigger_error('errchain-notice', E_USER_NOTICE);
            return $response->html('ROUTE-SURVIVED');
        });

        $this->assertSame(200, $r->status, 'a notice is still only logged');
        $this->assertContains([E_USER_NOTICE, 'errchain-notice'], $this->seen);
    }
}
