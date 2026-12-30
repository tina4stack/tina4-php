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
 * SQL Server sessions behave the same on both PHP backends (sqlsrv and
 * pdo_dblib / FreeTDS), including after the server ends a transaction itself.
 *
 * Two defects surfaced on pdo_dblib through ADR-0122's ON DELETE SET NULL case:
 *
 * 1. A DB-Library login starts with the legacy session options, so a column
 *    declared without NULL / NOT NULL came out NOT NULL (sqlsrv: nullable).
 *    `parent_id INTEGER ... ON DELETE SET NULL` was then refused.
 * 2. Over pdo_dblib a refused CREATE TABLE constraint ends the transaction on
 *    the server (@@TRANCOUNT 0), as XACT_ABORT ON or a deadlock does on any
 *    driver, while PDO keeps its in-transaction flag. rollback() sent a
 *    bare ROLLBACK, the server answered error 3903, PDO kept the flag (the next
 *    startTransaction() threw "There is already an active transaction"), and on
 *    PHP 8.2's pdo_dblib the error was written through a freed statement's
 *    error buffer: the PHP process segfaulted (CI exit 139).
 *
 * Real SQL Server, whichever backend this PHP has. No doubles.
 */

use PHPUnit\Framework\TestCase;
use Tina4\Database\Database;

class MssqlServerEndedTransactionTest extends TestCase
{
    private const PARENT = 't4_mssql_ended_parent';
    private const CHILD = 't4_mssql_ended_child';

    private ?Database $db = null;

    protected function setUp(): void
    {
        if (!getenv('TINA4_TEST_MSSQL_URL') && !getenv('TINA4_TEST_MSSQL_HOST')) {
            $this->markTestSkipped('[needs:mssql] set TINA4_TEST_MSSQL_URL to run the SQL Server session tests');
        }
        $this->db = Database::create(MssqlTestEnv::urlWithCredentials());
        $this->drop();
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            $this->drop();
            $this->db->close();
            $this->db = null;
        }
    }

    private function drop(): void
    {
        foreach ([self::CHILD, self::PARENT] as $table) {
            try {
                if ($this->db->tableExists($table)) {
                    $this->db->execute("DROP TABLE {$table}");
                }
            } catch (\Throwable) {
                // best effort
            }
        }
    }

    private function parentRows(): int
    {
        return (int) ($this->db->fetchOne('SELECT COUNT(*) AS n FROM ' . self::PARENT)['n'] ?? -1);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testAColumnDeclaredWithoutNullabilityAcceptsNull(): void
    {
        $this->db->execute('CREATE TABLE ' . self::PARENT . ' (id INTEGER PRIMARY KEY, ref INTEGER)');
        $nullable = $this->db->fetchOne(
            'SELECT CAST(is_nullable AS INT) AS n FROM sys.columns WHERE object_id = OBJECT_ID(?) AND name = ?',
            [self::PARENT, 'ref']
        );
        $this->assertSame(1, (int) ($nullable['n'] ?? 0), 'the engine catalogue marks the column nullable');
        $this->db->execute('INSERT INTO ' . self::PARENT . ' (id, ref) VALUES (1, NULL)');
        $this->assertSame(1, $this->parentRows());
    }

    /** A fresh transaction opens, its rollback undoes its write, and a commit keeps one. */
    private function assertTransactionsStillWork(): void
    {
        $this->db->startTransaction();
        $this->db->execute('INSERT INTO ' . self::PARENT . ' (id) VALUES (1)');
        $this->db->rollback();
        $this->assertSame(0, $this->parentRows(), 'the rollback undid the insert');

        $this->db->startTransaction();
        $this->db->execute('INSERT INTO ' . self::PARENT . ' (id) VALUES (2)');
        $this->db->commit();
        $this->assertSame(1, $this->parentRows(), 'the commit kept the insert');
    }

    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testRollbackAfterTheServerEndedTheTransactionLeavesTheConnectionUsable(): void
    {
        $this->db->execute('CREATE TABLE ' . self::PARENT . ' (id INTEGER PRIMARY KEY)');
        $this->db->execute('INSERT INTO ' . self::PARENT . ' (id) VALUES (9)');

        $this->db->startTransaction();
        // XACT_ABORT ON: any run-time error rolls back the whole transaction on
        // the server, the way a deadlock victim or a batch-aborting error does.
        // One batch, because sqlsrv runs a statement through sp_prepexec and a
        // SET inside it lasts only for that call.
        try {
            $this->db->execute('SET XACT_ABORT ON; INSERT INTO ' . self::PARENT . ' (id) VALUES (9)');
            $this->fail('the engine must refuse a duplicate primary key');
        } catch (\Throwable $e) {
            $this->assertMatchesRegularExpression('/PRIMARY KEY|duplicate/i', $e->getMessage());
        }
        // The instrument, over pdo_dblib (explicit BEGIN TRANSACTION): the server
        // really ended the transaction while PDO still holds its flag. sqlsrv
        // runs ODBC manual-commit as IMPLICIT_TRANSACTIONS, so its next
        // statement opens a new one and @@TRANCOUNT says nothing there.
        $connection = $this->db->getAdapter()->getConnection();
        if ($connection instanceof \PDO) {
            $this->assertTrue($connection->inTransaction(), 'PDO still believes it is in a transaction');
            $this->assertSame(0, (int) ($this->db->fetchOne('SELECT @@TRANCOUNT AS n')['n'] ?? -1));
        }
        $this->db->execute('SET XACT_ABORT OFF');

        $this->db->rollback();
        $this->db->execute('DELETE FROM ' . self::PARENT);

        $this->assertTransactionsStillWork();
    }

    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testRollbackAfterARefusedForeignKeyConstraintLeavesTheConnectionUsable(): void
    {
        // The CI case: SET NULL on a NOT NULL column. The engine refuses the
        // constraint; over pdo_dblib that also ends the transaction on the server.
        $this->db->execute('CREATE TABLE ' . self::PARENT . ' (id INTEGER PRIMARY KEY)');
        $this->db->startTransaction();
        try {
            $this->db->execute('CREATE TABLE ' . self::CHILD . ' (id INTEGER PRIMARY KEY, parent_id INTEGER NOT NULL, '
                . 'FOREIGN KEY (parent_id) REFERENCES ' . self::PARENT . ' (id) ON DELETE SET NULL)');
            $this->fail('the engine must refuse SET NULL on a NOT NULL column');
        } catch (\Throwable $e) {
            // sqlsrv reports the first server message, pdo_dblib the last one.
            $this->assertMatchesRegularExpression('/foreign key|constraint/i', $e->getMessage());
        }
        $connection = $this->db->getAdapter()->getConnection();
        if ($connection instanceof \PDO) {
            $this->assertSame(0, (int) ($this->db->fetchOne('SELECT @@TRANCOUNT AS n')['n'] ?? -1),
                'over pdo_dblib the server ended the transaction');
        }
        $this->db->rollback();
        $this->assertFalse($this->db->tableExists(self::CHILD));

        $this->assertTransactionsStillWork();
    }
}
