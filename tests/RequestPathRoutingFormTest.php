<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * The path a middleware reads is the path the router matches.
 *
 * $request->path is the path as sent with every percent-escape decoded once,
 * except %2F and %25 - the same single decode Router::match() applies. A
 * middleware that guards an area by path therefore reads /admin/report for
 * /%61dmin/report, exactly as the router does. $request->rawPath keeps the path
 * as sent. A doubled leading slash is not collapsed, so //admin/report reaches
 * no route (tina4-python matches the same way). One trailing slash is dropped
 * before matching, never more: /rpf-items/ reaches /rpf-items, /rpf-items//
 * reaches nothing.
 *
 * Real dispatch through the TestClient front controller; no test doubles.
 * Case names match tina4-python, tina4-ruby and tina4-nodejs.
 */

use PHPUnit\Framework\TestCase;
use Tina4\Middleware;
use Tina4\Router;
use Tina4\TestClient;

class RpfAreaGuard
{
    /** @var string[] */
    public static array $seen = [];

    public static function beforeAreaGuard($request, $response)
    {
        self::$seen[] = $request->path;
        if (str_starts_with($request->path, '/rpf-admin')) {
            return $response->json(['error' => 'blocked'], 403);
        }
        return [$request, $response];
    }
}

class RequestPathRoutingFormTest extends TestCase
{
    /** @var string[] */
    private static array $served = [];

    protected function setUp(): void
    {
        Router::clear();
        Middleware::reset();
        RpfAreaGuard::$seen = [];
        self::$served = [];
        Router::get('/rpf-admin/report', function ($req, $res) {
            self::$served[] = $req->path;
            return $res->json(['report' => 'admin']);
        })->noAuth();
        Router::get('/rpf-open/{name}', function ($req, $res) {
            self::$served[] = $req->path;
            return $res->json(['name' => $req->params['name'], 'path' => $req->path, 'raw' => $req->rawPath]);
        })->noAuth();
        Router::get('/rpf-items', function ($req, $res) {
            self::$served[] = $req->path;
            return $res->json(['items' => true]);
        })->noAuth();
        Middleware::use(RpfAreaGuard::class);
    }

    protected function tearDown(): void
    {
        Router::clear();
        Middleware::reset();
    }

    public function testAPathGuardSeesAnEscapedLetterDecoded(): void
    {
        $r = (new TestClient())->get('/%72pf-admin/report');
        $this->assertSame(403, $r->status);
        $this->assertSame(['/rpf-admin/report'], RpfAreaGuard::$seen);
        $this->assertSame([], self::$served);
    }

    public function testAPathGuardStillRefusesThePlainPath(): void
    {
        $this->assertSame(403, (new TestClient())->get('/rpf-admin/report')->status);
        $this->assertSame([], self::$served);
    }

    public function testAPercentEscapeIsDecodedOnlyOnce(): void
    {
        // "%%37%32" decodes once to the text "%72", never on to "r": no route is
        // /%72pf-admin/report, so nothing is served.
        $this->assertSame(404, (new TestClient())->get('/%%37%32pf-admin/report')->status);
        $this->assertSame([], self::$served);
    }

    public function testADoubledLeadingSlashDoesNotReachARoute(): void
    {
        $this->assertSame(404, (new TestClient())->get('//rpf-admin/report')->status);
        $this->assertSame([], self::$served);
    }

    public function testAnEncodedSlashStaysEncodedInTheRequestPath(): void
    {
        $r = (new TestClient())->get('/rpf-open/a%2Fb');
        $this->assertSame(200, $r->status);
        $this->assertSame(['name' => 'a/b', 'path' => '/rpf-open/a%2Fb', 'raw' => '/rpf-open/a%2Fb'], json_decode($r->body, true));
    }

    public function testTheRequestKeepsThePathAsSent(): void
    {
        $r = (new TestClient())->get('/rpf-open/caf%C3%A9');
        $this->assertSame(200, $r->status);
        $this->assertSame(['name' => 'café', 'path' => '/rpf-open/café', 'raw' => '/rpf-open/caf%C3%A9'], json_decode($r->body, true));
    }

    public function testOneTrailingSlashReachesTheRoute(): void
    {
        $this->assertSame(200, (new TestClient())->get('/rpf-items/')->status);
        $this->assertSame(200, (new TestClient())->get('/rpf-open/x/')->status);
    }

    public function testMoreThanOneTrailingSlashReachesNoRoute(): void
    {
        foreach (['/rpf-items//', '/rpf-items///', '/rpf-open/x//'] as $path) {
            $this->assertSame(404, (new TestClient())->get($path)->status, $path);
        }
        $this->assertSame([], self::$served);
    }
    public function testADotSegmentIsNotResolvedBeforeMatching(): void
    {
        $this->assertSame(404, (new TestClient())->get('/rpf-x/../rpf-open/y')->status);
        $this->assertSame([], self::$served);
    }

    public function testAParameterNeverCarriesAParentSegment(): void
    {
        foreach (['/rpf-open/..', '/rpf-open/%2e%2e', '/rpf-open/%2E%2E', '/rpf-open/a%2F..'] as $path) {
            $this->assertSame(404, (new TestClient())->get($path)->status, $path);
        }
        $this->assertSame([], self::$served);
    }
}
