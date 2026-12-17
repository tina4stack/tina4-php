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

use Tina4\DatabaseUrl;

/**
 * Database wrapper that provides a consistent API matching Python/Ruby conventions.
 *
 * Can be used as:
 *   - Database::create($url)  — static factory (returns Database instance)
 *   - new Database($url)      — constructor
 *   - Database::fromEnv()     — from TINA4_DATABASE_URL env var
 *
 * All methods delegate to the internal DatabaseAdapter.
 *
 * Supported schemes:
 *   sqlite              => SQLite3Adapter
 *   postgres, postgresql => PostgresAdapter
 *   mysql               => MySQLAdapter
 *   mssql, sqlserver     => MSSQLAdapter
 *   firebird            => FirebirdAdapter
 *   mongodb, pymongo    => MongoDBAdapter
 *   odbc                => ODBCAdapter
 */
class Database implements DatabaseAdapter
{
    /** @var array<string, class-string<DatabaseAdapter>> Maps scheme to adapter class */
    private const ADAPTER_MAP = [
        'sqlite' => SQLite3Adapter::class,
        'postgres' => PostgresAdapter::class,
        'postgresql' => PostgresAdapter::class,
        'pgsql' => PostgresAdapter::class,
        'mysql' => MySQLAdapter::class,
        'mssql' => MSSQLAdapter::class,
        'sqlserver' => MSSQLAdapter::class,
        'firebird' => FirebirdAdapter::class,
        'mongodb' => MongoDBAdapter::class,
        'pymongo' => MongoDBAdapter::class,
        'odbc' => ODBCAdapter::class,
    ];

    /** @var DatabaseAdapter The underlying database adapter (single-connection mode) */
    private ?DatabaseAdapter $adapter = null;

    /** @var array<int, \WeakReference<self>> Every live Database, probed by the readiness check. */
    private static array $liveDatabases = [];

    /** Closed by close(): the readiness check no longer probes it. */
    private bool $readinessClosed = false;

    /**
     * The process whose connections $adapter and $pool hold (ADR-0074).
     *
     * The built-in server forks: a child per request (TINA4_SERVE_FORK) or a
     * pool of workers. A connection opened before the fork - the app's
     * database, opened at boot by startup migrations - came through it as the
     * SAME server session in every process, so request B's statement ran inside
     * request A's open transaction and A's rollback undid B's committed write
     * (tina4-nodejs#231, reproduced here on PostgreSQL and MySQL). A process
     * that finds connections opened by another pid leaves them and opens its own.
     */
    private int $connectionsPid = 0;

    /**
     * Connections a forked process inherited and left. Held, never closed and
     * never used: closing one sends the engine's terminate message on the
     * session the parent still owns.
     *
     * @var list<DatabaseAdapter>
     */
    private static array $inheritedConnections = [];

    /** @var DatabaseAdapter[] Connection pool (pooled mode) */
    private array $pool = [];

    /** @var int Pool size (0 = single connection) */
    private int $poolSize = 0;

    /** Connect hooks, shared with every adapter this Database opens (ADR-0110). */
    private ConnectHooks $connectHooks;

    /** @var int Round-robin index for pool rotation */
    private int $poolIndex = 0;

    /** @var int Rows affected by the most recent execute() (0 for DDL/SELECT). */
    private int $affectedRows = 0;

    /**
     * The key an execute() of a write with RETURNING / OUTPUT handed back. Such a
     * statement runs through the adapter's query(), which records no last id, so
     * lastInsertId() answers from here until the next execute(). Null otherwise.
     */
    private int|string|null $returnedId = null;

    /**
     * @var DatabaseAdapter|null Adapter pinned to the current transaction.
     *
     * With pooling enabled, ordinary calls round-robin through the pool.
     * Inside a transaction, however, all calls must land on the SAME
     * adapter — otherwise startTransaction(), execute() and commit()
     * each rotate to a different connection and the transaction is
     * meaningless (executes autocommit on whatever adapter they hit;
     * the final commit lands on yet another adapter that has nothing
     * to commit; rollback() is silently no-op'd).
     *
     * A shared Database may be used by native Fibers or Swoole coroutines.
     * Each execution context has its own transaction/operation state, and
     * the pool owns exclusive leases until terminal commit/rollback.
     */
    private ?\WeakMap $fiberContexts = null;
    private array $coroutineContexts = [];
    private ?object $mainContext = null;
    /** @var array<int, object> Exclusive execution-context owners of pool slots. */
    private array $poolOwners = [];

    /**
     * @var int Explicit-transaction depth counter (DB-contract C, v3.13.37).
     *
     * startTransaction() increments; commit()/rollback() decrement. A second
     * startTransaction() on a connection that's already mid-transaction is a
     * nested begin — most engines silently commit or no-op an inner BEGIN,
     * leaving the connection mid-transaction with the caller none the wiser.
     * We keep this depth counter and log a warning instead of silently
     * re-beginning; the inner commit just unwinds the depth, the OUTER commit
     * is the real one. Parity with Python's _tx_local.depth.
     */


    /**
     * @var bool Whether the current pin came from an explicit startTransaction()
     *           (vs an internal pin like getNextId's). getNextId's SQLite path
     *           must NOT open a nested BEGIN IMMEDIATE while a user transaction
     *           is open on the same connection.
     */


    /** @var string Connection URL for lazy pool creation */
    private string $url;

    /** @var bool|null Auto-commit setting for pool connections */
    private ?bool $autoCommit;
    private ?string $lastError = null;

    /**
     * Cache of introspected primary-key columns, keyed by table name.
     *
     * @var array<string, array<int, string>>
     */
    private array $pkCache = [];

    /** @var string Username for pool connections */
    private string $dbUsername;

    /** @var string Password for pool connections */
    private string $dbPassword;

