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
 * PostgreSQL database adapter — uses PHP's ext-pgsql (pg_*) functions.
 * The extension is optional; a clear error is thrown if not installed.
 */
class PostgresAdapter implements DatabaseAdapter
{
    use CrudSqlTrait;

    /**
     * PostgreSQL returns the whole inserted row, which is how this adapter
     * captures the generated id without a second round trip.
     *
     * This is the ONE genuinely engine-specific part of building an INSERT
     * here, and the only reason PostgreSQL used to justify its own copy of the
     * whole method.
     *
     * @return string The RETURNING clause appended to a single-row INSERT
     */
    public function insertReturningClause(): string
    {
        return ' RETURNING *';
    }

    use AutocommitTrait;

    use ConnectAliasTrait;

    use SupportsAtomicBatchTrait;
    use ConnectTimeoutTrait;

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

    // Provides stripTrailingSemicolons() (v3.13.12) and splitSchema() (v3.13.14 #48).
    // This adapter referenced both helpers but never mixed the trait in, so every
    // fetch()/fetchOne()/getColumns() fatalled on PostgreSQL — undetected because
    // the PG test suite skips without a live server.
    use SqlNormalizerTrait;
    use FetchOneTrait;
    use ExecuteManyLoopTrait;

    /** @var \PgSql\Connection|resource|null */
    private mixed $db = null;
    private ?string $lastError = null;
    private bool $autoCommit;
    private int|string $lastId = 0;

    /** @var int Rows affected by the most recent write (pg_affected_rows()). */
    private int $affectedRows = 0;

    /** True between startTransaction() and commit()/rollback(). Gates the
     * reconnect so a drop INSIDE an explicit transaction surfaces instead of
     * being silently retried on a fresh link (#244). */
    private bool $inTransaction = false;

    /**
     * @param string $connectionString DSN: "host=... port=... dbname=... user=... password=..."
     *                                  or URL: "pgsql://user:pass@host:port/dbname"
     * @param bool|null $autoCommit Whether to auto-commit
     */
    public function __construct(
        #[\SensitiveParameter] private readonly string $connectionString,
        ?bool $autoCommit = null,
        private readonly string $username = '',
        #[\SensitiveParameter] private readonly string $password = '',
    ) {
        if (!function_exists('pg_connect')) {
            throw new DatabaseDriverMissing(
                'PostgresAdapter requires the ext-pgsql PHP extension. '
                . 'Install it with: sudo apt-get install php-pgsql (Debian/Ubuntu) '
                . 'or brew install php (macOS with pgsql enabled).'
            );
        }

        $envAutoCommit = \Tina4\DotEnv::getEnv('TINA4_AUTOCOMMIT');
        $this->autoCommit = $autoCommit ?? ($envAutoCommit !== null ? filter_var($envAutoCommit, FILTER_VALIDATE_BOOLEAN) : true);
        $this->open();
    }

    public function open(): void
    {
        if ($this->db !== null) {
            return;
        }

        $dsn = $this->buildDsn($this->connectionString);

        // Bound the connect (TINA4_DATABASE_CONNECT_TIMEOUT). libpq's own
        // connect_timeout covers the whole connection request, not just the TCP
        // handshake — MEASURED at 3.00s against a socket that accepts and never
        // replies, where an unbounded pg_connect() blocked past 25s.
        $timeout = $this->beginConnectTimeout();
        if (str_contains($dsn, 'connect_timeout=')) {
            // The caller put connect_timeout in their own conninfo. It is
            // theirs: do not override it, and do not claim its expiry as ours.
            $this->connectTimeoutArmed = 0;
        } elseif ($timeout > 0) {
            $dsn .= ' connect_timeout=' . $timeout;
        }

        // PGSQL_CONNECT_FORCE_NEW: without it, pg_connect() reuses one libpq
        // connection for every adapter sharing a DSN — so a pool of N adapters
        // would all share ONE connection (and closing one would break the
        // rest). Forcing a new connection makes each pooled adapter genuinely
        // independent, matching psycopg2 / node-pg / the pg gem.
        // Clear any unrelated pending warning so error_get_last() below can only
        // report THIS pg_connect's failure.
        error_clear_last();
        // Inside a readiness probe libpq's own connect_timeout cannot hold the
        // deadline: it is whole seconds with a 2-second floor. Its non-blocking
        // connect, polled against the exact remaining budget, can (ADR-0046).
        $budget = $this->connectBudget();
        $conn = $budget === null
            ? @pg_connect($dsn, PGSQL_CONNECT_FORCE_NEW)
            : $this->connectWithin($dsn, $budget);
        if ($conn === false) {
            $this->throwIfConnectTimedOut(
                'PostgresAdapter',
                self::dsnTarget($dsn),
                error_get_last()['message'] ?? ''
            );
            // Say WHY and say WHICH. "Failed to connect to PostgreSQL" on its own
            // sent 43 identical errors to a maintainer who then went looking for a
            // driver bug; the real cause was a database that did not exist, and
            // libpq had said so all along. The @ suppresses the warning but
            // error_get_last() still holds its message.
            $why = error_get_last()['message'] ?? '';
            $why = trim(preg_replace('/^pg_connect\(\):\s*/i', '', $why) ?? '');
            $this->lastError = 'Failed to connect to PostgreSQL'
                . ' [' . $this->safeDsn($dsn) . ']'
                . ($why !== '' ? ': ' . $why : '');
            throw new \RuntimeException("PostgresAdapter: {$this->lastError}");
        }

        $this->db = $conn;
    }

