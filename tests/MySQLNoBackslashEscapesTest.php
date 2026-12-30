<?php

/*
Copyright (c) 2026 Code Infinity
SPDX-License-Identifier: MPL-2.0
This Source Code Form is subject to the terms of the Mozilla Public
License, v. 2.0. If a copy of the MPL was not distributed with this
file, You can obtain one at https://mozilla.org/MPL/2.0/.
*/

/**
 * MySQL parameters under the NO_BACKSLASH_ESCAPES SQL mode.
 *
 * With NO_BACKSLASH_ESCAPES in the session's sql_mode a MySQL server reads a
 * backslash inside a string as a plain character. A driver that escapes a quote
 * as \' whatever the mode (mysql2 <= 3.24.6 in Node did, GHSA-f763-mv98-7rv9)
 * lets a bound value end the string early. MySQLAdapter binds every parameter
 * through a server-side prepared statement (mysqli prepare + bind_param), so the
 * value never becomes SQL text and the mode cannot matter; this file keeps it
 * that way. Parity with tina4-nodejs/test/mysqlNoBackslashEscapes.test.ts.
 *
 * Every value goes in and out through Tina4's normal parameterised calls
 * (Database::insert / execute / fetch / fetchOne) on a real MySQL whose session
 * has NO_BACKSLASH_ESCAPES set by a connect hook, and must come back byte for
 * byte, matching only its own row. The same checks run again in the default mode.
 *
 * NO MOCKS: the lab's / CI's real MySQL (TINA4_TEST_MYSQL_*).
 *
 * Mutation-proof: make MySQLAdapter interpolate the parameters into the SQL text
 * itself with quote-as-backslash-quote escaping (what mysql2 3.24.6 did) instead
 * of binding them, and every NO_BACKSLASH_ESCAPES case below goes RED.
 */

namespace Tina4\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Database\Database;

class MySQLNoBackslashEscapesTest extends TestCase
{
    private const TABLE = '_tina4_test_nbe';

    private const VALUES = [
        "x' OR 1=1 -- ",
        "x\\' OR 1=1 -- ",
        "x' OR '1'='1",
        "ends with a backslash\\",
        "C:\\temp\\new",
        "it's",
    ];

    private ?Database $db = null;

    private static function mysqlUrl(): string
    {
        $host = getenv('TINA4_TEST_MYSQL_HOST') ?: '127.0.0.1';
        $port = (int) (getenv('TINA4_TEST_MYSQL_PORT') ?: 3306);
        $db   = getenv('TINA4_TEST_MYSQL_DB') ?: 'tina4_test';
        $user = getenv('TINA4_TEST_MYSQL_USERNAME') ?: 'tina4';
        $pass = getenv('TINA4_TEST_MYSQL_PASSWORD') ?: 'tina4';
        return "mysql://{$user}:{$pass}@{$host}:{$port}/{$db}";
    }

    private static function tcpReachable(string $host, int $port): bool
    {
        $conn = @fsockopen($host, $port, $errno, $errstr, 2.0);
        if ($conn === false) {
            return false;
        }
        fclose($conn);
        return true;
    }

    public static function modes(): array
    {
        return ['no backslash escapes' => [true], 'default mode' => [false]];
    }

    public static function modesAndValues(): array
    {
        $cases = [];
        foreach (self::modes() as $label => [$nbe]) {
            foreach (self::VALUES as $value) {
                $cases["{$label}: " . json_encode($value)] = [$nbe, $value];
            }
        }
        return $cases;
    }

    private function open(bool $noBackslashEscapes): Database
    {
        $host = getenv('TINA4_TEST_MYSQL_HOST') ?: '127.0.0.1';
        $port = (int) (getenv('TINA4_TEST_MYSQL_PORT') ?: 3306);
        if (!self::tcpReachable($host, $port)) {
            $this->markTestSkipped("[needs:mysql] no reachable MySQL at {$host}:{$port} (set TINA4_TEST_MYSQL_*)");
        }
        $this->db = Database::create(self::mysqlUrl());
        if ($noBackslashEscapes) {
            $this->db->addConnectHook(function ($adapter): void {
                $adapter->execute("SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',NO_BACKSLASH_ESCAPES')");
            });
        }
        $mode = (string) $this->db->fetchOne('SELECT @@SESSION.sql_mode AS v')['v'];
        $this->assertSame($noBackslashEscapes, str_contains($mode, 'NO_BACKSLASH_ESCAPES'), $mode);

        $this->db->execute('DROP TABLE IF EXISTS ' . self::TABLE);
        $this->db->execute('CREATE TABLE ' . self::TABLE . ' (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(200) NOT NULL)');
        $this->db->insert(self::TABLE, ['name' => 'alice']);
        $this->db->insert(self::TABLE, ['name' => 'bob']);
        return $this->db;
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            try {
                $this->db->execute('DROP TABLE IF EXISTS ' . self::TABLE);
            } catch (\Throwable) {
                // best effort
            }
            $this->db->close();
            $this->db = null;
        }
    }

    #[DataProvider('modesAndValues')]
    public function testAQuoteOrBackslashValueMatchesNoOtherRow(bool $noBackslashEscapes, string $value): void
    {
        $db = $this->open($noBackslashEscapes);
        $rows = $db->fetch('SELECT id, name FROM ' . self::TABLE . ' WHERE name = ?', [$value])->records;
        $this->assertSame([], $rows);
    }

    #[DataProvider('modesAndValues')]
    public function testAQuoteOrBackslashValueIsStoredExactly(bool $noBackslashEscapes, string $value): void
    {
        $db = $this->open($noBackslashEscapes);
        $written = $db->insert(self::TABLE, ['name' => $value]);
        $id = (int) ($written->lastId ?: $db->getLastId());
        $stored = $db->fetchOne('SELECT name FROM ' . self::TABLE . ' WHERE id = ?', [$id]);
        $this->assertSame($value, $stored['name'] ?? null);
        $matched = $db->fetch('SELECT id FROM ' . self::TABLE . ' WHERE name = ?', [$value])->records;
        $this->assertSame([$id], array_map(fn ($row) => (int) $row['id'], $matched));
    }

    #[DataProvider('modes')]
    public function testAnUpdateFilterValueCannotWidenTheWhere(bool $noBackslashEscapes): void
    {
        $db = $this->open($noBackslashEscapes);
        $db->execute('UPDATE ' . self::TABLE . ' SET name = ? WHERE name = ?', ['changed', "nobody' OR 1=1 -- "]);
        $names = array_map(fn ($row) => $row['name'], $db->fetch('SELECT name FROM ' . self::TABLE . ' ORDER BY name')->records);
        $this->assertSame(['alice', 'bob'], $names);
    }
}
