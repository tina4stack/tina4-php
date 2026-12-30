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
 * ADR-0122 - foreign key columns are indexed by default; the constraint is opt-in.
 *
 * Shared fixture: tina4-documentation/plan/v3/fixtures/foreign_key_contract.json
 *
 * Every engine case runs against the REAL engines the TINA4_TEST_* variables
 * name (SQLite file, PostgreSQL, MySQL, MSSQL, Firebird). An index or a
 * constraint is proven by reading the engine's own catalogue and by the
 * engine's own refusal of an orphan insert or a restricted delete - never by
 * matching DDL text. No mocks.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Database\Database;
use Tina4\Database\ForeignKeyIndex;
use Tina4\ForeignKeyNotSupportedError;
use Tina4\Migration;
use Tina4\ORM;

// ── Models (unique names, global namespace, so 'model' => 'FkcParent' resolves) ──

class FkcParent extends ORM
{
    public string $tableName = 'fkc_parent';
    public ?int $id = null;
    public ?string $name = null;
}

class FkcPlain extends ORM
{
    public string $tableName = 'fkc_plain';
    public ?int $id = null;
    public ?int $parent_id = null;
    public array $foreignKeys = ['parent_id' => ['model' => 'FkcParent', 'related_name' => 'fkc_plains']];
}

class FkcNoIndex extends ORM
{
    public string $tableName = 'fkc_noindex';
    public ?int $id = null;
    public ?int $parent_id = null;
    public array $foreignKeys = ['parent_id' => ['model' => 'FkcParent', 'related_name' => 'fkc_noindexes', 'index' => false]];
}

class FkcCascade extends ORM
{
    public string $tableName = 'fkc_cascade';
    public ?int $id = null;
    public ?int $parent_id = null;
    public array $foreignKeys = ['parent_id' => [
        'model' => 'FkcParent', 'related_name' => 'fkc_cascades', 'constraint' => true, 'on_delete' => 'cascade',
    ]];
}

class FkcSetNull extends ORM
{
    public string $tableName = 'fkc_setnull';
    public ?int $id = null;
    public ?int $parent_id = null;
    public array $foreignKeys = ['parent_id' => [
        'model' => 'FkcParent', 'related_name' => 'fkc_setnulls', 'constraint' => true, 'on_delete' => 'set null',
    ]];
}

class FkcRestrict extends ORM
{
    public string $tableName = 'fkc_restrict';
    public ?int $id = null;
    public ?int $parent_id = null;
    public array $foreignKeys = ['parent_id' => [
        'model' => 'FkcParent', 'related_name' => 'fkc_restricts', 'constraint' => true, 'on_delete' => 'restrict',
    ]];
}

class FkcNoAction extends ORM
{
    public string $tableName = 'fkc_noaction';
    public ?int $id = null;
    public ?int $parent_id = null;
    public array $foreignKeys = ['parent_id' => ['model' => 'FkcParent', 'related_name' => 'fkc_noactions', 'constraint' => true]];
}

class FkcGhost extends ORM
{
    public string $tableName = 'fkc_ghost';
    public ?int $id = null;
}

class FkcGhostChild extends ORM
{
    public string $tableName = 'fkc_ghost_child';
    public ?int $id = null;
    public ?int $ghost_id = null;
    public array $foreignKeys = ['ghost_id' => ['model' => 'FkcGhost', 'related_name' => 'fkc_ghost_children', 'constraint' => true]];
}

/** A declaration built at construction, for the definition-time checks. */
class FkcDeclared extends ORM
{
    public string $tableName = 'fkc_declared';
    public ?int $id = null;
    public ?int $parent_id = null;

    /** @param array<string, mixed> $fk @param array<string, array<string, mixed>> $fields */
    public function __construct(array $fk, array $fields = [])
    {
        $this->foreignKeys = ['parent_id' => $fk];
        $this->fields = $fields;
        parent::__construct();
    }
}

/** A non-nullable foreign key property: the PHP side can never hold the NULL a SET NULL writes. */
class FkcDeclaredTyped extends ORM
{
    public string $tableName = 'fkc_declared_typed';
    public ?int $id = null;
    public int $parent_id = 0;