    /**
     * Create a new Database wrapper instance.
     *
     * @param string $url Connection URL (e.g. "sqlite::memory:", "postgres://user:pass@host/db")
     * @param bool|null $autoCommit Override auto-commit setting
     * @param string $username Database username
     * @param string $password Database password
     * @param int $pool Number of pooled connections (0 = single connection, N>0 = round-robin pool)
     */
    public function __construct(#[\SensitiveParameter] string $url, ?bool $autoCommit = null, string $username = '', #[\SensitiveParameter] string $password = '', int $pool = 0)
    {
        $this->url = $url;
        $this->autoCommit = $autoCommit;
        $this->connectionsPid = (int) getmypid();
        $this->dbUsername = $username;
        $this->dbPassword = $password;
        $this->connectHooks = new ConnectHooks();

        // TINA4_DB_POOL: env-level default for the connection pool size.
        // The constructor arg wins when explicitly nonzero; otherwise the env
        // is consulted, falling back to 0 (single connection).
        if ($pool === 0) {
            $envPool = \Tina4\DotEnv::getEnv('TINA4_DB_POOL');
            if ($envPool !== null && $envPool !== '' && (int) $envPool > 0) {
                $pool = (int) $envPool;
            }
        }
        $this->poolSize = $pool;

        if ($pool > 0) {
            // Pooled mode — adapters created lazily via getPooledAdapter()
            $this->pool = array_fill(0, $pool, null);
        } else {
            // Single-connection mode — current behavior
            $this->adapter = $this->openAdapter();
        }

        // An opened database is an ACTIVATED dependency, so it gates readiness
        // by default (ADR-0046 decision D). close() takes it out of the probe;
        // Readiness::unregister('database') downgrades it for good.
        self::$liveDatabases[spl_object_id($this)] = \WeakReference::create($this);
        \Tina4\Readiness::registerFramework('database', [self::class, 'readinessCheck']);
    }

    /**
     * The framework `database` readiness check (ADR-0046): probe every open
     * Database in this process with its engine's cheapest non-mutating
     * statement. A closed Database is not probed.
     *
     * Each probe is held to the readiness deadline by the DRIVER's own
     * timeouts (connect and statement), the only bound a blocking call inside
     * a C driver obeys - PHP cannot interrupt it.
     *
     * @return bool True when every open database answered
     * @throws \Throwable The first probe failure; Readiness reports it as error without its text
     */
    public static function readinessCheck(): bool
    {
        foreach (self::$liveDatabases as $id => $reference) {
            $database = $reference->get();
            if ($database === null) {
                unset(self::$liveDatabases[$id]);
                continue;
            }
            if (!$database->readinessClosed) {
                $database->readinessProbe();
            }
        }
        return true;
    }

    /**
     * One non-mutating round trip on a leased connection, held to the readiness
     * budget; throws on failure.
     *
     * A connection that fails the probe is closed and dropped from the pool, so
     * the next borrower opens a fresh one instead of re-drawing a dead socket.
     * A connection the probe had to OPEN is dropped too: it was opened with the
     * driver's timeouts cut to the readiness budget, which must never serve an
     * application query.
     *
     * @return void
     * @throws \Throwable When the database cannot answer in time
     */
    public function readinessProbe(): void
    {
        $this->executionContext(); // a forked child leaves its parent's connections first
        $before = $this->poolSize > 0 ? $this->pool : [$this->adapter];
        $lease = $this->borrowAdapter();
        $raw = $lease instanceof CachedDatabase ? $lease->getAdapter() : $lease;
        $seconds = \Tina4\Readiness::remainingSeconds() ?? \Tina4\Health::currentTimeout();
        try {
            if (method_exists($raw, 'readinessProbe')) {
                $raw->readinessProbe($seconds);
            } else {
                $raw->fetchOne('SELECT 1');
            }
        } catch (\Throwable $e) {
            $this->returnAdapter($lease, true);
            throw $e;
        }
        $this->returnAdapter($lease, !in_array($lease, $before, true));
    }

    /**
     * Create a Database instance from a connection URL string.
     *
     * @param string $url Connection URL (e.g. "sqlite::memory:", "postgres://user:pass@host/db")
     * @param bool|null $autoCommit Override auto-commit setting
     * @param string $username Database username
     * @param string $password Database password
     * @param int $pool Number of pooled connections (0 = single, N>0 = round-robin pool)
     * @return self
     * @throws \InvalidArgumentException If the URL scheme is unsupported
     * @throws \RuntimeException If the required PHP extension is missing
     */
    public static function create(#[\SensitiveParameter] string $url, ?bool $autoCommit = null, string $username = '', #[\SensitiveParameter] string $password = '', int $pool = 0): self
    {
        return new self($url, $autoCommit, $username, $password, $pool);
    }


    /**
     * Create a Database instance from the TINA4_DATABASE_URL environment variable.
     *
     * @param string $envKey Environment variable name (default: TINA4_DATABASE_URL)
     * @param bool|null $autoCommit Override auto-commit setting
     * @return self|null Null if the env var is not set
     */
    public static function fromEnv(string $envKey = 'TINA4_DATABASE_URL', ?bool $autoCommit = null, int $pool = 0): ?self
    {
        $url = \Tina4\DotEnv::getEnv($envKey);

        if ($url === null || $url === '') {
            return null;
        }

        $username = \Tina4\DotEnv::getEnv('TINA4_DATABASE_USERNAME') ?? '';
        $password = \Tina4\DotEnv::getEnv('TINA4_DATABASE_PASSWORD') ?? '';

        return new self($url, $autoCommit, $username, $password, $pool);
    }

    /**
     * Get the next adapter — from pool (round-robin) or single connection.
     *
     * If a transaction is in progress, returns the pinned adapter so that
     * startTransaction(), every execute(), and the final commit/rollback
     * all run on the same connection. Without this, pool>0 silently breaks
     * atomicity (rollback no-ops, executes autocommit on rotated adapters).
     *
     * @return DatabaseAdapter
     */
    private function executionContext(): object
    {
        // Every lease and pin starts here, so this is where a forked process
        // first notices it is holding its parent's connections.
        if ($this->connectionsPid !== (int) getmypid()) {
            $this->leaveInheritedConnections();
        }
        $make = static fn() => (object) ['pinnedAdapter' => null, 'txDepth' => 0,
            'insideExplicitTransaction' => false, 'operationAdapter' => null];
        // Fibers are native execution contexts; their objects avoid recycled IDs.
        if (($fiber = \Fiber::getCurrent()) !== null) {
            $this->fiberContexts ??= new \WeakMap();
            return $this->fiberContexts[$fiber] ??= $make();
        }
        foreach (['Swoole\\Coroutine', 'OpenSwoole\\Coroutine'] as $class) {
            if (class_exists($class, false) && ($id = $class::getCid()) >= 0) {
                return $this->coroutineContexts[$class . ':' . $id] ??= $make();
            }
        }
        return $this->mainContext ??= $make();
    }

    private function borrowAdapter(): DatabaseAdapter
    {
        $size = max(1, $this->poolSize);
        for ($i = 0; $i < $size; $i++) {
            $idx = $this->poolIndex;
            $this->poolIndex = ($idx + 1) % $size;
            if (isset($this->poolOwners[$idx])) {
                continue;
            }
            // Reserve before connecting: an async driver can yield here.
            $this->poolOwners[$idx] = $this->executionContext();
            try {
                if ($this->poolSize === 0) {
                    $this->adapter ??= $this->openAdapter();
                    return $this->adapter;
                }
                if ($this->pool[$idx] === null) {
                    $this->pool[$idx] = $this->openAdapter();
                }
                return $this->pool[$idx];
            } catch (\Throwable $e) {
                unset($this->poolOwners[$idx]);
                throw $e;
            }
        }
        throw new \RuntimeException('Database connection pool exhausted');
    }

    /**
     * Open a connection for this Database: the adapter shares the connect
     * hooks (so its own reconnect replays them) and runs them now, before any
     * statement does.
     */
    private function openAdapter(): DatabaseAdapter
    {
        $adapter = self::createAdapter($this->url, $this->autoCommit, $this->dbUsername, $this->dbPassword);
        if (method_exists($adapter, 'useConnectHooks')) {
            $adapter->useConnectHooks($this->connectHooks);
        }
        $this->connectHooks->run($adapter);
        return self::wrapWithCache($adapter, $this->url);
    }

    /**
     * Run $hook($adapter) on every open connection, on each new one, and on
     * each connection an adapter re-opens after the server dropped it - before
     * any statement runs on it (ADR-0110, tina4-python#337). Use it to restore
     * session state a reconnect would otherwise lose: SET search_path,
     * set_config(..., false). State that changes per request cannot be a hook:
     * set TINA4_DB_RECONNECT_RETRY=false and restore it yourself.
     *
     * @param callable(DatabaseAdapter): mixed $hook
     */
    public function addConnectHook(callable $hook): void
    {
        $this->connectHooks->add($hook);
        $open = $this->poolSize > 0 ? $this->pool : [$this->adapter];
        foreach ($open as $adapter) {
            if ($adapter === null) {
                continue;
            }
            $hook($adapter instanceof CachedDatabase ? $adapter->getAdapter() : $adapter);
        }
    }

    /**
     * In a forked process: stop using every connection the parent opened, so
     * the next borrow opens this process's own. The parent's leases and
     * transaction pins mean nothing here either.
     *
     * SQLite is kept: its connection is a file handle, not a server session, so
     * no two processes can share a transaction through it, and an in-memory
     * database exists only in that handle (dropping it would empty the
     * database the child was forked with).
     */
    private function leaveInheritedConnections(): void
    {
        $this->connectionsPid = (int) getmypid();
        $this->poolOwners = [];
        $this->fiberContexts = null;
        $this->coroutineContexts = [];
        $this->mainContext = null;
        $leave = static function (?DatabaseAdapter $adapter): bool {
            if ($adapter === null) {
                return false;
            }
            $raw = $adapter instanceof CachedDatabase ? $adapter->getAdapter() : $adapter;
            if ($raw instanceof SQLite3Adapter || $raw instanceof PdoSqliteAdapter) {
                return false;
            }
            self::$inheritedConnections[] = $adapter;
            return true;
        };
        if ($this->poolSize > 0) {
            foreach ($this->pool as $idx => $adapter) {
                if ($leave($adapter)) {
                    $this->pool[$idx] = null;
                }
            }
        } elseif ($leave($this->adapter)) {
            $this->adapter = null;
        }
    }

    private function returnAdapter(DatabaseAdapter $adapter, bool $discard = false): void
    {
        $candidates = $this->poolSize > 0 ? $this->pool : [$this->adapter];
        foreach ($candidates as $idx => $candidate) {
            $raw = $candidate instanceof CachedDatabase ? $candidate->getAdapter() : $candidate;
            if ($adapter !== $candidate && $adapter !== $raw) {
                continue;
            }
            if (($this->poolOwners[$idx] ?? null) !== $this->executionContext()) {
                throw new \LogicException('Adapter is not leased by this execution context');
            }
            if ($discard) {
                try { $candidate->close(); } catch (\Throwable) {}
                if ($this->poolSize > 0) {
                    $this->pool[$idx] = null;
                } else {
                    $this->adapter = null;
                }
            }
            unset($this->poolOwners[$idx]);
            return;
        }
        throw new \LogicException('Adapter does not belong to this pool');
    }

    private function getNextAdapter(): DatabaseAdapter
    {
        $state = $this->executionContext();
        if ($state->pinnedAdapter !== null) {
            return $state->pinnedAdapter;
        }
        if ($state->operationAdapter !== null) {
            return $state->operationAdapter;
        }
        // Non-owning metadata getter: never expose another context's lease.
        $adapter = $this->borrowAdapter();
        $this->returnAdapter($adapter);
        return $adapter;
    }

    private function enterOperation(): ?DatabaseAdapter
    {
        $state = $this->executionContext();
        if ($state->pinnedAdapter !== null || $state->operationAdapter !== null) {
            return null;
        }
        return $state->operationAdapter = $this->borrowAdapter();
    }

    private function leaveOperation(?DatabaseAdapter $adapter, bool $failed): void
    {
        if ($adapter === null) { return; }
        $state = $this->executionContext();
        $state->operationAdapter = null;
        if ($state->pinnedAdapter === $adapter) { return; }
        $discard = false;
        if ($failed) {
            try { $adapter->rollback(); } catch (\Throwable) { $discard = true; }
        }
        $this->returnAdapter($adapter, $discard);
    }

    /**
     * Run a single delegating operation inside an adapter lease. Borrows an
     * adapter for the call, returns it afterwards, and rolls it back if the
     * operation raised — the exact bracket every simple facade getter shares.
     *
     * The per-row hot paths (query/fetch/execute/insert/update/delete) keep
     * their brackets inline: they carry extra work (caching, id capture) and
     * must not pay a closure allocation per call.
     *
     * @param callable $operation The delegating call to run under the lease
     */
    private function withOperation(callable $operation): mixed
    {
        $lease = $this->enterOperation();
        $operationFailed = false;
        try {
            return $operation();
        } catch (\Throwable $e) {
            $operationFailed = true;
            throw $e;
        } finally {
            $this->leaveOperation($lease, $operationFailed);
        }
    }

    private function releaseTransaction(bool $discard = false): void
    {
        $state = $this->executionContext();
        $adapter = $state->pinnedAdapter;
        $state->pinnedAdapter = null;
        $state->insideExplicitTransaction = false;
        $state->txDepth = 0;
        if ($adapter !== null && $state->operationAdapter !== $adapter) {
            $this->returnAdapter($adapter, $discard);
        }
    }

    /**
     * Get the underlying DatabaseAdapter for driver-specific operations.
     *
     * Returns the RAW driver adapter (e.g. SQLite3Adapter), unwrapping the
     * transparent query-cache decorator if present. This matches Python's
     * Database.get_adapter(), whose query cache lives inside the Database
     * class rather than in a wrapper — callers reaching for getAdapter()
     * want the real driver (getDatabase(), driver-specific methods, etc.),
     * not the cache shell. Cached reads/writes still flow through the
     * wrapper via the internal getNextAdapter().
     *
     * With pooling enabled, returns the next adapter via round-robin.
     *
     * @return DatabaseAdapter
     */
    public function getAdapter(): DatabaseAdapter
    {
        $adapter = $this->getNextAdapter();
        if ($adapter instanceof CachedDatabase) {
            return $adapter->getAdapter();
        }
        return $adapter;
    }

    /**
     * Get pool size (0 = single connection mode).
     */
    public function poolSize(): int
    {
        return $this->poolSize;
    }

    /**
     * Alias for poolSize() — returns total pool size (0 = single connection mode).
     */
    public function size(): int
    {
        return $this->poolSize;
    }

    /**
     * Get the number of active (created) connections in the pool.
     */
    public function activeCount(): int
    {
        if ($this->poolSize === 0) {
            return $this->adapter !== null ? 1 : 0;
        }
        return count(array_filter($this->pool, fn($a) => $a !== null));
    }

    /**
     * Borrow the next adapter from the pool (round-robin).
     *
     * In PHP, connections are persistent objects in the pool array.
     * checkout() returns the next available adapter, lazily creating it if needed.
     * Call checkin() when done to signal the connection is available again.
     *
     * @return DatabaseAdapter
     */
    public function checkout(): DatabaseAdapter
    {
        $adapter = $this->borrowAdapter();
        return $adapter instanceof CachedDatabase ? $adapter->getAdapter() : $adapter;
    }

    /**
     * Return a borrowed adapter to the pool.
     *
     * Only the execution context that checked out the adapter may return it.
     * Transaction leases belong to commit/rollback, not an explicit borrower.
     *
     * @param DatabaseAdapter $adapter The adapter previously returned by checkout()
     */
    public function checkin(DatabaseAdapter $adapter): void
    {
        $pin = $this->executionContext()->pinnedAdapter;
        $rawPin = $pin instanceof CachedDatabase ? $pin->getAdapter() : $pin;
        if ($adapter === $pin || $adapter === $rawPin) {
            throw new \LogicException('Cannot check in an active transaction');
        }
        $this->returnAdapter($adapter);
    }

    /**
     * Close all pooled (or single) connections and release resources.
     *
     * After calling closeAll() the instance should not be used further
     * unless connections are re-established.
     */
    public function closeAll(): void
    {
        $this->close();
    }

    // -------------------------------------------------------------------------
    // Query methods
    // -------------------------------------------------------------------------

    /**
     * Execute a query with parameter binding and return results.
     *
     * @param string $sql SQL query
     * @param array<mixed> $params Bound parameters
     * @return array<int, array<string, mixed>> Array of associative arrays
     */
    public function query(string $sql, array $params = []): array
    {
        $lease = $this->enterOperation();
        $operationFailed = false;
        try {
            return $this->getNextAdapter()->query($sql, $params);
        } catch (\Throwable $e) {
            $operationFailed = true;
            throw $e;
        } finally {
            $this->leaveOperation($lease, $operationFailed);
        }
    }

    /**
     * Fetch results with pagination.
     *
     * Returns a DatabaseResult object that supports iteration, counting,
     * array access, and JSON serialisation.
     *
     * @param string $sql SQL query
     * @param array<mixed> $params Bound parameters
     * @param int $limit Max rows to return
     * @param int $offset Starting offset
     * @param bool $noCache When true, bypass the query cache for this call —
     *   no lookup, no store — and run straight against the connection. Default
     *   false preserves caching. Parity with Python Database.fetch(no_cache=).
     * @return DatabaseResult
     */
    public function fetch(string $sql, array $params = [], int $limit = 100, int $offset = 0, bool $noCache = false): DatabaseResult
    {
        $lease = $this->enterOperation();
        $operationFailed = false;
        try {
            $adapter = $this->getNextAdapter();

            // FAIL LOUD (v3.13.37, DB-contract A): the adapter's fetch() RAISES on a
            // bad statement (no swallow-to-empty-result). Mirror the Python master's
            // _fetch_direct: clear lastError on success, and on a SQL error capture
            // the cause on getError() — preferring the adapter's own error message
            // (set in its error path) over the str() of the exception — BEFORE the
            // re-raise. Engines that don't expose their own lastError still get a
            // populated getError() via $e->getMessage().
            try {
                $raw = $adapter instanceof CachedDatabase
                    ? $adapter->fetch($sql, $params, $limit, $offset, $noCache)
                    : $adapter->fetch($sql, $params, $limit, $offset);
                $this->lastError = null;
            } catch (\Throwable $e) {
                $this->lastError = $adapter->error() ?: ($e->getMessage() ?: $this->lastError);
                throw $e;
            }

            $records = $raw['data'] ?? [];
            $columns = !empty($records) ? array_keys($records[0]) : [];
            $total   = $raw['total'] ?? count($records);

            return new DatabaseResult(
                records: $records,
                columns: $columns,
                count:   $total,
                limit:   $limit,
                offset:  $offset,
                adapter: $adapter,
                sql:     $sql,
            );
        } catch (\Throwable $e) {
            $operationFailed = true;
            throw $e;
        } finally {
            $this->leaveOperation($lease, $operationFailed);
        }
    }

    /**
     * Fetch rows and return the records array directly.
     *
     * Symmetric with `fetchOne()`. For the common case where you just want
     * the rows and don't need the `DatabaseResult` metadata (count, limit,
     * offset, sql, error, last_id), this is one less attribute access than
     * `fetch(...)->records`.
     *
     *     $rows = $db->fetchAll("SELECT * FROM users WHERE active = ?", [1]);
     *     foreach ($rows as $row) {
     *         echo $row['name'], PHP_EOL;
     *     }
     *
     * Returns `[]` (not `null`) when no rows match. Cross-framework parity
     * with Python `db.fetch_all()`, Ruby `db.fetch_all`, and Node
     * `db.fetchAll()`.
     *
     * v3.13.12: default `$limit` is **0** (no truncation) — the method
     * name says `fetchAll`, so it returns all matching rows. Pre-v3.13.12
     * silently truncated to 100. Pass an explicit `$limit` to cap.
     *
     * `$noCache=true` bypasses the query cache for this one call (see fetch()).
     */
    public function fetchAll(string $sql, array $params = [], int $limit = 0, int $offset = 0, bool $noCache = false): array
    {
        $lease = $this->enterOperation();
        $operationFailed = false;
        try {
            return $this->fetch($sql, $params, $limit, $offset, $noCache)->records;
        } catch (\Throwable $e) {
            $operationFailed = true;
            throw $e;
        } finally {
            $this->leaveOperation($lease, $operationFailed);
        }
    }

    /**
     * Run a query and return the first row or null.
     *
     * @param string $sql SQL query
     * @param array<mixed> $params Bound parameters
     * @param bool $noCache When true, bypass the query cache for this call (see fetch()).
     * @return array<string, mixed>|null
     */
    public function fetchOne(string $sql, array $params = [], bool $noCache = false): ?array
    {
        $lease = $this->enterOperation();
        $operationFailed = false;
        try {
            $adapter = $this->getNextAdapter();

            // FAIL LOUD (v3.13.37, DB-contract A): fetchOne() used to call the
            // adapter directly, so a SQL error raised (good) but getError() stayed
            // null — the public API couldn't read the cause. Route it through the
            // same error-capturing path fetch() uses: clear lastError on success,
            // and on a SQL error capture the cause (adapter->error() preferred over
            // the exception message) BEFORE the re-raise. Because it raises before
            // the CachedDatabase wrapper can store the result, a buried failure can
            // never be cached. Mirrors the Python master's _fetch_one_direct.
            try {
                $result = $adapter instanceof CachedDatabase
                    ? $adapter->fetchOne($sql, $params, $noCache)
                    : $adapter->fetchOne($sql, $params);
                $this->lastError = null;
                return $result;
            } catch (\Throwable $e) {
                $this->lastError = $adapter->error() ?: ($e->getMessage() ?: $this->lastError);
                throw $e;
            }
        } catch (\Throwable $e) {
            $operationFailed = true;
            throw $e;
        } finally {
            $this->leaveOperation($lease, $operationFailed);
        }
    }

    /**
     * Execute a DDL or data manipulation statement (no result set).
     *
     * FAIL LOUD contract (parity with the Python master and with this
     * framework's own fetch()/fetchOne()): on a SQL error — bad statement,
     * constraint violation, dead/aborted connection, missing driver — this
     * sets getError() AND RAISES a {@see DatabaseException} (or lets a driver
     * exception propagate). It never returns false. On SUCCESS it returns a
     * DatabaseResult holding the rows of any statement that produces them -
     * SELECT, WITH ... SELECT, a write with RETURNING (SQL Server: OUTPUT), a
     * CALL/EXEC - run once, with no COUNT probe and no pagination; and true
     * for a write or DDL that produces none. Always truthy.
     *
     * Callers that need a bool must wrap this in try/catch (see ORM::save(),
     * ORM::createTable(), Migration::migrate(), DevAdmin + MCP database tools).
     *
     * @param string $sql SQL statement
     * @param array<mixed> $params Bound parameters
     * @return true|DatabaseResult True for writes, DatabaseResult for RETURNING/stored proc
     * @throws DatabaseException When the statement fails (cause on getError()).
     */
    public function execute(string $sql, array $params = []): bool|DatabaseResult
    {
        $lease = $this->enterOperation();
        $operationFailed = false;
        try {
            $adapter = $this->getNextAdapter();

            // A statement that produces rows - a query, a CALL/EXEC, a write with
            // RETURNING or OUTPUT - hands them back as a DatabaseResult. It runs
            // ONCE through the adapter's query(), with no COUNT probe and no
            // pagination, and commits like any other statement outside a
            // transaction.
            if (SqlStatement::producesRows($sql)) {
                try {
                    $rows = $adapter->query($sql, $params);
                } catch (\Exception $e) {
                    $this->affectedRows = 0;
                    $this->lastError = $e->getMessage();
                    throw $e;
                }
                if ($adapter->error() !== null) {
                    $this->affectedRows = 0;
                    $this->lastError = $adapter->error();
                    throw new DatabaseException('Database::execute() failed: ' . $this->lastError);
                }
                $this->affectedRows = SqlStatement::isWrite($sql) ? count($rows) : 0;
                $this->lastError = null;
                // A write that returned its key keeps lastInsertId() working, as it
                // did when RETURNING went through the adapter's execute().
                $first = $rows[0] ?? [];
                $this->returnedId = SqlStatement::isWrite($sql) && $first !== [] ? reset($first) : null;
                return new DatabaseResult(
                    records: $rows,
                    columns: $rows === [] ? [] : array_keys($rows[0]),
                    count: count($rows),
                    adapter: $adapter,
                    sql: $sql,
                    affectedRows: $this->affectedRows,
                );
            }

            $this->returnedId = null;
            try {
                $result = $adapter->execute($sql, $params);
            } catch (\Exception $e) {
                // Adapter raised (driver exception, or our own DatabaseException
                // re-thrown from the adapter). Capture the cause and re-raise —
                // fetch()/fetchOne() already behave this way; execute() was the
                // lone swallower. Python master: "set last_error; raise".
                $this->affectedRows = 0;
                $this->lastError = $e->getMessage();
                throw $e;
            }
            // Capture the affected-row count from the adapter that just ran the write
            // (guarded — an adapter that does not expose it reports 0). Consumers read
            // it via affectedRows(); the dev-MCP database_execute tool returns it.
            $this->affectedRows = method_exists($adapter, 'affectedRows') ? (int) $adapter->affectedRows() : 0;

            // Plain write/DDL: PHP adapters return a boolean and record the driver
            // error in error(). A false return means the statement failed — capture
            // the cause and RAISE rather than return false (the old behaviour
            // silently masked failed INSERT/UPDATE/DELETE/DDL one level up).
            if ($result === false) {
                $this->lastError = $adapter->error();
                throw new DatabaseException(
                    'Database::execute() failed: ' . ($this->lastError ?? 'unknown error')
                );
            }
            $this->lastError = null;
            return true;
        } catch (\Throwable $e) {
            $operationFailed = true;
            throw $e;
        } finally {
            $this->leaveOperation($lease, $operationFailed);
        }
    }

    /**
     * Alias for execute() — matches adapter-level naming convention.
     *
     * Shares execute()'s FAIL-LOUD contract: returns true on success and
     * RAISES (never returns false) on a SQL error, with the cause on
     * getError(). Callers that need a bool must wrap this in try/catch.
     *
     * @param string $sql SQL statement
     * @param array<mixed> $params Bound parameters
     * @return bool True on success
     * @throws DatabaseException When the statement fails (cause on getError()).
     *
     * @deprecated Use execute() instead. exec() is a thin backward-compat alias
     *   and will be removed in a future major version. execute() is the single
     *   canonical write method across all four Tina4 frameworks.
     */
    public function exec(string $sql, array $params = []): bool
    {
        $lease = $this->enterOperation();
        $operationFailed = false;
        try {
            $result = $this->execute($sql, $params);
            // execute() returns a DatabaseResult for RETURNING/CALL/EXEC/SELECT;
            // exec() promises a bool, so collapse that to true. A failure has
            // already raised inside execute() before reaching here.
            return $result !== false;
        } catch (\Throwable $e) {
            $operationFailed = true;
            throw $e;
        } finally {
            $this->leaveOperation($lease, $operationFailed);
        }
    }

    // -------------------------------------------------------------------------
    // CRUD convenience methods
    // -------------------------------------------------------------------------

    /**
     * Insert a row, or a batch of rows, into a table.
     *
     * A single associative array inserts ONE row and delegates to the engine
     * adapter (which keeps its engine-specific placeholder style + RETURNING /
     * lastId handling). A list of associative arrays is a BATCH insert: it is
     * run through the facade's own executeMany(), which pins ONE connection and
     * wraps the whole batch in a SINGLE transaction.
     *
     * This is the parity fix for the Python master's batch-insert pass. Routing
     * a batch straight to the adapter's per-row executeMany() was a footgun on
     * the auto-committing engines (PostgreSQL/MySQL/MSSQL/Firebird): every row
     * committed on its own, so the batch was NOT atomic, a failing row was
     * silently SWALLOWED (the adapter executeMany() counts only the rows that
     * did not throw and returns true if >0), and getLastId() was unreliable.
     * Running the batch through the facade's executeMany() makes it atomic +
     * fail-loud (one bad row rolls the whole batch back and RAISES) and reads a
     * deterministic last id from the pinned connection.
     *
     * @param string $table Table name
     * @param array<string, mixed>|array<int, array<string, mixed>> $data
     *        Column => value pairs (one row), or a list of such arrays (batch)
     * @return bool True on success
     * @throws DatabaseException When a batch row fails (the whole batch is rolled back).
     */
    public function insert(string $table, array $data): DatabaseResult
    {
        $lease = $this->enterOperation();
        $operationFailed = false;
        try {
            // A list of rows (indexed array whose first element is itself an array)
            // is a batch insert. An empty array is treated as a single (degenerate)
            // insert by the adapter, as before.
            if (isset($data[0]) && is_array($data[0])) {
                return $this->insertBatch($table, $data);
            }

            $adapter = $this->getNextAdapter();
            $result = $adapter->insert($table, $data);
            // Fail-loud: an adapter that returns false failed — capture + raise
            // (parity with execute()/fetch()). Adapters that already raise never
            // reach this branch.
            if ($result === false) {
                $this->lastError = $adapter->error();
                throw new DatabaseException('Database::insert() failed: ' . ($this->lastError ?? 'unknown error'));
            }
            return $this->writeResult($adapter, withLastId: true, minAffected: 1);
        } catch (\Throwable $e) {
            $operationFailed = true;
            throw $e;
        } finally {
            $this->leaveOperation($lease, $operationFailed);
        }
    }

    /**
     * Build the DatabaseResult returned by insert/update/delete (parity with the
     * Python master, whose write methods return a DatabaseResult carrying
     * affectedRows + lastId). Reads the affected-row count from the adapter that
     * just ran the write (guarded — 0 when the adapter can't report it), and the
     * last insert id for inserts. The object is always truthy, so `if ($db->
     * insert(...))` still works.
     *
     * @param DatabaseAdapter $adapter The adapter that ran the write (same
     *        connection, so lastInsertId()/affectedRows() are correct under pooling)
     * @param bool $withLastId Populate lastId (inserts only; null for update/delete)
     * @return DatabaseResult
     */
    private function writeResult(DatabaseAdapter $adapter, bool $withLastId, int $minAffected = 0): DatabaseResult
    {
        $this->returnedId = null; // this write's id comes from the adapter
        // A successful single-row insert affects exactly one row, but some
        // adapters (PDO `INSERT ... RETURNING` on Postgres, MSSQL's identity
        // insert) do not surface a rowcount on the insert path, reporting 0.
        // Floor the count at $minAffected (1 for a single insert) so the
        // best-effort affectedRows matches the Python master (whose adapters
        // read the real cursor rowcount of 1). update()/delete() pass 0 — there
        // a 0 legitimately means "no rows matched".
        $reported = method_exists($adapter, 'affectedRows') ? (int) $adapter->affectedRows() : 0;
        $this->affectedRows = max($reported, $minAffected);
        $this->lastError = null;
        return new DatabaseResult(
            records: [],
            columns: [],
            count: 0,
            limit: 0,
            offset: 0,
            adapter: null,
            sql: null,
            affectedRows: $this->affectedRows,
            lastId: $withLastId ? $adapter->lastInsertId() : null,
            error: null,
        );
    }

    /**
     * Atomically insert a list of associative-array rows in ONE transaction on
     * ONE connection, then record the last inserted id.
     *
     * @param string $table Table name
     * @param array<int, array<string, mixed>> $rows List of column => value rows
     * @return bool True on success (false only for an empty list)
     * @throws DatabaseException When any row fails — the whole batch is rolled back.
     */
    private function insertBatch(string $table, array $rows): DatabaseResult
    {
        if (empty($rows)) {
            $this->affectedRows = 0;
            return new DatabaseResult(records: [], columns: [], count: 0, limit: 0, offset: 0, adapter: null, sql: null, affectedRows: 0, lastId: null, error: null);
        }

        // Columns come from the first row; every row must share the same keys.
        $keys = array_keys($rows[0]);
        ColumnName::assertAll($keys);
        $cols = implode(', ', $keys);
        // Generic ? placeholders — each engine's execute() handles its own
        // dialect (PostgreSQL's execute() rewrites ? -> $N via convertPlaceholders).
        $placeholders = implode(', ', array_fill(0, count($keys), '?'));
        $sql = "INSERT INTO {$table} ({$cols}) VALUES ({$placeholders})";

        $paramsList = array_map(static fn(array $row) => array_values($row), $rows);

        // executeMany() pins one adapter, opens a transaction, runs every row,
        // commits, and RE-RAISES (rolling back) on the first failed row.
        // Returns the shared aggregate DatabaseResult (ADR-0044); affectedRows
        // is the total row count.
        $count = $this->executeMany($sql, $paramsList)->affectedRows;

        // After a successful batch the pin is released; getLastId() reads from
        // the (now committed) connection's last insert id where the engine
        // exposes it (SERIAL/AUTOINCREMENT/IDENTITY). Engines without a usable
        // last-id concept simply report whatever lastInsertId() returns.
        //
        // lastId must stay the LAST inserted row's id. MySQL's LAST_INSERT_ID()
        // reports the FIRST id of a multi-row INSERT, so a COLLAPSED batch would
        // silently start reporting the first id instead of the last. Only the
        // final chunk's rows matter — that chunk produced the reported id.
        // The LAST row's id, not the first: the MySQL adapter normalises that
        // itself at write time (it is the only place that knows both the first
        // id and the statement's row count), so getLastId() and this result
        // always agree.
        $this->affectedRows = $count;
        return new DatabaseResult(records: [], columns: [], count: 0, limit: 0, offset: 0, adapter: null, sql: null, affectedRows: $count, lastId: $this->getLastId(), error: null);
    }

    /**
     * Update rows in a table.
     *
     * @param string $table Table name
     * @param array<string, mixed> $data Column => value pairs to set
     * @param string $filterSql WHERE clause SQL (e.g. "id = ?", "age > ? AND status = ?")
     * @param array<mixed> $params Bound parameters for the WHERE clause
     * @return DatabaseResult Truthy result carrying affectedRows (lastId null for updates)
     */
    /**
     * Map each introspected key column to the caller's own key for it.
     *
     * Returns [[engineColumn => callerKey], [engine columns absent from data]].
     *
     * The engines disagree about identifier case BY DESIGN and always will:
     * Firebird folds an unquoted identifier to UPPER, PostgreSQL folds it to
     * LOWER, MySQL and SQLite preserve what was typed. Introspection therefore
     * hands back the ENGINE's spelling while $data carries whatever the caller
     * typed, and comparing the two case-sensitively made a correct call fail on
     * whichever engine folds the other way.
     *
     * That is a case-sensitivity bug, not a Firebird quirk - Firebird only made
     * it visible first, because the shared write-path contract writes lower-case
     * keys and Firebird reports upper-case ones.
     *
     * The fix deliberately does NOT lower-case what introspection returns: that
     * would special-case one engine and break a genuinely quoted mixed-case
     * table, which is a real thing on Firebird.
     *
     * Ambiguity is refused rather than guessed: with both `id` and `ID` present
     * there is no defensible way to choose, and choosing wrong here writes the
     * WHERE clause of an UPDATE.
     *
     * @param string[] $keyColumns
     * @return array{0: array<string,string>, 1: string[]}
     */
    private function matchKeyColumns(string $table, array $keyColumns, array $data): array
    {
        $resolved = [];
        $missing = [];
        foreach ($keyColumns as $column) {
            $folded = strtolower((string)$column);
            $matches = [];
            foreach (array_keys($data) as $key) {
                if (strtolower((string)$key) === $folded) {
                    $matches[] = (string)$key;
                }
            }
            if (count($matches) > 1) {
                sort($matches);
                throw new DatabaseException(sprintf(
                    'Database::update() was given more than one key for the primary-key '
                    . 'column %s: [%s] (table=%s). These differ only by case, so which one '
                    . 'identifies the row is ambiguous - pass exactly one, or pass an '
                    . 'explicit filter.',
                    $column,
                    implode(', ', $matches),
                    $table
                ));
            }
            if ($matches !== []) {
                $resolved[$column] = $matches[0];
            } else {
                $missing[] = $column;
            }
        }
        return [$resolved, $missing];
    }

    public function update(string $table, array $data, string|array $filterSql = '', array $params = []): DatabaseResult
    {
        $lease = $this->enterOperation();
        $operationFailed = false;
        try {
            [$filterSql, $params] = $this->asWhere($filterSql, $params);

            if ($filterSql === '') {
                $pkColumns = $this->primaryKey($table);
                [$resolved, $missing] = $this->matchKeyColumns($table, $pkColumns, $data);

                if ($pkColumns === [] || $missing !== []) {
                    throw new DatabaseException(sprintf(
                        'Database::update() requires a filter or the complete primary key in the data; '
                        . 'pass a filter explicitly to update multiple rows (table=%s, primary key=[%s], '
                        . 'missing from data=[%s]). To empty a table use truncate(%s).',
                        $table,
                        implode(', ', $pkColumns),
                        implode(', ', $missing),
                        $table
                    ));
                }

                // EVERY key column goes into the WHERE. A composite key built from
                // only its first column would match every row sharing that value -
                // the data-loss bug this method exists to prevent, reintroduced.
                // The WHERE is built from the ENGINE's column name and the CALLER's
                // value, which is why the lookup goes through $resolved.
                $params = [];
                $where = [];
                foreach ($pkColumns as $column) {
                    $callerKey = $resolved[$column];
                    $params[] = $data[$callerKey];
                    $where[] = $column . ' = ?';
                    unset($data[$callerKey]);
                }

                if ($data === []) {
                    throw new DatabaseException(sprintf(
                        'Database::update() was given only the primary key [%s] and no columns to set (table=%s)',
                        implode(', ', $pkColumns),
                        $table
                    ));
                }

                $filterSql = implode(' AND ', $where);
            }

            $adapter = $this->getNextAdapter();
            $result = $adapter->update($table, $data, $filterSql, $params);
            if ($result === false) {
                $this->lastError = $adapter->error();
                throw new DatabaseException('Database::update() failed: ' . ($this->lastError ?? 'unknown error'));
            }
            return $this->writeResult($adapter, withLastId: false);
        } catch (\Throwable $e) {
            $operationFailed = true;
            throw $e;
        } finally {
            $this->leaveOperation($lease, $operationFailed);
        }
    }

    /**
     * Return the table's primary-key columns, introspected once and cached.
     *
     * Returns a LIST because a primary key may span several columns. A composite
     * key is still one primary key; it just has more than one column.
     *
     * @param string $table Table name
     * @return array<int, string> Key column names, empty when there is no primary key
     */
    public function primaryKey(string $table): array
    {
        $lease = $this->enterOperation();
        $operationFailed = false;
        try {
            if (!array_key_exists($table, $this->pkCache)) {
                try {
                    $columns = $this->getColumns($table);
                    $pkColumns = array_values(array_filter($columns, static fn(array $c): bool => !empty($c['primaryKey'])));
                    // ADR-0044 amendment: sort by primaryKeyPosition so a composite
                    // PRIMARY KEY (b, a) returns ["b", "a"] (declared key order), not
                    // table-column order. A column with no reported position sorts last.
                    usort($pkColumns, static function (array $a, array $b): int {
                        $posA = $a['primaryKeyPosition'] ?? null;
                        $posB = $b['primaryKeyPosition'] ?? null;
                        if ($posA === $posB) {
                            return 0;
                        }
                        if ($posA === null) {
                            return 1;
                        }
                        if ($posB === null) {
                            return -1;
                        }
                        return $posA <=> $posB;
                    });
                    $this->pkCache[$table] = array_values(array_map(
                        static fn(array $c): string => (string)$c['name'],
                        $pkColumns
                    ));
                } catch (\Throwable) {
                    $this->pkCache[$table] = [];
                }
            }
            return $this->pkCache[$table];
        } catch (\Throwable $e) {
            $operationFailed = true;
            throw $e;
        } finally {
            $this->leaveOperation($lease, $operationFailed);
        }
    }

    /**
     * Normalise a filter to a [sql, params] pair, accepting an array or a string.
     *
     * @param string|array<string, mixed> $filter WHERE clause SQL, or column => value pairs
     * @param array<mixed> $params Bound parameters (string filters only)
     * @return array{0: string, 1: array<mixed>}
     */
    private function asWhere(string|array $filter, array $params): array
    {
        if (is_array($filter)) {
            if ($filter === []) {
                return ['', []];
            }
            ColumnName::assertAll(array_keys($filter));
            $where = array_map(static fn(string $k): string => $k . ' = ?', array_keys($filter));
            return [implode(' AND ', $where), array_values($filter)];
        }
        return [$filter, $params];
    }

    /**
     * Remove every row from a table. The explicit spelling of a whole-table delete.
     *
     * @param string $table Table name
     * @return DatabaseResult Truthy result carrying affectedRows (lastId null)
     * @throws DatabaseException When the delete fails
     */
    public function truncate(string $table): DatabaseResult
    {
        $lease = $this->enterOperation();
        $operationFailed = false;
        try {
            $adapter = $this->getNextAdapter();
            $result = $adapter->delete($table, '1 = 1', []);
            if ($result === false) {
                $this->lastError = $adapter->error();
                throw new DatabaseException('Database::truncate() failed: ' . ($this->lastError ?? 'unknown error'));
            }
            return $this->writeResult($adapter, withLastId: false);
        } catch (\Throwable $e) {
            $operationFailed = true;
            throw $e;
        } finally {
            $this->leaveOperation($lease, $operationFailed);
        }
    }

    /**
     * Delete rows from a table.
     *
     * @param string $table Table name
     * @param string $filterSql WHERE clause SQL (e.g. "id = ?")
     * @param array<mixed> $params Bound parameters for the WHERE clause
     * @return DatabaseResult Truthy result carrying affectedRows (lastId null for deletes)
     */
    public function delete(string $table, string|array $filter = '', array $whereParams = []): DatabaseResult
    {
        $lease = $this->enterOperation();
        $operationFailed = false;
        try {
            // A list of filter maps deletes each listed row (the batch form the
            // adapters already accept). Every map is checked before any row is
            // deleted, so a bad key never leaves a partial delete behind.
            if (is_array($filter) && isset($filter[0]) && is_array($filter[0])) {
                foreach ($filter as $rowFilter) {
                    ColumnName::assertAll(array_keys($rowFilter));
                }
                $affected = 0;
                foreach ($filter as $rowFilter) {
                    $affected += $this->delete($table, $rowFilter)->affectedRows;
                }
                $this->affectedRows = $affected;
                return new DatabaseResult(records: [], columns: [], count: 0, limit: 0, offset: 0, adapter: null, sql: null, affectedRows: $affected, lastId: null, error: null);
            }

            [$filterSql, $whereParams] = $this->asWhere($filter, $whereParams);
            if ($filterSql === '') {
                throw new DatabaseException(sprintf(
                    'Database::delete() requires a filter (table=%s). To remove every row use truncate(%s).',
                    $table,
                    $table
                ));
            }

            $adapter = $this->getNextAdapter();
            $result = $adapter->delete($table, $filterSql, $whereParams);
            if ($result === false) {
                $this->lastError = $adapter->error();
                throw new DatabaseException('Database::delete() failed: ' . ($this->lastError ?? 'unknown error'));
            }
            return $this->writeResult($adapter, withLastId: false);
        } catch (\Throwable $e) {
            $operationFailed = true;
            throw $e;
        } finally {
            $this->leaveOperation($lease, $operationFailed);
        }
    }

    // -------------------------------------------------------------------------
    // Connection & transaction management
    // -------------------------------------------------------------------------

    /**
     * Close all database connections (pool or single).
     */
    /**
     * Open the database connection (no-op — connections are opened lazily in the constructor).
     */
    public function open(): void
    {
        // Connections are opened in the constructor — this satisfies the interface.
    }

    /**
     * Connect (ADR-0044 canonical name; no-op for the same reason as open()
     * above — connections are opened lazily in the constructor).
     */
    public function connect(): void
    {
        // Connections are opened in the constructor — this satisfies the interface.
    }

    /**
     * The canonical, credential-free engine name of the current adapter.
     */
    public function getDatabaseType(): string
    {
        return $this->withOperation(fn() => $this->getNextAdapter()->getDatabaseType());
    }

    /**
     * Get the current autocommit setting, or set it on the active adapter.
     */
    public function autocommit(?bool $on = null): bool
    {
        return $this->withOperation(fn() => $this->getNextAdapter()->autocommit($on));
    }

    public function close(): void
    {
        $this->readinessClosed = true;
        if ($this->poolSize > 0) {
            foreach ($this->pool as $i => $adapter) {
                if ($adapter !== null) {
                    $adapter->close();
                    $this->pool[$i] = null;
                }
            }
        } elseif ($this->adapter !== null) {
            $this->adapter->close();
        }
        $this->poolOwners = [];
        $this->fiberContexts = null;
        $this->coroutineContexts = [];
        $this->mainContext = null;
    }

    /**
     * Get the last inserted auto-increment ID.
     */
    public function lastInsertId(): int|string
    {
        return $this->withOperation(fn() => $this->returnedId ?? $this->getNextAdapter()->lastInsertId());
    }

    /**
     * Begin a transaction. Pins the adapter for the whole transaction so
     * executes and the final commit/rollback all run on the same connection.
     *
     * Nested-begin guard (v3.13.37, DB-contract C): a second startTransaction()
     * on a connection that already has an open transaction is a double-begin —
     * the inner BEGIN silently commits or no-ops on most engines, leaving the
     * connection mid-transaction with the caller none the wiser. We keep a
     * depth counter and log a clear warning instead of silently re-beginning.
     * The pin stays on the original adapter so commit/rollback still land on
     * the right connection.
     */
    public function startTransaction(): void
    {
        if ($this->executionContext()->pinnedAdapter !== null && $this->executionContext()->insideExplicitTransaction) {
            // Nested begin — warn and bump the depth; do NOT begin again.
            \Tina4\Log::warning(
                'startTransaction() called while a transaction is already open '
                . '(depth would become ' . ($this->executionContext()->txDepth + 1) . '). Nested '
                . 'transactions are not supported — the existing transaction '
                . 'stays open on its pinned connection and this nested begin is '
                . 'ignored. Commit or rollback the outer transaction first.'
            );
            $this->executionContext()->txDepth++;
            return;
        }
        $adapter = $this->executionContext()->operationAdapter ?? $this->borrowAdapter();
        $this->executionContext()->pinnedAdapter = $adapter;
        $this->executionContext()->insideExplicitTransaction = true;
        $this->executionContext()->txDepth = 1;
        try {
            $adapter->startTransaction();
        } catch (\Throwable $e) {
            $this->releaseTransaction(true);
            throw $e;
        }
    }

    /**
     * Commit the current transaction and release the adapter pin.
     *
     * FAIL LOUD (v3.13.37, DB-contract C): if the underlying commit raises,
     * capture getError() and RE-RAISE — never swallow. On failure the
     * transaction pin is RETAINED so the caller's follow-up rollback() lands on
     * the SAME connection (clearing it would leak a dirty connection back into
     * the pool and route the rollback to a different one). The pin is cleared
     * ONLY on a successful commit. An inner commit of an ignored nested begin
     * just unwinds the depth — the outer commit is the real one.
     */
    public function commit(): void
    {
        $lease = $this->enterOperation();
        $operationFailed = false;
        try {
            if ($this->executionContext()->txDepth > 1) {
                // Inner commit of an ignored nested begin — just unwind the depth.
                $this->executionContext()->txDepth--;
                return;
            }
            $adapter = $this->getNextAdapter();
            try {
                $adapter->commit();
                $this->lastError = null;
            } catch (\Throwable $e) {
                // Keep the pin so rollback() reaches this same connection.
                $this->lastError = $adapter->error() ?: ($e->getMessage() ?: $this->lastError);
                throw $e;
            }
            // Successful outer commit returns the exclusive transaction lease.
            $this->releaseTransaction();
        } catch (\Throwable $e) {
            $operationFailed = true;
            throw $e;
        } finally {
            $this->leaveOperation($lease, $operationFailed);
        }
    }

    /**
     * Rollback the current transaction and release the adapter pin.
     *
     * Rollback is the terminal cleanup of a transaction, so it ALWAYS clears the
     * pin (and the depth counter) — even after a failed commit it routes to the
     * retained pinned connection and cleans it up. If the underlying rollback
     * itself raises, getError() is captured and the error re-raised, but the pin
     * is still released so a poisoned connection doesn't stay pinned forever.
     */
    public function rollback(): void
    {
        $lease = $this->enterOperation();
        $operationFailed = false;
        try {
            $failed = false;
            $adapter = $this->getNextAdapter();
            try {
                $adapter->rollback();
                $this->lastError = null;
            } catch (\Throwable $e) {
                $failed = true;
                $this->lastError = $adapter->error() ?: ($e->getMessage() ?: $this->lastError);
                throw $e;
            } finally {
                // Terminal cleanup — always release the pin.
                $this->releaseTransaction($failed);
            }
        } catch (\Throwable $e) {
            $operationFailed = true;
            throw $e;
        } finally {
            $this->leaveOperation($lease, $operationFailed);
        }
    }

    // -------------------------------------------------------------------------
    // Schema introspection
    // -------------------------------------------------------------------------

    /**
     * Check if a table exists.
     */
    public function tableExists(string $tableName): bool
    {
        return $this->withOperation(fn() => $this->getNextAdapter()->tableExists($tableName));
    }

    /**
     * Return a list of table names in the database.
     *
     * @return array<int, string>
     */
    public function getTables(): array
    {
        return $this->withOperation(fn() => $this->getNextAdapter()->getTables());
    }

    /**
     * Return column information for a table.
     *
     * @param string $tableName Table name
     * @return array<int, array{name: string, type: string, nullable: bool}>
     */
    public function getColumns(string $tableName): array
    {
        return $this->withOperation(fn() => $this->getNextAdapter()->getColumns($tableName));
    }

    /**
     * Return the last execute() error message, or null.
     */
    public function getError(): ?string
    {
        return $this->lastError;
    }

    /**
     * Get the last inserted auto-increment ID.
     */
    public function getLastId(): int|string
    {
        return $this->withOperation(fn() => $this->returnedId ?? $this->getNextAdapter()->lastInsertId());
    }

    /**
     * Rows affected by the most recent execute() (INSERT/UPDATE/DELETE).
     *
     * Returns 0 for DDL, SELECT, or an engine whose adapter does not report a
     * count. Mirrors the row count the Python master surfaces on execute().
     */
    public function affectedRows(): int
    {
        return $this->affectedRows;
    }

    /**
     * Ensure the tina4_sequences table exists for race-safe ID generation.
     *
     * @param DatabaseAdapter $adapter
     */
    private function ensureSequenceTable(DatabaseAdapter $adapter): void
    {
        try {
            $adapter->execute(
                'CREATE TABLE IF NOT EXISTS tina4_sequences ('
                . 'seq_name VARCHAR(200) PRIMARY KEY, '
                . 'current_value INTEGER DEFAULT 0'
                . ')'
            );
        } catch (\Throwable) {
            // Table already exists — ignore
        }
    }

    /**
     * Best-effort MAX(pk) seed for a new sequence row. Returns 0 if the target
     * table is missing or empty. Parity with Python's _sequence_seed_value.
     *
     * @param DatabaseAdapter $adapter
     * @param string|null $table
     * @param string $pkColumn
     * @return int
     */
    private function sequenceSeedValue(DatabaseAdapter $adapter, ?string $table, string $pkColumn): int
    {
        if ($table === null || $table === '') {
            return 0;
        }
        try {
            $maxRow = $adapter->fetchOne("SELECT MAX({$pkColumn}) AS max_id FROM {$table}");
            if ($maxRow !== null) {
                $val = $maxRow['max_id'] ?? $maxRow['MAX_ID'] ?? null;
                if ($val !== null) {
                    return (int) $val;
                }
            }
        } catch (\Throwable) {
            // Table doesn't exist — start at 0.
        }
        return 0;
    }

    /**
     * Atomically increment and return the next value from tina4_sequences.
     *
     * v3.13.37 (DB-contract B): the old read-increment-read path had a RACE —
     * two concurrent callers could read the same current_value and return the
     * same id (duplicate primary keys). This now uses a single atomic
     * increment-and-return per engine, pinned to ONE connection so the two
     * statements (where two are needed) land on the same connection:
     *
     *   - SQLite: serialise the whole op under a `BEGIN IMMEDIATE` write
     *     transaction (acquires SQLite's file write lock before the UPDATE and
     *     holds it through the SELECT) — race-safe across processes. PHP's
     *     ext-sqlite3 double-executes an `UPDATE ... RETURNING` when the result
     *     is fetched (the write applies TWICE), so we deliberately use
     *     `UPDATE +1` then `SELECT current_value` under the lock instead of
     *     RETURNING — exactly the Python master's pre-3.35 shape.
     *   - MySQL: `UPDATE ... SET current_value = LAST_INSERT_ID(current_value+1)`
     *     then `SELECT LAST_INSERT_ID()` on the SAME connection (LAST_INSERT_ID
     *     is per-connection → race-safe).
     *   - MSSQL: `UPDATE ... SET current_value += 1 OUTPUT inserted.current_value`
     *     — one atomic statement; read the OUTPUT row.
     *
     * Seeding the row is race-safe: an atomic insert-if-absent (INSERT OR
     * IGNORE / INSERT IGNORE / INSERT ... WHERE NOT EXISTS) seeded from MAX(pk)
     * runs BEFORE the increment, so there is never a read-then-insert gap. On
     * error we RAISE (never silently fall back to 1).
     *
     * @param string $seqName Sequence name (e.g. "users.id")
     * @param string|null $table Table to seed from
     * @param string $pkColumn Primary key column to seed from
     * @param DatabaseAdapter $adapter The (possibly cache-wrapped) pinned adapter
     * @return int The next available ID
     */
    private function sequenceNext(string $seqName, ?string $table, string $pkColumn, DatabaseAdapter $adapter): int
    {
        // Resolve the raw driver adapter (unwrap the cache decorator) so the
        // SQLite low-level path can reach the live SQLite3 connection, and so
        // engine dispatch is reliable even when query caching is on.
        $raw = $adapter instanceof CachedDatabase ? $adapter->getAdapter() : $adapter;

        if ($raw instanceof SQLite3Adapter) {
            // If we're already inside an explicit transaction the connection is
            // mid-transaction — opening a nested BEGIN IMMEDIATE would fail
            // ("cannot start a transaction within a transaction"). In that case
            // the outer transaction already serialises the increment, so skip
            // our own BEGIN/COMMIT.
            $insideTxn = $this->executionContext()->pinnedAdapter !== null && $this->executionContext()->insideExplicitTransaction;
            return $this->sequenceNextSqlite($raw, $seqName, $table, $pkColumn, !$insideTxn);
        }

        $this->ensureSequenceTable($adapter);

        if ($raw instanceof MySQLAdapter) {
            return $this->sequenceNextMysql($adapter, $seqName, $table, $pkColumn);
        }
        if ($raw instanceof MSSQLAdapter) {
            return $this->sequenceNextMssql($adapter, $seqName, $table, $pkColumn);
        }
        // PostgreSQL fallback / any other engine routed here — generic
        // atomic-ish path (seed insert-if-absent, then +1, then SELECT).
        return $this->sequenceNextGeneric($adapter, $seqName, $table, $pkColumn);
    }

    /**
     * SQLite atomic sequence-next.
     *
     * Runs ensure-table + race-safe seed + atomic increment under a single
     * `BEGIN IMMEDIATE` write transaction directly on the live SQLite3
     * connection. IMMEDIATE acquires SQLite's file write lock up front, so the
     * UPDATE and the read-back SELECT are atomic with respect to every other
     * connection/process — no two callers can read the same counter. We avoid
     * `UPDATE ... RETURNING` because PHP's ext-sqlite3 executes the write a
     * SECOND time when the RETURNING result is fetched (the increment would
     * apply twice).
     *
     * @param SQLite3Adapter $raw
     * @param string $seqName
     * @param string|null $table
     * @param string $pkColumn
     * @return int
     */
    private function sequenceNextSqlite(SQLite3Adapter $raw, string $seqName, ?string $table, string $pkColumn, bool $ownTransaction = true): int
    {
        $conn = $raw->getConnection();
        if ($conn === null) {
            throw new \RuntimeException('getNextId: SQLite adapter has no live connection');
        }
        // Don't let a slow concurrent writer error out with SQLITE_BUSY — wait
        // for the write lock instead (the fork concurrency test depends on this).
        @$conn->busyTimeout(5000);

        $conn->exec(
            'CREATE TABLE IF NOT EXISTS tina4_sequences ('
            . 'seq_name VARCHAR(200) NOT NULL PRIMARY KEY, '
            . 'current_value INTEGER NOT NULL DEFAULT 0)'
        );

        $seed = $this->sequenceSeedValue($raw, $table, $pkColumn);

        // The whole increment runs inside one IMMEDIATE write transaction so
        // the seed + UPDATE + read-back are atomic under SQLite's file write
        // lock — race-safe across connections/processes. Skip BEGIN/COMMIT when
        // we're already inside an outer explicit transaction (a nested BEGIN
        // would fail) — the outer transaction already serialises us.
        if ($ownTransaction) {
            $conn->exec('BEGIN IMMEDIATE');
        }
        try {
            $insert = $conn->prepare(
                'INSERT OR IGNORE INTO tina4_sequences (seq_name, current_value) VALUES (?, ?)'
            );
            $insert->bindValue(1, $seqName, SQLITE3_TEXT);
            $insert->bindValue(2, $seed, SQLITE3_INTEGER);
            $insert->execute();
            $insert->close();

            $update = $conn->prepare(
                'UPDATE tina4_sequences SET current_value = current_value + 1 WHERE seq_name = ?'
            );
            $update->bindValue(1, $seqName, SQLITE3_TEXT);
            $update->execute();
            $update->close();

            $select = $conn->prepare(
                'SELECT current_value FROM tina4_sequences WHERE seq_name = ?'
            );
            $select->bindValue(1, $seqName, SQLITE3_TEXT);
            $result = $select->execute();
            $row = $result ? $result->fetchArray(SQLITE3_ASSOC) : false;
            $select->close();

            if ($ownTransaction) {
                $conn->exec('COMMIT');
            }
        } catch (\Throwable $e) {
            if ($ownTransaction) {
                @$conn->exec('ROLLBACK');
            }
            throw $e;
        }

        if ($row === false || !isset($row['current_value'])) {
            throw new \RuntimeException(
                "getNextId: sequence row '{$seqName}' vanished mid-increment"
            );
        }
        return (int) $row['current_value'];
    }

    /**
     * MySQL atomic sequence-next via per-connection LAST_INSERT_ID.
     *
     * @param DatabaseAdapter $adapter The pinned adapter (same connection both calls).
     * @param string $seqName
     * @param string|null $table
     * @param string $pkColumn
     * @return int
     */
    private function sequenceNextMysql(DatabaseAdapter $adapter, string $seqName, ?string $table, string $pkColumn): int
    {
        // Race-safe seed: INSERT IGNORE is a no-op if the row already exists.
        $seed = $this->sequenceSeedValue($adapter, $table, $pkColumn);
        $adapter->execute(
            'INSERT IGNORE INTO tina4_sequences (seq_name, current_value) VALUES (?, ?)',
            [$seqName, $seed]
        );
        // LAST_INSERT_ID(expr) stashes expr in THIS connection's session var and
        // returns it — atomic per-connection, no read-back race.
        $adapter->execute(
            'UPDATE tina4_sequences SET current_value = LAST_INSERT_ID(current_value + 1) WHERE seq_name = ?',
            [$seqName]
        );
        $row = $adapter->fetchOne('SELECT LAST_INSERT_ID() AS next_id');
        if ($row === null) {
            throw new \RuntimeException(
                "getNextId: LAST_INSERT_ID() returned nothing for '{$seqName}'"
            );
        }
        return (int) ($row['next_id'] ?? reset($row));
    }

    /**
     * MSSQL atomic sequence-next via a single UPDATE ... OUTPUT statement.
     *
     * @param DatabaseAdapter $adapter
     * @param string $seqName
     * @param string|null $table
     * @param string $pkColumn
     * @return int
     */
    private function sequenceNextMssql(DatabaseAdapter $adapter, string $seqName, ?string $table, string $pkColumn): int
    {
        // Race-safe seed: INSERT only when absent (single statement).
        $seed = $this->sequenceSeedValue($adapter, $table, $pkColumn);
        $adapter->execute(
            'INSERT INTO tina4_sequences (seq_name, current_value) '
            . 'SELECT ?, ? WHERE NOT EXISTS '
            . '(SELECT 1 FROM tina4_sequences WHERE seq_name = ?)',
            [$seqName, $seed, $seqName]
        );
        // Single atomic statement: increment + return the new value via OUTPUT.
        // The MSSQL adapter's execute() doesn't surface the OUTPUT rows, so read
        // them through fetchOne() on the same pinned connection.
        $row = $adapter->fetchOne(
            'UPDATE tina4_sequences SET current_value = current_value + 1 '
            . 'OUTPUT inserted.current_value AS next_id WHERE seq_name = ?',
            [$seqName]
        );
        if ($row === null || !isset($row['next_id'])) {
            throw new \RuntimeException(
                "getNextId: OUTPUT produced no row for sequence '{$seqName}'"
            );
        }
        return (int) $row['next_id'];
    }

    /**
     * Generic fallback atomic-ish sequence-next (e.g. PostgreSQL sequence-table
     * fallback, or any other engine routed here). Seeds if absent via an
     * insert-if-absent, then increments and reads on the pinned connection.
     *
     * @param DatabaseAdapter $adapter
     * @param string $seqName
     * @param string|null $table
     * @param string $pkColumn
     * @return int
     */
    private function sequenceNextGeneric(DatabaseAdapter $adapter, string $seqName, ?string $table, string $pkColumn): int
    {
        $seed = $this->sequenceSeedValue($adapter, $table, $pkColumn);
        try {
            $adapter->execute(
                'INSERT INTO tina4_sequences (seq_name, current_value) VALUES (?, ?)',
                [$seqName, $seed]
            );
        } catch (\Throwable) {
            // Row likely already exists (PK conflict) — fine, keep going.
        }
        // Single ATOMIC increment-and-return. The old path did the UPDATE then a
        // SEPARATE SELECT: between them another caller could increment and commit,
        // so both read the same value and returned a DUPLICATE id (a TOCTOU).
        // PostgreSQL (the engine that reaches this fallback) supports UPDATE ...
        // RETURNING, so the value we read is exactly the one this statement wrote.
        $row = $adapter->fetchOne(
            'UPDATE tina4_sequences SET current_value = current_value + 1 WHERE seq_name = ? RETURNING current_value',
            [$seqName]
        );
        if ($row === null || !isset($row['current_value'])) {
            throw new \RuntimeException("getNextId: sequence row '{$seqName}' missing");
        }
        return (int) $row['current_value'];
    }

    /**
     * Pre-generate the next available primary key ID using engine-aware strategies.
     *
     * - Firebird: creates the generator on first use seeded from MAX(pk) (an existing one is
     *   left alone), then increments it via GEN_ID (atomic).
     * - PostgreSQL: tries nextval() first; if the sequence is missing, auto-creates it
     *   seeded from MAX(pk), then retries; falls through to sequence table on failure.
     * - SQLite/MySQL/MSSQL: uses a race-safe tina4_sequences table with atomic UPDATE.
     * - Returns 1 if the table is empty or does not exist.
     *
     * @param string $table Table name
     * @param string $pkColumn Primary key column name
     * @param string|null $generatorName Firebird generator name override
     * @return int The next available ID
     */
    public function getNextId(string $table, string $pkColumn = 'id', ?string $generatorName = null): int
    {
        $lease = $this->enterOperation();
        $operationFailed = false;
        try {
            // Pin ONE adapter for the whole operation so the sequence-table engines
            // that need two statements (MySQL LAST_INSERT_ID, MSSQL seed+OUTPUT) hit
            // the SAME connection. If we're already inside a transaction the adapter
            // is already pinned; otherwise pin here and release in the finally so
            // the pool can rotate afterwards. Parity with Python's _sequence_next.
            $alreadyPinned = $this->executionContext()->pinnedAdapter !== null;
            $adapter = $this->getNextAdapter();
            if (!$alreadyPinned) {
                $this->executionContext()->pinnedAdapter = $adapter;
            }
            try {
                return $this->getNextIdPinned($table, $pkColumn, $generatorName, $adapter);
            } finally {
                if (!$alreadyPinned) {
                    $this->executionContext()->pinnedAdapter = null;
                }
            }
        } catch (\Throwable $e) {
            $operationFailed = true;
            throw $e;
        } finally {
            $this->leaveOperation($lease, $operationFailed);
        }
    }

    /**
     * getNextId() body, run with the adapter pinned. Resolves the raw driver so
     * engine dispatch works even when the query cache wrapper is active.
     *
     * @param string $table
     * @param string $pkColumn
     * @param string|null $generatorName
     * @param DatabaseAdapter $adapter The pinned (possibly cache-wrapped) adapter.
     * @return int
     */
    private function getNextIdPinned(string $table, string $pkColumn, ?string $generatorName, DatabaseAdapter $adapter): int
    {
        $raw = $adapter instanceof CachedDatabase ? $adapter->getAdapter() : $adapter;

        // Firebird — use generators (GEN_ID is atomic). Both the native adapter
        // and the pdo_firebird fallback speak Firebird, so match both.
        if ($raw instanceof FirebirdAdapter || $raw instanceof PdoFirebirdAdapter) {
            $genName = $generatorName ?? 'GEN_' . strtoupper($table) . '_ID';

            // First use: create the generator SEEDED from MAX(pk), so a table that
            // already holds rows (raw SQL, a migration, an import) never gets back
            // an id it has. It used to be created at 0, and the first id (1)
            // collided with an existing row. Firebird 4+ hands out the START WITH
            // value first. An existing generator is left alone. No rollback on
            // either failure below: a failed statement does not poison a Firebird
            // transaction, and rolling back here would discard a caller's open
            // transaction. Parity with the Python master's get_next_id.
            $exists = $adapter->fetchOne(
                'SELECT COUNT(*) AS n FROM RDB$GENERATORS WHERE RDB$GENERATOR_NAME = ?',
                [strtoupper($genName)]
            );
            if ($exists === null || (int) reset($exists) === 0) {
                try {
                    $maxRow = $adapter->fetchOne("SELECT COALESCE(MAX({$pkColumn}), 0) AS max_id FROM {$table}");
                    $start = ($maxRow === null ? 0 : (int) reset($maxRow)) + 1;
                } catch (\Throwable) {
                    $start = 1; // no such table: a free-standing named sequence
                }
                try {
                    $adapter->execute("CREATE SEQUENCE {$genName} START WITH {$start}");
                } catch (\Throwable) {
                    // A concurrent first caller created it — draw from theirs.
                }
            }

            $row = $adapter->fetchOne("SELECT GEN_ID({$genName}, 1) AS NEXT_ID FROM RDB\$DATABASE");
            return (int) ($row['NEXT_ID'] ?? $row['next_id'] ?? 1);
        }

        // PostgreSQL — try nextval() first, auto-create sequence if missing
        if ($raw instanceof PostgresAdapter || $raw instanceof PdoPostgresAdapter) {
            $seqName = strtolower($table) . '_' . strtolower($pkColumn) . '_seq';
            // Fast path: the sequence already exists — nextval() is atomic.
            try {
                $row = $adapter->fetchOne("SELECT nextval('{$seqName}') AS next_id");
                if ($row !== null && isset($row['next_id'])) {
                    return (int) $row['next_id'];
                }
            } catch (\Throwable) {
                // Sequence missing — create it idempotently below.
            }

            // First use: create the sequence IDEMPOTENTLY (CREATE SEQUENCE IF NOT
            // EXISTS), seeded from MAX(pk). Two concurrent first-callers therefore
            // share ONE counter — the loser's create is a no-op, not an error, so
            // it never falls to the tina4_sequences table and draws a DUPLICATE id
            // from a second, independent counter (the first-use race).
            try {
                $seed = 0;
                $maxRow = $adapter->fetchOne("SELECT COALESCE(MAX({$pkColumn}), 0) AS max_id FROM {$table}");
                if ($maxRow !== null) {
                    $seed = (int) ($maxRow['max_id'] ?? 0);
                }
                $adapter->execute("CREATE SEQUENCE IF NOT EXISTS {$seqName} START WITH " . ($seed + 1));
            } catch (\Throwable) {
                // A concurrent creator won the catalog race — the sequence exists now.
            }

            // ALWAYS draw from the sequence now that it exists. Never fall to the
            // sequence table just because our own CREATE lost the race.
            try {
                $row = $adapter->fetchOne("SELECT nextval('{$seqName}') AS next_id");
                if ($row !== null && isset($row['next_id'])) {
                    return (int) $row['next_id'];
                }
            } catch (\Throwable) {
                // Truly cannot use a sequence — last-resort table below.
            }

            // PostgreSQL fallback — use the (now atomic) sequence table
            return $this->sequenceNext("{$table}.{$pkColumn}", $table, $pkColumn, $adapter);
        }

        // MongoDB — atomic findOneAndUpdate on tina4_sequences collection
        if ($raw instanceof MongoDBAdapter) {
            return $this->mongoNextId($table, $pkColumn, $raw);
        }

        // SQLite / MySQL / MSSQL — use race-safe sequence table
        return $this->sequenceNext("{$table}.{$pkColumn}", $table, $pkColumn, $adapter);
    }

    /**
     * Get the next ID for MongoDB using an atomic findOneAndUpdate on the
     * tina4_sequences collection (race-safe, no transactions required).
     *
     * @param string $table Table / collection name
     * @param string $pkColumn Primary key column name
     * @param MongoDBAdapter $adapter
     * @return int The next available ID
     * @throws \RuntimeException If the adapter has no live database, or the atomic
     *                          increment produces no value (never returns 1 on error,
     *                          which would collide with an existing row).
     */
    private function mongoNextId(string $table, string $pkColumn, MongoDBAdapter $adapter): int
    {
        $seqName = "{$table}.{$pkColumn}";
        $db = $adapter->getDatabase();

        if ($db === null) {
            // Never return 1 on failure — that collides with a real existing row.
            throw new \RuntimeException(
                "getNextId: MongoDB adapter has no live database for '{$seqName}'"
            );
        }

        $sequences = $db->selectCollection('tina4_sequences');

        // Seed the counter from MAX(pk) the FIRST time only ($setOnInsert), keyed
        // by _id — its built-in unique index makes concurrent first-use upserts
        // race-safe, so two callers can never create two counters for one table.
        $existing = $sequences->findOne(
            ['_id' => $seqName],
            ['typeMap' => ['root' => 'array', 'document' => 'array']]
        );

        if ($existing === null) {
            $seed = 0;
            try {
                $collection = $db->selectCollection($table);
                $maxDoc = $collection->findOne(
                    [],
                    [
                        'sort'    => [$pkColumn => -1],
                        'typeMap' => ['root' => 'array', 'document' => 'array'],
                    ]
                );
                if ($maxDoc !== null && isset($maxDoc[$pkColumn])) {
                    $seed = (int) $maxDoc[$pkColumn];
                }
            } catch (\Throwable) {
                // Collection may not exist yet — seed 0.
            }

            $sequences->updateOne(
                ['_id' => $seqName],
                ['$setOnInsert' => ['current_value' => $seed]],
                ['upsert' => true]
            );
        }

        // Atomic increment-and-return. NEVER swallow an error into `return 1` — a
        // swallowed error hands back an id that collides with an existing row.
        $result = $sequences->findOneAndUpdate(
            ['_id' => $seqName],
            ['$inc' => ['current_value' => 1]],
            [
                'upsert'         => true,
                'returnDocument' => \MongoDB\Operation\FindOneAndUpdate::RETURN_DOCUMENT_AFTER,
                'typeMap'        => ['root' => 'array', 'document' => 'array'],
            ]
        );

        if (!is_array($result) || !isset($result['current_value'])) {
            throw new \RuntimeException(
                "getNextId: MongoDB counter '{$seqName}' produced no value"
            );
        }

        return (int) $result['current_value'];
    }

    /**
     * Execute a SQL statement with multiple parameter arrays in a single transaction.
     *
     * Each entry in $paramSets is passed to execute() as bound parameters.
     * If any execution fails, the transaction is rolled back and the exception is re-thrown.
     *
     * @param string $sql SQL statement with placeholders
     * @param array<int, array<mixed>> $paramSets Array of parameter arrays
     * @return array<int, bool> Array of execute() results
     * @throws \Exception If any execution fails (transaction is rolled back)
     */
    public function executeMany(string $sql, array $paramsList = []): DatabaseResult
    {
        $this->returnedId = null;
        // ADR-0044 (DBA-B01): empty input is a successful no-op — it opens no
        // transaction, calls no adapter, and performs no write.
        if ($paramsList === []) {
            return new DatabaseResult([], affectedRows: 0, lastId: null);
        }

        // ADR-0044 (DBA-D02): the facade delegates to the adapter's OWN
        // executeMany() exactly ONCE — it does not loop execute() itself.
        // Native batching (one multi-row VALUES round-trip instead of one per
        // row: 500 rows measured 9848ms on PostgreSQL row-at-a-time against
        // 15.8ms batched — 625x, MySQL 216x, MSSQL 121x) is the ADAPTER's job.
        $this->startTransaction();
        $adapter = $this->getNextAdapter(); // now returns the just-pinned adapter
        try {
            if (!$adapter->supportsAtomicBatch() && count($paramsList) > 1) {
                throw new UnsupportedAtomicBatchException(
                    "provider '{$adapter->getDatabaseType()}' cannot guarantee an atomic "
                    . 'batch write on this deployment (required deployment capability: '
                    . 'a transaction-capable configuration) — rejected before the first '
                    . 'write rather than risking partial durability'
                );
            }
            $raw = $adapter->executeMany($sql, $paramsList);
            $this->commit();
        } catch (\Throwable $e) {
            $this->rollback();
            $this->lastError = $e->getMessage();
            throw $e;
        }

        // Normalise whatever the adapter returned (a bare int today, or a
        // DatabaseResult) into the shared aggregate result. affectedRows is
        // the total ROW count — chunking/native batching must stay invisible.
        $affected = $raw instanceof DatabaseResult ? $raw->affectedRows : (int)$raw;
        $lastId = null;
        try {
            $lastId = $adapter->lastInsertId();
        } catch (\Throwable) {
            // Not every adapter can report one; last_id stays null.
        }
        return new DatabaseResult([], affectedRows: $affected, lastId: $lastId ?: null);
    }

    /**
     * Get the last error message.
     */
    public function error(): ?string
    {
        return $this->withOperation(fn() => $this->getNextAdapter()->error());
    }

    // -------------------------------------------------------------------------
    // Static utility methods
    // -------------------------------------------------------------------------

    /**
     * Convenience alias for fromEnv().
     *
     * Open a database connection — convention name matching SQLAlchemy
     * `engine.connect()` and the cross-framework Database.get_connection()
     * surface (Python tina4_python.database.Database.get_connection).
     *
     *     $db = Database::getConnection();                       // from TINA4_DATABASE_URL env
     *     $db = Database::getConnection('CUSTOM_URL_ENV');       // from a different env var
     *     $db = Database::getConnection('sqlite:///app.db');     // explicit URL
     *     $db = Database::getConnection('postgres://...', username: 'u', password: 'p');
     *
     * The first argument may be either an env-var NAME (back-compat path)
     * or a connection URL — anything containing `:` is treated as a URL,
     * otherwise it's looked up via DotEnv. Falls back to in-memory SQLite
     * when no URL can be resolved.
     */
    public static function getConnection(#[\SensitiveParameter] string $urlOrEnvKey = 'TINA4_DATABASE_URL', ?bool $autoCommit = null, string $username = '', #[\SensitiveParameter] string $password = '', int $pool = 0): self
    {
        // Treat anything with a scheme separator as a URL; otherwise it's
        // an env var name to look up.
        if (str_contains($urlOrEnvKey, '://') || str_starts_with($urlOrEnvKey, 'sqlite:')) {
            return new self($urlOrEnvKey, $autoCommit, $username, $password, $pool);
        }

        $db = self::fromEnv($urlOrEnvKey, $autoCommit, $pool);
        if ($db !== null) {
            return $db;
        }
        // Fallback: in-memory SQLite — same as Python tina4_python's default.
        return new self('sqlite::memory:', $autoCommit, $username, $password, $pool);
    }

    /**
     * Get the list of supported database schemes.
     *
     * @return array<string>
     */
    public static function supportedSchemes(): array
    {
        return array_unique(array_keys(self::ADAPTER_MAP));
    }

    /**
     * Check if a scheme is supported.
     */
    public static function isSupported(string $scheme): bool
    {
        return isset(self::ADAPTER_MAP[strtolower($scheme)]);
    }

    // -------------------------------------------------------------------------
    // Query cache convenience
    // -------------------------------------------------------------------------

    /**
     * Wrap an adapter in CachedDatabase when query caching is active.
     *
     * Both cache layers are OPT-IN — the wrapper reads TINA4_AUTO_CACHING /
     * TINA4_DB_CACHE and their TTL env vars internally, so no explicit config
     * is needed here. The request-scoped layer DEFAULTS OFF (TINA4_AUTO_CACHING
     * unset → false): an on-by-default request cache is a footgun — a
     * `SELECT MAX(id)` (or generator read) right before an INSERT in the same
     * request would return a cached pre-write value and produce duplicate
     * primary keys; any read-after-write in one request would show stale state.
     * Opt in via TINA4_AUTO_CACHING=true for read-heavy endpoints. We only wrap
     * when at least one layer is enabled:
     *
     *   TINA4_AUTO_CACHING=true   OR  TINA4_DB_CACHE=true   → wrapper
     *   neither set                                          → no wrapper
     *
     * Mirrors Python: enabled = persistent || requestScoped (both default off).
     *
     * @param DatabaseAdapter $adapter
     * @return DatabaseAdapter Original adapter or CachedDatabase wrapper
     */
    /**
     * Wrap an adapter in the query cache when either cache layer is enabled.
     *
     * The connection URL is passed through because the cache key must carry
     * DATABASE IDENTITY: without it, two databases sharing one backend
     * cross-serve each other's rows (ADR-0024).
     *
     * @param  string $url Connection URL of the database being wrapped
     */
    private static function wrapWithCache(DatabaseAdapter $adapter, #[\SensitiveParameter] string $url): DatabaseAdapter
    {
        $persistent = \Tina4\DotEnv::isTruthy(\Tina4\DotEnv::getEnv('TINA4_DB_CACHE') ?? 'false');
        $requestScoped = \Tina4\DotEnv::isTruthy(\Tina4\DotEnv::getEnv('TINA4_AUTO_CACHING') ?? 'false');
        if ($persistent || $requestScoped) {
            return new CachedDatabase($adapter, url: $url);
        }
        return $adapter;
    }

    /**
     * Get query cache statistics reflecting the real cache.
     *
     * @return array{enabled: bool, mode: string, hits: int, misses: int, size: int, ttl: int, backend: string}
     */
    public function cacheStats(): array
    {
        $lease = $this->enterOperation();
        $operationFailed = false;
        try {
            $adapter = $this->getNextAdapter();
            if ($adapter instanceof CachedDatabase) {
                return $adapter->cacheStats();
            }
            return [
                'enabled' => false,
                'mode' => 'off',
                'hits' => 0,
                'misses' => 0,
                'size' => 0,
                'ttl' => 0,
                'backend' => 'memory',
            ];
        } catch (\Throwable $e) {
            $operationFailed = true;
            throw $e;
        } finally {
            $this->leaveOperation($lease, $operationFailed);
        }
    }

    /**
     * Flush the query cache and reset counters.
     */
    public function cacheClear(): void
    {
        $lease = $this->enterOperation();
        $operationFailed = false;
        try {
            $adapter = $this->getNextAdapter();
            if ($adapter instanceof CachedDatabase) {
                $adapter->cacheClear();
            }
        } catch (\Throwable $e) {
            $operationFailed = true;
            throw $e;
        } finally {
            $this->leaveOperation($lease, $operationFailed);
        }
    }

    // -------------------------------------------------------------------------
    // Internal adapter factory
    // -------------------------------------------------------------------------

    /**
     * SILENT PDO fallback (SQLite): prefer ext-sqlite3 (the \SQLite3 class);
     * fall back to the pdo_sqlite driver when it is absent. Externally
     * identical — the developer gets a working DB either way.
     *
     * @throws \RuntimeException When neither ext-sqlite3 nor pdo_sqlite is present.
     */
    private static function makeSqlite(string $path, ?bool $autoCommit): DatabaseAdapter
    {
        if (class_exists('SQLite3')) {
            return new SQLite3Adapter($path, $autoCommit);
        }
        if (class_exists('PDO') && in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            return new PdoSqliteAdapter($path, $autoCommit);
        }
        throw new DatabaseDriverMissing(
            'SQLite requires ext-sqlite3 (the SQLite3 class) or the pdo_sqlite PDO driver. '
            . 'Install one with: brew install php (macOS), or apt-get install php-sqlite3 (Debian/Ubuntu).'
        );
    }

    /**
     * SILENT PDO fallback (PostgreSQL): prefer ext-pgsql (pg_connect); fall back
     * to the pdo_pgsql driver when it is absent.
     *
     * @throws \RuntimeException When neither ext-pgsql nor pdo_pgsql is present.
     */
    private static function makePostgres(#[\SensitiveParameter] string $url, ?bool $autoCommit, string $username, #[\SensitiveParameter] string $password): DatabaseAdapter
    {
        if (function_exists('pg_connect')) {
            return new PostgresAdapter($url, $autoCommit, username: $username, password: $password);
        }
        // Guard the PDO class: under `php -n` or a build without ext-pdo an
        // unguarded \PDO reference is a fatal Error instead of the message below.
        if (class_exists('PDO') && in_array('pgsql', \PDO::getAvailableDrivers(), true)) {
            return new PdoPostgresAdapter($url, $autoCommit, username: $username, password: $password);
        }
        throw new DatabaseDriverMissing(
            'PostgreSQL requires ext-pgsql (pg_connect) or the pdo_pgsql PDO driver. '
            . 'Install one with: apt-get install php-pgsql (Debian/Ubuntu) or brew install php (macOS).'
        );
    }

    /**
     * SILENT PDO fallback (Firebird): prefer ext-interbase (ibase_ / fbird_
     * functions), and fall back to the pdo_firebird driver when ext-interbase is
     * either ABSENT or PRESENT-BUT-BROKEN. ext-interbase was removed from PHP
     * core in 7.4 (PECL-only) and its macOS + Firebird 5 build is clumplet-broken
     * — ibase_connect exists yet every connect fails — so auto-mode tries native
     * first and, if that connect throws, transparently retries on pdo_firebird
     * ("ibase is broken -> use pdo"). A native failure is only surfaced when
     * there is no pdo_firebird to fall back to.
     *
     * Force a driver to skip the auto-detection: `TINA4_FIREBIRD_DRIVER=pdo`
     * (or `=interbase`) app-wide, or a `?driver=pdo` query param per connection.
     * Forcing pdo avoids the wasted native connect attempt on a known-broken host.
     *
     * @throws \RuntimeException When the requested — or the only remaining — driver is unavailable.
     */
    private static function makeFirebird(#[\SensitiveParameter] string $url, string $username, #[\SensitiveParameter] string $password, ?bool $autoCommit): DatabaseAdapter
    {
        $hasInterbase = function_exists('ibase_connect') || function_exists('fbird_connect');
        // Guard the PDO class: it can be absent (e.g. under `php -n`, or a build
        // without ext-pdo) — referencing \PDO unguarded would fatal instead of
        // giving the clear combined error below.
        $hasPdo = class_exists('PDO') && in_array('firebird', \PDO::getAvailableDrivers(), true);
        $forced = self::firebirdDriverPreference($url);

        if ($forced === 'pdo') {
            if (!$hasPdo) {
                throw new DatabaseDriverMissing(
                    'Firebird driver forced to pdo (TINA4_FIREBIRD_DRIVER/?driver=pdo) but the '
                    . 'pdo_firebird PDO driver is not installed.'
                );
            }
            return new PdoFirebirdAdapter($url, username: $username, password: $password, autoCommit: $autoCommit);
        }
        if ($forced === 'interbase') {
            if (!$hasInterbase) {
                throw new DatabaseDriverMissing(
                    'Firebird driver forced to interbase (TINA4_FIREBIRD_DRIVER/?driver=interbase) but '
                    . 'ext-interbase (ibase_*/fbird_* functions) is not available.'
                );
            }
            return new FirebirdAdapter($url, username: $username, password: $password, autoCommit: $autoCommit);
        }

        // Auto: prefer the native extension. If ext-interbase is PRESENT but
        // cannot connect — the macOS + Firebird 5 case, where the loaded
        // interbase build is clumplet-broken and every connect fails — fall
        // through to pdo_firebird instead of failing. This is the whole point of
        // a silent fallback: "ibase is broken -> use pdo". Only re-throw the
        // native error when there is no pdo_firebird to fall back to, so a real
        // misconfig (bad credentials, server down) still surfaces its cause.
        if ($hasInterbase) {
            try {
                return new FirebirdAdapter($url, username: $username, password: $password, autoCommit: $autoCommit);
            } catch (\Throwable $nativeError) {
                if (!$hasPdo) {
                    throw $nativeError;
                }
                \Tina4\Log::warning(
                    'Firebird: ext-interbase is installed but failed to connect ('
                    . $nativeError->getMessage() . '); falling back to pdo_firebird. '
                    . 'Set TINA4_FIREBIRD_DRIVER=pdo to skip the native attempt.'
                );
                // fall through to the pdo_firebird path below
            }
        }
        if ($hasPdo) {
            return new PdoFirebirdAdapter($url, username: $username, password: $password, autoCommit: $autoCommit);
        }
        throw new DatabaseDriverMissing(
            'Firebird requires ext-interbase (ibase_*/fbird_* functions) or the pdo_firebird PDO driver. '
            . 'ext-interbase was removed from PHP core in 7.4 (PECL-only); enable pdo_firebird instead.'
        );
    }

    /**
     * Resolve an explicit Firebird driver choice: a `?driver=` URL query param
     * (per-connection, wins) then the `TINA4_FIREBIRD_DRIVER` env var (app-wide).
     * Returns 'pdo', 'interbase', or '' (auto). `ibase` is accepted as a synonym
     * for 'interbase'.
     */
    private static function firebirdDriverPreference(#[\SensitiveParameter] string $url): string
    {
        // The shared URL rule (a '?' inside the password is not the query), and
        // ADR-0113: an option Firebird does not honour is refused here, before
        // any driver is picked or connected.
        $raw = FirebirdAdapter::urlOptions($url)['driver'] ?? '';
        if ($raw === '') {
            $raw = (string) (\Tina4\DotEnv::getEnv('TINA4_FIREBIRD_DRIVER') ?? '');
        }
        $raw = strtolower(trim($raw));
        return match ($raw) {
            'pdo', 'pdo_firebird' => 'pdo',
            'interbase', 'ibase', 'firebird' => 'interbase',
            default => '',
        };
    }

    /**
     * Create the raw DatabaseAdapter from a connection URL string.
     *
     * @param string $url Connection URL
     * @param bool|null $autoCommit Override auto-commit setting
     * @return DatabaseAdapter
     * @throws \InvalidArgumentException If the URL scheme is unsupported
     * @throws \RuntimeException If the required PHP extension is missing
     */
    private static function createAdapter(#[\SensitiveParameter] string $url, ?bool $autoCommit = null, string $username = '', #[\SensitiveParameter] string $password = ''): DatabaseAdapter
    {
        // `sqlite3:` is a documented alias for `sqlite:`. Normalise it FIRST:
        // the guards below all test `sqlite:`, which is FALSE for `sqlite3:`,
        // so the URL fell straight past this whole block and was taken as a
        // literal filename - producing a database file named "sqlite3:app.db".
        // Not merely ugly: a colon is an illegal filename character on Windows,
        // so the documented alias was unusable there.
        //
        // DatabaseUrl::parse already normalises it (DatabaseUrl.php:91). This
        // method re-implements the strip rather than calling it, which is
        // exactly how the two drifted apart. Collapsing them is filed as
        // follow-on work.
        if (str_starts_with($url, 'sqlite3:')) {
            $url = 'sqlite:' . substr($url, 8);
        }

        // Handle SQLite special cases
        if ($url === ':memory:' || $url === 'sqlite::memory:' || $url === 'sqlite:///:memory:') {
            return self::makeSqlite(':memory:', $autoCommit);
        }

        if (str_starts_with($url, 'sqlite:')) {
            // Strip the scheme on the RAW string (sqlite:/// -> sqlite:// -> sqlite:),
            // matching DatabaseUrl and tina4-python/ruby/nodejs. This keeps the documented
            // forms (three slashes = relative to cwd, four = absolute) AND makes a one-slash
            // absolute path (sqlite:/abs/app.db) resolve absolute instead of being mis-read
            // as a bare "sqlite:/abs/app.db" filename by the .db branch below (the footgun).
            //   sqlite:///data/app.db  -> "data/app.db"   (relative)
            //   sqlite:////abs/app.db  -> "/abs/app.db"   (absolute)
            //   sqlite:/abs/app.db     -> "/abs/app.db"   (absolute — the fix)
            //   sqlite:///C:/Users/app -> "C:/Users/app"  (Windows absolute)
            if (str_starts_with($url, 'sqlite:///')) {
                $path = substr($url, 10);   // "sqlite:///" is 10 chars
            } elseif (str_starts_with($url, 'sqlite://')) {
                $path = substr($url, 9);
            } else {
                $path = substr($url, 7);    // "sqlite:"
            }
            // Windows: drop the leading "/" before a drive letter (sqlite:///C:/...).
            if (preg_match('/^\/[A-Za-z]:/', $path)) {
                $path = substr($path, 1);
            }
            return self::makeSqlite($path === '' ? ':memory:' : $path, $autoCommit);
        }

        // ODBC: the part after odbc:/// is a raw ODBC connection string
        // (DSN=... or DRIVER={...};...), NOT a parseable URL - parse_url() chokes
        // on the braces, spaces and semicolons, so it must be special-cased like
        // sqlite BEFORE the generic parser (which is why `odbc:///...` used to
        // fail "Cannot determine database type" despite being in the map). The
        // credentials passed separately are honoured by ODBCAdapter.
        if (str_starts_with($url, 'odbc:')) {
            if (str_starts_with($url, 'odbc:///')) {
                $connectionString = substr($url, 8);
            } elseif (str_starts_with($url, 'odbc://')) {
                $connectionString = substr($url, 7);
            } else {
                $connectionString = substr($url, 5);   // "odbc:"
            }
            return new ODBCAdapter($connectionString, $username, $password, $autoCommit);
        }

        // For a bare file path ending in .db or .sqlite, assume SQLite
        if (!str_contains($url, '://') && preg_match('/\.(db|sqlite|sqlite3)$/i', $url)) {
            return self::makeSqlite($url, $autoCommit);
        }

        // Parse standard URL - by the framework's one URL rule, not
        // parse_url(), which accepted "postgres:/u:pw@h" and handed the
        // adapter "u:pw@h" as the database name (GHSA-h2mr-m3v3-cq8c).
        try {
            $parts = \Tina4\DatabaseUrl::parseParts($url);
        } catch (\InvalidArgumentException $e) {
            // Never the raw value, never chained: this is the SECOND copy of
            // the invalid-URL message (DatabaseUrl has the first) and it
            // leaked the password the same way - measured 2026-08-02 with a
            // bad port. The reason is generic or holds only the redacted URL.
            throw new \InvalidArgumentException(
                'Database: Cannot determine database type - ' . $e->getMessage() . '. '
                . "Use a URL like 'postgres://user:pass@host/db' or 'sqlite:///path/to/db'."
            );
        }

        $scheme = strtolower($parts['scheme']);

        if (!isset(self::ADAPTER_MAP[$scheme])) {
            throw new \InvalidArgumentException(
                "Database: Unsupported database scheme '{$scheme}'. "
                . 'Supported: ' . implode(', ', array_unique(array_keys(self::ADAPTER_MAP)))
            );
        }

        $adapterClass = self::ADAPTER_MAP[$scheme];

        return match ($adapterClass) {
            SQLite3Adapter::class => self::makeSqlite(
                ltrim($parts['path'] ?? ':memory:', '/'),
                $autoCommit,
            ),
            PostgresAdapter::class => self::makePostgres($url, $autoCommit, $username, $password),
            MySQLAdapter::class => new MySQLAdapter($url, username: $username, password: $password, autoCommit: $autoCommit),
            MSSQLAdapter::class => new MSSQLAdapter($url, username: $username, password: $password, autoCommit: $autoCommit),
            FirebirdAdapter::class => self::makeFirebird(
                $url,
                $username !== '' ? $username : (isset($parts['user']) ? urldecode($parts['user']) : 'SYSDBA'),
                $password !== '' ? $password : (isset($parts['pass']) ? urldecode($parts['pass']) : 'masterkey'),
                $autoCommit,
            ),
            MongoDBAdapter::class => new MongoDBAdapter(
                $url,
                username: $username,
                password: $password,
                autoCommit: $autoCommit,
            ),
            ODBCAdapter::class => new ODBCAdapter(
                // Strip leading slashes from the path — everything after odbc:/// is the DSN/connection string
                ltrim($parts['path'] ?? '', '/'),
                username: $username !== '' ? $username : (isset($parts['user']) ? urldecode($parts['user']) : ''),
                password: $password !== '' ? $password : (isset($parts['pass']) ? urldecode($parts['pass']) : ''),
                autoCommit: $autoCommit,
            ),
        };
    }
}
