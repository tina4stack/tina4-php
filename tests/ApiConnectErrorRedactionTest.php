<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


/**
 * A failed outbound request must not put the URL's secrets in its error.
 *
 * Api's connect-failure error was "Request failed: unable to connect to
 * {$currentUrl}" - the whole URL, so the userinfo password and any query-string
 * credential (api_key=, token=, ...) landed in the result's `error`, and from
 * there in application logs. The error now names only scheme://host[:port],
 * which is all a reader needs to see which endpoint was unreachable.
 *
 * NO MOCKS - the port is a real free localhost port nothing listens on, so the
 * connect genuinely fails. Assertions report labels only: a failing run must not
 * print the secret either.
 */

use PHPUnit\Framework\TestCase;
use Tina4\Api;
use Tina4\ApiStreamError;

final class ApiConnectErrorRedactionTest extends TestCase
{
    private const PASSWORD = 'pw';
    private const QUERY_SECRET = 'SECRET';

    private int $port;

    protected function setUp(): void
    {
        $this->port = FreePort::get();
    }

    /** The error names the endpoint and carries no part of the credentials. */
    private function assertRedacted(?string $error, string $label): void
    {
        $this->assertIsString($error, "{$label}: no error");
        $this->assertTrue(str_contains($error, 'unable to connect'), "{$label}: not the connect-failure error");
        $this->assertFalse(str_contains($error, self::PASSWORD), "{$label}: the userinfo password leaked");
        $this->assertFalse(str_contains($error, self::QUERY_SECRET), "{$label}: the query-string secret leaked");
        $this->assertFalse(str_contains($error, 'api_key'), "{$label}: the query string leaked");
        $this->assertFalse(str_contains($error, 'u:'), "{$label}: the userinfo leaked");
        $this->assertFalse(str_contains($error, '/p'), "{$label}: the path leaked");
        $this->assertTrue(str_contains($error, "http://127.0.0.1:{$this->port}"), "{$label}: endpoint host:port missing");
    }

    public function testAbsoluteUrlErrorCarriesOnlySchemeHostAndPort(): void
    {
        $url = 'http://u:' . self::PASSWORD . "@127.0.0.1:{$this->port}/p?api_key=" . self::QUERY_SECRET;
        $result = (new Api())->get($url);

        $this->assertNull($result['http_code']);
        $this->assertRedacted($result['error'], 'get absolute');
    }

    public function testBaseUrlWithUserinfoAndQueryParamsIsRedacted(): void
    {
        $api = new Api('http://u:' . self::PASSWORD . "@127.0.0.1:{$this->port}");
        $this->assertRedacted($api->get('/p', ['api_key' => self::QUERY_SECRET])['error'], 'get params');
        $this->assertRedacted($api->post('/p?api_key=' . self::QUERY_SECRET, ['a' => 1])['error'], 'post');
        $this->assertRedacted($api->upload('/p?api_key=' . self::QUERY_SECRET, fileBytes: 'x')['error'], 'upload');

        $file = (string)tempnam(sys_get_temp_dir(), 'tina4-dl-');
        try {
            $download = $api->download('/p', $file, ['api_key' => self::QUERY_SECRET]);
            $this->assertNull($download['path']);
            $this->assertRedacted($download['error'], 'download');
        } finally {
            @unlink($file);
        }
    }

    public function testStreamConnectFailureCarriesNoSecret(): void
    {
        $api = new Api('http://u:' . self::PASSWORD . "@127.0.0.1:{$this->port}");
        try {
            foreach ($api->streamBytes('/p?api_key=' . self::QUERY_SECRET, ['connect_timeout' => 2]) as $ignored) {
            }
            $this->fail('the stream connected to a closed port');
        } catch (ApiStreamError $error) {
            $message = $error->getMessage();
            $this->assertFalse(str_contains($message, self::PASSWORD), 'stream: the userinfo password leaked');
            $this->assertFalse(str_contains($message, self::QUERY_SECRET), 'stream: the query-string secret leaked');
            $this->assertFalse(str_contains($message, 'api_key'), 'stream: the query string leaked');
        }
    }
}
