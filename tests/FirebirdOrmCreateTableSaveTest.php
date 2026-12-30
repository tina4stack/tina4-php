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
 * A model whose table ORM::createTable() made on Firebird saves a new row.
 *
 * Firebird has no auto-increment column type, so createTable() writes a plain
 * INTEGER primary key. save() left the key blank and sent NULL, and Firebird
 * refused it: "validation error for column ID, value *** null ***". Every
 * insert through the ORM into a table the ORM itself created failed. The
 * Python master draws the id from the table's generator on the insert path;
 * save() now does the same (GEN_<TABLE>_ID, created on first use).
 *
 * Real Firebird only, on both drivers. No doubles.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Database\Database;
use Tina4\Database\FirebirdAdapter;
use Tina4\Database\PdoFirebirdAdapter;
use Tina4\ORM;

class FbCreatedWidget extends ORM
{
    public string $tableName = 't4_fb_created_widget';
    public ?int $id = null;
    public ?string $name = null;
}

class FirebirdOrmCreateTableSaveTest extends TestCase
{
    private const TABLE = 't4_fb_created_widget';

    private ?Database $db = null;

    /** @return array<string, array{string}> */
    public static function drivers(): array
    {
        return ['ext-interbase' => ['interbase'], 'pdo_firebird' => ['pdo']];
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            $this->drop();
            try {
                $this->db->close();
            } catch (\Throwable) {
                // best effort
            }
            $this->db = null;
        }
    }

    private function drop(): void
    {
        foreach (['DROP TABLE ' . self::TABLE, 'DROP SEQUENCE GEN_' . strtoupper(self::TABLE) . '_ID'] as $sql) {
            try {
                $this->db->execute($sql);
                $this->db->commit();
            } catch (\Throwable) {
                try {
                    $this->db->rollback();
                } catch (\Throwable) {
                    // nothing open
                }
            }
        }
    }

    private function connect(string $driver): Database
    {
        $url = getenv('TINA4_TEST_FIREBIRD_URL');
        if (!$url) {
            $this->markTestSkipped('[needs:firebird] Set TINA4_TEST_FIREBIRD_URL to run the Firebird createTable/save test');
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
        ORM::bindDatabase($this->db);
        $this->drop();
        return $this->db;
    }

    #[DataProvider('drivers')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testSaveIntoACreateTableTableAssignsTheId(string $driver): void
    {
        $this->connect($driver);
        $this->assertTrue((new FbCreatedWidget())->createTable());

        $first = new FbCreatedWidget(['name' => 'first']);
        $this->assertNotFalse($first->save(), 'save() refused: ' . (string) $first->getError());
        $second = new FbCreatedWidget(['name' => 'second']);
        $this->assertNotFalse($second->save(), 'save() refused: ' . (string) $second->getError());

        $this->assertGreaterThan(0, (int) $first->id);
        $this->assertGreaterThan((int) $first->id, (int) $second->id, 'each insert draws a new id');
        $this->assertSame('first', FbCreatedWidget::findById($first->id)?->name);
        $this->assertSame('second', FbCreatedWidget::findById($second->id)?->name);
    }

    #[DataProvider('drivers')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testACallerSetIdIsKept(string $driver): void
    {
        $this->connect($driver);
        $this->assertTrue((new FbCreatedWidget())->createTable());

        $row = new FbCreatedWidget(['id' => 4242, 'name' => 'chosen']);
        $this->assertNotFalse($row->save(), 'save() refused: ' . (string) $row->getError());
        $this->assertSame(4242, $row->id);
        $this->assertSame('chosen', FbCreatedWidget::findById(4242)?->name);
    }
}
