<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * A binary string bound into a SQLite BLOB column round-trips byte for byte.
 *
 * The bug: both SQLite adapters bound every PHP string as TEXT. ext-sqlite3
 * (the default adapter) stores the TEXT whole but fetchArray() hands it back
 * cut at the first NUL, so a payload that starts with 0x00 came back as ''
 * with no error: silent data loss on execute(), fetch() and ORM save()/load().
 * pdo_sqlite returned the bytes but stored them as TEXT, so SQL saw a
 * different value (length(data) = 0, typeof(data) = 'text').
 *
 * The contract (Python master): a byte value lands as storage-class BLOB and
 * reads back as the same bytes. Real SQLite files in a temp dir, no doubles.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Database\Database;
use Tina4\Database\PdoSqliteAdapter;
use Tina4\ORM;

class SqliteBlobNulItem extends ORM
{
    public string $tableName = 'blob_nul_item';
    public string $primaryKey = 'id';
    public ?int $id = null;
    public ?string $data = null;
}

class SqliteBlobNulTest extends TestCase
{
    private const SMALL = "\x00\x01\xffab\x00cd\x00";

    private string $dir;

    private \ReflectionProperty $globalDbProp;

    private ?\Tina4\Database\DatabaseAdapter $savedGlobalDb;

    protected function setUp(): void
    {
        // The ORM test binds its own adapter; keep the suite's binding to put back.
        $this->globalDbProp = new \ReflectionProperty(ORM::class, '_globalDb');
        $this->savedGlobalDb = $this->globalDbProp->getValue();
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tina4_blobnul_' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        $this->globalDbProp->setValue(null, $this->savedGlobalDb);
        foreach (glob($this->dir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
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

    /** @return array<string, array{string}> */
    public static function payloads(): array
    {
        return [
            'nul-led 9 bytes' => [self::SMALL],
            '64 KiB with NULs' => [self::bigPayload()],
        ];
    }

    private function nativeDb(): Database
    {
        return new Database('sqlite:///' . $this->dir . '/native.db');
    }

    private function assertStoredAsBlob($db, string $table, string $payload): void
    {
        $meta = $db->fetchOne("SELECT typeof(data) AS t, length(data) AS n FROM {$table} WHERE id = 1");
        $this->assertSame('blob', $meta['t'], 'a byte string must land as storage-class BLOB');
        $this->assertSame(strlen($payload), (int) $meta['n']);
    }

    #[DataProvider('payloads')]
    public function testDatabaseExecuteAndFetchKeepEveryByte(string $payload): void
    {
        $db = $this->nativeDb();
        $db->execute('CREATE TABLE blobs (id INTEGER PRIMARY KEY, data BLOB)');
        $db->execute('INSERT INTO blobs (id, data) VALUES (?, ?)', [1, $payload]);
        $db->commit();

        $one = $db->fetchOne('SELECT data FROM blobs WHERE id = ?', [1]);
        $this->assertSame(strlen($payload), strlen($one['data']));
        $this->assertSame($payload, $one['data']);

        $rows = $db->fetch('SELECT data FROM blobs WHERE id = ?', [1])->records;
        $this->assertSame($payload, $rows[0]['data']);

        $this->assertStoredAsBlob($db, 'blobs', $payload);
        $db->close();
    }

    #[DataProvider('payloads')]
    public function testOrmSaveAndLoadKeepEveryByte(string $payload): void
    {
        $db = $this->nativeDb();
        $db->execute('CREATE TABLE blob_nul_item (id INTEGER PRIMARY KEY, data BLOB)');
        $db->commit();
        ORM::bindDatabase($db);

        $item = new SqliteBlobNulItem();
        $item->id = 1;
        $item->data = $payload;
        $this->assertNotFalse($item->save());

        $found = SqliteBlobNulItem::findById(1);
        $this->assertNotNull($found);
        $this->assertSame(strlen($payload), strlen((string) $found->data));
        $this->assertSame($payload, $found->data);

        $loaded = new SqliteBlobNulItem();
        $this->assertTrue($loaded->load('id = ?', [1]));
        $this->assertSame($payload, $loaded->data);

        $this->assertStoredAsBlob($db, 'blob_nul_item', $payload);
        $db->close();
    }

    #[DataProvider('payloads')]
    public function testPdoSqliteFallbackStoresABlob(string $payload): void
    {
        $db = new PdoSqliteAdapter($this->dir . '/pdo.db');
        $db->execute('CREATE TABLE blobs (id INTEGER PRIMARY KEY, data BLOB)');
        $db->execute('INSERT INTO blobs (id, data) VALUES (?, ?)', [1, $payload]);
        $db->commit();

        $one = $db->fetchOne('SELECT data FROM blobs WHERE id = ?', [1]);
        $this->assertSame($payload, $one['data']);
        $this->assertStoredAsBlob($db, 'blobs', $payload);
        $db->close();
    }

    public function testPlainTextStillBindsAsText(): void
    {
        // Negative: the fix must not turn ordinary (UTF-8, NUL-free) strings
        // into BLOBs, or `WHERE name = ?` against a TEXT column stops matching.
        $db = $this->nativeDb();
        $db->execute('CREATE TABLE names (id INTEGER PRIMARY KEY, name TEXT)');
        $db->execute('INSERT INTO names (id, name) VALUES (?, ?)', [1, 'Zoë']);
        $db->commit();

        $meta = $db->fetchOne('SELECT typeof(name) AS t FROM names WHERE name = ?', ['Zoë']);
        $this->assertSame('text', $meta['t']);
        $db->close();
    }
}
