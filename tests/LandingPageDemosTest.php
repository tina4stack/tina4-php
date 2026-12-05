<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * The demos live in tina4stack/tina4-demos. The framework ships no demo code:
 * the welcome page links to the demos and makes no request of its own.
 *
 * Boots a REAL Tina4\App (the landing page is registered inside start()) and
 * dispatches a real GET / through the front controller. No doubles.
 */

use PHPUnit\Framework\TestCase;
use Tina4\App;
use Tina4\DotEnv;
use Tina4\Middleware;
use Tina4\Router;
use Tina4\TestClient;

class LandingPageDemosTest extends TestCase
{
    private const DEMOS_REPO = 'https://github.com/tina4stack/tina4-demos';
    private const PHP_DEMOS = self::DEMOS_REPO . '/tree/main/php';

    /** Anything in a page script that would send a request. */
    private const NETWORK_CALLS = '/\bfetch\s*\(|XMLHttpRequest|sendBeacon|EventSource|new\s+WebSocket|import\s*\(/';

    private string $projectDir = '';
    private string $originalCwd = '';

    protected function setUp(): void
    {
        $this->originalCwd = getcwd() ?: '.';
        $this->projectDir = sys_get_temp_dir() . '/tina4_landing_demos_' . getmypid() . '_' . uniqid();
        mkdir($this->projectDir, 0755, true);
        Router::clear();
        Middleware::reset();
        putenv('TINA4_DEBUG=true');
        $_ENV['TINA4_DEBUG'] = 'true';
        DotEnv::resetEnv();
        Router::resetTemplateCache();
    }

    protected function tearDown(): void
    {
        chdir($this->originalCwd);
        Router::clear();
        Middleware::reset();
        putenv('TINA4_DEBUG');
        unset($_ENV['TINA4_DEBUG'], $_SERVER['TINA4_DEBUG']);
        DotEnv::resetEnv();
        Router::resetTemplateCache();
        @rmdir($this->projectDir);
    }

    private function landing(): string
    {
        chdir($this->projectDir);
        $app = new App(basePath: $this->projectDir);
        $app->start();
        AppTestSupport::releaseHandlers($app);
        $r = (new TestClient())->get('/');
        $this->assertSame(200, $r->status);
        return $r->body;
    }

    public function testTheLandingPageLinksToTheDemosRepository(): void
    {
        $body = $this->landing();
        $this->assertStringContainsString('id="demos"', $body);
        $this->assertStringContainsString('href="' . self::PHP_DEMOS . '"', $body);
        $this->assertStringContainsString('href="' . self::DEMOS_REPO . '"', $body);
        $this->assertStringContainsString('href="#demos"', $body);
    }

    public function testTheLandingPageMakesNoNetworkCall(): void
    {
        $body = $this->landing();
        preg_match_all('#<script\b[^>]*>(.*?)</script>#is', $body, $m);
        $this->assertNotEmpty($m[1], 'the landing page still carries its star script');
        foreach ($m[1] as $script) {
            $this->assertDoesNotMatchRegularExpression(self::NETWORK_CALLS, $script);
        }
        $this->assertStringNotContainsString('/__dev/api/', $body);
        $this->assertStringNotContainsStringIgnoringCase('<form', $body);
    }
}