    public function close(): void
    {
        if ($this->db !== null) {
            pg_close($this->db);
            $this->db = null;
        }
    }

    /**
     * One `SELECT 1` round trip, bounded by $seconds; throws when the server
     * cannot answer in time (ADR-0046 readiness).
     *
     * libpq has no client-side statement timeout, and a blocking pg_query()
     * against a server that stopped answering waits for TCP to give up. The
     * probe therefore sends the query without waiting and polls the
     * connection's socket against the deadline. On expiry the connection is
     * abandoned (closed), so the next statement opens a fresh one instead of
     * reading a stale answer off this one.
     *
     * @param float $seconds The time the probe may take, connect included
     * @return void
     * @throws \RuntimeException When the server does not answer in time or the probe fails
     */
    public function readinessProbe(float $seconds): void
    {
        $deadline = hrtime(true) + (int) round($seconds * 1e9);
        // A connection the probe has to open is closed again afterwards: the
        // next statement reopens it through ensureOpen(), which also replays the
        // connect hooks on it.
        $openedHere = $this->db === null || $this->connectionIsDead();
        if ($openedHere) {
            $this->abandonConnection();
            $this->open();
        }
        try {
            $this->probeOpenConnection($seconds, $deadline);
        } finally {
            if ($openedHere) {
                $this->abandonConnection();
            }
        }
    }

    /** The bounded `SELECT 1` on the open connection (see readinessProbe()). */
    private function probeOpenConnection(float $seconds, int|float $deadline): void
    {
        $db = $this->db;
        if (@pg_connection_busy($db) || !@pg_send_query($db, 'SELECT 1')) {
            $this->abandonConnection();
            throw new \RuntimeException('PostgresAdapter: the readiness probe could not be sent');
        }
        $socket = pg_socket($db);
        while (pg_connection_busy($db)) {
            if (!self::waitForSocket($socket, $deadline, PGSQL_POLLING_READING)) {
                $this->abandonConnection();
                throw new \RuntimeException(sprintf('PostgresAdapter: no answer to the readiness probe within %.2f seconds', $seconds));
            }
            if (!@pg_consume_input($db)) {
                $this->abandonConnection();
                throw new \RuntimeException('PostgresAdapter: the connection failed during the readiness probe');
            }
        }
        $ok = false;
        while (($result = pg_get_result($db)) !== false) {
            $ok = $ok || pg_result_status($result) === PGSQL_TUPLES_OK;
        }
        if (!$ok) {
            throw new \RuntimeException('PostgresAdapter: the readiness probe failed');
        }
    }

