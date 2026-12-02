<?php
/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Database\ConnectHooks;
use Tina4\Database\Database;
use Tina4\Database\DatabaseAdapter;
use Tina4\Database\PdoPostgresAdapter;
use Tina4\Database\PostgresAdapter;

/**
 * ADR-0110 (tina4-python#337): a reconnect no longer drops session state, or
 * half a transaction, silently.
 *
 * Since #244 the PostgreSQL adapters replace a connection the server dropped
 * and re-run the failed statement once. The new connection had none of the
 * old one's session state (SET, set_config), and nothing could restore it, so
 * an app whose row-level security reads a session setting saw every tenant's
 * rows. And the retry was decided by the framework's own transaction flag
 * only: after a raw-SQL BEGIN it re-ran the failed statement alone, in
 * autocommit, on the new connection.
 *
 * Now: Database::addConnectHook() hooks run on every connection and are
 * replayed after a reconnect, before any statement; TINA4_DB_RECONNECT_RETRY=
 * false surfaces the drop instead of re-running; and the retry reads the
 * SERVER's transaction status, so a raw BEGIN is never retried alone.
 *
 * NO MOCKS - a REAL PostgreSQL; the drop is a real pg_terminate_backend from a
 * second connection. Both the native ext-pgsql adapter and pdo_pgsql.
 */
final class PostgresReconnectSessionStateTest extends TestCase
{
    private const PG_DB = 'tina4_php';
    private const SETTING = "SELECT current_setting('app.tenant', true) AS v, pg_backend_pid() AS p";

    private ?\PgTestEnv $pg = null;

    protected function setUp(): void
    {
        $this->pg = \PgTestEnv::resolve();
        if (!$this->pg->reachable()) {
            $this->markTestSkipped(sprintf('[needs:postgres] PostgreSQL not reachable at %s:%d', $this->pg->host, $this->pg->port));
        }
        $this->setRetry(null);
    }

    protected function tearDown(): void
    {
        $this->setRetry(null);
    }

    private function setRetry(?string $value): void
    {
        if ($value === null) {
            putenv('TINA4_DB_RECONNECT_RETRY');
            unset($_ENV['TINA4_DB_RECONNECT_RETRY']);
            return;
        }
        putenv("TINA4_DB_RECONNECT_RETRY={$value}");
        $_ENV['TINA4_DB_RECONNECT_RETRY'] = $value;
    }

    private function url(): string
    {
        return $this->pg->url(self::PG_DB);
    }

    private function killer(): Database
    {
        return Database::create($this->url(), username: $this->pg->user, password: $this->pg->pass);
    }

    private function drop(int $pid): void
    {
        $this->assertGreaterThan(0, $pid, 'no backend pid to drop');
        // query(), not fetch(): fetch() runs a count probe first, which would
        // terminate the backend before the page query reports on it.
        $gone = $this->killer()->query('SELECT pg_terminate_backend(?) AS g', [$pid])[0]['g'] ?? null;
        $this->assertTrue($gone === true || $gone === 't', 'pg_terminate_backend did not drop the connection');
    }

    /**
     * Read the setting through fetch(), the call that RAISES on a failed
     * statement (query() reports one through error() and an empty result).
     *
     * @return array{v: ?string, p: int}
     */
    private function setting(Database|DatabaseAdapter $db): array
    {
        $result = $db->fetch(self::SETTING);
        // Database::fetch() answers a DatabaseResult, an adapter's fetch() a page array.
        $row = ($result instanceof \Tina4\Database\DatabaseResult ? $result->records : $result["data"])[0];
        return ['v' => $row['v'] === '' ? null : $row['v'], 'p' => (int)$row['p']];
    }

    /** @return iterable<string, array{0: string}> */
    public static function adapters(): iterable
    {
        yield 'ext-pgsql' => ['native'];
        yield 'pdo_pgsql' => ['pdo'];
    }

