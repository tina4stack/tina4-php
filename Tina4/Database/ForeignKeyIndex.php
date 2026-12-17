<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Tina4\Database;

/**
 * Foreign key column indexes, the same way on every engine (tina4: ADR-0122).
 *
 * ORM::createTable() indexes every foreign key column, and generated migrations
 * write `CREATE INDEX IF NOT EXISTS` for it. PostgreSQL and SQLite understand
 * `IF NOT EXISTS` on an index; MySQL, MSSQL and Firebird don't, so there the
 * catalogue is read first and an index that already exists is left alone.
 */
final class ForeignKeyIndex
{
    /** PostgreSQL and Firebird cap identifiers at 63 characters (MySQL at 64). */
    private const MAX_INDEX_NAME = 63;

    /** Engines that parse CREATE INDEX IF NOT EXISTS; the rest get a catalogue check. */
    private const NATIVE_IF_NOT_EXISTS = ['sqlite', 'postgresql', 'postgres'];

    /** CREATE [UNIQUE] INDEX IF NOT EXISTS <name> ON <table> - the migration form. */
    private const CREATE_INDEX_IF_NOT_EXISTS = '/^\s*CREATE\s+(?:UNIQUE\s+)?INDEX\s+IF\s+NOT\s+EXISTS\s+'
        . '(?:"([^"]+)"|\[([^\]]+)\]|`([^`]+)`|(\w+))\s+ON\s+'
        . '(?:"([^"]+)"|\[([^\]]+)\]|`([^`]+)`|([\w.]+))/i';

    /**
     * Return the index name for a foreign key column: `idx_<table>_<column>`.
     *
     * A dot in a schema-qualified table becomes `_`. A name past 63 characters
     * keeps its first 54, then `_` and the first 8 hex characters of the SHA-1
     * of the full name, so it stays unique and is spelled the same by all four
     * frameworks.
     *
     * @param string $table  The table name, optionally schema-qualified
     * @param string $column The foreign key column
     * @return string The index name
     */
    public static function name(string $table, string $column): string
    {
        $name = 'idx_' . str_replace('.', '_', $table) . '_' . $column;
        if (strlen($name) <= self::MAX_INDEX_NAME) {
            return $name;
        }
        return substr($name, 0, 54) . '_' . substr(sha1($name), 0, 8);
    }

    /**
     * Report whether the engine's catalogue already holds an index on a table.
     *
     * @param DatabaseAdapter $db    The connection to read
     * @param string          $table The table the index belongs to
     * @param string          $index The index name
     * @return bool True when the index exists
     */
    public static function exists(DatabaseAdapter $db, string $table, string $index): bool
    {
        $bare = str_contains($table, '.') ? substr($table, strrpos($table, '.') + 1) : $table;
        [$sql, $params] = match (self::engine($db)) {
            'mysql' => ['SELECT COUNT(*) AS n FROM information_schema.statistics '
                . 'WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?', [$bare, $index]],
            'mssql' => ['SELECT COUNT(*) AS n FROM sys.indexes WHERE object_id = OBJECT_ID(?) AND name = ?', [$table, $index]],
            'firebird' => ['SELECT COUNT(*) AS n FROM RDB$INDICES WHERE RDB$INDEX_NAME = ?', [strtoupper($index)]],
            'postgresql', 'postgres' => ['SELECT COUNT(*) AS n FROM pg_indexes WHERE indexname = ?', [strtolower($index)]],
            default => ["SELECT COUNT(*) AS n FROM sqlite_master WHERE type = 'index' AND name = ?", [$index]],
        };
        $row = $db->fetchOne($sql, $params);
        return $row !== null && $row !== [] && (int) reset($row) > 0;
    }

    /**
     * Build the CREATE INDEX statement for an engine, with IF NOT EXISTS where it parses.
     *
     * @param string $engine The engine name (getDatabaseType())
     * @param string $index  The index name
     * @param string $table  The table, as written in SQL
     * @param string $column The indexed column
     * @return string The statement
     */
    public static function createSql(string $engine, string $index, string $table, string $column): string
    {
        $guard = in_array(strtolower($engine), self::NATIVE_IF_NOT_EXISTS, true) ? 'IF NOT EXISTS ' : '';
        return "CREATE INDEX {$guard}{$index} ON {$table} ({$column})";
    }

    /**
     * Create an index on table(column) unless the catalogue already has it.
     *
     * @param DatabaseAdapter $db     The connection to run on (the caller owns the transaction)
     * @param string          $table  The table
     * @param string          $column The indexed column
     * @param string          $index  The index name
     * @return bool True when a statement ran, false when the index already existed
     * @throws \Throwable When the engine refuses the CREATE INDEX
     */
    public static function ensure(DatabaseAdapter $db, string $table, string $column, string $index): bool
    {
        $engine = self::engine($db);
        if (!in_array($engine, self::NATIVE_IF_NOT_EXISTS, true) && self::exists($db, $table, $index)) {
            return false;
        }
        $db->execute(self::createSql($engine, $index, $table, $column));
        return true;
    }

    /**
     * Return a skip reason when a migration's `CREATE INDEX IF NOT EXISTS` names
     * an index that already exists, on an engine without `IF NOT EXISTS` for an
     * index (MySQL, MSSQL, Firebird). Null means run the statement, after
     * {@see rewrite()} has dropped the `IF NOT EXISTS`.
     *
     * @param DatabaseAdapter $db        The connection the migration runs on
     * @param string          $statement One migration statement
     * @return string|null The skip reason, or null to run it
     */
    public static function skipReason(DatabaseAdapter $db, string $statement): ?string
    {
        if (in_array(self::engine($db), self::NATIVE_IF_NOT_EXISTS, true)) {
            return null;
        }
        if (!preg_match(self::CREATE_INDEX_IF_NOT_EXISTS, $statement, $m)) {
            return null;
        }
        $index = self::firstGroup($m, 1, 4);
        $table = self::firstGroup($m, 5, 8);
        if (self::exists($db, $table, $index)) {
            return "Index {$index} already exists on {$table}, skipping CREATE INDEX";
        }
        return null;
    }

    /**
     * Drop `IF NOT EXISTS` from a CREATE INDEX on an engine that cannot parse it.
     *
     * @param DatabaseAdapter $db        The connection the migration runs on
     * @param string          $statement One migration statement
     * @return string The statement to execute
     */
    public static function rewrite(DatabaseAdapter $db, string $statement): string
    {
        if (in_array(self::engine($db), self::NATIVE_IF_NOT_EXISTS, true)
            || !preg_match(self::CREATE_INDEX_IF_NOT_EXISTS, $statement)) {
            return $statement;
        }
        return (string) preg_replace('/\bIF\s+NOT\s+EXISTS\s+/i', '', $statement, 1);
    }

    private static function engine(DatabaseAdapter $db): string
    {
        $engine = strtolower($db->getDatabaseType());
        return $engine === 'sqlserver' ? 'mssql' : $engine;
    }

    /** @param array<int, string> $m */
    private static function firstGroup(array $m, int $from, int $to): string
    {
        for ($i = $from; $i <= $to; $i++) {
            if (isset($m[$i]) && $m[$i] !== '') {
                return $m[$i];
            }
        }
        return '';
    }
}