    /**
     * Open a connection with libpq's non-blocking connect, polled against
     * $budget seconds. Returns false (with the reason in error_get_last()
     * cleared) when it fails or the budget runs out.
     *
     * @return \PgSql\Connection|resource|false
     */
    private function connectWithin(#[\SensitiveParameter] string $dsn, float $budget)
    {
        $deadline = hrtime(true) + (int) round($budget * 1e9);
        $conn = @pg_connect($dsn, PGSQL_CONNECT_FORCE_NEW | PGSQL_CONNECT_ASYNC);
        if ($conn === false) {
            return false;
        }
        while (true) {
            $state = pg_connect_poll($conn);
            if ($state === PGSQL_POLLING_OK) {
                return $conn;
            }
            if ($state === PGSQL_POLLING_FAILED || !self::waitForSocket(pg_socket($conn), $deadline, $state)) {
                $timedOut = $state !== PGSQL_POLLING_FAILED;
                @pg_close($conn);
                if ($timedOut) {
                    throw new \RuntimeException(sprintf(
                        'PostgresAdapter: connect to %s timed out after %.2f seconds (the readiness deadline)',
                        self::dsnTarget($dsn),
                        $budget
                    ));
                }
                return false;
            }
        }
    }

    /**
     * Wait until $socket is readable (or writable, while libpq is writing),
     * but never past $deadline (hrtime nanoseconds). False when time ran out.
     *
     * @param resource $socket
     */
    private static function waitForSocket($socket, int|float $deadline, int $state): bool
    {
        $left = ($deadline - hrtime(true)) / 1e9;
        if ($left <= 0) {
            return false;
        }
        $read = $state === PGSQL_POLLING_WRITING ? [] : [$socket];
        $write = $state === PGSQL_POLLING_WRITING ? [$socket] : [];
        $except = [];
        $seconds = (int) floor($left);
        $ready = @stream_select($read, $write, $except, $seconds, (int) (($left - $seconds) * 1e6));
        return $ready !== false && ($ready > 0 || hrtime(true) < $deadline);
    }

    /**
     * Links the probe gave up on while a query was still in flight, kept
     * unclosed where closing them would block (see abandonConnection()).
     *
     * @var array<int, \PgSql\Connection|resource>
     */
    private static array $parkedConnections = [];

    /**
     * Drop a connection the probe gave up on, so the next statement reconnects.
     *
     * PHP drains a link's pending results with a BLOCKING PQgetResult() before
     * it closes it, so pg_close() on a link whose server stopped answering
     * waits as long as the server does. Shutting the socket down first makes
     * libpq read end-of-file and the close return at once (MEASURED on Linux,
     * PHP 8.2: blocked past 12s without it, 0.00s with it). Windows' select()
     * does not wake on a local shutdown (MEASURED, PHP 8.4), and without
     * ext-sockets there is no shutdown to call: there the link is parked,
     * unclosed, for the rest of the process rather than blocking this request.
     */
    private function abandonConnection(): void
    {
        if ($this->db === null) {
            return;
        }
        $db = $this->db;
        $this->db = null;
        $this->hooksOwed = true;
        if (@pg_connection_busy($db)) {
            $socket = function_exists('socket_import_stream') ? @socket_import_stream(pg_socket($db)) : false;
            if ($socket === false || PHP_OS_FAMILY === 'Windows') {
                self::$parkedConnections[] = $db;
                return;
            }
            @socket_shutdown($socket, 2);
        }
        @pg_close($db);
    }

    /** The owning Database's connect hooks, replayed after a reconnect (ADR-0110). */
    private ?ConnectHooks $connectHooks = null;

    /** True from a reconnect until its connect hooks ran on the new connection. */
    private bool $hooksOwed = false;

    /**
     * Share the owning Database's connect hooks, so a reconnect replays them
     * on the new connection before any statement runs on it (ADR-0110).
     */
    public function useConnectHooks(ConnectHooks $hooks): void
    {
        $this->connectHooks = $hooks;
    }


    public function query(string $sql, array $params = []): array
    {
        $this->ensureOpen();
        $this->lastError = null;

        try {
            // pg_query_params binds positionally by $1, $2…; named placeholders
            // emitted by ORM/QueryBuilder must be translated to ? first
            // (then convertPlaceholders rewrites ? to $N).
            // With no parameters the SQL goes to the server untouched, so a `?`
            // (the jsonb operator, or one in a literal) is never rewritten.
            if (!empty($params)) {
                [$sql, $params] = \Tina4\SQLTranslator::namedToPositional($sql, $params, backslashEscapes: false);
            }
            $pgSql = empty($params) ? $sql : $this->convertPlaceholders($sql);

            $result = $this->execWithReconnect($pgSql, $params);

            if ($result === false) {
                $this->lastError = pg_last_error($this->db);
                return [];
            }

            // ext-pgsql has no automatic type map — pg_fetch_assoc() returns
            // EVERY column as a PHP string (id "1", bool 't', floats "1.5").
            // Build a name→caster map once per result so a Tina4 app on SQLite
            // (native-ish types) sees the SAME shapes on PostgreSQL, matching
            // the Python (psycopg2) and Node (node-postgres) adapters.
            $casters = $this->buildColumnCasters($result);

            $rows = [];
            while ($row = pg_fetch_assoc($result)) {
                foreach ($casters as $col => $cast) {
                    // Skip nulls — a NULL column stays null in every engine.
                    if (isset($row[$col])) {
                        $row[$col] = $cast($row[$col]);
                    }
                }
                $rows[] = $row;
            }

            pg_free_result($result);

            // Track last insert ID from RETURNING clause
            if (!empty($rows) && $this->isInsertReturning($sql)) {
                $first = reset($rows[0]);
                if ($first !== false) {
                    $this->lastId = $first;
                }
            }

            return $rows;
        } catch (\Exception $e) {
            $this->lastError = $e->getMessage();
            return [];
        }
    }

    public function fetch(string $sql, array $params = [], int $limit = 100, int $offset = 0): array
    {
        $this->ensureOpen();
        $this->lastError = null;
        // v3.13.12: strip trailing `;` before COUNT(*) wrap + LIMIT/OFFSET append.
        $sql = self::stripTrailingSemicolons($sql);

        // A write runs once: no COUNT probe, no pagination (SqlStatement::isWrite).
        if (SqlStatement::isWrite($sql)) {
            return $this->fetchWriteOnce($sql, $params, $limit, $offset);
        }

        // FAIL LOUD: query() records the driver error in error() and returns
        // []. fetch() must RAISE that instead of returning an empty result set
        // (parity with execute() and the Python master). query() clears
        // lastError on entry, so a non-null lastError after the call means the
        // statement failed.
        // The closing paren goes on its OWN LINE (wrapCountSubquery): inline, a
        // trailing `-- comment` in the user SQL comments the `)` out and the
        // probe fails on otherwise-valid SQL.
        $countSql = self::wrapCountSubquery($sql, '_count_query');
        $countResult = $this->query($countSql, $params);
        if ($this->lastError !== null) {
            throw new DatabaseException('PostgreSQL fetch() failed: ' . $this->lastError);
        }
        $total = (int)($countResult[0]['total'] ?? 0);

        // v3.13.12: $limit <= 0 means "no pagination" (fetchAll's
        // default — give me ALL rows).
        // When the user SQL already ends with its own LIMIT clause, don't
        // append a second one — `... LIMIT 1 LIMIT 100 OFFSET 0` is a PG
        // syntax error that would otherwise be swallowed into an empty
        // result.
        // NEW LINE (appendSqlClause): appended inline the cap lands inside a
        // trailing `-- comment` and is swallowed, returning the WHOLE table.
        $pagedSql = ($limit <= 0 || self::hasTrailingLimit($sql))
            ? $sql
            : self::appendSqlClause($sql, "LIMIT {$limit} OFFSET {$offset}");
        $data = $this->query($pagedSql, $params);
        if ($this->lastError !== null) {
            throw new DatabaseException('PostgreSQL fetch() failed: ' . $this->lastError);
        }

        return [
            'data' => $data,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ];
    }

    protected function engineLabel(): string
    {
        return 'PostgreSQL';
    }

    public function execute(string $sql, array $params = []): bool|DatabaseResult
    {
        $this->ensureOpen();
        $this->lastError = null;

        try {
            // pg_query_params binds positionally by $1, $2…; named placeholders
            // emitted by ORM/QueryBuilder must be translated to ? first
            // (then convertPlaceholders rewrites ? to $N).
            // With no parameters the SQL goes to the server untouched, so a `?`
            // (the jsonb operator, or one in a literal) is never rewritten.
            if (!empty($params)) {
                [$sql, $params] = \Tina4\SQLTranslator::namedToPositional($sql, $params, backslashEscapes: false);
            }
            $pgSql = empty($params) ? $sql : $this->convertPlaceholders($sql);

            $result = $this->execWithReconnect($pgSql, $params);

            if ($result === false) {
                // FAIL LOUD: capture the cause on error() AND raise — execute()
                // must never swallow a failed statement (parity with Python and
                // with fetch()/fetchOne() here).
                $this->affectedRows = 0;
                $this->lastError = pg_last_error($this->db);
                throw new DatabaseException('PostgreSQL execute() failed: ' . ($this->lastError ?: 'unknown error'));
            }

            // Rows affected by this write (0 for DDL); read before freeing.
            $this->affectedRows = (int) pg_affected_rows($result);

            $hasReturning = $this->isInsertReturning($sql);

            // Capture RETURNING id if present
            if ($hasReturning) {
                $row = pg_fetch_assoc($result);
                if ($row !== false) {
                    $first = reset($row);
                    if ($first !== false) {
                        $this->lastId = $first;
                    }
                }
            }

            pg_free_result($result);

            // For an INSERT without RETURNING, probe lastval() so getLastId()
            // works on auto-increment PKs.
            //
            // Issue #38: SELECT lastval() raises on tables with no sequence
            // (UUID, ULID, hash PKs etc.). The exception itself isn't fatal,
            // but PostgreSQL marks the whole transaction as aborted, so every
            // subsequent statement on this connection fails with
            // "current transaction is aborted" — far away from the real cause.
            //
            // Fix: wrap the probe in a SAVEPOINT. If lastval() raises, we
            // ROLLBACK TO SAVEPOINT and the outer transaction stays usable;
            // lastId just stays at its previous value. On success we RELEASE.
            if (!$hasReturning && $this->isInsert($sql)) {
                $sp = @pg_query($this->db, 'SAVEPOINT _t4_lastval_probe');
                if ($sp !== false) {
                    @pg_free_result($sp);
                    $probe = @pg_query($this->db, 'SELECT lastval()');
                    if ($probe === false) {
                        $rb = @pg_query($this->db, 'ROLLBACK TO SAVEPOINT _t4_lastval_probe');
                        if ($rb !== false) { @pg_free_result($rb); }
                    } else {
                        $row = pg_fetch_row($probe);
                        if ($row !== false && isset($row[0])) {
                            $this->lastId = $row[0];
                        }
                        pg_free_result($probe);
                        $rel = @pg_query($this->db, 'RELEASE SAVEPOINT _t4_lastval_probe');
                        if ($rel !== false) { @pg_free_result($rel); }
                    }
                }
            }

            return true;
        } catch (DatabaseException $e) {
            // Already captured + raised above — let it propagate unchanged.
            throw $e;
        } catch (\Exception $e) {
            $this->lastError = $e->getMessage();
            throw $e;
        }
    }

    public function tableExists(string $table): bool
    {
        // v3.13.14 (#48): to_regclass() resolves a (possibly schema-qualified)
        // relation name using the same rules as a FROM clause (search_path
        // included), returning NULL if absent. Pre-fix this hardcoded
        // schemaname='public' and matched the whole dotted string as a flat
        // tablename, so a table in a non-public schema was invisible.
        $rows = $this->query("SELECT to_regclass($1) AS oid", [$table]);
        return count($rows) > 0 && ($rows[0]['oid'] ?? null) !== null;
    }

    public function getColumns(string $table): array
    {
        // v3.13.14 (#48): honour a schema-qualified name; default to public.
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
                WHERE c.table_name = $1 AND c.table_schema = $2
                ORDER BY c.ordinal_position";

        $rows = $this->query($sql, [$tbl, $schema]);
        $columns = [];

        foreach ($rows as $row) {
            $columns[] = [
                'name' => $row['column_name'],
                'type' => $row['data_type'],
                'nullable' => $row['is_nullable'] === 'YES',
                'default' => $row['column_default'],
                'primaryKey' => ($row['is_primary'] ?? 'f') === 't' || ($row['is_primary'] ?? false) === true,
            ];
        }

        return $columns;
    }

    public function getTables(): array
    {
        // v3.13.14 (#48): list every user schema; public tables stay bare,
        // others are returned schema-qualified so they round-trip back through
        // tableExists()/getColumns().
        $rows = $this->query(
            "SELECT schemaname, tablename FROM pg_tables
             WHERE schemaname NOT IN ('pg_catalog', 'information_schema')
             ORDER BY schemaname, tablename"
        );
        return array_map(
            fn($r) => $r['schemaname'] === 'public'
                ? $r['tablename']
                : $r['schemaname'] . '.' . $r['tablename'],
            $rows
        );
    }

    public function lastInsertId(): int|string
    {
        return $this->lastId;
    }

    /**
     * Rows affected by the most recent write (pg_affected_rows()).
     */
    public function affectedRows(): int
    {
        return $this->affectedRows;
    }

    public function startTransaction(): void
    {
        $this->ensureOpen();
        if (@pg_query($this->db, 'BEGIN') === false) {
            $this->lastError = pg_last_error($this->db);
            throw new DatabaseException('PostgreSQL BEGIN failed: ' . $this->lastError);
        }
        $this->lastError = null;
        $this->inTransaction = true;
    }

    public function commit(): void
    {
        $this->ensureOpen();
        if (@pg_query($this->db, 'COMMIT') === false) {
            $this->lastError = pg_last_error($this->db);
            throw new DatabaseException('PostgreSQL COMMIT failed: ' . $this->lastError);
        }
        $this->lastError = null;
        $this->inTransaction = false;
    }

    public function rollback(): void
    {
        $this->ensureOpen();
        if (@pg_query($this->db, 'ROLLBACK') === false) {
            $this->lastError = pg_last_error($this->db);
            throw new DatabaseException('PostgreSQL ROLLBACK failed: ' . $this->lastError);
        }
        $this->lastError = null;
        $this->inTransaction = false;
    }

    public function error(): ?string
    {
        return $this->lastError;
    }

    /**
     * Get the underlying pg connection resource.
     */
    public function getConnection(): mixed
    {
        return $this->db;
    }

    /**
     * Get the connection string.
     */
    public function getDatabase(): string
    {
        return $this->connectionString;
    }

    // ── Private helpers ──────────────────────────────────────────────

    private function ensureOpen(): void
    {
        if ($this->db === null) {
            $this->open();
            // A reconnect whose reopen or hook replay failed left $db null: the
            // hooks are still owed to this new connection.
            $this->replayConnectHooks();
            return;
        }
        // Rebuild a link the server dropped BEFORE a statement runs on it, so a
        // prior failed reconnect does not leave every later statement failing on
        // a dead resource (#244). Never mid-transaction - there the drop surfaces.
        if (!$this->inTransaction && $this->connectionIsDead()) {
            $this->reconnect();
        }
    }

    /**
     * True when the server has dropped the link under us (failover, idle reap,
     * pg_terminate_backend). A caller-closed adapter has $db === null and is not
     * "dead" - it stays closed.
     */
    private function connectionIsDead(): bool
    {
        return $this->db !== null && @pg_connection_status($this->db) === PGSQL_CONNECTION_BAD;
    }

    /**
     * Replace a dropped link with a fresh one opened from the original connect
     * arguments. A reconnect that itself fails leaves $db === null, so the next
     * statement's ensureOpen() reopens and recovers once a server returns (#244,
     * parity with the Python master #236/#242).
     */
    private function reconnect(): void
    {
        if ($this->db !== null) {
            @pg_close($this->db);
        }
        $this->db = null;
        $this->hooksOwed = true;
        $this->open();
        \Tina4\Log::warning('PostgreSQL connection was closed by the server - reconnected.');
        $this->replayConnectHooks();
    }

    /**
     * Run the connect hooks on a connection a reconnect just opened, before any
     * statement runs on it - session state (SET, set_config) does not survive a
     * reconnect otherwise (ADR-0110). A hook that fails closes the new
     * connection again, so the next statement reconnects and replays them
     * afresh rather than running on a session without its state.
     */
    private function replayConnectHooks(): void
    {
        if (!$this->hooksOwed) {
            return;
        }
        if ($this->connectHooks !== null) {
            try {
                $this->connectHooks->run($this);
            } catch (\Throwable $e) {
                if ($this->db !== null) {
                    @pg_close($this->db);
                }
                $this->db = null;
                throw $e;
            }
        }
        $this->hooksOwed = false;
    }

    /**
     * Run a pg query, reconnecting and retrying ONCE when a dropped link - not a
     * real SQL error - made it fail, and only when no explicit transaction owns
     * the link. Returns the pg result, or false (a genuine error the caller
     * reports exactly as before).
     *
     * @param array<int|string, mixed> $params
     * @return \PgSql\Result|resource|false
     */
    private function execWithReconnect(string $pgSql, array $params)
    {
        $run = function () use ($pgSql, $params) {
            if (empty($params)) {
                return @pg_query($this->db, $pgSql);
            }
            return @pg_query_params($this->db, $pgSql, $this->flattenParams($params));
        };
        // The SERVER's transaction status, read before the statement runs (it
        // is unknown once the link is gone). A transaction opened with raw SQL
        // ("BEGIN") leaves $inTransaction false; re-running only the failed
        // statement on a new link would commit half of it (ADR-0110).
        $idle = @pg_transaction_status($this->db) === PGSQL_TRANSACTION_IDLE;
        $result = $run();
        if ($result !== false) {
            return $result;
        }
        if ($this->inTransaction || !$this->connectionIsDead()) {
            return false;
        }
        if (!$idle || !ConnectHooks::retryEnabled()) {
            // The caller sees the error; the next statement's ensureOpen()
            // reconnects and replays the connect hooks.
            return false;
        }
        $this->reconnect();
        return $run();
    }

    /**
     * The DSN with the password removed, safe to put in an exception message.
     *
     * The host/port/dbname/user are exactly what a maintainer needs to see; the
     * password is exactly what must never reach a log or a 500 body.
     *
     * Delegates to the framework's single redaction primitive. The local
     * regex it replaced matched `password=` followed by \S-star, and \S-star
     * stops at the first SPACE - so a password with a space had its TAIL survive into the
     * logged message. Measured 2026-08-02 against live PostgreSQL: a connect
     * failure with the password "s3ntinel-Pa55 word" logged
     * "password=*** word".
     */
    private function safeDsn(#[\SensitiveParameter] string $dsn): string
    {
        // The one rule also masks secret-valued options (sslpassword, an
        // api_token - ADR-0113); sslmode and the like stay readable.
        return trim(\Tina4\DatabaseUrl::redact($dsn));
    }

    /**
     * "host:port" for the connect-timeout message, read back out of the libpq
     * conninfo so both DSN forms (URL-built and caller-supplied key=value) name
     * the same target. Values may be single-quoted by {@see quoteDsnValue()}.
     *
     * @param string $dsn The conninfo string handed to pg_connect().
     * @return string The target as "host:port", using libpq's own defaults.
     */
    private static function dsnTarget(#[\SensitiveParameter] string $dsn): string
    {
        $value = static function (string $key) use ($dsn): string {
            if (!preg_match("/\b{$key}=(?:'([^']*)'|([^\s']+))/", $dsn, $matches)) {
                return '';
            }
            return ($matches[2] ?? '') !== '' ? $matches[2] : $matches[1];
        };

        return ($value('host') ?: 'localhost') . ':' . ($value('port') ?: '5432');
    }

    /**
     * Quote a value for a libpq keyword/value DSN.
     *
     * libpq ends an unquoted value at the first SPACE, and LAST-OCCURRENCE-WINS
     * for a repeated keyword - so an unescaped password is a connection-string
     * INJECTION, not a cosmetic bug. Measured 2026-08-02 against live
     * PostgreSQL 55432: the URL asked for dbname tina4_py, and the password
     * "tina4 dbname=postgres" connected to the "postgres" database instead. The
     * same mechanism reaches sslmode= (dropping TLS on a connection the
     * operator believes is encrypted), host= and hostaddr=.
     *
     * Single quotes delimit the value; inside them a backslash escapes a
     * literal backslash and a literal single quote. That is the whole libpq
     * grammar, so quoting is total - there is no character left that can end
     * the value early.
     */
    public static function quoteDsnValue(#[\SensitiveParameter] string $value): string
    {
        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
    }

    /**
     * Build a libpq-style DSN from either a URL or key=value string.
     */
    private function buildDsn(#[\SensitiveParameter] string $input): string
    {
        // Already a key=value DSN — the caller wrote it, so it is theirs to quote.
        // "keyword=" must open it: "postgres:/u:pw@h/db?sslmode=require" holds
        // an '=' too, and handed to libpq raw it came back quoted, password
        // and all, in libpq's own "missing '=' after ..." error.
        if (preg_match('/^\s*[A-Za-z_][A-Za-z0-9_]*\s*=/', $input)) {
            return $input;
        }

        // Parse URL format - the framework's one URL rule. parse_url() read
        // "postgres:/u:pw@h/db" as the PATH "/u:pw@h/db" and this method then
        // sent (and the connect error printed) dbname='u:pw@h/db'. A value
        // that is not a usable URL is refused without being echoed.
        try {
            $parts = \Tina4\DatabaseUrl::parseParts($input);
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException('PostgresAdapter: invalid connection URL - ' . $e->getMessage());
        }

        // EVERY interpolated value is quoted, not just the password: host,
        // dbname and user reach libpq the same way and inject the same way.
        $dsn = '';
        if (isset($parts['host'])) {
            $dsn .= 'host=' . self::quoteDsnValue((string)$parts['host']) . ' ';
        }
        if (isset($parts['port'])) {
            $dsn .= 'port=' . self::quoteDsnValue((string)$parts['port']) . ' ';
        }
        if (isset($parts['path'])) {
            $dbName = ltrim($parts['path'], '/');
            if ($dbName !== '') {
                $dsn .= 'dbname=' . self::quoteDsnValue($dbName) . ' ';
            }
        }

        $user = isset($parts['user']) ? urldecode($parts['user']) : $this->username;

        // ABSENT and BLANK are different, and the difference decides whether a
        // fallback may fire. A URL that spells "user:@host" states an EMPTY
        // password, so it must be sent AS an empty password; omitting the
        // keyword lets libpq fall back to PGPASSWORD / .pgpass instead.
        // Measured 2026-08-02: PGPASSWORD=tina4 with the URL
        // postgres://tina4:@192.168.88.99:55432/tina4_py CONNECTED - the same
        // .env authenticating with a password nobody put in it.
        $passwordIsSet = isset($parts['pass']) || $this->password !== '';
        $pass = isset($parts['pass']) ? urldecode($parts['pass']) : $this->password;

        if ($user !== '') {
            $dsn .= 'user=' . self::quoteDsnValue($user) . ' ';
        }
        if ($passwordIsSet) {
            $dsn .= 'password=' . self::quoteDsnValue($pass) . ' ';
        }

        // ADR-0113: the query is libpq keywords. They used to be dropped, so
        // `?sslmode=require` connected in plain text. libpq refuses a keyword
        // it does not know; Tina4 refuses the endpoint/credential ones.
        return trim($dsn . self::optionKeywords($parts['query'] ?? null));
    }

    /** The URL query as quoted libpq conninfo keywords (ADR-0113). */
    private static function optionKeywords(#[\SensitiveParameter] ?string $query): string
    {
        $conninfo = '';
        foreach (self::libpqOptions($query) as $key => $value) {
            $conninfo .= ' ' . $key . '=' . self::quoteDsnValue($value);
        }
        return $conninfo;
    }

    /**
     * Keywords that belong in the URL itself. libpq would let a query
     * `password=` or `dbname=` silently override the URL (last one wins);
     * Tina4 refuses them so the URL's credential precedence holds.
     */
    private const URL_ONLY_KEYWORDS = ['host', 'hostaddr', 'port', 'dbname', 'user', 'password', 'passfile', 'service'];

    /**
     * A postgres URL's query as libpq keywords (ADR-0113), shared by the
     * ext-pgsql and pdo_pgsql adapters. Any libpq keyword passes through -
     * libpq validates it - except the URL-only ones; a repeated key, or a
     * malformed escape, is refused. Nothing here echoes a value.
     *
     * @param string|null $query The URL query, without '?'
     * @return array<string, string>
     * @throws \InvalidArgumentException
     */
    public static function libpqOptions(#[\SensitiveParameter] ?string $query): array
    {
        $options = \Tina4\DatabaseUrl::queryOptions($query);
        \Tina4\DatabaseUrl::refuseRepeatedOptions($options);
        $keywords = [];
        foreach ($options as $key => $values) {
            $key = (string) $key;
            if (in_array($key, self::URL_ONLY_KEYWORDS, true)) {
                throw new \InvalidArgumentException(
                    "DatabaseUrl: option '{$key}' is not allowed in the query for postgres (set it in the URL itself)"
                );
            }
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) !== 1) {
                // Not a libpq keyword shape, and it would be interpolated
                // unquoted into the conninfo string.
                throw new \InvalidArgumentException("DatabaseUrl: unsupported option '{$key}' for postgres (supported: libpq connection keywords)");
            }
            $keywords[$key] = $values[0];
        }
        return $keywords;
    }

    /**
     * Rewrite `?` placeholders to PostgreSQL's `$1, $2, ...`.
     *
     * Only placeholders in SQL code are rewritten - never a `?` inside a string
     * literal (including E'...' and $$...$$), a quoted identifier or a comment
     * ({@see \Tina4\SQLTranslator::mapSqlCode()}). SQL that already uses `$N`
     * placeholders in its code is returned unchanged.
     */
    private function convertPlaceholders(string $sql): string
    {
        $hasDollarPlaceholders = false;
        \Tina4\SQLTranslator::mapSqlCode($sql, static function (string $code) use (&$hasDollarPlaceholders): string {
            $hasDollarPlaceholders = $hasDollarPlaceholders || preg_match('/\$\d+/', $code) === 1;
            return $code;
        });
        if ($hasDollarPlaceholders) {
            return $sql;
        }

        return \Tina4\SQLTranslator::replacePlaceholders($sql, static fn(int $ordinal): string => '$' . ($ordinal + 1));
    }

    /**
     * Flatten associative or indexed params to a simple indexed array.
     *
     * ext-pgsql sends every parameter as a NUL-terminated text value, so a byte
     * string would reach the server cut at its first NUL (a payload led by 0x00
     * stored as zero bytes). A binary string goes as bytea hex input (`\x..`)
     * instead, the text form the server decodes back to the same bytes; this
     * is what psycopg2 sends for a Python bytes value.
     *
     * @param array<int|string, mixed> $params The bound parameter values.
     * @return array<int, mixed> The positional values pg_query_params() takes.
     */
    private function flattenParams(array $params): array
    {
        $values = [];
        foreach ($params as $value) {
            $values[] = is_string($value) && self::isBinaryString($value) ? '\\x' . bin2hex($value) : $value;
        }
        // PostgreSQL has a native BOOLEAN; ext-pgsql sends params as text and
        // stringifies PHP `false` to '' — which PG rejects ("invalid input
        // syntax for type boolean"). Bind booleans as 't'/'f' so they
        // round-trip. (Top-level scalars only — IN-clause arrays pass through.)
        return self::normalizeBoolParams($values, nativeBoolean: true);
    }

    /**
     * Check if a SQL statement is an INSERT with RETURNING.
     */
    private function isInsertReturning(string $sql): bool
    {
        return $this->isInsert($sql) && (bool)preg_match('/\bRETURNING\b/i', $sql);
    }

    /**
     * Check if a SQL statement is an INSERT.
     */
    private function isInsert(string $sql): bool
    {
        return (bool)preg_match('/^\s*INSERT\b/i', $sql);
    }

    /**
     * Build a per-result map of column name → value caster.
     *
     * ext-pgsql returns every column as a PHP string. We inspect each
     * field's PostgreSQL type once (via pg_field_type) and pre-compute a
     * cheap closure that coerces the cell to the native PHP type the other
     * Tina4 frameworks (Python/psycopg2, Node/node-postgres) and SQLite3
     * return. Computing the casters once per result — not per cell — keeps
     * the fetch loop tight.
     *
     * Type map (must-fix conversions are int + bool — they break `===` and
     * boolean logic):
     *   int2/int4/int8           → int
     *   bool                     → bool   ('t' → true, 'f' → false)
     *   float4/float8/numeric    → float  (numeric may lose precision; float
     *                                       is accepted for parity — see report)
     *   bytea                    → raw bytes (unescaped, unchanged behaviour)
     *   everything else          → left as string (text/varchar/uuid/json/
     *                                       jsonb/timestamp/date/time/…)
     *
     * Columns left as strings cost nothing: they get no entry in the map, so
     * the fetch loop never touches them.
     *
     * @param \PgSql\Result|resource $result A pg_query[_params] result handle
     * @return array<string, callable(string):mixed>
     */
    private function buildColumnCasters($result): array
    {
        $casters = [];
        $numFields = pg_num_fields($result);

        for ($i = 0; $i < $numFields; $i++) {
            $name = pg_field_name($result, $i);
            $type = pg_field_type($result, $i);

            $caster = match ($type) {
                // Integers: int2 (smallint), int4 (integer/serial),
                // int8 (bigint/bigserial). bigint can exceed PHP_INT_MAX on
                // 32-bit builds — (int) is correct on 64-bit, which is the
                // only supported target.
                'int2', 'int4', 'int8' => static fn(string $v): int => (int) $v,

                // Booleans: PG hands back 't' / 'f'.
                'bool' => static fn(string $v): bool => $v === 't',

                // Floating point + arbitrary-precision numeric. numeric is
                // cast to float for parity with psycopg2/node-postgres default
                // shapes; this can lose precision on very large/precise values
                // (documented as a known minor diff).
                'float4', 'float8', 'numeric' => static fn(string $v): float => (float) $v,

                // Binary: PG returns hex-escaped (\x…) strings via
                // pg_fetch_assoc — unescape to raw bytes (pre-existing
                // behaviour, now folded into the single caster pass).
                'bytea' => static fn(string $v): string => pg_unescape_bytea($v),

                // text / varchar / char / uuid / json / jsonb / timestamp /
                // timestamptz / date / time / interval / etc. → leave as
                // string. json/jsonb stay raw strings (caller decodes if it
                // wants an array). timestamps stay strings — conventional in
                // PHP and what SQLite returns too.
                default => null,
            };

            if ($caster !== null) {
                $casters[$name] = $caster;
            }
        }

        return $casters;
    }
}
