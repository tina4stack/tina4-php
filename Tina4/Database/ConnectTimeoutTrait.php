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
 * The shared connect bound — TINA4_DATABASE_CONNECT_TIMEOUT.
 *
 *   unit:       SECONDS
 *   default:    10
 *   <= 0:       disables the bound (unbounded — the old behaviour)
 *   garbage:    warn and use 10
 *   on expiry:  throw, naming the host, the port, the elapsed seconds, and
 *               the variable that tunes it
 *
 * A database connect that can block forever hangs the application with no log,
 * no error and no signal: the process sits at 0.0% CPU looking healthy while
 * every request behind it queues. The Node sibling measured a Firebird driver
 * that never called back sitting for 16 minutes.
 *
 * MEASURED HERE (Ubuntu 24.04.4 LTS x86_64, PHP 8.3.6) against a REAL socket
 * that accepts and never replies — a listening socket whose owner never
 * accept()s, so the kernel completes the TCP handshake from the listen backlog
 * and the driver then waits forever for a reply. Nothing is simulated; the peer
 * is the OS TCP stack. With no bound armed, SEVEN of the eight drivers blocked
 * past 25s: ext-pgsql, pdo_pgsql, mysqli, pdo_mysql, pdo_dblib, ext-interbase
 * and PDO_Firebird. Only ext-mongodb stopped on its own (10.01s).
 *
 * Each adapter arms its OWN driver's timeout. No sleep, no signal, no watchdog
 * thread: only the driver can abandon its own socket cleanly, and PHP cannot
 * interrupt a blocking call inside a C driver (MEASURED: pcntl_alarm with an
 * async SIGALRM handler did NOT interrupt ibase_connect() or PDO_Firebird —
 * libfbclient retries through EINTR, so the alarm never lands).
 *
 * The mechanism per driver was chosen by MEASUREMENT, not by documentation —
 * two of the documented ones do not do what they say:
 *
 *   ext-pgsql      connect_timeout=N in the libpq conninfo            3.00s
 *   pdo_pgsql      PDO::ATTR_TIMEOUT — NOT the DSN. pdo_pgsql appends
 *                  its own "connect_timeout=<ATTR_TIMEOUT|30>" to the
 *                  conninfo and libpq lets the LAST duplicate win, so a
 *                  connect_timeout put in the DSN is silently overridden
 *                  (measured: DSN copy still blocked past 25s)          3.00s
 *   mysqli         MYSQLI_OPT_CONNECT_TIMEOUT *and* MYSQLI_OPT_READ_TIMEOUT
 *                  via mysqli_init()/real_connect(). CONNECT_TIMEOUT alone
 *                  bounds only the TCP connect, not the greeting-packet read
 *                  (measured: CONNECT_TIMEOUT alone still blocked past 25s) 3.00s
 *   ext-mongodb    connectTimeoutMS + serverSelectionTimeoutMS on the URI 3.00s
 *   sqlsrv         LoginTimeout in the connection info
 *   pdo_odbc       PDO::ATTR_TIMEOUT (SQL_ATTR_LOGIN_TIMEOUT)
 *   pdo_dblib      PDO::ATTR_TIMEOUT + DBLIB_ATTR_CONNECTION_TIMEOUT
 *   Firebird       NO driver mechanism exists in ext-interbase or
 *                  PDO_Firebird — neither exposes isc_dpb_connect_timeout.
 *                  Bounded by {@see preflightConnectTimeout()} instead.
 *
 * SQLite is absent on purpose: it opens a local file and has no network to
 * block on, so there is nothing to bound.
 */
trait ConnectTimeoutTrait
{
    /** Contract default, in SECONDS, when the variable is unset or garbage. */
    private const CONNECT_TIMEOUT_DEFAULT = 10;

    /**
     * Monotonic clock (hrtime, nanoseconds) at the moment the driver connect
     * was armed. A timeout is decided and reported on this clock only: a
     * wall-clock step (NTP, a resumed VM, WSL2, Docker Desktop) during the
     * connect can neither make a fast failure a timeout nor print a duration
     * the connect never took.
     */
    private int|float $connectStartedAtMonotonic = 0;

    /** Seconds armed for the current connect; <= 0 means unbounded. */
    private int $connectTimeoutArmed = 0;

    /** Raw values already warned about, so a reconnect loop cannot spam the log. */
    private static array $connectTimeoutWarned = [];

