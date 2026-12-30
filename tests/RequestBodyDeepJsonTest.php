<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

use PHPUnit\Framework\TestCase;

/**
 * A JSON body nested deeper than json_decode() follows is malformed JSON, on
 * any route.
 *
 * json_decode() stops at 512 levels and reports an error rather than
 * recursing, so a body of 100000 nested lists reaches the route with
 * $request->body holding the raw text, the way any other malformed JSON
 * does. Python raised RecursionError while building the request and answered
 * no route at all (tina4-python 3.13.173); this pins PHP's answer so it never
 * becomes a 500. A real server process and a real socket; nothing mocked.
 */
class RequestBodyDeepJsonTest extends TestCase
{
    private const DEPTH = 100000;

    private const ROUTES = <<<'PHP'
<?php
\Tina4\Router::post('/deep/echo', function ($request, $response) {
    $body = $request->body;
    return $response(['type' => get_debug_type($body), 'length' => is_string($body) ? strlen($body) : null]);
})->noAuth();
\Tina4\Router::get('/deep/alive', function ($request, $response) {
    return $response(['alive' => true]);
});
PHP;

    private static ?SocketServerApp $server = null;

    public static function setUpBeforeClass(): void
    {
        self::$server = SocketServerApp::boot(self::ROUTES);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
    }

    /** @return array<string, mixed> */
    private function echo(int $depth): array
    {
        $answer = self::$server->post('/deep/echo', str_repeat('[', $depth) . str_repeat(']', $depth), 'application/json');
        $this->assertSame(200, $answer['status'], substr($answer['raw'], 0, 400));
        return json_decode($answer['body'], true, 512, JSON_THROW_ON_ERROR);
    }

    public function testAJsonBodyNestedPastTheParsersLimitReachesTheRouteAsText(): void
    {
        $this->assertSame(['type' => 'string', 'length' => 2 * self::DEPTH], $this->echo(self::DEPTH));
        $alive = self::$server->get('/deep/alive');
        $this->assertSame(200, $alive['status'], $alive['raw']);
    }

    public function testAJsonBodyWithinTheParsersLimitIsStillParsed(): void
    {
        $this->assertSame(['type' => 'array', 'length' => null], $this->echo(40));
    }
}
