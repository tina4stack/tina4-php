<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

namespace Tina4\Database;

/**
 * The PostgreSQL readiness probe (ADR-0046 decision B), held to the probe's
 * deadline by libpq's own non-blocking API: a connect polled with
 * pg_connect_poll() and a query sent with pg_send_query(), both waited on with
 * stream_select() against the exact remaining budget.
 *
 * Used by {@see PostgresAdapter} only; it reads the adapter's $db link,
 * $hooksOwed flag, open(), connectionIsDead(), connectBudget() and dsnTarget().
 * Proven by HealthContractTest on a real blackhole listener, a real TCP proxy
 * that freezes an established link, and a real pg_sleep on the lab server.
 */
trait PostgresReadinessTrait
{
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
            $this->failProbe('the readiness probe could not be sent');
        }
        $socket = pg_socket($db);
        while (pg_connection_busy($db)) {
            if (!self::waitForSocket($socket, $deadline, false)) {
                $this->failProbe(sprintf('no answer to the readiness probe within %.2f seconds', $seconds));
            }
            if (!@pg_consume_input($db)) {
                $this->failProbe('the connection failed during the readiness probe');
            }
        }
        if (!self::drainProbeResult($db)) {
            throw new \RuntimeException('PostgresAdapter: the readiness probe failed');
        }
    }

    /**
     * Read every result the answered probe left on $db, so the link is idle
     * again; true when one of them carried the row.
     *
     * @param \PgSql\Connection|resource $db
     */
    private static function drainProbeResult($db): bool
    {
        $ok = false;
        while (($result = pg_get_result($db)) !== false) {
            $ok = $ok || pg_result_status($result) === PGSQL_TUPLES_OK;
        }
        return $ok;
    }

    /**
     * Abandon the link the probe was using and throw $reason.
     *
     * @throws \RuntimeException Always
     */
    private function failProbe(string $reason): never
    {
        $this->abandonConnection();
        throw new \RuntimeException('PostgresAdapter: ' . $reason);
    }

    /**
     * Open a link for open(). Inside a readiness probe libpq's own
     * connect_timeout cannot hold the deadline (whole seconds, 2-second floor),
     * so the non-blocking connect is polled against the exact remaining budget.
     *
     * @return \PgSql\Connection|resource|false
     */
    private function connectLink(#[\SensitiveParameter] string $dsn)
    {
        $budget = $this->connectBudget();
        return $budget === null
            ? @pg_connect($dsn, PGSQL_CONNECT_FORCE_NEW)
            : $this->connectWithin($dsn, $budget);
    }

    /**
     * Open a connection with libpq's non-blocking connect, polled against
     * $budget seconds. Returns false when the server refuses it.
     *
     * @return \PgSql\Connection|resource|false
     * @throws \RuntimeException When the budget runs out first
     */
    private function connectWithin(#[\SensitiveParameter] string $dsn, float $budget)
    {
        $deadline = hrtime(true) + (int) round($budget * 1e9);
        $conn = @pg_connect($dsn, PGSQL_CONNECT_FORCE_NEW | PGSQL_CONNECT_ASYNC);
        $state = $conn === false ? PGSQL_POLLING_FAILED : pg_connect_poll($conn);
        while ($state !== PGSQL_POLLING_OK && $state !== PGSQL_POLLING_FAILED) {
            if (!self::waitForSocket(pg_socket($conn), $deadline, $state === PGSQL_POLLING_WRITING)) {
                @pg_close($conn);
                throw new \RuntimeException(sprintf(
                    'PostgresAdapter: connect to %s timed out after %.2f seconds (the readiness deadline)',
                    self::dsnTarget($dsn),
                    $budget
                ));
            }
            $state = pg_connect_poll($conn);
        }
        if ($state === PGSQL_POLLING_OK) {
            return $conn;
        }
        if ($conn !== false) {
            @pg_close($conn);
        }
        return false;
    }

    /**
     * Wait until $socket is readable (or writable, while libpq is writing),
     * but never past $deadline (hrtime nanoseconds). False when time ran out.
     *
     * @param resource $socket
     */
    private static function waitForSocket($socket, int|float $deadline, bool $writing): bool
    {
        $left = ($deadline - hrtime(true)) / 1e9;
        if ($left <= 0) {
            return false;
        }
        $read = $writing ? [] : [$socket];
        $write = $writing ? [$socket] : [];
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
}
