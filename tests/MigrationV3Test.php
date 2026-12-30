<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


/**
 * Tina4 — The Intelligent Native Application 4ramework
 * Copyright (c) 2026 Code Infinity
 * License: MPL-2.0 https://mozilla.org/MPL/2.0/
 */

use PHPUnit\Framework\TestCase;
use Tina4\Database\SQLite3Adapter;
use Tina4\Migration;

class MigrationV3Test extends TestCase
{
    private SQLite3Adapter $db;
    private string $migrationsDir;

    protected function setUp(): void
    {
        $this->db = new SQLite3Adapter(':memory:');
        $this->migrationsDir = sys_get_temp_dir() . '/tina4_migrations_test_' . uniqid();
        mkdir($this->migrationsDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->db->close();
        $this->removeDir($this->migrationsDir);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }

    // --- Setup ---

    public function testMigrationsTableCreated(): void
    {
        // #277: the tracking table is ensured by status()/migrate(), not the ctor.
        (new Migration($this->db, $this->migrationsDir))->status();
        $this->assertTrue($this->db->tableExists('tina4_migration'));
    }

    // --- Migrate ---

    public function testMigrateNoPendingFiles(): void
    {
        $migration = new Migration($this->db, $this->migrationsDir);
        $result = $migration->migrate();

        $this->assertSame([], $result['applied']);
        $this->assertSame([], $result['errors']);
    }

    public function testMigrateSingleFile(): void
    {
        file_put_contents(
            $this->migrationsDir . '/20240101000000_create_users.sql',
            'CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, email TEXT)'
        );

        $migration = new Migration($this->db, $this->migrationsDir);
        $result = $migration->migrate();

        $this->assertCount(1, $result['applied']);
        $this->assertSame('20240101000000_create_users.sql', $result['applied'][0]);
        $this->assertTrue($this->db->tableExists('users'));
    }

    public function testMigrateMultipleFiles(): void
    {
        file_put_contents(
            $this->migrationsDir . '/20240101000000_create_users.sql',
            'CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL)'
        );
        file_put_contents(
            $this->migrationsDir . '/20240102000000_create_posts.sql',
            'CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT NOT NULL, user_id INTEGER)'
        );

        $migration = new Migration($this->db, $this->migrationsDir);
        $result = $migration->migrate();

        $this->assertCount(2, $result['applied']);
        $this->assertTrue($this->db->tableExists('users'));
        $this->assertTrue($this->db->tableExists('posts'));
    }

    public function testMigrateMultiStatementFile(): void
    {
        file_put_contents(
            $this->migrationsDir . '/20240101000000_setup.sql',
            "CREATE TABLE a (id INTEGER PRIMARY KEY);\nCREATE TABLE b (id INTEGER PRIMARY KEY)"
        );

        $migration = new Migration($this->db, $this->migrationsDir);
        $result = $migration->migrate();

        $this->assertCount(1, $result['applied']);
        $this->assertTrue($this->db->tableExists('a'));
        $this->assertTrue($this->db->tableExists('b'));
    }

    /**
     * Live PostgreSQL: the migration runner must build its own bookkeeping
     * table (tina4_migration) with engine-correct DDL -- SERIAL, not SQLite's
     * AUTOINCREMENT -- then run a real CREATE TABLE + INSERT migration. This is
     * the regression guard for the bug where createV3Table() emitted
     * SQLite-only DDL for every non-Firebird engine, so `new Migration($pg,...)`
     * fataled with "syntax error at or near AUTOINCREMENT" and migrations were
     * entirely unusable on Postgres. Gated on TINA4_TEST_PG_URL so CI
     * without a live Postgres just no-ops (mirrors DatabaseDriversTest).
     */
    public function testMigrationRunnerWorksOnLivePostgres(): void
    {
        if (!extension_loaded('pdo_pgsql') && !function_exists('pg_connect')) {
            $this->markTestSkipped('[needs:postgres] no PostgreSQL driver (pdo_pgsql / ext-pgsql) installed');
        }
        $url = getenv('TINA4_TEST_PG_URL');
        if (!$url) {
            $this->markTestSkipped('[needs:postgres] Set TINA4_TEST_PG_URL to run the live PostgreSQL migration test (e.g. postgres://tina4:tina4@localhost:55432/tina4_php)');
        }

        // Construct via the Database facade -- exactly how apps wire migrations
        // (Database::create / fromEnv), and what the bug report reproduces with.
        $pg = \Tina4\Database\Database::create($url);
        // Clean slate so createV3Table() actually runs and the migration applies.
        foreach (['mig_widget', 'tina4_migration'] as $t) {
            try { $pg->execute("DROP TABLE IF EXISTS {$t}"); } catch (\Throwable) {}
        }

        file_put_contents(
            $this->migrationsDir . '/20240101000000_create_widgets.sql',
            "CREATE TABLE mig_widget (id SERIAL PRIMARY KEY, name VARCHAR(50));\n" .
            "INSERT INTO mig_widget (name) VALUES ('alpha')"
        );

        // status() builds the bookkeeping table (#277 moved it off the
        // constructor) -- the exact DDL that used to throw the AUTOINCREMENT
        // syntax error on Postgres.
        $migration = new Migration($pg, $this->migrationsDir);
        $migration->status();
        $this->assertTrue($pg->tableExists('tina4_migration'), 'bookkeeping table created on PG');

        $result = $migration->migrate();
        $this->assertCount(1, $result['applied']);
        $this->assertSame([], $result['errors']);
        $this->assertTrue($pg->tableExists('mig_widget'), 'user migration ran on PG');

        $rows = $pg->query("SELECT name FROM mig_widget");
        $this->assertSame('alpha', $rows[0]['name'] ?? null);

        // The bookkeeping row got a SERIAL-assigned id -- proves the PK type
        // works, not merely that the DDL parsed.
        $bk = $pg->query("SELECT id, migration_name FROM tina4_migration ORDER BY id");
        $this->assertGreaterThanOrEqual(1, (int)($bk[0]['id'] ?? 0));
        $this->assertSame('20240101000000_create_widgets.sql', $bk[0]['migration_name'] ?? null);

        foreach (['mig_widget', 'tina4_migration'] as $t) {
            try { $pg->execute("DROP TABLE IF EXISTS {$t}"); } catch (\Throwable) {}
        }
        $pg->close();
    }

    /**
     * Live Firebird: a table upgraded in-place from the v2 bookkeeping schema
     * (`migration_id`-keyed, no `migration` column) must NOT re-run migrations
     * that were already recorded. Firebird's adapter returns UPPERCASE result
     * keys, so before the fix upgradeV2ToV3()'s backfill read $row['migration_id']
     * (lower case) as null and getPendingMigrations()'s
     * array_column(..., 'migration') missed the MIGRATION key — every recorded
     * migration was re-listed as pending and re-run. Gated on
     * TINA4_TEST_FIREBIRD_URL so CI without a live Firebird just no-ops.
     */
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testV2ToV3UpgradeRecognisesLegacyMigrationsOnLiveFirebird(): void
    {
        if (!function_exists('ibase_connect') && !function_exists('fbird_connect')) {
            $this->markTestSkipped('[needs:firebird] ext-interbase not installed');
        }
        $url = getenv('TINA4_TEST_FIREBIRD_URL');
        if (!$url) {
            $this->markTestSkipped('[needs:firebird] Set TINA4_TEST_FIREBIRD_URL to run the live Firebird v2->v3 migration test (e.g. firebird://SYSDBA:masterkey@localhost/path/to/test.fdb)');
        }

        // This is the NATIVE ext-interbase regression test (issue #133: the
        // native adapter returns UPPERCASE result keys). Pin the driver to
        // interbase so auto-mode does NOT fall back to pdo_firebird — the
        // migration-runner v2->v3 upgrade through the pdo path is a separate,
        // tracked concern. ext-interbase can be present-but-broken (macOS + FB5
        // clumplet); skip loudly when native cannot connect rather than error.
        $ibaseUrl = $url . (str_contains($url, '?') ? '&' : '?') . 'driver=interbase';
        try {
            $fb = \Tina4\Database\Database::create($ibaseUrl);
        } catch (\Throwable $e) {
            $this->markTestSkipped('[needs:firebird] native ext-interbase connect failed (' . $e->getMessage() . ') — live v2->v3 upgrade test UNVERIFIED here.');
        }
        foreach (['tina4_migration', 'mig_legacy_v2', 'mig_new_widget'] as $t) {
            try { $fb->execute("DROP TABLE {$t}"); } catch (\Throwable) {}
        }

        // Seed a *legacy v2* bookkeeping table exactly as tina4-php v2 (and the
        // syncer) created it: migration_id-keyed, no `migration` column.
        $fb->execute(
            "CREATE TABLE tina4_migration (" .
            "migration_id VARCHAR(14) NOT NULL PRIMARY KEY, " .
            "description VARCHAR(1000), content BLOB SUB_TYPE 0, passed INTEGER)"
        );
        $fb->execute("INSERT INTO tina4_migration (migration_id, passed) VALUES ('20240101000000', 1)");

        // One migration matching the recorded prefix (its CREATE TABLE must NOT
        // run — already applied), one brand-new migration (must run).
        file_put_contents($this->migrationsDir . '/20240101000000_create_legacy.sql', "CREATE TABLE mig_legacy_v2 (id INTEGER)");
        file_put_contents($this->migrationsDir . '/20240102000000_create_new.sql', "CREATE TABLE mig_new_widget (id INTEGER)");

        // #277: status() upgrades the v2 table to v3 in place (not the constructor).
        $migration = new Migration($fb, $this->migrationsDir);
        $migration->status();

        $pending = array_map('basename', $migration->getPendingMigrations());
        $this->assertNotContains('20240101000000_create_legacy.sql', $pending, 'legacy migration recorded by migration_id was re-listed as pending');
        $this->assertContains('20240102000000_create_new.sql', $pending, 'a genuinely new migration must be pending');

        // getAppliedMigrations() exposes lower-case keys regardless of engine.
        $applied = $migration->getAppliedMigrations();
        $this->assertNotEmpty($applied);
        $this->assertArrayHasKey('migration_name', $applied[0]);

        // A real run applies ONLY the new migration; the legacy one never re-runs.
        $result = $migration->migrate();
        $this->assertContains('20240102000000_create_new.sql', $result['applied']);
        $this->assertNotContains('20240101000000_create_legacy.sql', $result['applied']);
        $this->assertSame([], $result['errors']);
        $this->assertTrue($fb->tableExists('mig_new_widget'), 'new migration did not run');
        $this->assertFalse($fb->tableExists('mig_legacy_v2'), 'legacy migration was wrongly re-run');

        foreach (['tina4_migration', 'mig_legacy_v2', 'mig_new_widget'] as $t) {
            try { $fb->execute("DROP TABLE {$t}"); } catch (\Throwable) {}
        }
        $fb->close();
    }

    /**
     * Migrations must work through the pdo_firebird fallback too (PR #168). The
     * Migration runner picks engine-aware DDL via detectDialect(), which used to
     * recognise only the native FirebirdAdapter — so on the pdo fallback it fell
     * through to the SQLite default and emitted AUTOINCREMENT (fatal on Firebird)
     * for a fresh table, and the wrong ADD COLUMN form for the v2->v3 upgrade.
     * Force the pdo driver and prove BOTH the fresh createV3Table() path and the
     * legacy v2->v3 in-place upgrade run for real. NO mocks — real FB5 server.
     */
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testMigrationsWorkOnPdoFirebirdFallback(): void
    {
        if (!in_array('firebird', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('[needs:firebird] pdo_firebird driver not present — pdo migration path UNVERIFIED.');
        }
        $url = getenv('TINA4_TEST_FIREBIRD_URL');
        if (!$url) {
            $this->markTestSkipped('[needs:firebird] Set TINA4_TEST_FIREBIRD_URL to run the live pdo_firebird migration test.');
        }
        $pdoUrl = $url . (str_contains($url, '?') ? '&' : '?') . 'driver=pdo';
        $fb = \Tina4\Database\Database::create($pdoUrl);
        $this->assertInstanceOf(\Tina4\Database\PdoFirebirdAdapter::class, $fb->getAdapter());

        foreach (['tina4_migration', 'mig_pdo_legacy', 'mig_pdo_new'] as $t) {
            try { $fb->execute("DROP TABLE {$t}"); } catch (\Throwable) {}
        }

        // --- Fresh path: createV3Table() must emit Firebird DDL, not AUTOINCREMENT.
        file_put_contents($this->migrationsDir . '/20240103000000_pdo_fresh.sql', 'CREATE TABLE mig_pdo_new (id INTEGER)');
        $fresh = new Migration($fb, $this->migrationsDir);
        $fresh->status(); // #277: ensure builds the bookkeeping table, not the ctor
        $this->assertTrue($fb->tableExists('tina4_migration'), 'bookkeeping table created on pdo_firebird');
        $cols = array_map('strtoupper', array_column($fb->getColumns('tina4_migration'), 'name'));
        $this->assertContains('MIGRATION_NAME', $cols, 'v3 bookkeeping schema created on pdo_firebird');
        $res = $fresh->migrate();
        $this->assertContains('20240103000000_pdo_fresh.sql', $res['applied']);
        $this->assertSame([], $res['errors']);
        $this->assertTrue($fb->tableExists('mig_pdo_new'));

        // --- Legacy path: rebuild a v2 table + upgrade in place through pdo.
        foreach (['tina4_migration', 'mig_pdo_legacy'] as $t) {
            try { $fb->execute("DROP TABLE {$t}"); } catch (\Throwable) {}
        }
        $fb->execute(
            'CREATE TABLE tina4_migration (migration_id VARCHAR(14) NOT NULL PRIMARY KEY, '
            . 'description VARCHAR(1000), content BLOB SUB_TYPE 0, passed INTEGER)'
        );
        $fb->execute("INSERT INTO tina4_migration (migration_id, passed) VALUES ('20240104000000', 1)");
        file_put_contents($this->migrationsDir . '/20240104000000_pdo_legacy.sql', 'CREATE TABLE mig_pdo_legacy (id INTEGER)');
        $legacy = new Migration($fb, $this->migrationsDir);
        $legacy->status(); // #277: ensure performs the v2->v3 upgrade, not the ctor
        $applied = $legacy->getAppliedMigrations();
        $this->assertNotEmpty($applied, 'v2->v3 upgrade backfilled the legacy row on pdo_firebird');
        $this->assertArrayHasKey('migration_name', $applied[0]);
        $pending = array_map('basename', $legacy->getPendingMigrations());
        $this->assertNotContains('20240104000000_pdo_legacy.sql', $pending, 'legacy migration must NOT be re-listed as pending');

        foreach (['tina4_migration', 'mig_pdo_legacy', 'mig_pdo_new'] as $t) {
            try { $fb->execute("DROP TABLE {$t}"); } catch (\Throwable) {}
        }
        $fb->close();
    }

    public function testMigrateSkipsAlreadyApplied(): void
    {
        file_put_contents(
            $this->migrationsDir . '/20240101000000_create_users.sql',
            'CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)'
        );

        $migration = new Migration($this->db, $this->migrationsDir);
        $result1 = $migration->migrate();
        $this->assertCount(1, $result1['applied']);

        // Run again — should skip
        $migration2 = new Migration($this->db, $this->migrationsDir);
        $result2 = $migration2->migrate();
        $this->assertCount(0, $result2['applied']);
    }

    public function testMigrateSkipsEmptyFiles(): void
    {
        file_put_contents($this->migrationsDir . '/20240101000000_empty.sql', '');

        $migration = new Migration($this->db, $this->migrationsDir);
        $result = $migration->migrate();

        $this->assertCount(0, $result['applied']);
        $this->assertCount(1, $result['skipped']);
    }

    public function testMigrateRecordsError(): void
    {
        file_put_contents(
            $this->migrationsDir . '/20240101000000_bad.sql',
            'THIS IS NOT VALID SQL'
        );

        $migration = new Migration($this->db, $this->migrationsDir);
        $result = $migration->migrate();

        $this->assertCount(0, $result['applied']);
        $this->assertNotEmpty($result['errors']);
    }

    public function testMigrateErrorStopsExecution(): void
    {
        file_put_contents(
            $this->migrationsDir . '/20240101000000_create_users.sql',
            'CREATE TABLE users (id INTEGER PRIMARY KEY)'
        );
        file_put_contents(
            $this->migrationsDir . '/20240102000000_bad.sql',
            'INVALID SQL STATEMENT'
        );
        file_put_contents(
            $this->migrationsDir . '/20240103000000_create_posts.sql',
            'CREATE TABLE posts (id INTEGER PRIMARY KEY)'
        );

        $migration = new Migration($this->db, $this->migrationsDir);
        $result = $migration->migrate();

        $this->assertCount(1, $result['applied']);
        $this->assertNotEmpty($result['errors']);
        $this->assertFalse($this->db->tableExists('posts')); // Third migration should not run
    }

    // --- Rollback ---

    public function testRollback(): void
    {
        file_put_contents(
            $this->migrationsDir . '/20240101000000_create_users.sql',
            'CREATE TABLE users (id INTEGER PRIMARY KEY)'
        );
        // A real .down.sql companion is required now that rollback is
        // fail-safe (MIG-DEC-02, 3.13.99): a missing down artifact RAISES
        // instead of silently dropping the tracking record.
        file_put_contents($this->migrationsDir . '/20240101000000_create_users.down.sql', 'DROP TABLE users');
        file_put_contents(
            $this->migrationsDir . '/20240102000000_create_posts.sql',
            'CREATE TABLE posts (id INTEGER PRIMARY KEY)'
        );
        file_put_contents($this->migrationsDir . '/20240102000000_create_posts.down.sql', 'DROP TABLE posts');

        $migration = new Migration($this->db, $this->migrationsDir);
        $migration->migrate();

        $result = $migration->rollback();

        $this->assertCount(2, $result['rolledBack']);
        $this->assertEmpty($result['errors']);
    }

    public function testRollbackRemovesMigrationRecords(): void
    {
        file_put_contents(
            $this->migrationsDir . '/20240101000000_create_users.sql',
            'CREATE TABLE users (id INTEGER PRIMARY KEY)'
        );
        // Fail-safe rollback (MIG-DEC-02) needs a real down artifact to
        // succeed -- a missing one now RAISES rather than dropping tracking.
        file_put_contents($this->migrationsDir . '/20240101000000_create_users.down.sql', 'DROP TABLE users');

        $migration = new Migration($this->db, $this->migrationsDir);
        $migration->migrate();

        $this->assertCount(1, $migration->getAppliedMigrations());

        $migration->rollback();

        $this->assertCount(0, $migration->getAppliedMigrations());
    }

    public function testRollbackEmptyDatabase(): void
    {
        $migration = new Migration($this->db, $this->migrationsDir);
        $result = $migration->rollback();

        $this->assertSame([], $result['rolledBack']);
        $this->assertSame([], $result['errors']);
    }

    // --- Batch Numbers ---

    public function testBatchNumbers(): void
    {
        file_put_contents(
            $this->migrationsDir . '/20240101000000_a.sql',
            'CREATE TABLE a (id INTEGER PRIMARY KEY)'
        );

        $migration = new Migration($this->db, $this->migrationsDir);
        $migration->migrate();

        // Add another migration file
        file_put_contents(
            $this->migrationsDir . '/20240102000000_b.sql',
            'CREATE TABLE b (id INTEGER PRIMARY KEY)'
        );

        $migration2 = new Migration($this->db, $this->migrationsDir);
        $migration2->migrate();

        $applied = $migration2->getAppliedMigrations();
        $this->assertCount(2, $applied);
        $this->assertSame(1, $applied[0]['batch']);
        $this->assertSame(2, $applied[1]['batch']);
    }

    public function testRollbackOnlyLastBatch(): void
    {
        file_put_contents(
            $this->migrationsDir . '/20240101000000_a.sql',
            'CREATE TABLE a (id INTEGER PRIMARY KEY)'
        );

        $migration = new Migration($this->db, $this->migrationsDir);
        $migration->migrate();

        file_put_contents(
            $this->migrationsDir . '/20240102000000_b.sql',
            'CREATE TABLE b (id INTEGER PRIMARY KEY)'
        );
        // Fail-safe rollback (MIG-DEC-02) needs a real down artifact.
        file_put_contents($this->migrationsDir . '/20240102000000_b.down.sql', 'DROP TABLE b');

        $migration2 = new Migration($this->db, $this->migrationsDir);
        $migration2->migrate();

        // Rollback should only undo the second batch
        $result = $migration2->rollback();
        $this->assertCount(1, $result['rolledBack']);
        $this->assertSame('20240102000000_b.sql', $result['rolledBack'][0]);

        // First migration should still be applied
        $applied = $migration2->getAppliedMigrations();
        $this->assertCount(1, $applied);
        $this->assertSame('20240101000000_a.sql', $applied[0]['migration_name']);
    }

    // --- Listing ---

    public function testGetPendingMigrations(): void
    {
        file_put_contents(
            $this->migrationsDir . '/20240101000000_a.sql',
            'CREATE TABLE a (id INTEGER PRIMARY KEY)'
        );
        file_put_contents(
            $this->migrationsDir . '/20240102000000_b.sql',
            'CREATE TABLE b (id INTEGER PRIMARY KEY)'
        );

        $migration = new Migration($this->db, $this->migrationsDir);
        $this->assertCount(2, $migration->getPendingMigrations());

        $migration->migrate();
        $this->assertCount(0, $migration->getPendingMigrations());
    }

    public function testGetMigrationFiles(): void
    {
        file_put_contents($this->migrationsDir . '/20240101000000_a.sql', 'SELECT 1');
        file_put_contents($this->migrationsDir . '/20240102000000_b.sql', 'SELECT 1');
        file_put_contents($this->migrationsDir . '/not_a_migration.txt', 'nope');

        $migration = new Migration($this->db, $this->migrationsDir);
        $files = $migration->getMigrationFiles();

        $this->assertCount(2, $files);
    }

    public function testMigrationsRunInOrder(): void
    {
        file_put_contents(
            $this->migrationsDir . '/20240102000000_second.sql',
            'CREATE TABLE second (id INTEGER PRIMARY KEY)'
        );
        file_put_contents(
            $this->migrationsDir . '/20240101000000_first.sql',
            'CREATE TABLE first (id INTEGER PRIMARY KEY)'
        );

        $migration = new Migration($this->db, $this->migrationsDir);
        $result = $migration->migrate();

        $this->assertSame('20240101000000_first.sql', $result['applied'][0]);
        $this->assertSame('20240102000000_second.sql', $result['applied'][1]);
    }

    // --- Pending status ---

    public function testGetPendingAndAppliedStatus(): void
    {
        file_put_contents(
            $this->migrationsDir . '/20240101000000_create_orders.sql',
            'CREATE TABLE orders (id INTEGER PRIMARY KEY)'
        );

        $migration = new Migration($this->db, $this->migrationsDir);
        $pending = $migration->getPendingMigrations();
        $this->assertCount(1, $pending);

        $migration->migrate();
        $pending2 = $migration->getPendingMigrations();
        $this->assertCount(0, $pending2);
        $applied = $migration->getAppliedMigrations();
        $this->assertCount(1, $applied);
    }

    // --- Multi-statement with rollback on failure ---

    public function testMultiStatementWithSemicolons(): void
    {
        file_put_contents(
            $this->migrationsDir . '/20240101000000_multi.sql',
            "CREATE TABLE t1 (id INTEGER PRIMARY KEY);\n" .
            "INSERT INTO t1 (id) VALUES (1);\n" .
            "CREATE TABLE t2 (id INTEGER PRIMARY KEY);"
        );

        $migration = new Migration($this->db, $this->migrationsDir);
        $result = $migration->migrate();

        $this->assertCount(1, $result['applied']);
        $this->assertTrue($this->db->tableExists('t1'));
        $this->assertTrue($this->db->tableExists('t2'));
    }

    // --- SQL with comments ---

    public function testSqlWithLineComments(): void
    {
        file_put_contents(
            $this->migrationsDir . '/20240101000000_comments.sql',
            "-- This is a comment\n" .
            "CREATE TABLE commented (id INTEGER PRIMARY KEY);\n" .
            "-- Another comment\n"
        );

        $migration = new Migration($this->db, $this->migrationsDir);
        $result = $migration->migrate();

        $this->assertCount(1, $result['applied']);
        $this->assertTrue($this->db->tableExists('commented'));
    }

    // --- Description sanitization in migration filenames ---

    public function testMigrationFileFiltersSqlOnly(): void
    {
        file_put_contents($this->migrationsDir . '/20240101000000_a.sql', 'SELECT 1');
        file_put_contents($this->migrationsDir . '/not_a_migration.txt', 'nope');
        file_put_contents($this->migrationsDir . '/readme.md', '# readme');

        $migration = new Migration($this->db, $this->migrationsDir);
        $files = $migration->getMigrationFiles();

        $this->assertCount(1, $files);
    }

    // --- Rollback removes migration records (verify via count) ---

    public function testRollbackClearsAppliedRecords(): void
    {
        file_put_contents(
            $this->migrationsDir . '/20240101000000_create_rb.sql',
            'CREATE TABLE rb (id INTEGER PRIMARY KEY)'
        );
        // Fail-safe rollback (MIG-DEC-02) needs a real down artifact.
        file_put_contents($this->migrationsDir . '/20240101000000_create_rb.down.sql', 'DROP TABLE rb');

        $migration = new Migration($this->db, $this->migrationsDir);
        $migration->migrate();
        $this->assertCount(1, $migration->getAppliedMigrations());

        $migration->rollback();
        $this->assertCount(0, $migration->getAppliedMigrations());
    }

    // --- Error stops further migrations ---

    public function testErrorInMiddleStopsFurtherMigrations(): void
    {
        file_put_contents(
            $this->migrationsDir . '/20240101000000_good.sql',
            'CREATE TABLE good_table (id INTEGER PRIMARY KEY)'
        );
        file_put_contents(
            $this->migrationsDir . '/20240102000000_bad_err.sql',
            'THIS IS INVALID SQL'
        );
        file_put_contents(
            $this->migrationsDir . '/20240103000000_after.sql',
            'CREATE TABLE after_table (id INTEGER PRIMARY KEY)'
        );

        $migration = new Migration($this->db, $this->migrationsDir);
        $result = $migration->migrate();

        $this->assertCount(1, $result['applied']);
        $this->assertNotEmpty($result['errors']);
        $this->assertFalse($this->db->tableExists('after_table'));
    }

    // --- Applied migrations have data ---

    public function testAppliedMigrationsHaveData(): void
    {
        file_put_contents(
            $this->migrationsDir . '/20240101000000_ts_test.sql',
            'CREATE TABLE ts_test (id INTEGER PRIMARY KEY)'
        );

        $migration = new Migration($this->db, $this->migrationsDir);
        $migration->migrate();

        $applied = $migration->getAppliedMigrations();
        $this->assertCount(1, $applied);
        $this->assertArrayHasKey('migration_name', $applied[0]);
        $this->assertArrayHasKey('batch', $applied[0]);
    }

    // --- PHP class-based migrations ---

    public function testMigratePHPFile(): void
    {
        file_put_contents(
            $this->migrationsDir . '/20240101000000_create_php_table.php',
            <<<'PHP'
            <?php
            use Tina4\MigrationBase;
            class CreatePhpTable extends MigrationBase
            {
                public function up($db): void
                {
                    $db->exec("CREATE TABLE php_table (id INTEGER PRIMARY KEY, label TEXT)");
                }
                public function down($db): void
                {
                    $db->exec("DROP TABLE IF EXISTS php_table");
                }
            }
            PHP
        );

        $migration = new Migration($this->db, $this->migrationsDir);
        $result = $migration->migrate();

        $this->assertCount(1, $result['applied']);
        $this->assertSame('20240101000000_create_php_table.php', $result['applied'][0]);
        $this->assertTrue($this->db->tableExists('php_table'));
    }

    public function testRollbackPHPFile(): void
    {
        file_put_contents(
            $this->migrationsDir . '/20240101000000_create_rb_php.php',
            <<<'PHP'
            <?php
            use Tina4\MigrationBase;
            class CreateRbPhp extends MigrationBase
            {
                public function up($db): void
                {
                    $db->exec("CREATE TABLE rb_php (id INTEGER PRIMARY KEY)");
                }
                public function down($db): void
                {
                    $db->exec("DROP TABLE IF EXISTS rb_php");
                }
            }
            PHP
        );

        $migration = new Migration($this->db, $this->migrationsDir);
        $migration->migrate();
        $this->assertTrue($this->db->tableExists('rb_php'));

        $result = $migration->rollback();
        $this->assertCount(1, $result['rolledBack']);
        $this->assertEmpty($result['errors']);
        $this->assertCount(0, $migration->getAppliedMigrations());
    }

    public function testMixedSqlAndPHPMigrationsRunInOrder(): void
    {
        file_put_contents(
            $this->migrationsDir . '/20240101000000_sql_first.sql',
            'CREATE TABLE sql_first (id INTEGER PRIMARY KEY)'
        );
        file_put_contents(
            $this->migrationsDir . '/20240102000000_php_second.php',
            <<<'PHP'
            <?php
            use Tina4\MigrationBase;
            class PhpSecond extends MigrationBase
            {
                public function up($db): void
                {
                    $db->exec("CREATE TABLE php_second (id INTEGER PRIMARY KEY)");
                }
                public function down($db): void
                {
                    $db->exec("DROP TABLE IF EXISTS php_second");
                }
            }
            PHP
        );

        $migration = new Migration($this->db, $this->migrationsDir);
        $result = $migration->migrate();

        $this->assertCount(2, $result['applied']);
        $this->assertSame('20240101000000_sql_first.sql', $result['applied'][0]);
        $this->assertSame('20240102000000_php_second.php', $result['applied'][1]);
        $this->assertTrue($this->db->tableExists('sql_first'));
        $this->assertTrue($this->db->tableExists('php_second'));
    }

    public function testCreatePhpMigration(): void
    {
        $migration = new Migration($this->db, $this->migrationsDir);
        $path = $migration->create('add feature table', 'php');

        $this->assertStringEndsWith('.php', $path);
        $this->assertFileExists($path);
        $content = file_get_contents($path);
        $this->assertStringContainsString('MigrationBase', $content);
        $this->assertStringContainsString('public function up($db): void', $content);
        $this->assertStringContainsString('public function down($db): void', $content);
    }

    public function testPHPMigrationWithNoSubclassThrows(): void
    {
        file_put_contents(
            $this->migrationsDir . '/20240101000000_no_class.php',
            '<?php // no MigrationBase subclass here'
        );

        $migration = new Migration($this->db, $this->migrationsDir);
        $result = $migration->migrate();

        $this->assertCount(0, $result['applied']);
        $this->assertNotEmpty($result['errors']);
    }

    public function testGetMigrationFilesIncludesPHPFiles(): void
    {
        file_put_contents($this->migrationsDir . '/20240101000000_a.sql', 'SELECT 1');
        file_put_contents(
            $this->migrationsDir . '/20240102000000_b.php',
            '<?php use Tina4\MigrationBase; class MigB extends MigrationBase { public function up($db): void {} public function down($db): void {} }'
        );
        // Non-migration PHP file (no digit prefix) — should be excluded
        file_put_contents($this->migrationsDir . '/Helper.php', '<?php // helper');

        $migration = new Migration($this->db, $this->migrationsDir);
        $files = array_map('basename', $migration->getMigrationFiles());

        $this->assertContains('20240101000000_a.sql', $files);
        $this->assertContains('20240102000000_b.php', $files);
        $this->assertNotContains('Helper.php', $files);
        $this->assertCount(2, $files);
    }

    // --- Canonical tina4_migration schema (3.13.55 cross-framework parity) ---

    /** Column names of the tracking table, lower-cased. */
    private function trackingColumns(): array
    {
        return array_map(
            static fn($c) => strtolower((string)($c['name'] ?? '')),
            $this->db->getColumns('tina4_migration')
        );
    }

    public function testFreshTableHasCanonicalColumns(): void
    {
        // #277: status() ensures the tracking table (the constructor no longer does).
        (new Migration($this->db, $this->migrationsDir))->status();
        $this->assertTrue($this->db->tableExists('tina4_migration'));

        $cols = $this->trackingColumns();
        foreach (['id', 'migration_name', 'description', 'batch', 'executed_at', 'passed'] as $expected) {
            $this->assertContains($expected, $cols, "canonical column {$expected} missing from a fresh table");
        }
        // The pre-3.13.55 columns must NOT be present on a fresh table.
        $this->assertNotContains('migration', $cols, 'legacy `migration` column should be gone');
        $this->assertNotContains('applied_at', $cols, 'legacy `applied_at` column should be gone');
    }

    public function testRecordedMigrationReadsBackAndDoesNotRerun(): void
    {
        file_put_contents(
            $this->migrationsDir . '/20240101000000_create_widgets.sql',
            'CREATE TABLE widgets (id INTEGER PRIMARY KEY, name TEXT)'
        );

        $migration = new Migration($this->db, $this->migrationsDir);
        $result = $migration->migrate();
        $this->assertSame(['20240101000000_create_widgets.sql'], $result['applied']);

        // Read it back through the public API.
        $applied = $migration->getAppliedMigrations();
        $this->assertCount(1, $applied);
        $this->assertSame('20240101000000_create_widgets.sql', $applied[0]['migration_name']);
        $this->assertSame('create widgets', $applied[0]['description'], 'description derived from the filename');
        $this->assertNotEmpty($applied[0]['executed_at'], 'executed_at written as an explicit string');

        // passed = 1 landed (a migration is "applied" iff passed = 1).
        $rows = $this->db->query(
            "SELECT passed FROM tina4_migration WHERE migration_name = :n",
            [':n' => '20240101000000_create_widgets.sql']
        );
        $this->assertSame(1, (int)($rows[0]['passed'] ?? 0));

        // A second migrate() (fresh runner on the same DB) must NOT re-run it.
        $migration2 = new Migration($this->db, $this->migrationsDir);
        $result2 = $migration2->migrate();
        $this->assertSame([], $result2['applied']);
        $this->assertSame([], $result2['errors']);
    }

    public function testOldV3TableUpgradedInPlaceAndNotReapplied(): void
    {
        // A tracking table created by an OLDER v3 (<= 3.13.54): a `migration`
        // column + TIMESTAMP applied_at, and none of migration_name / description
        // / passed. State was tracked purely by row existence.
        $this->db->execute(
            "CREATE TABLE tina4_migration (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                migration VARCHAR(255) NOT NULL UNIQUE,
                batch INTEGER NOT NULL,
                applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )"
        );
        $this->db->execute(
            "INSERT INTO tina4_migration (migration, batch) VALUES (:m, 1)",
            [':m' => '20240101000000_create_legacy.sql']
        );

        // The already-applied migration file — its CREATE TABLE must NOT run.
        file_put_contents(
            $this->migrationsDir . '/20240101000000_create_legacy.sql',
            'CREATE TABLE legacy_should_not_exist (id INTEGER)'
        );
        // A brand-new migration that MUST run.
        file_put_contents(
            $this->migrationsDir . '/20240102000000_create_fresh.sql',
            'CREATE TABLE fresh_widget (id INTEGER)'
        );

        // #277: status() performs the in-place upgrade (the constructor no longer does).
        $migration = new Migration($this->db, $this->migrationsDir);
        $migration->status();

        $cols = $this->trackingColumns();
        foreach (['migration_name', 'description', 'executed_at', 'passed'] as $expected) {
            $this->assertContains($expected, $cols, "in-place upgrade did not add {$expected}");
        }

        // migration_name copied from the old `migration` column.
        $applied = $migration->getAppliedMigrations();
        $this->assertCount(1, $applied);
        $this->assertSame('20240101000000_create_legacy.sql', $applied[0]['migration_name']);

        // The already-applied migration must not be pending / re-run.
        $pending = array_map('basename', $migration->getPendingMigrations());
        $this->assertNotContains('20240101000000_create_legacy.sql', $pending);
        $this->assertContains('20240102000000_create_fresh.sql', $pending);

        $result = $migration->migrate();
        $this->assertContains('20240102000000_create_fresh.sql', $result['applied']);
        $this->assertNotContains('20240101000000_create_legacy.sql', $result['applied']);
        $this->assertSame([], $result['errors']);
        $this->assertTrue($this->db->tableExists('fresh_widget'), 'the genuinely new migration did not run');
        $this->assertFalse(
            $this->db->tableExists('legacy_should_not_exist'),
            'an already-applied migration was wrongly re-run after the in-place upgrade'
        );
    }

    public function testV2MigrationIdTableUpgradedOnSqlite(): void
    {
        // A legacy v2 tina4_migration table exactly as tina4-php v2 created it:
        // migration_id-keyed, with description + passed, and NO migration_name.
        $this->db->execute(
            "CREATE TABLE tina4_migration (
                migration_id VARCHAR(14) NOT NULL PRIMARY KEY,
                description VARCHAR(1000),
                content BLOB,
                passed INTEGER
            )"
        );
        $this->db->execute(
            "INSERT INTO tina4_migration (migration_id, description, passed) VALUES ('20240101000000', 'create legacy', 1)"
        );

        // One migration matching the recorded prefix (must NOT run), one new (must run).
        file_put_contents($this->migrationsDir . '/20240101000000_create_legacy.sql', 'CREATE TABLE v2_legacy (id INTEGER)');
        file_put_contents($this->migrationsDir . '/20240102000000_create_new.sql', 'CREATE TABLE v2_new (id INTEGER)');

        // #277: status() upgrades the v2 table to the canonical shape (the
        // constructor no longer does).
        $migration = new Migration($this->db, $this->migrationsDir);
        $migration->status();

        $cols = $this->trackingColumns();
        $this->assertContains('migration_name', $cols, 'v2->v3 upgrade did not add migration_name');
        $this->assertContains('batch', $cols);
        $this->assertContains('executed_at', $cols);
        // migration_id is retained (kept as the legacy PK).
        $this->assertContains('migration_id', $cols);

        $pending = array_map('basename', $migration->getPendingMigrations());
        $this->assertNotContains('20240101000000_create_legacy.sql', $pending, 'a recorded v2 migration was re-listed as pending');
        $this->assertContains('20240102000000_create_new.sql', $pending);

        $result = $migration->migrate();
        $this->assertContains('20240102000000_create_new.sql', $result['applied']);
        $this->assertNotContains('20240101000000_create_legacy.sql', $result['applied']);
        $this->assertSame([], $result['errors']);
        $this->assertTrue($this->db->tableExists('v2_new'));
        $this->assertFalse($this->db->tableExists('v2_legacy'), 'a recorded v2 migration was wrongly re-run');

        // recordMigration kept the legacy migration_id PK populated for the new row.
        $rows = $this->db->query(
            "SELECT migration_id FROM tina4_migration WHERE migration_name = '20240102000000_create_new.sql'"
        );
        $this->assertNotEmpty($rows);
        $this->assertSame('20240102000000', $rows[0]['migration_id']);
    }
}
