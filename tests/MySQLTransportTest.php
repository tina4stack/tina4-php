<?php

/*
Copyright (c) 2026 Code Infinity
SPDX-License-Identifier: MPL-2.0
This Source Code Form is subject to the terms of the Mozilla Public
License, v. 2.0. If a copy of the MPL was not distributed with this
file, You can obtain one at https://mozilla.org/MPL/2.0/.
*/

/**
 * How MySQLAdapter connects to MySQL 8: the Python master's transport.
 *
 *   - a server that offers TLS gets a TLS connection (mysql-connector's
 *     default; the certificate is not checked, as in Python);
 *   - a server without TLS still connects, in plaintext;
 *   - a caching_sha2_password login without TLS is refused. mysqlnd would
 *     otherwise ask the server for its RSA key over plaintext, and a key
 *     fetched that way can be swapped by anyone on the path.
 *
 * NO MOCKS: real MySQL servers. TINA4_TEST_MYSQL_URL is the normal MySQL 8
 * (it has TLS). TINA4_TEST_MYSQL_NOTLS_URL and TINA4_TEST_MYSQL_NOTLS_SHA2_URL
 * point at a second MySQL 8 started without TLS: the first account uses
 * mysql_native_password, the second caching_sha2_password and must never have
 * logged in (a completed full login is cached until FLUSH PRIVILEGES or a
 * restart, and later logins then skip the RSA step). Parity with
 * tina4-nodejs/test/mysqlNoBackslashEscapes.test.ts.
 *
 * Mutation-proof: drop the TLS flags and the TLS case goes RED; drop the
 * plaintext fallback and the no-TLS case goes RED; drop the empty server key
 * and the caching_sha2_password case goes RED (mysqlnd fetches the key and
 * logs in).
 */

namespace Tina4\Tests;

use PHPUnit\Framework\TestCase;
use Tina4\Database\Database;

class MySQLTransportTest extends TestCase
{
    private const CIPHER_SQL = "SELECT VARIABLE_VALUE AS v FROM performance_schema.session_status WHERE VARIABLE_NAME = 'Ssl_cipher'";

    private static function url(string $name, string $needs): string
    {
        $url = (string) getenv($name);
        if ($url === '') {
            self::markTestSkipped("[needs:{$needs}] {$name} is not configured");
        }
        return $url;
    }

    private static function cipher(string $url): string
    {
        $db = Database::create($url);
        try {
            return (string) ($db->fetchOne(self::CIPHER_SQL)['v'] ?? '');
        } finally {
            $db->close();
        }
    }

    public function testAServerThatOffersTlsGetsATlsConnection(): void
    {
        $cipher = self::cipher(self::url('TINA4_TEST_MYSQL_URL', 'mysql'));
        $this->assertNotSame('', $cipher, 'the connection to a TLS-capable MySQL is plaintext');
    }

    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testAServerWithoutTlsStillConnectsInPlaintext(): void
    {
        $cipher = self::cipher(self::url('TINA4_TEST_MYSQL_NOTLS_URL', 'mysql-notls'));
        $this->assertSame('', $cipher);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testCachingSha2WithoutTlsIsRefusedNeverSentUnderAKeyFetchedInPlaintext(): void
    {
        $url = self::url('TINA4_TEST_MYSQL_NOTLS_SHA2_URL', 'mysql-notls');
        $error = 'connected: the RSA key was fetched in plaintext';
        try {
            Database::create($url)->close();
        } catch (\RuntimeException $e) {
            $error = $e->getMessage();
        }
        $this->assertStringContainsString('Access denied', $error);
        $this->assertStringContainsString('over plaintext', $error);
    }
}
