<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * A JSON body whose text escapes half of a surrogate pair (\ud800 with no low
 * half, or a lone \udc00) holds no valid text, so it is read as malformed JSON:
 * the route never receives a parsed value. The same cases run in all four
 * frameworks; PHP already behaved this way, so this pins it. Real dispatch
 * through TestClient.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Router;
use Tina4\TestClient;

class JsonBodyUnpairedSurrogateTest extends TestCase
{
    protected function setUp(): void
    {
        Router::clear();
        Router::post('/json/signup', function ($request, $response) {
            $body = $request->body;
            if (!is_array($body)) {
                return $response->json(['parsed' => false], 400);
            }
            return $response->json(['parsed' => true, 'body' => $body]);
        })->noAuth();
    }

    protected function tearDown(): void
    {
        Router::clear();
    }

    private static function post(string $text)
    {
        return (new TestClient())->post('/json/signup', null, $text, ['Content-Type' => 'application/json']);
    }

    public static function unpaired(): array
    {
        return [
            'lone high' => ['{"password":"\ud800"}'],
            'lone low' => ['{"password":"a\udfffb"}'],
            'high then not low' => ['{"password":"\ud800A"}'],
            'in a key' => ['{"\ud800":"key"}'],
            'nested' => ['{"a":[{"b":"\udbff"}]}'],
        ];
    }

    #[DataProvider('unpaired')]
    public function testAJsonBodyWithAnUnpairedSurrogateIsReadAsMalformed(string $text): void
    {
        $r = self::post($text);
        $this->assertSame(400, $r->status);
        $this->assertSame(['parsed' => false], $r->json());
    }

    public static function valid(): array
    {
        return [
            'a full pair' => ['{"password":"😀"}', ['password' => "\u{1F600}"]],
            'an escaped backslash' => ['{"password":"\\\\ud800"}', ['password' => '\ud800']],
            'plain' => ['{"password":"ok"}', ['password' => 'ok']],
        ];
    }

    #[DataProvider('valid')]
    public function testAJsonBodyWithValidTextStillParses(string $text, array $expected): void
    {
        $r = self::post($text);
        $this->assertSame(200, $r->status);
        $this->assertSame(['parsed' => true, 'body' => $expected], $r->json());
    }
}
