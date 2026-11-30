<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


/**
 * Which redirects the Api client follows, and what it resends when it does.
 *
 * Three holes in the manual redirect loop:
 *
 *  - A 307/308 preserves method and body, and the client resent that body to
 *    whatever origin the Location named. A request body is the caller's data for
 *    the server it addressed; a 307 must not forward it to a different origin.
 *  - Only POST was downgraded on 301/302. A PUT, PATCH or DELETE body was resent
 *    on a 301/302, including to another origin.
 *  - An https:// request followed a redirect to plain http://, sending the rest
 *    of the exchange in clear text.
 *
 * Now: an https -> http hop is not followed; a 307/308 carrying a body to a
 * different origin is not followed (the caller gets the 3xx back and decides);
 * every non-GET/HEAD 301/302/303 becomes a bodyless GET (Ruby and Node parity).
 * Same-origin 307/308 still resend the body, and the existing per-hop SSRF guard
 * and cross-origin header allowlist are unchanged.
 *
 * NO MOCKS - two `php -S` servers on two ports (two origins) plus a real TLS
 * listener with a throwaway self-signed certificate; every case is a real
 * socket round trip, and "not followed" is proven from the target server's own
 * hit counter.
 */

use PHPUnit\Framework\TestCase;
use Tina4\Api;

