<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

use PHPUnit\Framework\TestCase;
use Tina4\Middleware\CorsMiddleware;
use Tina4\Request;

/**
 * X-Forwarded-Proto decides the CORS same-origin check only when it comes from
 * a proxy listed in TINA4_TRUSTED_PROXIES; from any other sender the request's
 * own scheme is the connection's. Same rule as Request::$url, the session
 * cookies' Secure flag and HSTS (SecurityHeadersContractTest). The same cases
 * exist in the other three frameworks.
 */
class ForwardedProtoTrustTest extends TestCase
{
    private string|false $savedTrusted = false;

    protected function setUp(): void
    {
        $this->savedTrusted = getenv('TINA4_TRUSTED_PROXIES');
        putenv('TINA4_TRUSTED_PROXIES');
        unset($_SERVER['HTTPS']);
    }

    protected function tearDown(): void
    {
        putenv($this->savedTrusted === false ? 'TINA4_TRUSTED_PROXIES' : 'TINA4_TRUSTED_PROXIES=' . $this->savedTrusted);
    }

    private static function request(string $peer): Request
    {
        return Request::create(
            method: 'POST',
            path: '/api/save',
            headers: ['host' => 'app.example', 'x-forwarded-proto' => 'https', 'origin' => 'https://app.example'],
            ip: $peer,
            remoteIp: $peer,
        );
    }

    public function testForwardedProtoFromAnUnlistedPeerDoesNotMakeAnHttpsOriginSameOrigin(): void
    {
        $this->assertFalse(CorsMiddleware::isSameOrigin('https://app.example', self::request('203.0.113.9')));
        $this->assertTrue(CorsMiddleware::isSameOrigin('http://app.example', self::request('203.0.113.9')));
    }

    public function testForwardedProtoFromAListedProxyDecidesTheSameOriginScheme(): void
    {
        putenv('TINA4_TRUSTED_PROXIES=127.0.0.1');
        $this->assertTrue(CorsMiddleware::isSameOrigin('https://app.example', self::request('127.0.0.1')));
        $this->assertFalse(CorsMiddleware::isSameOrigin('http://app.example', self::request('127.0.0.1')));
    }
}
