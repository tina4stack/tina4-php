<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

/**
 * A generated (SQLite-canonical) migration applies on PostgreSQL.
 *
 * `tina4php generate model` writes `id INTEGER PRIMARY KEY AUTOINCREMENT`, and
 * the MySQL, MSSQL and Firebird adapters translate it on the way in. The two
 * PostgreSQL adapters did not, so every generated migration failed there with
 * `syntax error at or near "AUTOINCREMENT"`. The Python master's PostgreSQL
 * adapter translates it; both PHP adapters now do, for CREATE/ALTER TABLE only.
 *
 * Real PostgreSQL only, on ext-pgsql and pdo_pgsql. No doubles.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Database\DatabaseAdapter;
use Tina4\Database\PdoPostgresAdapter;
use Tina4\Database\PostgresAdapter;

class PostgresAutoincrementDdlTest extends TestCase
{
    private const TABLE = 't4_pg_autoinc_ddl';

    private ?DatabaseAdapter $db = null;

    /** @return array<string, array{string}> */
    public static function drivers(): array
    {
        return ['ext-pgsql' => ['pgsql'], 'pdo_pgsql' => ['pdo']];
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

    private function connect(string $driver): DatabaseAdapter
    {
        $pg = PgTestEnv::resolve();
        if (!$pg->reachable()) {
            $this->markTestSkipped('[needs:postgres] PostgreSQL not reachable here - set TINA4_TEST_PG_URL');
        }
        $url = $pg->url('tina4_php');
        if ($driver === 'pdo') {
            if (!class_exists('PDO') || !in_array('pgsql', \PDO::getAvailableDrivers(), true)) {
                $this->markTestSkipped('[needs:postgres] pdo_pgsql is not installed');
            }
            $this->db = new PdoPostgresAdapter($url, username: $pg->user, password: $pg->pass);
        } else {
            if (!function_exists('pg_connect')) {
                $this->markTestSkipped('[needs:postgres] ext-pgsql is not installed');
            }
            $this->db = new PostgresAdapter($url, username: $pg->user, password: $pg->pass);
        }
        $this->db->execute('DROP TABLE IF EXISTS ' . self::TABLE);
        return $this->db;
    }

    #[DataProvider('drivers')]
    public function testAutoincrementCreateTableAppliesAndCounts(string $driver): void
    {
        $db = $this->connect($driver);
        $db->execute(
            "-- generated\nCREATE TABLE IF NOT EXISTS " . self::TABLE
            . " (\n    id INTEGER PRIMARY KEY AUTOINCREMENT,\n    note VARCHAR(255) DEFAULT ''\n)"
        );
        $db->execute('INSERT INTO ' . self::TABLE . ' (note) VALUES (?)', ['a']);
        $db->execute('INSERT INTO ' . self::TABLE . ' (note) VALUES (?)', ['b']);
        $row = $db->fetchOne('SELECT MIN(id) AS lo, MAX(id) AS hi, COUNT(*) AS n FROM ' . self::TABLE);
        $this->assertSame([1, 2, 2], [(int) $row['lo'], (int) $row['hi'], (int) $row['n']], 'SERIAL assigns 1, 2');
    }

    #[DataProvider('drivers')]
    public function testTheWordInDataIsNeverRewritten(string $driver): void
    {
        $db = $this->connect($driver);
        $db->execute('CREATE TABLE ' . self::TABLE . ' (id SERIAL PRIMARY KEY, note VARCHAR(255))');
        $db->execute('INSERT INTO ' . self::TABLE . " (note) VALUES ('INTEGER PRIMARY KEY AUTOINCREMENT')");
        $row = $db->fetchOne('SELECT note FROM ' . self::TABLE);
        $this->assertSame('INTEGER PRIMARY KEY AUTOINCREMENT', $row['note'] ?? null, 'DML is untouched');
    }
}