    /**
     * Arm the bound and start the clock. Call immediately before the driver
     * connect; the returned value is the timeout to hand the driver, and 0 or
     * less means "do not arm anything — wait indefinitely, as before".
     */
    protected function beginConnectTimeout(): int
    {
        $armed = $this->resolveConnectTimeout();
        // Inside a readiness probe the connect may not outlive the probe's
        // deadline (ADR-0046 decision B): the bound is the remaining budget,
        // rounded UP to the whole seconds these drivers take, and never longer
        // than the configured bound. 0 ("wait indefinitely") is bounded too.
        $budget = $this->connectBudget();
        if ($budget !== null) {
            $bounded = max(1, (int) ceil($budget));
            $armed = $armed > 0 ? min($armed, $bounded) : $bounded;
        }
        $this->connectTimeoutArmed = $armed;
        $this->connectStartedAtMonotonic = hrtime(true);

        return $this->connectTimeoutArmed;
    }

    /**
     * Seconds left on the readiness probe this connect is running inside, or
     * null outside one. A driver that takes fractional seconds (libpq's
     * non-blocking connect, a bounded TCP pre-flight) uses this exact value;
     * the rest get it rounded up through beginConnectTimeout().
     */
    protected function connectBudget(): ?float
    {
        return \Tina4\Readiness::remainingSeconds();
    }

    /**
     * Throw the contract exception if the armed bound has been reached.
     *
     * Call this at the adapter's connect-FAILURE site, before its own error
     * path, so a genuine driver error (bad password, no such database) still
     * reports its real cause and only a real expiry reports a timeout.
     *
     * Prefer the driver's explicit timeout diagnosis at the deadline boundary.
     * Its native clock can expire a fraction before PHP's next microtime()
     * sample reaches the same integer duration. MEASURED usual overshoot at a
     * 3s bound — ext-pgsql 3.002781s, pdo_pgsql 3.003829s, mysqli 3.002987s,
     * ext-mongodb 3.003139s — but GitHub Actions observed ext-pgsql returning
     * "timeout expired" just below the PHP-side comparison.
     *
     * This TRANSLATES the driver's failure rather than pre-empting it: the
     * driver's own timer is the only timer, so the operator's N means N (no
     * grace inflating it to N + something), and the driver's diagnosis — often
     * the more specific one — is KEPT, both appended to the message and set as
     * the previous exception. Without the translation the operator gets the
     * raw driver text ("timeout expired", "MySQL server has gone away", "No
     * suitable servers found"), none of which names a variable to tune and
     * most of which name no host or port.
     *
     * @param string $engine Adapter label for the message (e.g. "PostgresAdapter").
     * @param string $target What it tried to reach, as "host:port".
     *                       #[\SensitiveParameter]: a connection string without "://"
     *                       is taken whole as the host, password and all, and ODBC
     *                       passes its whole connection string. $cause too: a driver's
     *                       message can repeat that host.
     * @param string|\Throwable|null $cause The driver's own failure, kept as the cause.
     */
    protected function throwIfConnectTimedOut(
        string $engine,
        #[\SensitiveParameter] string $target,
        #[\SensitiveParameter] string|\Throwable|null $cause = null
    ): void {
        $error = self::connectTimeoutError(
            $engine,
            $target,
            (hrtime(true) - $this->connectStartedAtMonotonic) / 1e9,
            $this->connectTimeoutArmed,
            $cause
        );
        if ($error !== null) {
            throw $error;
        }
    }

    /**
     * The contract exception for a connect failure, or null when the failure
     * is not a timeout. Pure: it reads no clock, so every case is testable
     * with the elapsed times as plain numbers.
     *
     * A timeout is a MONOTONIC elapsed at or past the armed bound, or the
     * driver's own timeout diagnosis, and the message reports that monotonic
     * elapsed - the same clock in all four frameworks. It used to be decided on
     * the wall clock, so a wall-clock step turned a fast failure into a
     * "timeout".
     *
     * @param string $engine Adapter label for the message (e.g. "PostgresAdapter").
     * @param string $target What it tried to reach, as "host:port" (redacted for display).
     * @param float  $elapsedMonotonic Seconds elapsed on the monotonic clock; decides and is reported.
     * @param int    $armed  Seconds armed; <= 0 means unbounded (never a timeout).
     * @param string|\Throwable|null $driverSaid The driver's own failure, kept as the cause.
     */
    public static function connectTimeoutError(
        string $engine,
        #[\SensitiveParameter] string $target,
        float $elapsedMonotonic,
        int $armed,
        #[\SensitiveParameter] string|\Throwable|null $driverSaid = null
    ): ?\RuntimeException {
        $driverText = $driverSaid instanceof \Throwable ? $driverSaid->getMessage() : (string) $driverSaid;
        $driverReportedTimeout = preg_match('/\b(?:timed\s+out|timeout(?:\s+expired)?)\b/i', $driverText) === 1;
        if ($armed <= 0 || ($elapsedMonotonic < $armed && !$driverReportedTimeout)) {
            return null;
        }

        $driverText = trim((string) preg_replace('/\s+/', ' ', $driverText));

        return new \RuntimeException(
            sprintf(
                '%s: connect to %s timed out after %.1f seconds '
                . '(TINA4_DATABASE_CONNECT_TIMEOUT=%d seconds; set it to 0 to wait indefinitely)',
                $engine,
                self::displayTarget($target),
                $elapsedMonotonic,
                $armed
            ) . ($driverText !== '' ? ' — the driver said: ' . $driverText : ''),
            0,
            $driverSaid instanceof \Throwable ? $driverSaid : null
        );
    }

