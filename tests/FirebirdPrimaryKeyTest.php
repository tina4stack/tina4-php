<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * Firebird getColumns() reports the primary key, and Database::primaryKey()
 * returns it in declared key order, on both Firebird drivers.
 *
 * The bug: both adapters read the PK query's column as `PK_FIELD`, but every
 * row key goes through FirebirdAdapter::columnName(), which folds an all-caps
 * name to lowercase. The key was `pk_field`, the lookup found nothing, and
 * `primaryKey` was false for every column. primaryKey() answered [] on
 * Firebird, so anything that needs the key (the filterless update/delete
 * guard, upserts) refused or misbehaved.
 *
 * Neither adapter reported `primaryKeyPosition` either (ADR-0044 amendment),
 * so a composite PRIMARY KEY (b, a) came back in table-column order (a, b).
 *
 * Real Firebird only, gated on TINA4_TEST_FIREBIRD_URL. No doubles.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Database\Database;
use Tina4\Database\FirebirdAdapter;
use Tina4\Database\PdoFirebirdAdapter;

class FirebirdPrimaryKeyTest extends TestCase
{
    private const SINGLE = 't4_fbpk_single';

    private const COMPOSITE = 't4_fbpk_comp';

    private const NO_KEY = 't4_fbpk_nokey';

    private const TABLE_ORDER = 't4_fbpk_tableorder';

    private ?Database $db = null;

    /** @return array<string, array{string}> */
    public static function drivers(): array
    {
        return ['ext-interbase' => ['interbase'], 'pdo_firebird' => ['pdo']];
    }

