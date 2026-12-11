<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * ORM ModelCollection - the runner for ormcollection_contract.json (ADR-0064).
 *
 * tests/fixtures/ormcollection_contract.json is a byte-for-byte copy of
 * tina4-documentation/plan/v3/fixtures/ormcollection_contract.json. The table,
 * the seed and every call come from it; the Python, Ruby and Node runners read
 * the same bytes and carry the same case names.
 *
 * Every case runs on a real SQLite FILE and on the real PostgreSQL named by
 * TINA4_TEST_PG_URL. The table is filled with plain INSERTs, never through the
 * ORM under test. NO MOCKS.
 *
 * Mutation-proved: making the collection total the page length turns "where
 * total is outside pagination" red; dropping the soft-delete filter from where()
 * turns "the live total excludes soft deleted rows" red.
 */

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Database\Database;
use Tina4\Database\DatabaseAdapter;
use Tina4\ModelCollection;
use Tina4\ORM;

class OrmCollItem extends ORM
{
    public string $tableName = 'ormcoll_item';
    public string $primaryKey = 'id';
    public bool $softDelete = true;
}

final class OrmCollectionContractTest extends TestCase
{
    private const SCALARS = ['page', 'per_page', 'total_pages', 'limit', 'offset'];

    private static ?array $contract = null;
    private ?DatabaseAdapter $db = null;
    private string $sqlitePath = '';

