<?php
/*
Copyright (c) 2026 Code Infinity
SPDX-License-Identifier: MPL-2.0
This Source Code Form is subject to the terms of the Mozilla Public
License, v. 2.0. If a copy of the MPL was not distributed with this
file, You can obtain one at https://mozilla.org/MPL/2.0/.
*/

/**
 * Tina4 — The Intelligent Native Application 4ramework
 * License: MPL-2.0 https://mozilla.org/MPL/2.0/
 *
 * Medium security finding F5 — the configured Authorization token must never be
 * sent to a host other than the client's configured base origin.
 *
 * A path that is itself an absolute off-origin URL (e.g. get("http://evil/x"))
 * previously reused the base client's Authorization header, leaking a bearer
 * token to an attacker-chosen host. The cross-origin strip already existed for
 * REDIRECT following (see ApiTransferTest); this pins it for the initial request
 * target too. Only same-origin requests carry the token. Case names match the
 * sibling regressions in tina4-nodejs/test/apiCrossOriginToken.test.ts,
 * tina4-python/tests/test_api_cross_origin_token.py and
 * tina4-ruby/spec/api_cross_origin_token_spec.rb.
 *
 * NO MOCKS — two genuine PHP built-in servers on two free ports (= two origins),
 * every case a real socket round-trip. The router's /echo-headers endpoint
 * returns the headers the origin actually received.
 */

use PHPUnit\Framework\TestCase;
use Tina4\Api;

class ApiCrossOriginTokenTest extends TestCase
{
    private static TestServer $serverA;
    private static TestServer $serverB;
    private static string $baseA;
    private static string $baseB;

    public static function setUpBeforeClass(): void
    {
        $router = __DIR__ . '/fixtures/api_transfer_server.php';
        self::$serverA = TestServer::start($router);
        self::$serverB = TestServer::start($router);
        self::$baseA = self::$serverA->base();
        self::$baseB = self::$serverB->base();
    }

    public static function tearDownAfterClass(): void
    {
        self::$serverA->stop();
        self::$serverB->stop();
    }

    public function testAbsoluteOffOriginPathDoesNotLeakTheToken(): void
    {
        // Base is origin A with a bearer token; the path is an absolute URL on
        // origin B. The token must NOT be handed to origin B.
        $api = new Api(self::$baseA, 'Bearer SECRETTOKEN');
        $result = $api->get(self::$baseB . '/echo-headers');

        $this->assertSame(200, $result['http_code']);
        $received = $result['body'];
        $this->assertArrayNotHasKey(
            'authorization',
            $received,
            'bearer token leaked to an off-origin absolute URL'
        );
    }

    public function testAPathStartingWithHttpIsRelativeToTheBaseUrl(): void
    {
        // Only http:// or https:// makes a URL absolute: "httpbin/echo" is a path
        // on the base (the fixture answers 404 naming the path it received).
        $api = new Api(self::$baseA);
        $result = $api->get('httpbin/echo');
        $this->assertSame(404, $result['http_code']);
        $this->assertSame('/httpbin/echo', $result['body']['path'] ?? null);
        $this->assertSame(200, $api->get(self::$baseB . '/echo-headers')['http_code']);
    }

