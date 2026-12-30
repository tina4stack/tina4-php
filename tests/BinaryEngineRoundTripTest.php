<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * A byte string written to a binary column on Firebird, PostgreSQL, MySQL and
 * MSSQL reads back byte for byte, through Database and through the ORM.
 *
 * The bugs (silent data loss, no error raised):
 *  - Firebird, both adapters: every fetched string was rtrim()med, so a BLOB
 *    ending in NUL, space or newline lost its tail (9 bytes stored, 8 read),
 *    and a VARCHAR 'ab ' came back 'ab'.
 *  - PostgreSQL, both adapters: a byte string was sent as a text parameter,
 *    which the server cuts at the first NUL - a payload led by 0x00 was stored
 *    as zero bytes.
 *  - MSSQL over pdo_dblib (FreeTDS): the DB-Library login runs with
 *    ANSI_PADDING OFF, so a VARCHAR(n) / VARBINARY(n) column created on it
 *    trims trailing spaces / 0x00 on every write. ext-sqlsrv (ODBC) and
 *    pymssql log in with it ON.
 *
 * The contract (Python master, measured on the lab): bytes round-trip whole;
 * CHAR(10) 'ab ' comes back as the engine pads it ('ab' + 8 spaces on
 * Firebird, PostgreSQL and MSSQL; 'ab' on MySQL, whose server strips CHAR
 * padding) and VARCHAR/text 'ab ' keeps its trailing space. Python trims no
 * column type on any engine.
 *
 * Real engines only, gated on the TINA4_TEST_* coordinates. No doubles.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Database\Database;
use Tina4\Database\DatabaseAdapter;
use Tina4\Database\PdoPostgresAdapter;
use Tina4\ORM;

class BinaryEngineItem extends ORM
{
    public string $tableName = 't4_bin_rt_item';
    public string $primaryKey = 'id';
    public ?int $id = null;
    public ?string $payload = null;
}

class BinaryEngineRoundTripTest extends TestCase
{
    private const TABLE = 't4_bin_rt';

    private const ITEM_TABLE = 't4_bin_rt_item';

    /**
     * Per engine: the large binary type, the text-blob type, what CHAR(10)
     * 'ab ' reads back as, and a bounded binary type (VARBINARY(n) and kin,
     * where MSSQL's ANSI_PADDING OFF trims trailing 0x00).
     */
    private const TYPES = [
        'firebird' => ['BLOB SUB_TYPE 0', 'BLOB SUB_TYPE TEXT', 'ab        ', 'VARCHAR(16) CHARACTER SET OCTETS'],
        'firebird-pdo' => ['BLOB SUB_TYPE 0', 'BLOB SUB_TYPE TEXT', 'ab        ', 'VARCHAR(16) CHARACTER SET OCTETS'],
        'postgres' => ['BYTEA', 'TEXT', 'ab        ', 'BYTEA'],
        'postgres-pdo' => ['BYTEA', 'TEXT', 'ab        ', 'BYTEA'],
        'mysql' => ['LONGBLOB', 'LONGTEXT', 'ab', 'VARBINARY(16)'],
        'mssql' => ['VARBINARY(MAX)', 'NVARCHAR(MAX)', 'ab        ', 'VARBINARY(16)'],
    ];

    private ?DatabaseAdapter $db = null;

    private \ReflectionProperty $globalDbProp;

    private ?DatabaseAdapter $savedGlobalDb;

    protected function setUp(): void
    {
        $this->globalDbProp = new \ReflectionProperty(ORM::class, '_globalDb');
        $this->savedGlobalDb = $this->globalDbProp->getValue();
    }

    protected function tearDown(): void
    {
        $this->globalDbProp->setValue(null, $this->savedGlobalDb);
        if ($this->db !== null) {
            $this->dropTables();
            try {
                $this->db->close();
            } catch (\Throwable) {
                // best effort
            }
            $this->db = null;
        }
    }

    /** 64 KiB of random bytes with a NUL at every 7th offset. */
    private static function bigPayload(): string
    {
        $big = random_bytes(65536);
        for ($i = 0; $i < 65536; $i += 7) {
            $big[$i] = "\0";
        }
        return $big;
    }

    /**
     * Binary payloads, each one a byte string by the bind rule (a NUL byte or
     * not UTF-8), each ending in a byte a trim would eat.
     *
     * @return array<string, array{string}>
     */
    private static function payloads(): array
    {
        return [
            'nul-led 9 bytes' => ["\x00\x01\xffab\x00cd\x00"],
            '64 KiB with NULs' => [self::bigPayload() . "\0"],
            'ends in a space' => ["\x00\x01\xffab "],
            'ends in a newline' => ["\x00\x01\xffab\n"],
        ];
    }

    /** @return array<string, array{string, string}> */
    public static function enginePayloads(): array
    {
        $cases = [];
        foreach (array_keys(self::TYPES) as $engine) {
            foreach (self::payloads() as $label => [$payload]) {
                $cases["{$engine}: {$label}"] = [$engine, $payload];
            }
        }
        return $cases;
    }