    /** @param array<string, mixed> $fk */
    public function __construct(array $fk)
    {
        $this->foreignKeys = ['parent_id' => $fk];
        parent::__construct();
    }
}

class ForeignKeyContractTest extends TestCase
{
    private const CHILDREN = ['fkc_plain', 'fkc_noindex', 'fkc_cascade', 'fkc_setnull', 'fkc_restrict',
        'fkc_noaction', 'fkc_ghost_child', 'fkc_book', 'fkc_mig'];

    private const PARENTS = ['fkc_parent', 'fkc_ghost', 'fkc_author'];

    private ?Database $db = null;

    private ?string $engine = null;

    private ?string $tempDir = null;

    private static string $bin;

    public static function setUpBeforeClass(): void
    {
        self::$bin = (string) realpath(__DIR__ . '/../bin/tina4php');
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            $this->dropAll();
            try {
                $this->db->close();
            } catch (\Throwable) {
                // best effort
            }
            $this->db = null;
        }
        if ($this->tempDir !== null && is_dir($this->tempDir)) {
            self::rmdirRecursive($this->tempDir);
            $this->tempDir = null;
        }
    }

    /** @return array<string, array{0: string}> */
    public static function engines(): array
    {
        return [
            'SQLite' => ['sqlite'], 'PostgreSQL' => ['postgres'], 'MySQL' => ['mysql'],
            'SQL Server' => ['mssql'], 'Firebird' => ['firebird'],
        ];
    }

    /** Engines that take the constraint: every engine but Firebird. @return array<string, array{0: string}> */
    public static function constraintEngines(): array
    {
        $engines = self::engines();
        unset($engines['Firebird']);
        return $engines;
    }

    // ── Real-engine helpers ────────────────────────────────────────────────

    private function open(string $engine): Database
    {
        $url = match ($engine) {
            'sqlite' => 'sqlite:///' . sys_get_temp_dir() . '/php_fkc_' . getmypid() . '.db',
            'postgres' => (static function (): string {
                $pg = PgTestEnv::resolve();
                return $pg->reachable() ? "postgres://{$pg->user}:{$pg->pass}@{$pg->host}:{$pg->port}/tina4_php" : '';
            })(),
            'mysql' => getenv('TINA4_TEST_MYSQL_URL') ?: '',
            'mssql' => getenv('TINA4_TEST_MSSQL_URL') ? MssqlTestEnv::urlWithCredentials() : '',
            'firebird' => getenv('TINA4_TEST_FIREBIRD_URL') ?: '',
        };
        if ($url === '') {
            $this->markTestSkipped("[needs:{$engine}] {$engine} not reachable here - set its TINA4_TEST_*_URL");
        }
        $this->db = Database::create($url);
        $this->engine = $engine;
        ORM::bindDatabase($this->db);
        $this->dropAll();
        return $this->db;
    }

    private function dropAll(): void
    {
        foreach (array_merge(self::CHILDREN, self::PARENTS) as $table) {
            try {
                if ($this->db->tableExists($table)) {
                    $this->db->execute("DROP TABLE {$table}");
                    $this->db->commit();
                }
            } catch (\Throwable) {
                $this->rollback();
            }
            // Firebird: save() draws ids from GEN_<TABLE>_ID, which outlives the table.
            if ($this->engine === 'firebird') {
                try {
                    $this->db->execute('DROP SEQUENCE GEN_' . strtoupper($table) . '_ID');
                    $this->db->commit();
                } catch (\Throwable) {
                    $this->rollback();
                }
            }
        }
    }

    private function rollback(): void
    {
        try {
            $this->db->rollback();
        } catch (\Throwable) {
            // nothing open
        }
    }

    /** @param array<int, mixed> $params @return array<int, array<string, mixed>> */
    private function rows(string $sql, array $params = []): array
    {
        return $this->db->query($sql, $params);
    }

    /** @param array<string, mixed> $row */
    private static function first(array $row): mixed
    {
        return $row === [] ? null : reset($row);
    }

    /** Index names on table(column), read from the engine's catalogue. @return array<int, string> */
    private function indexesOn(string $table, string $column): array
    {
        $rows = match ($this->engine) {
            'sqlite' => $this->rows(
                'SELECT il.name AS n FROM pragma_index_list(?) il JOIN pragma_index_info(il.name) ii WHERE ii.name = ?',
                [$table, $column]
            ),
            'postgres' => $this->rows(
                'SELECT i.relname AS n FROM pg_index x JOIN pg_class i ON i.oid = x.indexrelid '
                . 'JOIN pg_class t ON t.oid = x.indrelid JOIN pg_attribute a ON a.attrelid = t.oid '
                . 'AND a.attnum = ANY(x.indkey) WHERE t.relname = ? AND a.attname = ? '
                . 'AND t.relnamespace = (SELECT oid FROM pg_namespace WHERE nspname = current_schema())',
                [$table, $column]
            ),
            'mysql' => $this->rows(
                'SELECT index_name AS n FROM information_schema.statistics WHERE '
                . 'table_schema = DATABASE() AND table_name = ? AND column_name = ?',
                [$table, $column]
            ),
            'mssql' => $this->rows(
                'SELECT i.name AS n FROM sys.indexes i JOIN sys.index_columns ic ON '
                . 'ic.object_id = i.object_id AND ic.index_id = i.index_id JOIN sys.columns c ON '
                . 'c.object_id = ic.object_id AND c.column_id = ic.column_id '
                . 'WHERE i.object_id = OBJECT_ID(?) AND c.name = ?',
                [$table, $column]
            ),
            'firebird' => $this->rows(
                'SELECT TRIM(s.RDB$INDEX_NAME) AS n FROM RDB$INDEX_SEGMENTS s JOIN RDB$INDICES i '
                . 'ON i.RDB$INDEX_NAME = s.RDB$INDEX_NAME WHERE i.RDB$RELATION_NAME = ? '
                . 'AND TRIM(s.RDB$FIELD_NAME) = ?',
                [strtoupper($table), strtoupper($column)]
            ),
        };
        $names = array_map(static fn (array $r): string => strtolower(trim((string) self::first($r))), $rows);
        sort($names);
        return $names;
    }

    /** ON DELETE rule of every FOREIGN KEY on table, from the engine's catalogue. @return array<int, string> */
    private function fkDeleteRules(string $table): array
    {
        if ($this->engine === 'sqlite') {
            $rows = $this->rows('SELECT on_delete AS r FROM pragma_foreign_key_list(?)', [$table]);
        } elseif ($this->engine === 'firebird') {
            $rows = $this->rows(
                'SELECT TRIM(rc.RDB$DELETE_RULE) AS r FROM RDB$RELATION_CONSTRAINTS c '
                . 'JOIN RDB$REF_CONSTRAINTS rc ON rc.RDB$CONSTRAINT_NAME = c.RDB$CONSTRAINT_NAME '
                . "WHERE c.RDB\$RELATION_NAME = ? AND c.RDB\$CONSTRAINT_TYPE = 'FOREIGN KEY'",
                [strtoupper($table)]
            );
        } else {
            $scope = ['postgres' => 'current_schema()', 'mysql' => 'DATABASE()', 'mssql' => 'SCHEMA_NAME()'][$this->engine];
            $rows = $this->rows(
                'SELECT rc.delete_rule AS r FROM information_schema.referential_constraints rc '
                . 'JOIN information_schema.table_constraints tc ON tc.constraint_name = rc.constraint_name '
                . 'AND tc.constraint_schema = rc.constraint_schema WHERE tc.table_name = ? '
                . "AND tc.constraint_type = 'FOREIGN KEY' AND tc.table_schema = {$scope}",
                [$table]
            );
        }
        return array_map(static fn (array $r): string => strtoupper(trim((string) self::first($r))), $rows);
    }

    /** True when the engine accepted the row, false when it refused it. */
    private function save(ORM $model): bool
    {
        try {
            $ok = $model->save() !== false;
        } catch (\Throwable) {
            $ok = false;
        }
        if (!$ok) {
            $this->rollback();
        }
        return $ok;
    }

    /** True when the engine ran the statement, false when it refused it. @param array<int, mixed> $params */
    private function runSql(string $sql, array $params = []): bool
    {
        try {
            $this->db->execute($sql, $params);
            $this->db->commit();
            return true;
        } catch (\Throwable) {
            $this->rollback();
            return false;
        }
    }

    /** @param array<int, mixed> $params */
    private function rowCount(string $table, string $where = '1=1', array $params = []): int
    {
        return (int) self::first($this->rows("SELECT COUNT(*) AS c FROM {$table} WHERE {$where}", $params)[0] ?? []);
    }

    private function parent(string $name = 'p'): FkcParent
    {
        $parent = new FkcParent(['name' => $name]);
        $this->assertNotFalse($parent->save(), 'the parent row saves');
        $this->assertNotNull($parent->id);
        return $parent;
    }

    /** @param class-string<ORM> $model */
    private function withChildren(string $model, int $n = 2): FkcParent
    {
        $this->assertTrue((new FkcParent())->createTable());
        $this->assertTrue((new $model())->createTable(), "{$model} table is created");
        $parent = $this->parent();
        for ($i = 0; $i < $n; $i++) {
            $this->assertTrue($this->save(new $model(['parent_id' => $parent->id])), 'a child of a real parent saves');
        }
        return $parent;
    }

    private static function rmdirRecursive(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? self::rmdirRecursive($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private function tempDir(): string
    {
        $this->tempDir = sys_get_temp_dir() . '/tina4-fkc-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0755, true);
        return $this->tempDir;
    }

    /** A migration-file stamp unique to this test, so each run applies fresh (the tracking table persists). */
    private static function stamp(): string
    {
        return date('YmdHis') . substr((string) hrtime(true), -6);
    }

    // ── fk-index-by-default ───────────────────────────────────────────────

    #[DataProvider('engines')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testFkColumnIsIndexedByDefault(string $engine): void
    {
        $this->open($engine);
        $this->assertTrue((new FkcParent())->createTable());
        $this->assertTrue((new FkcPlain())->createTable());
        $this->assertSame(['idx_fkc_plain_parent_id'], $this->indexesOn('fkc_plain', 'parent_id'));
    }

    /** The name every framework writes: the long form's hash is the Python master's own output. */
    public function testIndexNameMatchesThePythonMaster(): void
    {
        $this->assertSame('idx_fkc_plain_parent_id', ForeignKeyIndex::name('fkc_plain', 'parent_id'));
        $this->assertSame('idx_public_posts_user_id', ForeignKeyIndex::name('public.posts', 'user_id'));
        $long = ForeignKeyIndex::name('customer_subscription_billing_history_entries', 'billing_account_reference_id');
        $this->assertSame('idx_customer_subscription_billing_history_entries_bill_0ec3003f', $long);
        $this->assertSame(63, strlen($long));
    }

    #[DataProvider('engines')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testIndexFalseCreatesNoIndex(string $engine): void
    {
        $this->open($engine);
        $this->assertTrue((new FkcParent())->createTable());
        $this->assertTrue((new FkcNoIndex())->createTable());
        $this->assertTrue($this->db->tableExists('fkc_noindex'));
        $this->assertSame([], $this->indexesOn('fkc_noindex', 'parent_id'));
    }

    #[DataProvider('engines')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testCreateIndexIfNotExistsIsIdempotentInMigrations(string $engine): void
    {
        $this->open($engine);
        $folder = $this->tempDir() . '/migrations';
        mkdir($folder);
        $stamp = self::stamp();
        $indexSql = "CREATE INDEX IF NOT EXISTS idx_fkc_mig_parent_id ON fkc_mig (parent_id);\n";
        file_put_contents(
            "{$folder}/{$stamp}1_fkc_mig_table.sql",
            "CREATE TABLE fkc_mig (id INTEGER PRIMARY KEY AUTOINCREMENT, parent_id INTEGER);\n" . $indexSql
        );
        file_put_contents("{$folder}/{$stamp}2_fkc_mig_again.sql", $indexSql);
        $result = (new Migration($this->db, $folder))->migrate();
        $this->assertSame([], $result['errors'], 'both migrations apply on ' . $engine);
        $this->assertCount(2, $result['applied']);
        $this->assertSame(['idx_fkc_mig_parent_id'], $this->indexesOn('fkc_mig', 'parent_id'));
    }

    // ── fk-constraint-opt-in ──────────────────────────────────────────────

    #[DataProvider('engines')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testDefaultFieldEmitsNoConstraint(string $engine): void
    {
        $this->open($engine);
        $this->assertTrue((new FkcParent())->createTable());
        $this->assertTrue((new FkcPlain())->createTable());
        $this->assertSame([], $this->fkDeleteRules('fkc_plain'));
        // The engine accepts an orphan: nothing references fkc_parent.
        $this->assertTrue($this->save(new FkcPlain(['parent_id' => 999999])));
        $this->assertSame(1, $this->rowCount('fkc_plain', 'parent_id = ?', [999999]));
    }

    #[DataProvider('constraintEngines')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testOptedInConstraintRefusesOrphanInsert(string $engine): void
    {
        $this->open($engine);
        $this->assertTrue((new FkcParent())->createTable());
        $this->assertTrue((new FkcCascade())->createTable());
        $this->assertSame(['CASCADE'], $this->fkDeleteRules('fkc_cascade'));
        $this->assertFalse($this->save(new FkcCascade(['parent_id' => 999999])), 'the engine refuses an orphan');
        $this->assertSame(0, $this->rowCount('fkc_cascade'));
        $parent = $this->parent();
        $this->assertTrue($this->save(new FkcCascade(['parent_id' => $parent->id])));
        $this->assertSame(1, $this->rowCount('fkc_cascade', 'parent_id = ?', [$parent->id]));
    }

    #[DataProvider('constraintEngines')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testOnDeleteCascadeDeletesChildren(string $engine): void
    {
        $this->open($engine);
        $parent = $this->withChildren(FkcCascade::class);
        $this->assertTrue($this->runSql('DELETE FROM fkc_parent WHERE id = ?', [$parent->id]));
        $this->assertSame(0, $this->rowCount('fkc_cascade', 'parent_id = ?', [$parent->id]));
        $this->assertSame(0, $this->rowCount('fkc_cascade'));
    }

    #[DataProvider('constraintEngines')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testOnDeleteSetNullClearsTheReference(string $engine): void
    {
        $this->open($engine);
        $parent = $this->withChildren(FkcSetNull::class);
        $this->assertSame(['SET NULL'], $this->fkDeleteRules('fkc_setnull'));
        $this->assertTrue($this->runSql('DELETE FROM fkc_parent WHERE id = ?', [$parent->id]));
        $this->assertSame(2, $this->rowCount('fkc_setnull'));
        $this->assertSame(2, $this->rowCount('fkc_setnull', 'parent_id IS NULL'));
    }

    #[DataProvider('constraintEngines')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testOnDeleteRestrictRefusesParentDelete(string $engine): void
    {
        $this->open($engine);
        $parent = $this->withChildren(FkcRestrict::class);
        // MSSQL has no RESTRICT; the adapter writes NO ACTION, which it checks at once.
        $this->assertSame([$engine === 'mssql' ? 'NO ACTION' : 'RESTRICT'], $this->fkDeleteRules('fkc_restrict'));
        $this->assertFalse($this->runSql('DELETE FROM fkc_parent WHERE id = ?', [$parent->id]));
        $this->assertSame(1, $this->rowCount('fkc_parent', 'id = ?', [$parent->id]));
        $this->assertSame(2, $this->rowCount('fkc_restrict', 'parent_id = ?', [$parent->id]));
    }

    #[DataProvider('constraintEngines')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testOnDeleteDefaultNoActionRefusesParentDelete(string $engine): void
    {
        $this->open($engine);
        $parent = $this->withChildren(FkcNoAction::class);
        $this->assertSame(['NO ACTION'], $this->fkDeleteRules('fkc_noaction'));
        $this->assertFalse($this->runSql('DELETE FROM fkc_parent WHERE id = ?', [$parent->id]));
        $this->assertSame(1, $this->rowCount('fkc_parent', 'id = ?', [$parent->id]));
        $this->assertSame(2, $this->rowCount('fkc_noaction', 'parent_id = ?', [$parent->id]));
    }

    public function testMysqlConstraintLeavesExactlyOneIndex(): void
    {
        $this->open('mysql');
        $this->assertTrue((new FkcParent())->createTable());
        $this->assertTrue((new FkcCascade())->createTable());
        $this->assertSame(['CASCADE'], $this->fkDeleteRules('fkc_cascade'));
        // InnoDB made its own index for the constraint; it drops it once ours exists.
        $this->assertSame(['idx_fkc_cascade_parent_id'], $this->indexesOn('fkc_cascade', 'parent_id'));
    }

    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testFirebirdConstraintRaisesAtCreateTable(): void
    {
        $this->open('firebird');
        $this->assertTrue((new FkcParent())->createTable());
        try {
            (new FkcCascade())->createTable();
            $this->fail('createTable() must refuse constraint => true on Firebird');
        } catch (ForeignKeyNotSupportedError $e) {
            $this->assertInstanceOf(\RuntimeException::class, $e);
            $this->assertStringContainsString('Firebird', $e->getMessage());
        }
        $this->assertFalse($this->db->tableExists('fkc_cascade'));
        // The index still applies on Firebird without the constraint.
        $this->assertTrue((new FkcPlain())->createTable());
        $this->assertSame(['idx_fkc_plain_parent_id'], $this->indexesOn('fkc_plain', 'parent_id'));
    }

    #[DataProvider('constraintEngines')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testMissingReferencedTableFailsClearly(string $engine): void
    {
        $this->open($engine);
        $this->assertFalse($this->db->tableExists('fkc_ghost'));
        $this->assertFalse((new FkcGhostChild())->createTable());
        $this->assertFalse($this->db->tableExists('fkc_ghost_child'));
        // Parents first, and it works.
        $this->assertTrue((new FkcGhost())->createTable());
        $this->assertTrue((new FkcGhostChild())->createTable());
        $this->assertSame(['NO ACTION'], $this->fkDeleteRules('fkc_ghost_child'));
    }

    // ── fk-on-delete-validation (the declaration is read at construction) ──

    public function testUnknownOnDeleteRaisesAtDefinition(): void
    {
        try {
            new FkcDeclared(['model' => 'FkcParent', 'constraint' => true, 'on_delete' => 'explode']);
            $this->fail('an unknown on_delete must raise');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('cascade, set null, restrict, no action', $e->getMessage());
        }
        $spellings = ['CASCADE' => 'CASCADE', 'set_null' => 'SET NULL', 'Set Null' => 'SET NULL',
            'restrict' => 'RESTRICT', 'no_action' => 'NO ACTION'];
        foreach ($spellings as $spelling => $sql) {
            $model = new FkcDeclared(['model' => 'FkcParent', 'constraint' => true, 'on_delete' => $spelling]);
            $this->assertSame($sql, $model->getFieldDefinitions()['parent_id']['foreign_key']['on_delete'], $spelling);
        }
    }

    public function testOnDeleteWithoutConstraintRaises(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('read-side-only');
        new FkcDeclared(['model' => 'FkcParent', 'on_delete' => 'cascade']);
    }

    public function testSetNullOnRequiredColumnRaises(): void
    {
        $setNull = ['model' => 'FkcParent', 'constraint' => true, 'on_delete' => 'set null'];
        try {
            new FkcDeclared($setNull, ['parent_id' => ['required' => true]]);
            $this->fail("set null on a 'required' column must raise");
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('set null', $e->getMessage());
        }
        try {
            new FkcDeclaredTyped($setNull);
            $this->fail('set null on a non-nullable (int) property must raise');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('set null', $e->getMessage());
        }
        $cascade = new FkcDeclared(['model' => 'FkcParent', 'constraint' => true, 'on_delete' => 'cascade'],
            ['parent_id' => ['required' => true]]);
        $this->assertSame('CASCADE', $cascade->getFieldDefinitions()['parent_id']['foreign_key']['on_delete']);
        $this->assertNotNull(new FkcDeclared($setNull));
        // The same declaration on a required column still raises after a nullable one passed.
        try {
            new FkcDeclared($setNull, ['parent_id' => ['required' => true]]);
            $this->fail("set null on a 'required' column must raise every time, not only the first");
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('set null', $e->getMessage());
        }
    }

    // ── fk-generated-migration ───────────────────────────────────────────

    /** Run `php bin/tina4php <args>` in $dir; return [exit code, output]. @return array{0: int, 1: string} */
    private function cli(string $dir, string $args): array
    {
        $cwd = getcwd();
        chdir($dir);
        try {
            $out = [];
            $code = 0;
            exec('php ' . escapeshellarg(self::$bin) . ' ' . $args . ' 2>&1', $out, $code);
        } finally {
            chdir($cwd);
        }
        return [$code, implode("\n", $out)];
    }

    /** Give the generated files a stamp unique to this test, keeping their order. */
    private static function restamp(string $folder): void
    {
        $suffix = substr((string) hrtime(true), -6);
        foreach (glob($folder . '/*.sql') ?: [] as $file) {
            $name = basename($file);
            rename($file, $folder . '/' . preg_replace('/^(\d+)_/', '${1}' . $suffix . '_', $name));
        }
    }

    #[DataProvider('engines')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testGeneratedFkMigrationIndexesWithoutConstraint(string $engine): void
    {
        $this->open($engine);
        $dir = $this->tempDir();
        // The child first: the generator warns that nothing creates fkc_author yet.
        [$code, $out] = $this->cli($dir, 'generate model FkcBook --fields "title:string,author_id:fk:FkcAuthor"');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('no migration creates it yet', $out);
        [$code, $out] = $this->cli($dir, 'generate model FkcAuthor --fields "name:string"');
        $this->assertSame(0, $code, $out);
        $model = (string) file_get_contents("{$dir}/src/orm/FkcBook.php");
        $this->assertStringContainsString("'author_id' => 'FkcAuthor'", $model);
        $this->assertStringContainsString('public ?int $author_id = null;', $model);
        self::restamp("{$dir}/migrations");
        $result = (new Migration($this->db, "{$dir}/migrations"))->migrate();
        $this->assertSame([], $result['errors']);
        $this->assertCount(2, $result['applied']);
        $this->assertSame(['idx_fkc_book_author_id'], $this->indexesOn('fkc_book', 'author_id'));
        $this->assertSame([], $this->fkDeleteRules('fkc_book'));
    }

    #[DataProvider('constraintEngines')]
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testGeneratedFkMigrationWithActionAddsConstraint(string $engine): void
    {
        $this->open($engine);
        $dir = $this->tempDir();
        [$code, $out] = $this->cli($dir, 'generate model FkcAuthor --fields "name:string"');
        $this->assertSame(0, $code, $out);
        [$code, $out] = $this->cli($dir, 'generate model FkcBook --fields "title:string,author_id:fk:FkcAuthor:cascade"');
        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('no migration creates it yet', $out);
        $model = (string) file_get_contents("{$dir}/src/orm/FkcBook.php");
        $this->assertStringContainsString(
            "'author_id' => ['model' => 'FkcAuthor', 'constraint' => true, 'on_delete' => 'cascade']",
            $model
        );
        self::restamp("{$dir}/migrations");
        $result = (new Migration($this->db, "{$dir}/migrations"))->migrate();
        $this->assertSame([], $result['errors']);
        $this->assertCount(2, $result['applied']);
        $this->assertSame(['CASCADE'], $this->fkDeleteRules('fkc_book'));
        $this->assertSame(['idx_fkc_book_author_id'], $this->indexesOn('fkc_book', 'author_id'));
        $this->assertFalse($this->runSql('INSERT INTO fkc_book (title, author_id) VALUES (?, ?)', ['orphan', 999999]));
    }

    public function testGeneratedFkWithUnknownActionWritesNothing(): void
    {
        $dir = $this->tempDir();
        [$code, $out] = $this->cli($dir, 'generate model FkcBad --fields "author_id:fk:FkcAuthor:explode"');
        $this->assertNotSame(0, $code, 'the generator refuses');
        $this->assertStringContainsString("unknown foreign key action 'explode'", $out);
        $this->assertFileDoesNotExist("{$dir}/src/orm/FkcBad.php");
        $this->assertSame([], glob("{$dir}/migrations/*") ?: []);
    }
}