    public function testSameOriginRequestStillCarriesTheToken(): void
    {
        $api = new Api(self::$baseA, 'Bearer SECRETTOKEN');
        $result = $api->get('/echo-headers');

        $this->assertSame(200, $result['http_code']);
        $received = $result['body'];
        $this->assertSame(
            'Bearer SECRETTOKEN',
            $received['authorization'] ?? null,
            'same-origin request lost its Authorization header'
        );
    }
    public function testFinalTargetCredentialsOnEveryHttpPath(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'tina4-origin-');
        try {
            foreach (['token', 'headers', 'jar'] as $credentials) {
                $api = new Api(self::$baseA,
                    authHeader: $credentials === 'token' ? 'Bearer synthetic-origin-token' : '',
                    headers: $credentials === 'headers' ? ['aUtHoRiZaTiOn' => 'Bearer synthetic-header', 'cOoKiE' => 'session=synthetic-header'] : [],
                    cookies: $credentials === 'jar');
                if ($credentials === 'jar') { $api->get('/set-cookie'); }
                foreach (['get', 'post', 'upload', 'download', 'stream'] as $method) {
                    foreach ([true, false] as $offOrigin) {
                        $path = $offOrigin ? self::$baseB . '/echo-headers' : '/echo-headers';
                        if ($method === 'download') {
                            $result = $api->download($path, $file);
                            $this->assertSame(200, $result['http_code']);
                            $body = json_decode(file_get_contents($file), true);
                        } elseif ($method === 'stream') {
                            $body = json_decode(implode('', iterator_to_array($api->streamBytes($path))), true);
                        } elseif ($method === 'upload') {
                            $body = $api->upload($path, fileBytes: 'payload', filename: 'sample.txt')['body'];
                        } else { $body = $api->$method($path)['body']; }
                        if ($offOrigin) {
                            $this->assertArrayNotHasKey('authorization', $body, $method . ' leaked auth');
                            $this->assertArrayNotHasKey('cookie', $body, $method . ' leaked cookies');
                        } else {
                            $this->assertArrayHasKey($credentials === 'jar' ? 'cookie' : 'authorization', $body);
                        }
                    }
                }
                $headers = ['aUtHoRiZaTiOn' => 'Bearer synthetic-override', 'cOoKiE' => 'session=synthetic-override'];
                $upload = $api->upload(self::$baseB . '/echo-headers', headers: $headers, fileBytes: 'payload')['body'];
                $stream = json_decode(implode('', iterator_to_array($api->streamBytes(self::$baseB . '/echo-headers', ['headers' => $headers]))), true);
                foreach ([$upload, $stream] as $body) {
                    $this->assertArrayNotHasKey('authorization', $body);
                    $this->assertArrayNotHasKey('cookie', $body);
                }
            }
        } finally { @unlink($file); }
    }

    // A configured header can carry a credential under any name. It is bound to
    // the base origin exactly like the token: never to an absolute target on
    // another origin, never onto a cross-origin redirect hop.

    public function testConfiguredHeaderStaysOffAnAbsoluteOffOriginTarget(): void
    {
        foreach (['ctor', 'addHeaders'] as $how) {
            $api = $how === 'ctor' ? new Api(self::$baseA, headers: ['X-Api-Key' => 'synthetic-key']) : new Api(self::$baseA);
            if ($how === 'addHeaders') { $api->addHeaders(['X-Api-Key' => 'synthetic-key']); }
            $off = $api->get(self::$baseB . '/echo-headers');
            $this->assertSame(200, $off['http_code']);
            $this->assertArrayNotHasKey('x-api-key', $off['body'], "{$how} key leaked to an absolute off-origin URL");
            $this->assertSame('synthetic-key', $api->get('/echo-headers')['body']['x-api-key'] ?? null, "{$how} key lost on its own origin");
        }
    }

    public function testConfiguredAndPerCallHeadersStayOffACrossOriginRedirect(): void
    {
        $api = new Api(self::$baseA, headers: ['X-Api-Key' => 'synthetic-key', 'Accept' => 'application/json']);
        $toB = '/redirect?code=302&to=' . rawurlencode(self::$baseB . '/echo-headers');
        $body = $api->get($toB)['body'];
        $this->assertArrayNotHasKey('x-api-key', $body, 'configured key followed a redirect to another origin');
        $this->assertSame('application/json', $body['accept'] ?? null, 'content negotiation must still cross');

        // A 307 that would carry the upload body to another origin is no longer
        // followed at all (ApiRedirectPolicyTest), so the per-call header is
        // pinned on a 302 instead: the upload is re-issued to origin B as a
        // bodyless GET, and the per-call header must not go with it.
        $toB302 = '/redirect?code=302&to=' . rawurlencode(self::$baseB . '/echo-headers');
        $upload = $api->upload($toB302, headers: ['X-Upload-Token' => 'synthetic-call'], fileBytes: 'payload', filename: 'a.txt');
        $this->assertSame(200, $upload['http_code']);
        $this->assertArrayNotHasKey('x-upload-token', $upload['body'], 'per-call header followed a redirect to another origin');
        $toB307 = '/redirect?code=307&to=' . rawurlencode(self::$baseB . '/echo-headers');
        $this->assertSame(307, $api->upload($toB307, headers: ['X-Upload-Token' => 'synthetic-call'], fileBytes: 'payload', filename: 'a.txt')['http_code']);

        $toA = '/redirect?code=302&to=' . rawurlencode(self::$baseA . '/echo-headers');
        $this->assertSame('synthetic-key', $api->get($toA)['body']['x-api-key'] ?? null, 'same-origin redirect lost the key');
    }

    public function testBaselessClientSendsConfiguredHeaderOnlyToTheUrlItNames(): void
    {
        $api = new Api('', headers: ['X-Api-Key' => 'synthetic-key']);
        $this->assertSame('synthetic-key', $api->get(self::$baseA . '/echo-headers')['body']['x-api-key'] ?? null);
        $hop = self::$baseA . '/redirect?code=302&to=' . rawurlencode(self::$baseB . '/echo-headers');
        $this->assertArrayNotHasKey('x-api-key', $api->get($hop)['body'], 'baseless key followed a redirect to another origin');
    }

    // A client built without a base URL has no origin to bind its Authorization
    // header to, so it goes to the URL each call names - the same rule as its
    // configured headers. A redirect to another origin still drops it.

    public function testAClientWithoutABaseUrlSendsItsAuthorizationHeader(): void
    {
        $api = new Api('', 'Bearer SECRETTOKEN');
        $result = $api->get(self::$baseA . '/echo-headers');
        $this->assertSame(200, $result['http_code']);
        $this->assertSame('Bearer SECRETTOKEN', $result['body']['authorization'] ?? null);
    }

    public function testAClientWithoutABaseUrlDropsItOnACrossOriginRedirect(): void
    {
        $api = new Api('', 'Bearer SECRETTOKEN');
        $hop = self::$baseA . '/redirect?code=302&to=' . rawurlencode(self::$baseB . '/echo-headers');
        $result = $api->get($hop);
        $this->assertSame(200, $result['http_code']);
        $this->assertArrayNotHasKey('authorization', $result['body'], 'token followed a redirect to another origin');
    }
}