    private function adapter(string $kind): DatabaseAdapter
    {
        if ($kind === 'native') {
            if (!function_exists('pg_connect')) {
                $this->markTestSkipped('[needs:postgres] ext-pgsql is not loaded.');
            }
            return new PostgresAdapter($this->url(), username: $this->pg->user, password: $this->pg->pass);
        }
        if (!in_array('pgsql', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('[needs:postgres] pdo_pgsql is not loaded.');
        }
        return new PdoPostgresAdapter($this->url(), username: $this->pg->user, password: $this->pg->pass);
    }

    public function testDatabaseHooksAreReplayedAfterAReconnectBeforeTheRetry(): void
    {
        $db = Database::create($this->url(), username: $this->pg->user, password: $this->pg->pass);
        $runs = 0;
        $db->addConnectHook(function (DatabaseAdapter $adapter) use (&$runs): void {
            $runs++;
            $adapter->query("SELECT set_config('app.tenant', 'acme', false)");
        });

        $before = $this->setting($db);
        $this->assertSame('acme', $before['v']);
        $runsBeforeDrop = $runs;

        $this->drop($before['p']);

        $after = $this->setting($db);
        $this->assertNotSame($before['p'], $after['p'], 'expected a new backend');
        $this->assertSame('acme', $after['v'], 'the reconnect dropped the hook\'s session state');
        $this->assertSame($runsBeforeDrop + 1, $runs, 'the hook runs exactly once per reconnect');
        $this->assertSame('acme', $this->setting($db)['v']);
    }

    public function testAHookAddedBeforeTheFirstConnectionRunsOnEachNewOne(): void
    {
        $db = Database::create($this->url(), username: $this->pg->user, password: $this->pg->pass, pool: 2);
        $db->addConnectHook(fn (DatabaseAdapter $a) => $a->query("SELECT set_config('app.tenant', 'acme', false)"));
        $this->assertSame('acme', $this->setting($db)['v']);
    }

    #[DataProvider('adapters')]
    public function testAnAdapterReplaysSharedHooksAfterAReconnect(string $kind): void
    {
        $adapter = $this->adapter($kind);
        $hooks = new ConnectHooks();
        $hooks->add(fn (DatabaseAdapter $a) => $a->query("SELECT set_config('app.tenant', 'acme', false)"));
        $adapter->useConnectHooks($hooks);
        $hooks->run($adapter);

        $before = $this->setting($adapter);
        $this->drop($before['p']);
        $after = $this->setting($adapter);

        $this->assertNotSame($before['p'], $after['p']);
        $this->assertSame('acme', $after['v']);
    }

    #[DataProvider('adapters')]
    public function testRetryOffSurfacesTheDropThenHealsWithoutTheOldState(string $kind): void
    {
        $this->setRetry('false');
        $adapter = $this->adapter($kind);
        $adapter->query("SELECT set_config('app.tenant', 'acme', false)");
        $before = $this->setting($adapter);
        $this->assertSame('acme', $before['v']);

        $this->drop($before['p']);

        $surfaced = false;
        try {
            $this->setting($adapter);
        } catch (\Throwable) {
            $surfaced = true;
        }
        $this->assertTrue($surfaced, 'TINA4_DB_RECONNECT_RETRY=false must surface the drop');

        $healed = $this->setting($adapter);
        $this->assertNotSame($before['p'], $healed['p']);
        $this->assertNull($healed['v'], 'per-request state is the caller\'s to restore');
    }

    #[DataProvider('adapters')]
    public function testARawBeginIsNeverRetriedAloneAfterADrop(string $kind): void
    {
        $table = 't4_pg_raw_begin_' . $kind;
        $adapter = $this->adapter($kind);
        $adapter->execute("DROP TABLE IF EXISTS {$table}");
        $adapter->execute("CREATE TABLE {$table} (id int)");
        $pid = $this->setting($adapter)['p'];

        $adapter->execute('BEGIN');
        $adapter->execute("INSERT INTO {$table} VALUES (1)");
        $this->drop($pid);

        $surfaced = false;
        try {
            $result = $adapter->execute("INSERT INTO {$table} VALUES (2)");
            $surfaced = $result === false || ($result instanceof \Tina4\DatabaseResult && $result->error !== null);
        } catch (\Throwable) {
            $surfaced = true;
        }

        $rows = $this->killer()->query("SELECT id FROM {$table}");
        $this->killer()->execute("DROP TABLE IF EXISTS {$table}");
        $this->assertSame([], $rows, 'half a transaction was committed on its own');
        $this->assertTrue($surfaced, 'the drop inside a raw transaction must reach the caller');
    }

    public function testAHookThatFailsOnTheReplayNeverLeavesAStatelessSession(): void
    {
        $db = Database::create($this->url(), username: $this->pg->user, password: $this->pg->pass);
        $calls = 0;
        $failOn = null;
        $db->addConnectHook(function (DatabaseAdapter $a) use (&$calls, &$failOn): void {
            $calls++;
            if ($calls === $failOn) {
                throw new \RuntimeException('tenant lookup failed');
            }
            $a->query("SELECT set_config('app.tenant', 'acme', false)");
        });
        $before = $this->setting($db);
        $failOn = $calls + 1;

        $this->drop($before['p']);
        $raised = null;
        try {
            $this->setting($db);
        } catch (\Throwable $e) {
            $raised = $e;
        }
        $this->assertNotNull($raised, 'the failed hook must reach the caller');

        $this->assertSame('acme', $this->setting($db)['v'], 'a statement ran on a session whose hook failed');
    }
}
