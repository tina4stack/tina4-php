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

namespace Tina4\Database;

/**
 * PostgreSQL database adapter over the pdo_pgsql driver — the SILENT fallback
 * used by Database::create() when ext-pgsql (pg_connect) is absent.
 *
 * Externally indistinguishable from PostgresAdapter. pdo_pgsql with
 * ATTR_STRINGIFY_FETCHES=false already returns native int/float/bool, but it
 * leaves NUMERIC a string and hands BYTEA back as a stream resource — so this
 * adapter applies the SAME native-type coercion the native adapter's
 * buildColumnCasters() does (keyed on getColumnMeta native_type):
 *   int2/int4/int8 -> int, bool -> bool, float4/float8/numeric -> float,
 *   bytea -> raw bytes.
 * lastInsertId() is a numeric STRING, matching the native pg_fetch RETURNING id.
 */
class PdoPostgresAdapter implements DatabaseAdapter
{
    use AutocommitTrait;

    /**
     * The SQL dialect this adapter speaks.
     *
     * An adapter has to be able to NAME its engine before anything can build
     * DDL for it. Until now the only way to find out was ORM::detectDialect(),
     * a private instanceof chain that type-checks the adapter from outside -
     * so a caller depended on the concrete class rather than the contract, and
     * a new adapter was invisible to it until someone edited that match block.
     *
     * This is the prerequisite for createTable() and addColumn() on the
     * adapter, which is why those two are the last of the contract to land.
     */
    public function getDatabaseType(): string
    {
        return 'postgresql';
    }

    use SqlNormalizerTrait;
    use PdoAdapterTrait;

    /** INTEGER PRIMARY KEY AUTOINCREMENT -> SERIAL PRIMARY KEY in CREATE/ALTER TABLE (see SQLTranslator::ddlTypes()). */
    protected function translateDdl(string $sql): string
    {
        return \Tina4\SQLTranslator::ddlTypes($sql, 'postgresql');
    }

    /** Set in the constructor: promoting it would repeat the sibling adapter's signature line for line. */
    private readonly string $password;

    public function __construct(
        #[\SensitiveParameter] private readonly string $connectionString,
        ?bool $autoCommit = null,
        private readonly string $username = '',
        #[\SensitiveParameter] string $password = '',
    ) {
        $this->password = $password;
        $this->autoCommit = $this->resolveAutoCommit($autoCommit);
        $this->open();
    }

    protected function engineLabel(): string
    {
        return 'PostgreSQL (PDO)';
    }