    private static function contract(): array
    {
        return self::$contract ??= json_decode(
            (string) file_get_contents(__DIR__ . '/fixtures/ormcollection_contract.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }

    /** @return array<string, array{0: string}> */
    public static function engines(): array
    {
        $engines = [];
        foreach (self::contract()['engines'] as $engine) {
            $engines[$engine] = [$engine];
        }
        return $engines;
    }

    private static function call(string $name): array
    {
        foreach (self::contract()['calls'] as $call) {
            if ($call['name'] === $name) {
                return $call;
            }
        }
        throw new \RuntimeException("no call named '{$name}' in the fixture");
    }

    private function connect(string $engine): DatabaseAdapter
    {
        $contract = self::contract();
        if ($engine === 'sqlite') {
            $this->sqlitePath = str_replace('\\', '/', sys_get_temp_dir()) . '/ormcoll-' . bin2hex(random_bytes(6)) . '.db';
            $db = Database::create('sqlite:///' . $this->sqlitePath);
        } else {
            $url = (string) getenv('TINA4_TEST_PG_URL');
            if ($url === '') {
                $this->markTestSkipped('[needs:postgres] TINA4_TEST_PG_URL is not set');
            }
            $db = Database::create($url);
        }
        try {
            $db->execute("DROP TABLE IF EXISTS {$contract['table']}");
        } catch (\Throwable) {
            // a first run has nothing to drop
        }
        $db->execute($contract['ddl']);
        $rows = [];
        foreach ($contract['seed'] as $block) {
            for ($id = $block['from']; $id <= $block['to']; $id++) {
                $rows[] = [$id, $block['name_prefix'] . $id, $block['category'], $block['is_deleted']];
            }
        }
        $db->executeMany("INSERT INTO {$contract['table']} (id, name, category, is_deleted) VALUES (?, ?, ?, ?)", $rows);
        $db->commit();
        ORM::bindDatabase($db);
        return $this->db = $db;
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            try {
                $this->db->execute('DROP TABLE IF EXISTS ' . self::contract()['table']);
            } catch (\Throwable) {
                // best effort
            }
            $this->db->close();
            $this->db = null;
        }
        if ($this->sqlitePath !== '' && is_file($this->sqlitePath)) {
            @unlink($this->sqlitePath);
        }
    }

    private function run_(array $call): ModelCollection
    {
        $model = new OrmCollItem();
        return match ($call['method']) {
            'where' => $model->where($call['filter'], $call['params'], $call['limit'], $call['offset']),
            'select' => $model->select($call['sql'], $call['params'], $call['limit'], $call['offset']),
            'find_filter' => OrmCollItem::find($call['filter_map'], $call['limit'], $call['offset']),
            'all' => $model->all($call['limit'], $call['offset']),
            'with_trashed' => $model->withTrashed($call['filter'], $call['params'], $call['limit'], $call['offset']),
            default => throw new \RuntimeException("unknown method in fixture: {$call['method']}"),
        };
    }

    private function check(string $engine, string $name): ModelCollection
    {
        $this->connect($engine);
        $contract = self::contract();
        $call = self::call($name);
        $expect = $call['expect'];
        $rows = $this->run_($call);

        $this->assertInstanceOf(ModelCollection::class, $rows);
        $this->assertCount($expect['length'], $rows, "{$name}: page length");
        $this->assertSame($expect['total'], $rows->getTotalRecords(), "{$name}: getTotalRecords()");

        $envelope = $rows->toPaginate();
        $keys = array_keys($envelope);
        sort($keys);
        $want = $contract['envelope_keys'];
        sort($want);
        $this->assertSame($want, $keys);
        $this->assertSame($expect['total'], $envelope['total']);
        foreach (self::SCALARS as $key) {
            $this->assertSame($expect[$key], $envelope[$key], "{$name}: {$key}");
        }
        $this->assertCount($expect['length'], $envelope['records']);
        $modelKeys = $contract['model_keys'];
        sort($modelKeys);
        foreach ($envelope['records'] as $record) {
            $this->assertIsArray($record);
            $recordKeys = array_keys($record);
            sort($recordKeys);
            $this->assertSame($modelKeys, $recordKeys);
        }
        return $rows;
    }

    // ------------------------------------------ total is outside pagination

    #[DataProvider('engines')]
    public function testWhereTotalIsOutsidePagination(string $engine): void
    {
        $this->check($engine, 'where total is outside pagination');
    }

    #[DataProvider('engines')]
    public function testTheLastPartialPage(string $engine): void
    {
        $this->check($engine, 'the last partial page');
    }

    #[DataProvider('engines')]
    public function testAnEmptyPageStillReportsTheTotal(string $engine): void
    {
        $this->check($engine, 'an empty page still reports the total');
    }

    #[DataProvider('engines')]
    public function testZeroMatchesReportAZeroTotal(string $engine): void
    {
        $this->check($engine, 'zero matches report a zero total');
    }

    // --------------------------------------- every reader carries the total

    #[DataProvider('engines')]
    public function testSelectCarriesTheTotal(string $engine): void
    {
        $this->check($engine, 'select carries the total');
    }

    #[DataProvider('engines')]
    public function testFindWithAFilterCarriesTheTotal(string $engine): void
    {
        $this->check($engine, 'find with a filter carries the total');
    }

    #[DataProvider('engines')]
    public function testAllCarriesTheLiveTableTotal(string $engine): void
    {
        $this->check($engine, 'all carries the live table total');
    }

    // ------------------------------------------------------- soft delete

    #[DataProvider('engines')]
    public function testTheLiveTotalExcludesSoftDeletedRows(string $engine): void
    {
        $rows = $this->check($engine, 'the live total excludes soft deleted rows');
        foreach ($rows as $row) {
            $this->assertSame(0, (int) $row->toDict()['is_deleted']);
        }
    }

    #[DataProvider('engines')]
    public function testWithTrashedCountsSoftDeletedRows(string $engine): void
    {
        $this->check($engine, 'with trashed counts soft deleted rows');
    }

    // --------------------------------------- the envelope matches db fetch

    #[DataProvider('engines')]
    public function testTheEnvelopeMatchesDbFetchToPaginate(string $engine): void
    {
        $db = $this->connect($engine);
        foreach (self::contract()['calls'] as $call) {
            $name = $call['name'];
            $orm = $this->run_($call)->toPaginate();
            $raw = $db->fetch($call['fetch_sql'], $call['params'] ?? [], $call['limit'], $call['offset'])->toPaginate();
            $ormKeys = array_keys($orm);
            $rawKeys = array_keys($raw);
            sort($ormKeys);
            sort($rawKeys);
            $this->assertSame($rawKeys, $ormKeys, "{$name}: key sets differ");
            foreach (array_merge(['total'], self::SCALARS) as $key) {
                $this->assertSame($raw[$key], $orm[$key], "{$name}: {$key}");
            }
            $this->assertCount(count($raw['records']), $orm['records'], $name);
            foreach ($orm['records'] as $i => $record) {
                $a = array_keys($record);
                $b = array_keys($raw['records'][$i]);
                sort($a);
                sort($b);
                $this->assertSame($b, $a, "{$name}: record keys");
            }
        }
    }

    // --------------------------------------------------- list compatibility

    #[DataProvider('engines')]
    public function testTheCollectionIsListCompatible(string $engine): void
    {
        $this->connect($engine);
        $rows = $this->run_(self::call('where total is outside pagination'));
        $this->assertCount(20, $rows);
        $this->assertInstanceOf(OrmCollItem::class, $rows[0]);
        $seen = 0;
        foreach ($rows as $row) {
            $this->assertInstanceOf(OrmCollItem::class, $row);
            $seen++;
        }
        $this->assertSame(20, $seen);
        $native = $rows->toArray();
        $this->assertIsArray($native);
        $this->assertCount(3, array_slice($native, 2, 3));
        $decoded = json_decode((string) json_encode($rows), true);
        $this->assertIsList($decoded);
        $this->assertCount(20, $decoded);
        $keys = array_keys($decoded[0]);
        sort($keys);
        $want = self::contract()['model_keys'];
        sort($want);
        $this->assertSame($want, $keys);
    }

    // ------------------------------------------ find(pk) stays a single model

    private function findPk(string $engine, string $name): void
    {
        $this->connect($engine);
        $call = null;
        foreach (self::contract()['pk_calls'] as $candidate) {
            if ($candidate['name'] === $name) {
                $call = $candidate;
            }
        }
        $this->assertNotNull($call, $name);
        $found = OrmCollItem::find($call['pk']);
        if ($call['expect'] === null) {
            $this->assertNull($found, $name);
            return;
        }
        $this->assertInstanceOf(OrmCollItem::class, $found);
        $this->assertNotInstanceOf(ModelCollection::class, $found);
        $this->assertSame($call['pk'], (int) $found->id);
        $this->assertSame($call['expect']['name'], $found->name);
        $this->assertSame($call['expect']['category'], $found->category);
    }

    #[DataProvider('engines')]
    public function testFindByPrimaryKeyReturnsOneModel(string $engine): void
    {
        $this->findPk($engine, 'find by primary key returns one model');
    }

    #[DataProvider('engines')]
    public function testFindByAMissingPrimaryKeyReturnsNull(string $engine): void
    {
        $this->findPk($engine, 'find by a missing primary key returns null');
    }

    #[DataProvider('engines')]
    public function testFindByASoftDeletedPrimaryKeyReturnsNull(string $engine): void
    {
        $this->findPk($engine, 'find by a soft deleted primary key returns null');
    }
}