    /**
     * The connect target as it may be printed. A plain "host:port" is shown
     * as is. Anything that can carry a credential - ODBC's whole
     * "DSN=..;PWD=.." string, or a user:pw@host value - goes through the
     * framework's one redaction rule first (GHSA-h2mr-m3v3-cq8c); it used to
     * be printed verbatim.
     */
    private static function displayTarget(#[\SensitiveParameter] string $target): string
    {
        if (str_contains($target, '=') || str_contains($target, '@')) {
            return \Tina4\DatabaseUrl::redact($target);
        }
        return $target;
    }

    /**
     * Bound the connect for a driver that has NO timeout of its own, by
     * reaching the port ourselves first with a bounded TCP connect.
     *
     * This is the Firebird path. ext-interbase and PDO_Firebird expose no
     * connect timeout, and libfbclient retries through EINTR so a signal
     * cannot interrupt it either (both MEASURED). A bounded TCP connect is
     * the only real bound left, and it covers the case that actually hangs
     * indefinitely at the network layer: a host that is down or behind a
     * firewall that DROPS rather than rejects.
     *
     * It does NOT cover a peer that completes the TCP handshake and then never
     * speaks the protocol — the pre-flight connects fine and hands over to the
     * driver, which then waits on libfbclient's own ConnectionTimeout
     * (firebird.conf, default 180s; MEASURED here at 180.10s, so finite but
     * far above this bound). Lowering that would mean writing a firebird.conf
     * and repointing the process-global FIREBIRD env var, which is cached by
     * the client library on first read and would silently change every other
     * Firebird connection in the process — not worth it.
     *
     * Skipped entirely for an embedded/local database (no host), which has no
     * socket to bound.
     *
     * @param string $engine Adapter label for the message.
     * @param string $host   Server host; '' for an embedded/local database.
     * @param int    $port   Server port.
     */
    protected function preflightConnectTimeout(string $engine, string $host, int $port): void
    {
        if ($this->connectTimeoutArmed <= 0 || $host === '' || $port <= 0) {
            return;
        }

        $socket = @stream_socket_client(
            "tcp://{$host}:{$port}",
            $errorNumber,
            $errorString,
            min((float) $this->connectTimeoutArmed, $this->connectBudget() ?? INF)
        );

        if ($socket !== false) {
            fclose($socket);
            return;
        }

        // Out of time is the contract failure; anything else (refused, DNS)
        // is a real error the driver will report better than we can, so let
        // it through to the driver rather than pre-empting its message.
        $this->throwIfConnectTimedOut($engine, "{$host}:{$port}", (string) $errorString);
    }

    /**
     * Resolve TINA4_DATABASE_CONNECT_TIMEOUT to whole seconds.
     *
     * Unset or blank is the default (silently). Anything that is not a whole
     * number of seconds is garbage: warn once per distinct value and use the
     * default. A value of 0 or less is a deliberate opt-out and is returned
     * as-is for the callers to read as "unbounded".
     */
    private function resolveConnectTimeout(): int
    {
        $raw = \Tina4\DotEnv::getEnv('TINA4_DATABASE_CONNECT_TIMEOUT');
        if ($raw === null || trim($raw) === '') {
            return self::CONNECT_TIMEOUT_DEFAULT;
        }

        $seconds = filter_var(trim($raw), FILTER_VALIDATE_INT);
        if ($seconds === false) {
            if (!isset(self::$connectTimeoutWarned[$raw])) {
                self::$connectTimeoutWarned[$raw] = true;
                \Tina4\Log::warning(
                    'TINA4_DATABASE_CONNECT_TIMEOUT must be a whole number of seconds, got '
                    . var_export($raw, true) . ' — using the default of '
                    . self::CONNECT_TIMEOUT_DEFAULT . ' seconds'
                );
            }

            return self::CONNECT_TIMEOUT_DEFAULT;
        }

        return $seconds;
    }
}
