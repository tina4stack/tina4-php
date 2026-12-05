<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * A status set with status() is kept by the body helpers that follow it.
 *
 * $response->status(404) then $response($data) or $response->render(...)
 * answered 200: both reset the status to a default. With no status argument
 * they now keep the status already set, like json()/html() (ADR-0019 decision
 * 3); an explicit argument still wins.
 *
 * Real dispatch through the TestClient front controller. Case names match
 * tina4-python, tina4-ruby and tina4-nodejs.
 */

use PHPUnit\Framework\TestCase;
use Tina4\Router;
use Tina4\TestClient;

class ResponseStatusKeptTest extends TestCase
{
    private static string $templates;

    public static function setUpBeforeClass(): void
    {
        self::$templates = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rsk-' . bin2hex(random_bytes(4));
        mkdir(self::$templates);
        file_put_contents(self::$templates . DIRECTORY_SEPARATOR . 'page.twig', '<p>{{ x }}</p>');
    }

    public static function tearDownAfterClass(): void
    {
        @unlink(self::$templates . DIRECTORY_SEPARATOR . 'page.twig');
        @rmdir(self::$templates);
    }

    protected function setUp(): void
    {
        Router::clear();
        $dir = self::$templates;
        Router::get('/rsk/call', function ($q, $s) { $s->status(404); return $s(['missing' => true]); })->noAuth();
        Router::get('/rsk/call-explicit', function ($q, $s) { $s->status(404); return $s(['created' => true], 201); })->noAuth();
        Router::get('/rsk/call-default', fn($q, $s) => $s(['ok' => true]))->noAuth();
        Router::get('/rsk/json', function ($q, $s) { $s->status(404); return $s->json(['missing' => true]); })->noAuth();
        Router::get('/rsk/render', function ($q, $s) use ($dir) { $s->status(404); return $s->render('page.twig', ['x' => 1], templateDir: $dir); })->noAuth();
        Router::get('/rsk/render-default', fn($q, $s) => $s->render('page.twig', ['x' => 1], templateDir: $dir))->noAuth();
    }

    protected function tearDown(): void
    {
        Router::clear();
    }

    public function testAStatusSetBeforeCallingTheResponseIsKept(): void
    {
        $r = (new TestClient())->get('/rsk/call');
        $this->assertSame(404, $r->status);
        $this->assertSame(['missing' => true], json_decode($r->body, true));
    }

    public function testAnExplicitStatusOnTheCallStillWins(): void
    {
        $this->assertSame(201, (new TestClient())->get('/rsk/call-explicit')->status);
    }

    public function testCallingAFreshResponseStillAnswers200(): void
    {
        $this->assertSame(200, (new TestClient())->get('/rsk/call-default')->status);
    }

    public function testAStatusSetBeforeJsonIsKept(): void
    {
        $this->assertSame(404, (new TestClient())->get('/rsk/json')->status);
    }

    public function testAStatusSetBeforeRenderIsKept(): void
    {
        $r = (new TestClient())->get('/rsk/render');
        $this->assertSame(404, $r->status);
        $this->assertStringContainsString('<p>1</p>', $r->body);
    }

    public function testRenderingAFreshResponseStillAnswers200(): void
    {
        $this->assertSame(200, (new TestClient())->get('/rsk/render-default')->status);
    }
}