    /** @return array<string, array{string, string}> The payloads that fit a 16-byte column. */
    public static function engineShortPayloads(): array
    {
        $cases = [];
        foreach (array_keys(self::TYPES) as $engine) {
            foreach (self::payloads() as $label => [$payload]) {
                if (strlen($payload) <= 16) {
                    $cases["{$engine}: {$label}"] = [$engine, $payload];
                }
            }
        }
        return $cases;
    }

    /** @return array<string, array{string}> */
    public static function engines(): array
    {
        $cases = [];
        foreach (array_keys(self::TYPES) as $engine) {
            $cases[$engine] = [$engine];
        }
        return $cases;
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

    private function connect(string $engine): DatabaseAdapter
    {
        $this->db = match ($engine) {
            'firebird', 'firebird-pdo' => $this->connectFirebird($engine === 'firebird-pdo'),
            'postgres', 'postgres-pdo' => $this->connectPostgres($engine === 'postgres-pdo'),
            'mysql' => $this->connectMysql(),
            'mssql' => $this->connectMssql(),
        };
        $this->dropTables();
        return $this->db;
    }

    private function connectFirebird(bool $pdo): DatabaseAdapter
    {
        $url = getenv('TINA4_TEST_FIREBIRD_URL');
        if (!$url) {
            $this->markTestSkipped('[needs:firebird] Set TINA4_TEST_FIREBIRD_URL to run the Firebird binary round-trip');
        }
        if ($pdo) {
            if (!class_exists('PDO') || !in_array('firebird', \PDO::getAvailableDrivers(), true)) {
                $this->markTestSkipped('[needs:firebird] pdo_firebird is not installed');
            }
            $url .= (str_contains($url, '?') ? '&' : '?') . 'driver=pdo';
        } elseif (!function_exists('ibase_connect') && !function_exists('fbird_connect')) {
            $this->markTestSkipped('[needs:firebird] ext-interbase is not installed');
        }
        return Database::create($url);
    }

    private function connectPostgres(bool $pdo): DatabaseAdapter
    {
        if (!$pdo && !function_exists('pg_connect')) {
            $this->markTestSkipped('[needs:postgres] ext-pgsql (pg_connect) is not installed');
        }
        if ($pdo && (!class_exists('PDO') || !in_array('pgsql', \PDO::getAvailableDrivers(), true))) {
            $this->markTestSkipped('[needs:postgres] pdo_pgsql is not installed');
        }
        $pg = \PgTestEnv::resolve();
        if (!$pg->reachable()) {
            $this->markTestSkipped(sprintf('[needs:postgres] PostgreSQL not reachable at %s:%d', $pg->host, $pg->port));
        }
        $url = $pg->url(getenv('TINA4_TEST_PG_DB') ?: 'tina4_php');
        $db = Database::create($url, username: $pg->user, password: $pg->pass);
        if ($pdo) {
            // The facade over pdo_pgsql: what Database::create() builds on a host
            // without ext-pgsql. The real adapter on the real server, so the ORM
            // (which needs the facade) runs the fallback path too.
            $slot = new \ReflectionProperty(Database::class, 'adapter');
            $slot->getValue($db)->close();
            $slot->setValue($db, new PdoPostgresAdapter($url, username: $pg->user, password: $pg->pass));
            $this->assertInstanceOf(PdoPostgresAdapter::class, $db->getAdapter(), 'the facade must run on pdo_pgsql');
        }
        return $db;
    }

    private function connectMysql(): DatabaseAdapter
    {
        if (!extension_loaded('mysqli')) {
            $this->markTestSkipped('[needs:mysql] ext-mysqli is not installed');
        }
        $host = getenv('TINA4_TEST_MYSQL_HOST') ?: '127.0.0.1';
        $port = (int) (getenv('TINA4_TEST_MYSQL_PORT') ?: 3306);
        if (!self::tcpReachable($host, $port)) {
            $this->markTestSkipped("[needs:mysql] no reachable MySQL at {$host}:{$port} (set TINA4_TEST_MYSQL_*)");
        }
        $db = getenv('TINA4_TEST_MYSQL_DB') ?: 'tina4_test';
        $user = getenv('TINA4_TEST_MYSQL_USERNAME') ?: 'tina4';
        $pass = getenv('TINA4_TEST_MYSQL_PASSWORD') ?: 'tina4';
        return Database::create("mysql://{$host}:{$port}/{$db}", username: $user, password: $pass);
    }

    private function connectMssql(): DatabaseAdapter
    {
        if (!function_exists('sqlsrv_connect') && !in_array('dblib', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('[needs:mssql] MSSQL client not installed - neither ext-sqlsrv nor pdo_dblib is available');
        }
        if (!\MssqlTestEnv::reachable(2.0)) {
            $this->markTestSkipped(sprintf(
                '[needs:mssql] MSSQL not reachable at %s:%d (set TINA4_TEST_MSSQL_*)',
                \MssqlTestEnv::host(),
                \MssqlTestEnv::port()
            ));
        }
        return Database::create(\MssqlTestEnv::url(), username: \MssqlTestEnv::username(), password: \MssqlTestEnv::password());
    }

    private function dropTables(): void
    {
        foreach ([self::TABLE, self::ITEM_TABLE] as $table) {
            try {
                $this->db->execute("DROP TABLE {$table}");
                $this->db->commit();
            } catch (\Throwable) {
                // absent on a clean run
            }
        }
    }

    /** Lower-case the row keys: Firebird folds unquoted names, the others do not. */
    private static function row(array|false|null $row): array
    {
        return array_change_key_case((array) $row, CASE_LOWER);
    }

    #[DataProvider('enginePayloads')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testExecuteAndFetchKeepEveryByte(string $engine, string $payload): void
    {
        $db = $this->connect($engine);
        [$binary] = self::TYPES[$engine];
        $db->execute('CREATE TABLE ' . self::TABLE . " (id INTEGER NOT NULL PRIMARY KEY, data {$binary})");
        $db->commit();
        $db->execute('INSERT INTO ' . self::TABLE . ' (id, data) VALUES (?, ?)', [1, $payload]);
        $db->commit();

        $one = self::row($db->fetchOne('SELECT data FROM ' . self::TABLE . ' WHERE id = ?', [1]));
        $this->assertSame(strlen($payload), strlen((string) $one['data']), "{$engine}: length after fetchOne");
        $this->assertSame($payload, $one['data'], "{$engine}: bytes after fetchOne");

        $rows = $db->fetch('SELECT data FROM ' . self::TABLE . ' WHERE id = ?', [1])->records;
        $this->assertSame($payload, self::row($rows[0])['data'], "{$engine}: bytes after fetch");
    }

    #[DataProvider('engineShortPayloads')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testBoundedBinaryColumnKeepsTrailingBytes(string $engine, string $payload): void
    {
        $db = $this->connect($engine);
        $short = self::TYPES[$engine][3];
        $db->execute('CREATE TABLE ' . self::TABLE . " (id INTEGER NOT NULL PRIMARY KEY, data {$short})");
        $db->commit();
        $db->execute('INSERT INTO ' . self::TABLE . ' (id, data) VALUES (?, ?)', [1, $payload]);
        $db->commit();

        $one = self::row($db->fetchOne('SELECT data FROM ' . self::TABLE . ' WHERE id = ?', [1]));
        $this->assertSame(strlen($payload), strlen((string) $one['data']), "{$engine}: length in {$short}");
        $this->assertSame($payload, $one['data'], "{$engine}: bytes in {$short}");
    }

    #[DataProvider('enginePayloads')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testOrmSaveAndLoadKeepEveryByte(string $engine, string $payload): void
    {
        $db = $this->connect($engine);
        [$binary] = self::TYPES[$engine];
        $db->execute('CREATE TABLE ' . self::ITEM_TABLE . " (id INTEGER NOT NULL PRIMARY KEY, payload {$binary})");
        $db->commit();
        ORM::bindDatabase($db);

        $item = new BinaryEngineItem();
        $item->id = 1;
        $item->payload = $payload;
        $this->assertNotFalse($item->save(), "{$engine}: ORM save");

        $found = BinaryEngineItem::findById(1);
        $this->assertNotNull($found, "{$engine}: findById");
        $this->assertSame(strlen($payload), strlen((string) $found->payload), "{$engine}: length after findById");
        $this->assertSame($payload, $found->payload, "{$engine}: bytes after findById");

        $loaded = new BinaryEngineItem();
        $this->assertTrue($loaded->load('id = ?', [1]), "{$engine}: ORM load");
        $this->assertSame($payload, $loaded->payload, "{$engine}: bytes after load");
    }

    #[DataProvider('engines')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testTextColumnsReadBackAsPythonReturnsThem(string $engine): void
    {
        // Negative side of the fix: text stays text. CHAR keeps the engine's
        // padding and a trailing space on VARCHAR / text-blob is data, exactly
        // as tina4-python returns them on the same server.
        $db = $this->connect($engine);
        [, $textBlob, $charValue] = self::TYPES[$engine];
        $db->execute(
            'CREATE TABLE ' . self::TABLE
            . " (id INTEGER NOT NULL PRIMARY KEY, c CHAR(10), v VARCHAR(10), t {$textBlob})"
        );
        $db->commit();
        $db->execute('INSERT INTO ' . self::TABLE . ' (id, c, v, t) VALUES (?, ?, ?, ?)', [1, 'ab ', 'ab ', "Zoë\n "]);
        $db->commit();

        $row = self::row($db->fetchOne('SELECT c, v, t FROM ' . self::TABLE . ' WHERE id = ?', [1]));
        $this->assertSame($charValue, $row['c'], "{$engine}: CHAR(10)");
        $this->assertSame('ab ', $row['v'], "{$engine}: VARCHAR(10) keeps its trailing space");
        $this->assertSame("Zoë\n ", $row['t'], "{$engine}: text column keeps its trailing whitespace");

        // Text still binds as text: a WHERE on the VARCHAR matches.
        $hit = self::row($db->fetchOne('SELECT id FROM ' . self::TABLE . ' WHERE v = ?', ['ab ']));
        $this->assertSame(1, (int) ($hit['id'] ?? 0), "{$engine}: text parameter still matches a VARCHAR");
    }
}