final class ApiRedirectPolicyTest extends TestCase
{
    private static TestServer $serverA;
    private static TestServer $serverB;
    private static ?TestServer $tls = null;
    private static string $baseA;
    private static string $baseB;
    private static string $pem = '';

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
        self::$tls?->stop();
        if (self::$pem !== '') {
            @unlink(self::$pem);
        }
    }

    /** A fresh hit-counter key, so cases never see each other's traffic. */
    private function key(): string
    {
        return bin2hex(random_bytes(8));
    }

    /** How many requests $base's /echo-request saw under $key. */
    private function hits(string $base, string $key): int
    {
        $raw = file_get_contents("{$base}/hits?k={$key}");
        return (int)(json_decode((string)$raw, true)['hits'] ?? -1);
    }

    /** A path on origin A that answers $code with Location = $to. */
    private function redirect(int $code, string $to): string
    {
        return '/redirect?code=' . $code . '&to=' . rawurlencode($to);
    }

    // ── 307/308 must not carry a body to another origin ───────────────────

    public function testCrossOrigin307And308WithABodyAreNotFollowed(): void
    {
        foreach ([307, 308] as $code) {
            foreach (['post', 'put', 'patch'] as $verb) {
                $key = $this->key();
                $api = new Api(self::$baseA);
                $result = $api->$verb($this->redirect($code, self::$baseB . "/echo-request?k={$key}"), ['secret' => 'payload']);

                $this->assertSame($code, $result['http_code'], "{$verb} {$code}: the cross-origin hop was followed");
                $this->assertSame(0, $this->hits(self::$baseB, $key), "{$verb} {$code}: the other origin received the request");
            }
        }
    }

    public function testCrossOrigin307UploadIsNotFollowed(): void
    {
        $key = $this->key();
        $api = new Api(self::$baseA);
        $result = $api->upload($this->redirect(307, self::$baseB . "/echo-request?k={$key}"), fileBytes: 'file-bytes', filename: 'a.txt');

        $this->assertSame(307, $result['http_code']);
        $this->assertSame(0, $this->hits(self::$baseB, $key), 'the upload body was forwarded to another origin');
    }

    public function testSameOrigin307And308StillResendMethodAndBody(): void
    {
        foreach ([307, 308] as $code) {
            $key = $this->key();
            $api = new Api(self::$baseA);
            $result = $api->post($this->redirect($code, self::$baseA . "/echo-request?k={$key}"), ['x' => 1]);

            $this->assertSame(200, $result['http_code'], "{$code}: same-origin hop not followed");
            $this->assertSame('POST', $result['body']['method']);
            $this->assertSame('{"x":1}', $result['body']['body'], "{$code}: same-origin hop lost the body");
            $this->assertSame(1, $this->hits(self::$baseA, $key));
        }
    }

    public function testCrossOrigin307WithoutABodyIsStillFollowed(): void
    {
        $key = $this->key();
        $result = (new Api(self::$baseA))->get($this->redirect(307, self::$baseB . "/echo-request?k={$key}"));

        $this->assertSame(200, $result['http_code']);
        $this->assertSame('GET', $result['body']['method']);
        $this->assertSame(1, $this->hits(self::$baseB, $key));
    }

    // ── 301/302 turn every non-GET/HEAD into a bodyless GET ───────────────

    public function testNonGetOn301And302BecomesABodylessGet(): void
    {
        foreach ([301, 302, 303] as $code) {
            foreach (['put', 'patch', 'delete', 'post'] as $verb) {
                foreach ([self::$baseA, self::$baseB] as $target) {
                    $key = $this->key();
                    $api = new Api(self::$baseA);
                    $path = $this->redirect($code, "{$target}/echo-request?k={$key}");
                    $result = $api->$verb($path, ['secret' => 'payload']);
                    $label = "{$verb} {$code} to " . ($target === self::$baseA ? 'same' : 'other') . ' origin';

                    $this->assertSame(200, $result['http_code'], "{$label}: not followed");
                    $this->assertSame('GET', $result['body']['method'], "{$label}: method kept");
                    $this->assertSame('', $result['body']['body'], "{$label}: body resent");
                    $this->assertNull($result['body']['content_type'], "{$label}: content-type of a dropped body resent");
                    $this->assertContains($result['body']['content_length'], [null, '0'], "{$label}: content-length resent");
                }
            }
        }
    }

    public function testGetOn302StaysAGet(): void
    {
        $key = $this->key();
        $result = (new Api(self::$baseA))->get($this->redirect(302, self::$baseB . "/echo-request?k={$key}"));

        $this->assertSame(200, $result['http_code']);
        $this->assertSame('GET', $result['body']['method']);
        $this->assertSame(1, $this->hits(self::$baseB, $key));
    }

    // ── https must not be downgraded to http ───────────────────────────────

    /** Start the TLS listener once, with a throwaway self-signed certificate. */
    private function tlsBase(): string
    {
        if (!extension_loaded('openssl')) {
            $this->markTestSkipped('ext-openssl is required for the TLS fixture');
        }
        if (self::$tls === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            $csr = openssl_csr_new(['commonName' => '127.0.0.1'], $key);
            $cert = openssl_csr_sign($csr, null, $key, 1);
            openssl_x509_export($cert, $certPem);
            openssl_pkey_export($key, $keyPem);
            self::$pem = (string)tempnam(sys_get_temp_dir(), 'tina4-tls-');
            file_put_contents(self::$pem, $certPem . $keyPem);
            self::$tls = TestServer::startScript(__DIR__ . '/fixtures/api_tls_redirect_server.php', [self::$pem]);
        }
        return 'https://127.0.0.1:' . self::$tls->port;
    }

    public function testHttpsToHttpRedirectIsNotFollowed(): void
    {
        $https = $this->tlsBase();
        foreach ([301, 302, 307, 308] as $code) {
            $key = $this->key();
            $api = new Api($https, verifySSL: false);
            $result = $api->get($this->redirect($code, self::$baseB . "/echo-request?k={$key}"));

            $this->assertSame($code, $result['http_code'], "{$code}: the https -> http downgrade was followed");
            $this->assertSame(0, $this->hits(self::$baseB, $key), "{$code}: the plain-http origin received the request");
        }
    }

    public function testDownloadWritesNothingForAnUnfollowedRedirect(): void
    {
        $https = $this->tlsBase();
        $key = $this->key();
        $file = (string)tempnam(sys_get_temp_dir(), 'tina4-dl-');
        @unlink($file);
        try {
            $api = new Api($https, verifySSL: false);
            $result = $api->download($this->redirect(302, self::$baseB . "/echo-request?k={$key}"), $file);

            $this->assertSame(302, $result['http_code'], 'the https -> http download hop was followed');
            $this->assertNull($result['path'], 'an unfollowed redirect was reported as a saved download');
            $this->assertNotNull($result['error']);
            $this->assertFileDoesNotExist($file, 'the redirect response was written as the downloaded file');
            $this->assertSame(0, $this->hits(self::$baseB, $key));
        } finally {
            @unlink($file);
        }
    }

    public function testHttpsToHttpsRedirectIsStillFollowed(): void
    {
        $https = $this->tlsBase();
        $api = new Api($https, verifySSL: false);
        $result = $api->get($this->redirect(302, "{$https}/landed"));

        $this->assertSame(200, $result['http_code'], (string)$result['error']);
        $this->assertTrue($result['body']['tls']);
    }

    public function testHttpToHttpsUpgradeIsStillFollowed(): void
    {
        $https = $this->tlsBase();
        $api = new Api(self::$baseA, verifySSL: false);
        $result = $api->get($this->redirect(302, "{$https}/landed"));

        $this->assertSame(200, $result['http_code'], (string)$result['error']);
        $this->assertTrue($result['body']['tls']);
    }
}