    /**
     * True when a PDOException means the server dropped the link — a reconnect
     * candidate, not a real SQL error (#245, parity with PostgresAdapter #319).
     *
     * SQLSTATE class 08 is "connection exception"; 57P01/02/03 are admin
     * shutdown, crash shutdown and cannot_connect_now (what pg_terminate_backend
     * and a failover produce). pdo_pgsql does not always map a mid-flight drop to
     * a clean SQLSTATE — it surfaces as HY000 "server closed the connection
     * unexpectedly" / "no connection to the server" / "terminating connection due
     * to administrator command" — so the message is matched as well. A genuine
     * SQL error (42P01 undefined_table, 23505 unique_violation, ...) matches
     * none of these and surfaces unchanged.
     */
    protected function connectionWasLost(\PDOException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        if (str_starts_with($sqlState, '08')
            || in_array($sqlState, ['57P01', '57P02', '57P03'], true)) {
            return true;
        }

        $message = $exception->getMessage();
        foreach ([
            'server closed the connection unexpectedly',
            'no connection to the server',
            'terminating connection due to administrator command',
            'connection not open',
            'SSL connection has been closed unexpectedly',
            'could not connect to server',
        ] as $needle) {
            if (stripos($message, $needle) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Bound the connect with PDO::ATTR_TIMEOUT — NOT with connect_timeout in
     * the DSN.
     *
     * pdo_pgsql appends its own "connect_timeout=<ATTR_TIMEOUT, default 30>" to
     * the conninfo it hands libpq, and libpq lets the LAST duplicate of a
     * keyword win, so a connect_timeout written into the DSN is silently
     * overridden by pdo_pgsql's default. MEASURED against a socket that accepts
     * and never replies (Ubuntu 24.04.4, PHP 8.3.6): the DSN spelling still
     * blocked past 25s, ATTR_TIMEOUT stopped at 3.003829s.
     *
     * @param int $timeout Seconds resolved from TINA4_DATABASE_CONNECT_TIMEOUT.
     * @param array<int, mixed> $options PDO driver options built so far.
     * @return array<int, mixed> Options with the connect bound applied.
     */
    protected function armConnectTimeout(int $timeout, array $options): array
    {
        $options[\PDO::ATTR_TIMEOUT] = $timeout;

        return $options;
    }

    /** The server this connection reaches for, as "host:port". */
    protected function connectTarget(): string
    {
        // The shared URL rule, so the host named here is never a piece of
        // the password (GHSA-h2mr-m3v3-cq8c).
        $parts = \Tina4\DatabaseUrl::tryParseParts($this->connectionString) ?? [];
        if (isset($parts['host'])) {
            return $parts['host'] . ':' . ($parts['port'] ?? 5432);
        }

        // libpq key=value form.
        $host = preg_match('/\bhost=(\S+)/', $this->connectionString, $m) ? $m[1] : 'localhost';
        $port = preg_match('/\bport=(\S+)/', $this->connectionString, $m) ? $m[1] : '5432';

        return $host . ':' . $port;
    }

    protected function buildDsn(): array
    {
        $input = $this->connectionString;

        // libpq key=value DSN (e.g. "host=.. port=.. dbname=.. user=..").
        // "keyword=" must open it - a mangled URL such as
        // "postgres:/u:pw@h/db?sslmode=require" holds an '=' as well.
        if (preg_match('/^\s*[A-Za-z_][A-Za-z0-9_]*\s*=/', $input)) {
            $kv = [];
            foreach (preg_split('/\s+/', trim($input)) as $pair) {
                if (str_contains($pair, '=')) {
                    [$k, $v] = explode('=', $pair, 2);
                    $kv[$k] = $v;
                }
            }
            $user = $kv['user'] ?? $this->username;
            $pass = $kv['password'] ?? $this->password;
            unset($kv['user'], $kv['password']);
            $dsn = 'pgsql:' . implode(';', array_map(
                static fn($k, $v) => "{$k}={$v}",
                array_keys($kv),
                array_values($kv)
            ));
            return [$dsn, $user, $pass, []];
        }

        // URL form: postgres://user:pass@host:port/dbname - by the shared URL
        // rule; parse_url() put "u:pw@h" from "postgres:/u:pw@h/db" into
        // dbname. Refused without echoing the value.
        try {
            $parts = \Tina4\DatabaseUrl::parseParts($input);
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException('PdoPostgresAdapter: invalid connection URL - ' . $e->getMessage());
        }
        $host = $parts['host'] ?? 'localhost';
        $port = $parts['port'] ?? 5432;
        $dbname = isset($parts['path']) ? ltrim($parts['path'], '/') : '';
        $user = isset($parts['user']) ? urldecode($parts['user']) : $this->username;
        $pass = isset($parts['pass']) ? urldecode($parts['pass']) : $this->password;

        $dsn = "pgsql:host={$host};port={$port}";
        if ($dbname !== '') {
            $dsn .= ";dbname={$dbname}";
        }
        return [$dsn . self::optionKeywords($parts['query'] ?? null), $user, $pass, []];
    }

    /**
     * ADR-0113: the URL query as libpq keywords for the PDO DSN (the same
     * rule as the ext-pgsql adapter). pdo_pgsql hands the DSN to libpq after
     * turning each ';' into a space, so a value is libpq-quoted and may not
     * hold a ';' (it would be changed, silently, into a space).
     */
    private static function optionKeywords(#[\SensitiveParameter] ?string $query): string
    {
        $dsn = '';
        foreach (PostgresAdapter::libpqOptions($query) as $key => $value) {
            if (str_contains($value, ';')) {
                throw new \InvalidArgumentException(
                    "DatabaseUrl: invalid value for option '{$key}' for postgres (expected: a value without ';' on pdo_pgsql)"
                );
            }
            $dsn .= ";{$key}=" . PostgresAdapter::quoteDsnValue($value);
        }
        return $dsn;
    }

    /** PostgreSQL has a native BOOLEAN — bind booleans as 't'/'f' (matches native). */
    protected function normalizeParams(array $params): array
    {
        return self::normalizeBoolParams($params, nativeBoolean: true);
    }

    /** PG count probe needs a subquery alias. Paren on its own line (see wrapCountSubquery). */
    protected function wrapCountSql(string $sql): string
    {
        return self::wrapCountSubquery($sql, '_count_query');
    }

    /** Matches PostgresAdapter::insert(), which uses RETURNING *. */
    protected function insertReturningClause(): string
    {
        return ' RETURNING *';
    }

    /**
     * Bind a binary string (NUL byte or not UTF-8) as PARAM_LOB, which
     * pdo_pgsql sends in binary format. As PARAM_STR the server reads it as
     * NUL-terminated text and cuts it at the first NUL.
     *
     * @param string $value The bound parameter value.
     * @return bool True when the value is binary.
     */
    protected function bindsAsLob(string $value): bool
    {
        return self::isBinaryString($value);
    }

    /** Native pg_fetch returns the RETURNING id as a string — match it. */
    protected function normalizeReturnedId(mixed $value): int|string
    {
        return (string) $value;
    }

    /**
     * Non-RETURNING INSERT: read lastval() so getLastId() works on serial PKs,
     * SAVEPOINT-guarded inside a transaction so a lastval() error on a
     * sequence-less table (UUID/hash PK, issue #38) doesn't abort the whole
     * transaction. Mirrors PostgresAdapter::execute().
     */
    protected function captureLastIdAfterWrite(string $sql): void
    {
        if (!$this->isInsert($sql)) {
            return;
        }
        if (!$this->pdo->inTransaction()) {
            try {
                $this->lastId = (string) $this->pdo->query('SELECT lastval()')->fetchColumn();
            } catch (\PDOException) {
                // Sequence-less table — leave lastId unchanged.
            }
            return;
        }
        try {
            $this->pdo->exec('SAVEPOINT _t4_lastval_probe');
            try {
                $this->lastId = (string) $this->pdo->query('SELECT lastval()')->fetchColumn();
                $this->pdo->exec('RELEASE SAVEPOINT _t4_lastval_probe');
            } catch (\PDOException) {
                $this->pdo->exec('ROLLBACK TO SAVEPOINT _t4_lastval_probe');
            }
        } catch (\PDOException) {
            // SAVEPOINT unavailable — leave lastId unchanged.
        }
    }

    /**
     * Coerce ext-pgsql-string / PDO-native cells to the exact PHP types the
     * native PostgresAdapter returns. Idempotent on already-native values, so
     * it holds regardless of the PDO/libpq version's default typing.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<int, array<string, mixed>> $meta
     */
    protected function coerceRows(array $rows, array $meta): array
    {
        if ($rows === []) {
            return $rows;
        }

        $casters = [];
        foreach ($meta as $column) {
            $name = $column['name'] ?? null;
            if ($name === null) {
                continue;
            }
            $nativeType = $column['native_type'] ?? '';
            $caster = match ($nativeType) {
                'int2', 'int4', 'int8' => static fn($v) => (int) $v,
                'bool' => static fn($v) => is_bool($v) ? $v : ($v === 't' || $v === '1' || $v === 1 || $v === true),
                'float4', 'float8', 'numeric' => static fn($v) => (float) $v,
                'bytea' => static fn($v) => is_resource($v) ? stream_get_contents($v) : $v,
                default => null,
            };
            if ($caster !== null) {
                $casters[$name] = $caster;
            }
        }

        if ($casters === []) {
            return $rows;
        }

        foreach ($rows as &$row) {
            foreach ($casters as $col => $cast) {
                // Skip nulls — a NULL column stays null in every engine.
                if (array_key_exists($col, $row) && $row[$col] !== null) {
                    $row[$col] = $cast($row[$col]);
                }
            }
        }
        unset($row);

        return $rows;
    }

    public function getDatabase(): string
    {
        return $this->connectionString;
    }

    public function tableExists(string $table): bool
    {
        // to_regclass resolves a (possibly schema-qualified) relation using the
        // search_path, returning NULL if absent — same as PostgresAdapter.
        $rows = $this->query('SELECT to_regclass(?) AS oid', [$table]);
        return count($rows) > 0 && ($rows[0]['oid'] ?? null) !== null;
    }

    public function getColumns(string $table): array
    {
        [$schema, $tbl] = self::splitSchema($table);
        $schema = $schema ?? 'public';
        $sql = "SELECT c.column_name, c.data_type, c.is_nullable, c.column_default,
                    CASE WHEN tc.constraint_type = 'PRIMARY KEY' THEN true ELSE false END AS is_primary
                FROM information_schema.columns c
                LEFT JOIN information_schema.key_column_usage kcu
                    ON c.table_name = kcu.table_name AND c.column_name = kcu.column_name
                    AND c.table_schema = kcu.table_schema
                LEFT JOIN information_schema.table_constraints tc
                    ON kcu.constraint_name = tc.constraint_name AND tc.constraint_type = 'PRIMARY KEY'
                WHERE c.table_name = ? AND c.table_schema = ?
                ORDER BY c.ordinal_position";

        $rows = $this->query($sql, [$tbl, $schema]);
        $columns = [];
        foreach ($rows as $row) {
            $columns[] = [
                'name' => $row['column_name'],
                'type' => $row['data_type'],
                'nullable' => $row['is_nullable'] === 'YES',
                'default' => $row['column_default'],
                'primaryKey' => ($row['is_primary'] ?? false) === true || ($row['is_primary'] ?? 'f') === 't',
            ];
        }
        return $columns;
    }

    public function getTables(): array
    {
        $rows = $this->query(
            "SELECT schemaname, tablename FROM pg_tables
             WHERE schemaname NOT IN ('pg_catalog', 'information_schema')
             ORDER BY schemaname, tablename"
        );
        return array_map(
            static fn($r) => $r['schemaname'] === 'public'
                ? $r['tablename']
                : $r['schemaname'] . '.' . $r['tablename'],
            $rows
        );
    }
}
