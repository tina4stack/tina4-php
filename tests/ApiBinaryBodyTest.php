<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

use PHPUnit\Framework\TestCase;
use Tina4\Api;

/**
 * The buffered Api verbs keep a binary response body byte-for-byte, with its
 * status and headers (ADR-0109, parity with the fix for tina4-nodejs#234).
 *
 * PHP already did this (its strings are byte strings and the client never
 * transcodes a body); Python and Node decoded the body and replaced every
 * invalid UTF-8 byte with U+FFFD. This test pins the shared contract here so a
 * future "decode the body" change cannot regress it silently.
 *
 * Every case is a real round trip to a real `php -S` process. No mocks.
 */
class ApiBinaryBodyTest extends TestCase
{
    private static TestServer $server;

    public static function setUpBeforeClass(): void
    {
        self::$server = TestServer::start(__DIR__ . '/fixtures/api_binary_body_server.php');
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }

    private static function image(): string
    {
        $all = '';
        for ($i = 0; $i < 512; $i++) {
            $all .= chr($i % 256);
        }
        return "\xff\xd8\xff\xe0\x00\x10\x80\x9c\x00\x00" . $all;
    }

    private static function header(array $headers, string $name): string
    {
        foreach ($headers as $key => $value) {
            if (strcasecmp((string)$key, $name) === 0) {
                return is_array($value) ? (string)reset($value) : (string)$value;
            }
        }
        return '';
    }

    public function testBinaryBodyComesBackAsTheExactBytesWithStatusAndHeaders(): void
    {
        $result = (new Api(self::$server->base()))->get('/photo.jpg');

        $this->assertNull($result['error']);
        $this->assertSame(200, $result['http_code']);
        $this->assertSame('image/jpeg', self::header($result['headers'], 'Content-Type'));
        $this->assertSame(bin2hex(self::image()), bin2hex((string)$result['body']));
    }

    public function testBinaryRequestBodyRoundTripsThroughSendRequest(): void
    {
        $result = (new Api(self::$server->base()))->sendRequest('POST', '/echo', self::image(), 'application/octet-stream');

        $this->assertSame(200, $result['http_code']);
        $this->assertSame(bin2hex(self::image()), bin2hex((string)$result['body']));
    }

    public function testBinaryErrorBodyIsKeptAsBytesToo(): void
    {
        $result = (new Api(self::$server->base()))->get('/missing.bin');

        $this->assertSame(404, $result['http_code']);
        $this->assertSame(bin2hex("\xff\xfe\x00gone"), bin2hex((string)$result['body']));
    }

    public function testUtf8TextBodyIsUnchanged(): void
    {
        $result = (new Api(self::$server->base()))->get('/text');

        $this->assertSame("caf\xc3\xa9 \xe2\x9c\x93 a\x00b", $result['body']);
    }

    public function testJsonBodyIsStillParsed(): void
    {
        $result = (new Api(self::$server->base()))->get('/json');

        $this->assertSame(['name' => "caf\xc3\xa9"], $result['body']);
    }
}