    protected function tearDown(): void
    {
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

    private function connect(string $driver): Database
    {
        $url = getenv('TINA4_TEST_FIREBIRD_URL');
        if (!$url) {
            $this->markTestSkipped('[needs:firebird] Set TINA4_TEST_FIREBIRD_URL to run the Firebird primary-key test');
        }
        if ($driver === 'pdo') {
            if (!class_exists('PDO') || !in_array('firebird', \PDO::getAvailableDrivers(), true)) {
                $this->markTestSkipped('[needs:firebird] pdo_firebird is not installed');
            }
        } elseif (!function_exists('ibase_connect') && !function_exists('fbird_connect')) {
            $this->markTestSkipped('[needs:firebird] ext-interbase is not installed');
        }
        $url .= (str_contains($url, '?') ? '&' : '?') . 'driver=' . $driver;
        $this->db = Database::create($url);
        $this->assertInstanceOf(
            $driver === 'pdo' ? PdoFirebirdAdapter::class : FirebirdAdapter::class,
            $this->db->getAdapter(),
            "the test must run on the {$driver} driver"
        );

        $this->dropTables();
        $this->db->execute('CREATE TABLE ' . self::SINGLE . ' (id INTEGER NOT NULL PRIMARY KEY, name VARCHAR(20))');
        // Key declared (b, a): the reverse of table-column order.
        $this->db->execute(
            'CREATE TABLE ' . self::COMPOSITE . ' (a INTEGER NOT NULL, b INTEGER NOT NULL, val VARCHAR(20), '
            . 'PRIMARY KEY (b, a))'
        );
        $this->db->execute('CREATE TABLE ' . self::NO_KEY . ' (x INTEGER, y VARCHAR(20))');
        $this->db->execute(
            'CREATE TABLE ' . self::TABLE_ORDER . ' (x INTEGER NOT NULL, y INTEGER NOT NULL, PRIMARY KEY (x, y))'
        );
        $this->db->commit();
        return $this->db;
    }

    private function dropTables(): void
    {
        foreach ([self::SINGLE, self::COMPOSITE, self::NO_KEY, self::TABLE_ORDER] as $table) {
            try {
                if ($this->db->tableExists($table)) {
                    $this->db->execute("DROP TABLE {$table}");
                    $this->db->commit();
                }
            } catch (\Throwable) {
                // best effort
            }
        }
    }

    /**
     * @param array<int, array<string, mixed>> $columns
     * @return array<string, array<string, mixed>> keyed by lowercased column name
     */
    private static function byName(array $columns): array
    {
        $out = [];
        foreach ($columns as $column) {
            $out[strtolower($column['name'])] = $column;
        }
        return $out;
    }

    /** @param array<int, string> $names */
    private static function lower(array $names): array
    {
        return array_map('strtolower', $names);
    }

    #[DataProvider('drivers')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testGetColumnsMarksTheSingleColumnKey(string $driver): void
    {
        $db = $this->connect($driver);
        $columns = self::byName($db->getColumns(self::SINGLE));

        $this->assertSame(['id', 'name'], array_keys($columns));
        $this->assertTrue($columns['id']['primaryKey'], 'id is the primary key');
        $this->assertSame(1, $columns['id']['primaryKeyPosition']);
        $this->assertFalse($columns['name']['primaryKey'], 'name is not part of the key');
        $this->assertNull($columns['name']['primaryKeyPosition']);
    }

    #[DataProvider('drivers')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testPrimaryKeyReturnsTheSingleColumnKey(string $driver): void
    {
        $db = $this->connect($driver);
        $this->assertSame(['id'], self::lower($db->primaryKey(self::SINGLE)));
    }

    #[DataProvider('drivers')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testCompositeKeyIsReportedInDeclaredOrder(string $driver): void
    {
        $db = $this->connect($driver);
        $columns = self::byName($db->getColumns(self::COMPOSITE));

        $this->assertSame(['a', 'b', 'val'], array_keys($columns), 'table-column order is a, b, val');
        $this->assertTrue($columns['a']['primaryKey']);
        $this->assertTrue($columns['b']['primaryKey']);
        $this->assertFalse($columns['val']['primaryKey']);
        $this->assertSame(2, $columns['a']['primaryKeyPosition'], 'a is the second key column');
        $this->assertSame(1, $columns['b']['primaryKeyPosition'], 'b is the first key column');
        $this->assertNull($columns['val']['primaryKeyPosition']);

        $this->assertSame(['b', 'a'], self::lower($db->primaryKey(self::COMPOSITE)));
    }

    #[DataProvider('drivers')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testTableOrderCompositeKeyKeepsThatOrder(string $driver): void
    {
        $db = $this->connect($driver);
        $this->assertSame(['x', 'y'], self::lower($db->primaryKey(self::TABLE_ORDER)));
    }

    #[DataProvider('drivers')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testTableWithoutAKeyReportsNone(string $driver): void
    {
        $db = $this->connect($driver);
        foreach ($db->getColumns(self::NO_KEY) as $column) {
            $this->assertFalse($column['primaryKey'], "{$column['name']} is not a key column");
            $this->assertNull($column['primaryKeyPosition']);
        }
        $this->assertSame([], $db->primaryKey(self::NO_KEY));
    }

    /**
     * The facade's filterless update takes the key out of the data. With no
     * key introspected it refused every such update on Firebird.
     */
    #[DataProvider('drivers')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testFilterlessUpdateUsesTheCompositeKey(string $driver): void
    {
        $db = $this->connect($driver);
        $db->insert(self::COMPOSITE, ['a' => 1, 'b' => 1, 'val' => 'one']);
        $db->insert(self::COMPOSITE, ['a' => 1, 'b' => 2, 'val' => 'two']);
        $db->insert(self::COMPOSITE, ['a' => 2, 'b' => 2, 'val' => 'three']);
        $db->commit();

        $result = $db->update(self::COMPOSITE, ['a' => 1, 'b' => 2, 'val' => 'changed']);
        $db->commit();

        $this->assertSame(1, $result->affectedRows, 'exactly the one keyed row changes');
        $rows = $db->fetch('SELECT a, b, val FROM ' . self::COMPOSITE . ' ORDER BY b, a', [], 10)->records;
        $this->assertSame(
            [['one', 1, 1], ['changed', 1, 2], ['three', 2, 2]],
            array_map(static fn(array $r): array => [$r['val'], (int) $r['a'], (int) $r['b']], $rows)
        );
    }
}
