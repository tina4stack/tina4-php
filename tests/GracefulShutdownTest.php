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
 *
 * Feature 9 — graceful shutdown. The PHP quarter of the cross-framework
 * contract; the case names below are IDENTICAL in tina4-python, tina4-ruby and
 * tina4-nodejs on purpose, so the four suites can be read side by side.
 *
 * The contract:
 *   1. SIGTERM and SIGINT are trapped and run the same graceful shutdown.
 *   2. SIGHUP is NOT trapped — deliberate. The Rust CLI owns file watching and
 *      production logs go to stdout, so neither Puma's log-reopen nor
 *      gunicorn's config-reload use for SIGHUP is a Tina4 need.
 *   3. The listening socket stops accepting FIRST. A connection arriving after
 *      the signal gets a clean CONNECTION REFUSED — not a 503, not a TCP reset.
 *   4. An in-flight request runs to completion and its full response is written.
 *   5. The drain is bounded by TINA4_SHUTDOWN_TIMEOUT minus the cleanup reserve
 *      (ADR-0047: 25s of the default 30s); the hooks and resources get the rest.
 *   6. Exit code 0 on a handled signal.
 *
 * NO MOCKS. Every case spawns a REAL php process running the REAL Tina4 socket
 * server (tests/fixtures/graceful_shutdown_server.php), issues a REAL slow HTTP
 * request over a REAL socket, sends a REAL POSIX signal to that process, and
 * observes the REAL outcome and the REAL exit status. Nothing here calls a
 * handler function directly — that would test PHP's ability to call a closure,
 * not Tina4's ability to shut down.
 *
 * PROCESS HYGIENE. proc_open is given the ARRAY form, so there is no `sh -c`
 * layer and proc_get_status()['pid'] IS the php server. The exact pid is
 * signalled and, in teardown, escalated TERM -> KILL until the PORT is proven
 * free. The process GROUP is deliberately NOT signalled: with no shell in
 * between, the child sits in the TEST RUNNER's own group, so a negative-pid
 * kill would take phpunit down with it. fd 1 and 2 point at a real FILE — an
 * inherited descriptor makes a `phpunit | tee` pipeline hang forever even after
 * phpunit has printed its summary (see TestServer's docblock for the full
 * post-mortem).
 *
 * WINDOWS. There is no ext-pcntl and no SIGTERM, so the server traps Ctrl+C and
 * Ctrl+Break through sapi_windows_set_ctrl_handler(). The graceful cases (named
 * SIGTERM, identically to the other three suites) run there too: the fixture is
 * started in its own console process group and sent CTRL_BREAK_EVENT, which is
 * what a console or a service manager sends. Cases that cannot exist on Windows
 * (SIGINT to one child, SIGHUP) skip there with a reason naming why.
 */

use PHPUnit\Framework\TestCase;
use Tina4\WebSocket;

class GracefulShutdownTest extends TestCase
{
    /** How long the /slow route really blocks, in seconds. */
    private const SLOW_SECONDS = 2.0;

    /** How far into the slow request the signal is sent. */
    private const SIGNAL_DELAY_SECONDS = 0.6;

    /** Upper bound on a graceful shutdown for the exit-status cases. */
    private const EXIT_WAIT_SECONDS = 15.0;

    /**
     * How long /slow blocks in the stop-accepting cases. Windows answers a connect
     * to a CLOSED loopback port only after about 2s of SYN retries, and the cases
     * probe 127.0.0.1 and then [::1] after a listener close of about 1s, so the
     * drain must outlast about 5s or "refused" would arrive after the process had
     * exited. Measured on the windows-shutdown job: 5.0 was too short.
     */
    private const VERY_SLOW_SECONDS = 8.0;

    /**
     * How long the listeners may take to close once the signal is sent: half the
     * drain still to run, as in the Python master. Closing first is refused
     * within a few connects, closing last takes the whole drain, so the two can
     * never be confused. Measured close times: 1-6ms on an idle Linux box for
     * one process or a pool of 2, up to ~180ms with 192 busy loops on 24 cores,
     * and about 1s on Windows, where PHP's socket close waits up to 500ms per
     * listener (127.0.0.1 plus the [::1] sibling) before closesocket().
     */
    private const REFUSAL_BUDGET_SECONDS = (self::VERY_SLOW_SECONDS - self::SIGNAL_DELAY_SECONDS) / 2;

    /** connect() errno for a refused connection: Linux, BSD/macOS, Windows. */
    private const ECONNREFUSED = [111, 61, 10061];

    /** connect() errno for a handshake reset: Linux, BSD/macOS, Windows. */
    private const ECONNRESET = [104, 54, 10054];

    /** Connect timeout for the refusal probe: past Windows' ~2s refusal of a closed port. */
    private const PROBE_CONNECT_SECONDS = 3.0;

    /** Windows exit status of a process killed by an unhandled Ctrl+C / Ctrl+Break. */
    private const STATUS_CONTROL_C_EXIT = -1073741510;

    private const SKIP_NO_POSIX_SIGINT = '[needs:os=posix] Windows cannot send SIGINT (Ctrl+C) to a single '
        . 'child: a new console process group has Ctrl+C disabled, and group 0 would interrupt PHPUnit too';

    /** @var resource|null */
    private $process = null;

    private int $serverPid = 0;

    private int $serverPort = 0;

    private string $stateFile = '';

    private string $logFile = '';

    /** @var array<string, mixed>|null Final status, cached the moment the process stops. */
    private ?array $finalStatus = null;

    /** True when the fixture leads its own process group, so teardown may kill the group. */
    private bool $ownGroup = false;

    /** The forked request process a fork-mode case observed, killed in teardown if still alive. */
    private int $requestPid = 0;

    /** @var list<int> Every port handed to a fixture server, re-checked in tearDownAfterClass. */
    private static array $portsUsed = [];

    protected function setUp(): void
    {
        if (self::isWindows()) {
            if (!function_exists('sapi_windows_generate_ctrl_event')) {
                self::markTestSkipped('[needs:os=windows-cli] sapi_windows_generate_ctrl_event() is required to signal a real server');
            }
        } elseif (!function_exists('posix_kill') || !function_exists('pcntl_signal')) {
            self::markTestSkipped('ext-posix and ext-pcntl are required to signal a real server');
        }
        $unique = bin2hex(random_bytes(6));
        $this->stateFile = sys_get_temp_dir() . '/tina4_shutdown_' . $unique . '.state';
        $this->logFile = sys_get_temp_dir() . '/tina4_shutdown_' . $unique . '.log';
    }

    protected function tearDown(): void
    {
        $this->reapServer();
        foreach ([$this->stateFile, $this->logFile, $this->stateFile . '.sqlite', $this->stateFile . '.release'] as $file) {
            if ($file !== '' && file_exists($file)) {
                @unlink($file);
            }
        }
    }

    // ── the nine contract cases ────────────────────────────────────────────

    /** SIGTERM lets the in-flight request finish */
    public function testSigtermLetsTheInFlightRequestFinish(): void
    {
        $this->assertInFlightRequestSurvives();
    }

    /** SIGTERM stops accepting new connections */
    public function testSigtermStopsAcceptingNewConnections(): void
    {
        $this->startServer(slowSeconds: self::VERY_SLOW_SECONDS);
        $inFlight = $this->beginSlowRequest();
        $loopbacks = $this->listeningLoopbacks();
        usleep((int)(self::SIGNAL_DELAY_SECONDS * 1_000_000));

        $this->sendGracefulShutdown();
        // Knock until the door is shut, on every loopback listener. The
        // in-flight request is still being served the whole time, which is
        // exactly the window in which a listener left open accepts into the
        // kernel backlog and then resets the client. Under fork-per-request the
        // request runs in a child holding copies of every inherited socket.
        $verdicts = $this->awaitRefusalOn($loopbacks, $this->serverPort);
        $stateAtVerdict = $this->readState();
        $aliveAtVerdict = (bool)proc_get_status($this->process)['running'];

        $this->readResponse($inFlight);

        // The server must still be alive (draining) when the refusal arrives: a
        // refusal from a process the signal killed outright proves nothing about
        // closing the listener first. That holds under fork-per-request too: the
        // in-flight request runs in a child, and the server waits for it.
        $this->assertTrue(
            $aliveAtVerdict,
            'the server must still be running (draining) when the refusal arrives; '
            . 'a refusal from a process that already died proves nothing about closing the listener first'
        );

        $this->assertEveryListenerRefused($verdicts);
        $this->assertStringNotContainsString(
            'slow-finished',
            $stateAtVerdict,
            'the refusal must arrive WHILE the in-flight request is still draining; '
            . 'a refusal after the handler finished proves only that the process exited'
        );
    }

    /** SIGTERM exits with code 0 */
    public function testSigtermExitsWithCodeZero(): void
    {
        $this->assertSignalExitsCleanly();
    }

    /** SIGTERM releases the listening port */
    public function testSigtermReleasesTheListeningPort(): void
    {
        $this->startServer();
        $port = $this->serverPort;
        $inFlight = $this->beginSlowRequest();
        usleep((int)(self::SIGNAL_DELAY_SECONDS * 1_000_000));
        $this->sendGracefulShutdown();
        $response = $this->readResponse($inFlight);
        $status = $this->awaitExit();

        // The port must be released by the GRACEFUL path: a process killed by
        // the signal frees its port too, so on its own a rebind proves nothing.
        $this->assertStringContainsString('slow-done', $response, 'the drain must complete before the port is released');
        $this->assertSame(0, $status['exitcode'], 'the port must be released by a clean exit; log: ' . $this->readLog());

        $rebound = @stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $errstr);
        $this->assertIsResource(
            $rebound,
            "the port must be released on shutdown; rebinding {$port} failed: {$errstr} ({$errno})"
        );
        fclose($rebound);
    }

    /** SIGINT lets the in-flight request finish */
    #[\PHPUnit\Framework\Attributes\Group('posix')]
    public function testSigintLetsTheInFlightRequestFinish(): void
    {
        if (self::isWindows()) {
            self::markTestSkipped(self::SKIP_NO_POSIX_SIGINT);
        }
        $this->assertInFlightRequestSurvives(SIGINT);
    }

    /** SIGINT exits with code 0 */
    #[\PHPUnit\Framework\Attributes\Group('posix')]
    public function testSigintExitsWithCodeZero(): void
    {
        if (self::isWindows()) {
            self::markTestSkipped(self::SKIP_NO_POSIX_SIGINT);
        }
        $this->assertSignalExitsCleanly(SIGINT);
    }

    /**
     * SIGHUP is not trapped and terminates the process
     *
     * Pins the deliberate non-handling so nobody "fixes" it by accident: the
     * process must be gone AND killed BY the signal, not exited cleanly.
     */
    #[\PHPUnit\Framework\Attributes\Group('posix')]
    public function testSighupIsNotTrappedAndTerminatesTheProcess(): void
    {
        if (self::isWindows()) {
            self::markTestSkipped('[needs:os=posix] Windows has no SIGHUP');
        }
        $this->startServer();
        $this->signalServer(SIGHUP);
        $status = $this->awaitExit();

        $this->assertTrue(
            (bool)$status['signaled'],
            'SIGHUP must kill the process outright, not run a handler; the process exited with code '
            . var_export($status['exitcode'], true)
        );
        $this->assertSame(
            SIGHUP,
            $status['termsig'],
            'the process must be terminated by SIGHUP itself'
        );
    }

    /**
     * a registered background task does not block shutdown
     *
     * PHP's background tasks are tick callbacks on the server event loop
     * (Server::onTick / Server::tickCallbackCount), registered through
     * App::background(). A live one must not keep the loop alive past a signal.
     */
    public function testARegisteredBackgroundTaskDoesNotBlockShutdown(): void
    {
        $this->startServer(flags: ['background']);

        // Prove the task is really registered on the real loop before signalling,
        // so a no-op fixture can never make this case pass vacuously.
        $ticked = false;
        for ($attempt = 0; $attempt < 100; $attempt++) {
            if (str_contains($this->readState(), 'tick 1')) {
                $ticked = true;
                break;
            }
            usleep(50000);
        }
        $this->assertTrue($ticked, 'the real server must report exactly one registered tick callback: ' . $this->readState());

        $started = microtime(true);
        $this->sendGracefulShutdown();
        $status = $this->awaitExit();
        $elapsed = microtime(true) - $started;

        $this->assertSame(0, $status['exitcode'], 'a background task must not change the exit code');
        $this->assertLessThan(
            5.0,
            $elapsed,
            "a registered background task must not hold the process open; shutdown took {$elapsed}s"
        );
    }

    /**
     * TINA4_SHUTDOWN_TIMEOUT bounds the drain
     *
     * Booted with TINA4_SHUTDOWN_TIMEOUT=1 against a 5s handler and signalled
     * mid-request: the process must exit in well under 5s. The in-flight request
     * is expected to be cut short here — that is the point of a bound.
     */
    public function testShutdownTimeoutBoundsTheDrain(): void
    {
        $this->startServer(slowSeconds: 5.0, env: ['TINA4_SHUTDOWN_TIMEOUT' => '1']);
        $inFlight = $this->beginSlowRequest();
        usleep((int)(self::SIGNAL_DELAY_SECONDS * 1_000_000));

        $started = microtime(true);
        $this->sendGracefulShutdown();
        $status = $this->awaitExit();
        $elapsed = microtime(true) - $started;
        @fclose($inFlight);

        $this->assertLessThan(
            3.0,
            $elapsed,
            "TINA4_SHUTDOWN_TIMEOUT=1 must bound the drain of a 5s handler; the process took {$elapsed}s "
            . '(an unbounded drain waits for the whole handler)'
        );
        $this->assertSame(0, $status['exitcode'], 'a bounded shutdown still exits 0');
    }

    // ── the rest of the contract ───────────────────────────────────────────

    /**
     * A live WebSocket gets RFC 6455 close code 1001 ("going away").
     *
     * A real socket, a real handshake, a real signal, and the real bytes the
     * server puts on the wire — decoded here rather than trusted.
     */
    public function testALiveWebSocketIsToldItIsGoingAway(): void
    {
        $this->startServer();
        $webSocket = $this->openWebSocket();

        $this->sendGracefulShutdown();
        $frame = $this->readUntilClose($webSocket, 8.0);
        @fclose($webSocket);
        $this->awaitExit();

        $this->assertNotSame('', $frame, 'the server must send a close frame, not just drop the socket');
        $this->assertSame(
            WebSocket::OP_CLOSE,
            ord($frame[0]) & 0x0F,
            'the first frame after the signal must be a close frame'
        );

        $payloadLength = ord($frame[1]) & 0x7F;
        $this->assertGreaterThanOrEqual(2, $payloadLength, 'a close frame must carry a close code');
        $closeCode = unpack('n', substr($frame, 2, 2))[1];
        $this->assertSame(
            WebSocket::CLOSE_GOING_AWAY,
            $closeCode,
            "a shutting-down server must send close code 1001 (going away); got {$closeCode}"
        );
    }

    // An invalid TINA4_SHUTDOWN_TIMEOUT no longer warns and falls back to 30:
    // since ADR-0047 it stops the boot naming the variable. That is the shared
    // contract now - ShutdownContractTest, SD-V01..SD-V12.

    /**
     * A teardown step that THROWS during a handled signal still exits 0, not 255.
     *
     * The server traps SIGTERM with pcntl_async_signals(true), so the handler runs
     * at an arbitrary VM instruction boundary. A throw from inside it escapes from
     * that arbitrary point and, being uncatchable there, fatals the process —
     * turning a signal that must "drain and exit 0" into exit 255. That is the
     * exact intermittent failure that flaked release CI (a different shutdown case
     * each run, exit 255), and the handler bodies are now exception-safe.
     *
     * Deterministic, root-independent, NO MOCKS: TINA4_LOG_STRICT makes a failing
     * log sink RAISE instead of degrading, and an error.log that is a real
     * DIRECTORY cannot be opened for writing even by root (EISDIR), so the failure
     * is certain on every platform. TINA4_SHUTDOWN_TIMEOUT=1 with a 5s request in
     * flight makes the drain deadline pass, so the shutdown emits its
     * shutdown_timeout WARNING into that error sink - a real throw on the real
     * signal path of a real server process. (An invalid timeout used to provoke
     * the warning; since ADR-0047 that stops the boot.)
     *
     * Mutation proof: make ShutdownCoordinator::write() re-raise and this case
     * goes red (the throw escapes the drain and the child exits 255); restore it
     * and it is green.
     */
    public function testATeardownThrowDuringShutdownStillExitsZero(): void
    {
        $logDir = sys_get_temp_dir() . '/tina4_strictlog_' . bin2hex(random_bytes(6));
        mkdir($logDir, 0755, true);
        // The error sink's per-write LOCK file as a DIRECTORY. The sink OPENS fine
        // at boot (directory layout: tina4.log + error.log), so the server starts
        // and serves /ping — but the error sink is only WRITTEN for WARNING+, and
        // each write first does fopen('<error.log>.pid-lock', 'c'), which fails on
        // a directory even for root. Boot logs are INFO (main sink only), so the
        // broken lock is untouched until shutdown emits a WARNING. Deterministic
        // and permission-independent — no EISDIR-at-open, no chmod games.
        mkdir($logDir . '/error.log.pid-lock', 0755, true);

        try {
            // TINA4_SHUTDOWN_TIMEOUT=1 against a 5s request: the drain deadline
            // passes with the request in flight, and the shutdown_timeout WARNING
            // routes to the error sink and raises under strict.
            $this->startServer(slowSeconds: 5.0, env: [
                'TINA4_LOG_STRICT'       => 'true',
                'TINA4_LOG_OUTPUT'       => 'both',
                'TINA4_LOG_DIR'          => $logDir,
                'TINA4_SHUTDOWN_TIMEOUT' => '1',
            ]);
            $inFlight = $this->beginSlowRequest();
            $this->sendGracefulShutdown();
            $status = $this->awaitExit();
            @fclose($inFlight);

            $this->assertFalse(
                (bool)$status['signaled'],
                'a strict-log failure during shutdown must be handled, not kill the process (termsig '
                . var_export($status['termsig'], true) . ')'
            );
            $this->assertSame(
                0,
                $status['exitcode'],
                'a teardown step that throws must still drain and exit 0, never fatal (255); log: '
                . $this->readLog()
            );
        } finally {
            @rmdir($logDir . '/error.log.pid-lock');
            foreach (glob($logDir . '/*') ?: [] as $leftover) {
                @unlink($leftover);
            }
            @rmdir($logDir);
        }
    }

    /**
     * The database connection is really closed during shutdown, and resiliently.
     *
     * SQLite keeps its -wal/-shm sidecars for exactly as long as a connection is
     * open, so the fixture can see from inside the live process that an
     * onShutdown() hook still had the connection (hooks run first, ADR-0047) and
     * that it was genuinely released by the time App::run() returned, rather
     * than merely abandoned to process exit.
     */
    public function testTheDatabaseConnectionIsClosedDuringShutdown(): void
    {
        $this->startServer(flags: ['database']);
        $this->assertStringContainsString(
            'database-open',
            $this->readState(),
            'the fixture must really open a database before this proves anything'
        );

        $this->sendGracefulShutdown();
        $status = $this->awaitExit();
        $state = $this->readState();

        $this->assertStringContainsString(
            'database-open-in-hook yes',
            $state,
            "an onShutdown() hook must run while the database is still open; state: {$state}"
        );
        $this->assertStringContainsString(
            'database-still-open no',
            $state,
            "shutdown must close the database connection, not leave it to process exit; state: {$state}"
        );
        $this->assertStringContainsString(
            'second-close-survived',
            $state,
            'closing an already-closed connection must be logged at worst, never fatal'
        );
        $this->assertSame(
            0,
            $status['exitcode'],
            'a database failure during shutdown must never change the exit code; log: ' . $this->readLog()
        );
    }

    /**
     * an embedded App without an event loop is still killable by SIGTERM
     *
     * The severest case in this file, and the reason App::registerSignalHandlers()
     * was deleted rather than merely bypassed. A handler installed at App
     * CONSTRUCTION suppresses the default terminate action, but its PHP callback
     * only ever runs from pcntl_signal_dispatch() — which the server event loop
     * calls and an embedder does not. The result was a process that IGNORED
     * SIGTERM outright: `kill` and `docker stop` became no-ops with no workaround
     * available to the embedder.
     *
     * This is the documented integration shape (App::__invoke for Swoole /
     * RoadRunner / FrankenPHP / ReactPHP) and the shape of the scaffolded
     * index.php, so it is not a hypothetical. Server::start() is the ONLY place
     * allowed to trap signals; anything that registers one earlier has to keep
     * this green.
     */
    public function testAnEmbeddedAppWithoutAnEventLoopIsStillKillableBySigterm(): void
    {
        $this->startEmbeddedApp();

        $started = microtime(true);
        $this->sendGracefulShutdown();
        $status = $this->awaitExit(8.0, 'an embedded App with no event loop');
        $elapsed = microtime(true) - $started;

        if (self::isWindows()) {
            // Windows reports no signal; a process killed by an unhandled
            // CTRL_BREAK_EVENT exits with STATUS_CONTROL_C_EXIT instead.
            $this->assertSame(
                self::STATUS_CONTROL_C_EXIT,
                $status['exitcode'],
                'an App with no event loop must still die on CTRL_BREAK_EVENT — it exited with code '
                . var_export($status['exitcode'], true)
                . ', which means a ctrl handler swallowed the event and the process ran on'
            );
        } else {
            $this->assertTrue(
                (bool)$status['signaled'],
                'an App with no event loop must still die on SIGTERM — it exited with code '
                . var_export($status['exitcode'], true)
                . ', which means a handler swallowed the signal and the process ran on'
            );
            $this->assertSame(
                SIGTERM,
                $status['termsig'],
                'the process must be terminated by SIGTERM itself'
            );
        }
        $this->assertStringNotContainsString(
            'SURVIVED-SIGTERM',
            $this->readState(),
            'the embedded App outlived a SIGTERM and finished its loop — the process was unkillable'
        );
        $this->assertLessThan(
            3.0,
            $elapsed,
            "SIGTERM must take effect at once; the process lingered {$elapsed}s"
        );
    }

    /**
     * TINA4_DEFAULT_WEBSERVER is accepted and changes nothing in PHP.
     *
     * The env surface is uniform across all four frameworks, but this one only
     * SWITCHES anything where there is a third-party server to hand off to
     * (Python -> uvicorn, Ruby -> Puma). PHP always serves from its own built-in
     * server, so the setting is a genuine no-op here — and "no-op" has to mean
     * boots and serves exactly as before, not "ignored because boot failed".
     *
     * Lives with the server-lifecycle harness because it needs a REAL booted
     * Tina4 server, and this file owns the only one; duplicating the spawn/reap
     * machinery into an env-only test file would be the worse trade.
     */
    public function testDefaultWebserverEnvIsAcceptedAndStillServes(): void
    {
        // startServer() only returns once the real server has answered /ping,
        // so reaching this line already proves the setting did not break boot.
        $this->startServer(env: ['TINA4_DEFAULT_WEBSERVER' => 'TRUE']);

        $probe = @stream_socket_client("tcp://127.0.0.1:{$this->serverPort}", $errno, $errstr, 2.0);
        $this->assertIsResource($probe, "the server must still accept: {$errstr} ({$errno})");
        fwrite($probe, "GET /ping HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
        $answer = $this->readUntilClose($probe, 3.0);
        @fclose($probe);

        $this->assertStringContainsString('pong', $answer, 'the built-in server must serve exactly as before');

        $this->sendGracefulShutdown();
        $status = $this->awaitExit();

        $this->assertSame(0, $status['exitcode'], 'shutdown is unaffected too');
        $this->assertStringNotContainsString(
            'TINA4_DEFAULT_WEBSERVER',
            $this->readLog(),
            'the setting must be accepted silently — never warned about or rejected as unknown'
        );
    }

    // ── fork-per-request, the POSIX default ────────────────────────────────
    //
    // Every case above runs in whatever mode the platform defaults to, which on
    // Linux and macOS is fork-per-request: the slow request is served by a
    // forked CHILD, not by the process the test signals. These cases pin that
    // mode explicitly and check the child, because the parent-only cases above
    // could pass without the parent draining anything: a parent that exited at
    // once left the child running on its own, so the request still finished and
    // the "bounded" exit was fast for the wrong reason.

    /**
     * Fork mode: SIGTERM to the server waits for the in-flight request process.
     *
     * The signal goes to the server alone, the way Kubernetes and `docker stop`
     * deliver it to PID 1. The server must stay up until the forked child has
     * written its response, then exit 0, leaving no request process behind.
     */
    #[\PHPUnit\Framework\Attributes\Group('posix')]
    public function testForkModeSigtermToTheServerWaitsForTheInFlightRequest(): void
    {
        $this->startForkServer(flags: ['gated']);
        $inFlight = $this->beginSlowRequest();
        $child = $this->requestProcessPid();

        $started = microtime(true);
        $this->signalServer(SIGTERM);
        $this->releaseSlowRequest();
        $status = $this->awaitExit();
        $elapsed = microtime(true) - $started;
        $response = $this->readResponse($inFlight);

        $this->assertGreaterThan(
            self::SLOW_SECONDS - 0.1,
            $elapsed,
            "the server must drain the in-flight request process before it exits; it exited after {$elapsed}s "
            . 'while the request still had ' . self::SLOW_SECONDS . 's to run'
        );
        $this->assertStringContainsString('slow-finished', $this->readState(), 'the handler must run to completion');
        $this->assertStringContainsString('slow-done', $response, 'the in-flight request must get its whole response');
        $this->assertSame(0, $status['exitcode'], 'a drained shutdown exits 0; log: ' . $this->readLog());
        $this->assertProcessGone($child, 'the request process must be gone once the server has exited');
    }

    /**
     * Fork mode: TINA4_SHUTDOWN_TIMEOUT bounds the in-flight request process.
     *
     * A 5s handler, a 1s budget, SIGTERM to the server alone. The server must
     * exit 0 inside the budget AND take the overrunning request process with it.
     * A server that just exits leaves the child running with no bound at all.
     */
    #[\PHPUnit\Framework\Attributes\Group('posix')]
    public function testForkModeShutdownTimeoutKillsAnOverrunningRequestProcess(): void
    {
        $this->startForkServer(slowSeconds: 5.0, env: ['TINA4_SHUTDOWN_TIMEOUT' => '1']);
        $inFlight = $this->beginSlowRequest();
        $child = $this->requestProcessPid();
        usleep((int)(self::SIGNAL_DELAY_SECONDS * 1_000_000));

        $started = microtime(true);
        $this->signalServer(SIGTERM);
        $status = $this->awaitExit();
        $elapsed = microtime(true) - $started;
        @fclose($inFlight);

        $this->assertLessThan(3.0, $elapsed, "TINA4_SHUTDOWN_TIMEOUT=1 must bound the drain; it took {$elapsed}s");
        $this->assertSame(0, $status['exitcode'], 'a bounded shutdown still exits 0; log: ' . $this->readLog());
        $this->assertProcessGone(
            $child,
            'the request process still running past TINA4_SHUTDOWN_TIMEOUT must be killed, not orphaned'
        );
        $this->assertStringNotContainsString('slow-finished', $this->readState(), 'the overrunning handler was cut short');
    }

    /**
     * Fork mode: a signal to the whole process group drains the in-flight request.
     *
     * A terminal's Ctrl+C, and any supervisor that signals the group, reaches
     * the request process too. It must not die on the spot: the server owns the
     * shutdown, and the request finishes within its budget.
     *
     */
    #[\PHPUnit\Framework\Attributes\Group('posix')]
    #[\PHPUnit\Framework\Attributes\DataProvider('groupSignals')]
    public function testForkModeProcessGroupSignalDrainsTheInFlightRequest(string $name): void
    {
        $this->startForkServer(flags: ['own-group']);
        $signal = (int)constant($name);
        $inFlight = $this->beginSlowRequest();
        usleep((int)(self::SIGNAL_DELAY_SECONDS * 1_000_000));

        $this->signalGroup($signal);
        $response = $this->readResponse($inFlight);
        $status = $this->awaitExit();

        $this->assertStringContainsString(
            'slow-done',
            $response,
            "{$name} to the process group must not kill the request process mid-request; got: "
            . substr($response, 0, 200)
        );
        $this->assertStringContainsString('slow-finished', $this->readState(), 'the handler must run to completion');
        $this->assertFalse((bool)$status['signaled'], "the server must handle {$name}, not die of it");
        $this->assertSame(0, $status['exitcode'], 'a drained shutdown exits 0; log: ' . $this->readLog());
    }

    /**
     * Fork mode: a request process that rides out a group signal is still bounded.
     *
     * The other half of the case above: surviving the group signal must not
     * make the request process unbounded. TINA4_SHUTDOWN_TIMEOUT still applies.
     */
    #[\PHPUnit\Framework\Attributes\Group('posix')]
    public function testForkModeProcessGroupSignalIsStillBoundedByTheShutdownTimeout(): void
    {
        $this->startForkServer(slowSeconds: 5.0, flags: ['own-group'], env: ['TINA4_SHUTDOWN_TIMEOUT' => '1']);
        $inFlight = $this->beginSlowRequest();
        $child = $this->requestProcessPid();
        usleep((int)(self::SIGNAL_DELAY_SECONDS * 1_000_000));

        $started = microtime(true);
        $this->signalGroup(SIGTERM);
        $status = $this->awaitExit();
        $elapsed = microtime(true) - $started;
        @fclose($inFlight);

        $this->assertLessThan(3.0, $elapsed, "TINA4_SHUTDOWN_TIMEOUT=1 must bound the drain; it took {$elapsed}s");
        $this->assertSame(0, $status['exitcode'], 'a bounded shutdown still exits 0; log: ' . $this->readLog());
        $this->assertProcessGone($child, 'the request process must not outlive the shutdown budget');
    }

    /** @return array<string, array{string}> */
    public static function groupSignals(): array
    {
        return ['SIGTERM' => ['SIGTERM'], 'SIGINT' => ['SIGINT']];
    }


    // ── worker pool (TINA4_SERVE_WORKERS above 1) ──────────────────────────
    //
    // The same contract with the pool: the slow request is served by a
    // pre-forked worker, the supervisor owns the shutdown, and every worker
    // is bounded by TINA4_SHUTDOWN_TIMEOUT.

    /**
     * Pool mode: a signal to the whole process group drains the in-flight request.
     *
     * Ctrl+C in a terminal reaches every worker as well as the supervisor. A
     * worker must finish the request it is serving, not die on the spot.
     */
    #[\PHPUnit\Framework\Attributes\Group('posix')]
    #[\PHPUnit\Framework\Attributes\DataProvider('groupSignals')]
    public function testPoolModeProcessGroupSignalDrainsTheInFlightRequest(string $name): void
    {
        $this->startPoolServer(flags: ['own-group']);
        $signal = (int)constant($name);
        $inFlight = $this->beginSlowRequest();
        $this->requestProcessPid();
        usleep((int)(self::SIGNAL_DELAY_SECONDS * 1_000_000));

        $this->signalGroup($signal);
        $response = $this->readResponse($inFlight);
        $status = $this->awaitExit();

        $this->assertStringContainsString(
            'slow-done',
            $response,
            "{$name} to the process group must not kill the pool worker mid-request; got: "
            . substr($response, 0, 200)
        );
        $this->assertStringContainsString('slow-finished', $this->readState(), 'the handler must run to completion');
        $this->assertFalse((bool)$status['signaled'], "the server must handle {$name}, not die of it");
        $this->assertSame(0, $status['exitcode'], 'a drained shutdown exits 0; log: ' . $this->readLog());
    }

    /**
     * Pool mode: a worker still busy at TINA4_SHUTDOWN_TIMEOUT is killed.
     *
     * A 5s handler, a 1s budget. Whether the signal reaches the whole group
     * or the supervisor alone, the server must exit 0 inside the budget and
     * take the worker with it, never leave it running as an orphan.
     */
    #[\PHPUnit\Framework\Attributes\Group('posix')]
    #[\PHPUnit\Framework\Attributes\DataProvider('poolDeadlineSignals')]
    public function testPoolModeShutdownTimeoutKillsAWorkerStillServing(string $name, bool $toGroup): void
    {
        $this->startPoolServer(slowSeconds: 5.0, flags: ['own-group'], env: ['TINA4_SHUTDOWN_TIMEOUT' => '1']);
        $signal = (int)constant($name);
        $inFlight = $this->beginSlowRequest();
        $worker = $this->requestProcessPid();
        usleep((int)(self::SIGNAL_DELAY_SECONDS * 1_000_000));

        $started = microtime(true);
        $toGroup ? $this->signalGroup($signal) : $this->signalServer($signal);
        $status = $this->awaitExit();
        $elapsed = microtime(true) - $started;
        @fclose($inFlight);

        $this->assertLessThan(3.0, $elapsed, "TINA4_SHUTDOWN_TIMEOUT=1 must bound the drain; it took {$elapsed}s");
        $this->assertSame(0, $status['exitcode'], 'a bounded shutdown still exits 0; log: ' . $this->readLog());
        $this->assertProcessGone($worker, 'a worker still serving past TINA4_SHUTDOWN_TIMEOUT must be killed, not orphaned');
        $this->assertStringNotContainsString('slow-finished', $this->readState(), 'the overrunning handler was cut short');
    }

    /**
     * Pool mode: SIGTERM stops every worker accepting, not just the server.
     *
     * The workers share the listening socket. The server closing its own copy
     * is not enough: while a worker that is still serving holds its copy open,
     * a new connection is accepted into the kernel backlog and then reset when
     * that worker exits. It must be refused, as in the other modes.
     */
    #[\PHPUnit\Framework\Attributes\Group('posix')]
    public function testPoolModeSigtermStopsAcceptingNewConnections(): void
    {
        $this->startPoolServer(slowSeconds: self::VERY_SLOW_SECONDS, flags: ['own-group']);
        $inFlight = $this->beginSlowRequest();
        $this->requestProcessPid();
        $loopbacks = $this->listeningLoopbacks();
        usleep((int)(self::SIGNAL_DELAY_SECONDS * 1_000_000));

        $this->signalServer(SIGTERM);
        // Each listening socket is shared by the supervisor and both workers,
        // so it closes only when all three have run their signal handlers.
        $verdicts = $this->awaitRefusalOn($loopbacks, $this->serverPort);
        $stateAtVerdict = $this->readState();
        $response = $this->readResponse($inFlight);

        $this->assertEveryListenerRefused($verdicts);
        $this->assertStringNotContainsString(
            'slow-finished',
            $stateAtVerdict,
            'the refusal must arrive WHILE the in-flight request is still draining'
        );
        $this->assertStringContainsString('slow-done', $response, 'the in-flight request still gets its whole response');
    }

    /**
     * A raw TCP service stops accepting at SIGTERM too, while a forked child
     * is still serving an HTTP request.
     *
     * The child inherits the service's listening socket. If it keeps that copy,
     * the port stays in LISTEN after the server closed its own, and a device
     * connecting during the drain is accepted and then reset.
     */
    #[\PHPUnit\Framework\Attributes\Group('posix')]
    public function testForkModeSigtermStopsAcceptingOnARawTcpService(): void
    {
        $tcpPort = self::freePort();
        self::$portsUsed[] = $tcpPort;
        $this->startForkServer(slowSeconds: self::VERY_SLOW_SECONDS, flags: ['tcp'], env: ['GS_TCP_PORT' => (string)$tcpPort]);
        $this->assertSame("pong\n", $this->tcpRoundTrip($tcpPort), 'the raw TCP service must answer before the signal');
        $inFlight = $this->beginSlowRequest();
        $this->requestProcessPid();
        usleep((int)(self::SIGNAL_DELAY_SECONDS * 1_000_000));

        $this->signalServer(SIGTERM);
        $verdicts = $this->awaitRefusalOn(['127.0.0.1'], $tcpPort);
        $stateAtVerdict = $this->readState();
        $response = $this->readResponse($inFlight);

        $this->assertEveryListenerRefused($verdicts);
        $this->assertStringNotContainsString(
            'slow-finished',
            $stateAtVerdict,
            'the refusal must arrive WHILE the in-flight request is still draining'
        );
        $this->assertStringContainsString('slow-done', $response, 'the in-flight request still gets its whole response');
    }

    /**
     * A raw TCP connection the server closes is closed for its peer at once,
     * even while a forked request child that inherited it is still running.
     */
    #[\PHPUnit\Framework\Attributes\Group('posix')]
    public function testForkModeRequestChildDoesNotHoldARawTcpConnectionOpen(): void
    {
        $tcpPort = self::freePort();
        self::$portsUsed[] = $tcpPort;
        $this->startForkServer(slowSeconds: self::VERY_SLOW_SECONDS, flags: ['tcp'], env: ['GS_TCP_PORT' => (string)$tcpPort]);
        $device = @stream_socket_client("tcp://127.0.0.1:{$tcpPort}", $errno, $errstr, 2.0);
        $this->assertIsResource($device, "could not connect to the raw TCP service: {$errstr} ({$errno})");
        fwrite($device, "ping\n");
        $this->assertSame("pong\n", $this->readLine($device, 2.0), 'the server must have accepted the device before the fork');

        // Forked AFTER the device connected, so the child holds a copy of it.
        $inFlight = $this->beginSlowRequest();
        $this->requestProcessPid();

        $sent = microtime(true);
        fwrite($device, "bye\n");
        $rest = $this->readUntilClose($device, 3.0);
        $closedAfter = microtime(true) - $sent;
        $closed = feof($device);
        $stateAtClose = $this->readState();
        fclose($device);
        $this->readResponse($inFlight);

        $this->assertSame('', $rest, 'the server sends nothing after closing the connection');
        $this->assertTrue(
            $closed,
            sprintf('the peer must see the connection close while the request child runs; no EOF after %.2fs', $closedAfter)
        );
        $this->assertStringNotContainsString(
            'slow-finished',
            $stateAtClose,
            'the close must reach the peer before the request child finishes, not when it exits'
        );
    }

    /** @return array<string, array{string, bool}> */
    public static function poolDeadlineSignals(): array
    {
        return [
            'SIGINT to the group' => ['SIGINT', true],
            'SIGTERM to the server alone' => ['SIGTERM', false],
        ];
    }

    // ── shared assertions ──────────────────────────────────────────────────

    /**
     * A request already being served must run to completion and write its whole response.
     *
     * @param int|null $signal A POSIX signal, or null for the platform's graceful shutdown.
     */
    private function assertInFlightRequestSurvives(?int $signal = null): void
    {
        $this->startServer(flags: ['gated']);
        $inFlight = $this->beginSlowRequest();

        $started = microtime(true);
        $this->deliver($signal);
        $this->releaseSlowRequest();
        $response = $this->readResponse($inFlight);
        $elapsed = microtime(true) - $started;

        $this->assertStringContainsString(
            '200',
            substr($response, 0, 20),
            'the in-flight request must get its full 200 response, not a truncated one: '
            . substr($response, 0, 200)
        );
        $this->assertStringContainsString(
            'slow-done',
            $response,
            'the whole body must be written before the socket closes'
        );
        $this->assertStringContainsString(
            'slow-finished',
            $this->readState(),
            'the handler itself must run to completion — a signal must not truncate it (EINTR)'
        );
        $this->assertGreaterThan(
            self::SLOW_SECONDS - 0.1,
            $elapsed,
            'the response must arrive only after the handler really finished'
        );
    }

    /**
     * Let a `gated` /slow handler run its SLOW_SECONDS. Called only after the
     * signal has been sent, so the request is provably still in flight when
     * the signal lands: a fixed sleep before signalling could overshoot on a
     * loaded machine until the handler had already finished.
     */
    private function releaseSlowRequest(): void
    {
        $this->assertStringNotContainsString('slow-released', $this->readState(), 'the handler ran before the signal');
        file_put_contents($this->stateFile . '.release', '1');
    }

    /**
     * A handled signal drains and exits 0 — never 128+signum.
     *
     * @param int|null $signal A POSIX signal, or null for the platform's graceful shutdown.
     */
    private function assertSignalExitsCleanly(?int $signal = null): void
    {
        $this->startServer();
        $inFlight = $this->beginSlowRequest();
        usleep((int)(self::SIGNAL_DELAY_SECONDS * 1_000_000));
        $this->deliver($signal);
        $this->readResponse($inFlight);
        $status = $this->awaitExit();

        $this->assertFalse(
            (bool)$status['signaled'],
            'a trapped signal must be handled, not kill the process (termsig '
            . var_export($status['termsig'], true) . ')'
        );
        $this->assertSame(
            0,
            $status['exitcode'],
            'a handled signal drains and exits 0; server log: ' . $this->readLog()
        );
    }

    // ── fork-mode plumbing ─────────────────────────────────────────────────

    /**
     * Spawn the real server as a pool of TINA4_SERVE_WORKERS=2 pre-forked workers.
     *
     * @param float                 $slowSeconds How long /slow really blocks.
     * @param list<string>          $flags       Fixture flags (own-group, ...).
     * @param array<string, string> $env         Extra environment for the child.
     */
    private function startPoolServer(float $slowSeconds = self::SLOW_SECONDS, array $flags = [], array $env = []): void
    {
        if (self::isWindows() || !function_exists('pcntl_fork')) {
            self::markTestSkipped('[needs:os=posix] the worker pool needs pcntl_fork(), which Windows does not have');
        }
        $this->ownGroup = in_array('own-group', $flags, true);
        $this->startServer($slowSeconds, $flags, $env + ['TINA4_SERVE_WORKERS' => '2']);
    }

    /**
     * Spawn the real server with fork-per-request pinned ON.
     *
     * @param float                 $slowSeconds How long /slow really blocks.
     * @param list<string>          $flags       Fixture flags (own-group, ...).
     * @param array<string, string> $env         Extra environment for the child.
     */
    private function startForkServer(float $slowSeconds = self::SLOW_SECONDS, array $flags = [], array $env = []): void
    {
        if (self::isWindows() || !function_exists('pcntl_fork')) {
            self::markTestSkipped('[needs:os=posix] fork-per-request needs pcntl_fork(), which Windows does not have');
        }
        $this->ownGroup = in_array('own-group', $flags, true);
        $this->startServer($slowSeconds, $flags, $env + ['TINA4_SERVE_FORK' => 'true']);
    }

    /**
     * The pid of the process serving /slow, proven to be a forked child.
     *
     * Recorded for teardown too, so a request process the server failed to
     * stop never outlives the test.
     */
    private function requestProcessPid(): int
    {
        $matched = preg_match('/slow-started \S+ pid (\d+)/', $this->readState(), $found);
        $this->assertSame(1, $matched, 'the fixture must record which process serves /slow: ' . $this->readState());
        $this->requestPid = (int)$found[1];
        $this->assertNotSame(
            $this->serverPid,
            $this->requestPid,
            '/slow must be served by a forked child (a request process or a pool worker), not the server process'
        );

        return $this->requestPid;
    }

    /** Send a REAL signal to the server's whole process group (the fixture leads its own). */
    private function signalGroup(int $signal): void
    {
        $this->assertTrue($this->ownGroup, 'only a server started with own-group may be signalled as a group');
        $this->assertTrue(
            posix_kill(-$this->serverPid, $signal),
            "could not signal the server process group {$this->serverPid}"
        );
    }

    /** The process must be gone, allowing a moment for the kernel to reap it. */
    private function assertProcessGone(int $pid, string $message): void
    {
        $deadline = microtime(true) + 1.0;
        while (self::isProcessRunning($pid) && microtime(true) < $deadline) {
            usleep(20000);
        }
        $this->assertFalse(self::isProcessRunning($pid), "{$message} (pid {$pid} is still running)");
    }

    /**
     * True while a pid is a live process. A zombie is not: it has finished and
     * only waits for whoever inherited it to collect the status, which inside a
     * container without an init may never happen.
     */
    private static function isProcessRunning(int $pid): bool
    {
        $stat = @file_get_contents("/proc/{$pid}/stat");
        if (is_string($stat)) {
            $state = substr($stat, strrpos($stat, ')') + 2, 1);

            return $state !== 'Z' && $state !== 'X';
        }

        return $pid > 0 && @posix_kill($pid, 0);
    }

    // ── real server plumbing ───────────────────────────────────────────────

    /**
     * Spawn the real Tina4 socket server and wait until it genuinely serves.
     *
     * @param float                 $slowSeconds How long /slow really blocks.
     * @param list<string>          $flags       Fixture flags (background, database).
     * @param array<string, string> $env         Extra environment for the child.
     */
    private function startServer(float $slowSeconds = self::SLOW_SECONDS, array $flags = [], array $env = []): void
    {
        $this->serverPort = self::freePort();
        self::$portsUsed[] = $this->serverPort;
        $this->spawnFixture(
            'graceful_shutdown_server.php',
            [(string)$this->serverPort, $this->stateFile, (string)$slowSeconds, implode(',', $flags)],
            $env
        );

        for ($attempt = 0; $attempt < 200; $attempt++) {
            $probe = @stream_socket_client("tcp://127.0.0.1:{$this->serverPort}", $errno, $errstr, 0.2);
            if ($probe !== false) {
                fwrite($probe, "GET /ping HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
                $answer = $this->readUntilClose($probe, 2.0);
                fclose($probe);
                if (str_contains($answer, 'pong')) {
                    return;
                }
            }
            usleep(25000);
        }

        $this->fail(
            "the real Tina4 server never served /ping on port {$this->serverPort}; log: " . $this->readLog()
        );
    }

    /**
     * Spawn a real App with NO server and NO event loop, and wait until it is up.
     *
     * No port is involved — the process under test never listens; the whole point
     * is that nothing ever pumps the signal queue.
     */
    private function startEmbeddedApp(): void
    {
        $this->spawnFixture('embedded_app_no_loop.php', [$this->stateFile, '10.0']);

        for ($attempt = 0; $attempt < 400; $attempt++) {
            if (str_contains($this->readState(), 'embedded-app-ready')) {
                return;
            }
            usleep(25000);
        }

        $this->fail('the embedded App never reached its loop; log: ' . $this->readLog());
    }

    /**
     * proc_open a fixture as a real child process, recording its pid.
     *
     * ARRAY form on purpose: it execs php directly with no `sh -c` layer, so
     * proc_get_status()['pid'] IS the php process and the signal really reaches
     * it. With the string form, sh is the child and signalling it can leave the
     * real process orphaned.
     *
     * @param string                $fixture Filename under tests/fixtures/.
     * @param list<string>          $args    Arguments passed after the script.
     * @param array<string, string> $env     Extra environment for the child.
     */
    private function spawnFixture(string $fixture, array $args, array $env = []): void
    {
        $platform = [];
        if (self::isWindows()) {
            // A hand-built environment inherits nothing, and on Windows Winsock
            // cannot even create a socket without SystemRoot (WSAEPROVIDERFAILEDINIT).
            foreach (['SystemRoot', 'WINDIR', 'TEMP', 'TMP', 'USERPROFILE', 'LOCALAPPDATA', 'APPDATA'] as $name) {
                $value = getenv($name);
                if ($value !== false) {
                    $platform[$name] = $value;
                }
            }
        }
        $environment = $env + $platform + [
            ...\ChildEnv::platform(), 'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'HOME' => getenv('HOME') ?: sys_get_temp_dir(),
            'TINA4_NO_BROWSER' => 'true', // a hand-built env inherits nothing: never open a browser
            // Boot directly (no tina4 CLI in a test), keep it quiet, and keep
            // migrations and the AI port out of the picture.
            'TINA4_OVERRIDE_CLIENT' => 'true',
            'TINA4_SUPPRESS' => 'true',
            'TINA4_AUTO_MIGRATE' => 'false',
            'TINA4_DEBUG' => 'false',
            'TINA4_SECRET' => 'tina4-php-test-suite-secret-0123456789abcdef',
        ];

        // fd 1 and 2 -> a real FILE. Never a pipe nobody reads (the child would
        // block once the 64KB buffer filled) and never the runner's own fds.
        //
        // Windows: fd 2 shares fd 1's handle, because two separately opened
        // handles to one file each keep their own offset there and overwrite
        // each other's lines. The child leads its own console process group so
        // CTRL_BREAK_EVENT reaches it and not PHPUnit.
        $windows = self::isWindows();
        $this->process = proc_open(
            array_merge([PHP_BINARY, __DIR__ . '/fixtures/' . $fixture], $args),
            [
                0 => ['file', $windows ? 'NUL' : '/dev/null', 'r'],
                1 => ['file', $this->logFile, 'a'],
                2 => $windows ? ['redirect', 1] : ['file', $this->logFile, 'a'],
            ],
            $pipes,
            dirname(__DIR__),
            $environment,
            $windows ? ['create_process_group' => true] : null
        );
        $this->assertIsResource($this->process, "the {$fixture} process must start");

        $status = proc_get_status($this->process);
        $this->serverPid = (int)($status['pid'] ?? 0);
        $this->assertGreaterThan(0, $this->serverPid, "{$fixture} must report a pid");
    }

    /** Open a socket and write the slow request, leaving the response unread. */
    private function beginSlowRequest()
    {
        $socket = @stream_socket_client("tcp://127.0.0.1:{$this->serverPort}", $errno, $errstr, 2.0);
        $this->assertIsResource($socket, "could not start the slow request: {$errstr} ({$errno})");
        fwrite($socket, "GET /slow HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");

        // Wait until the server has really entered the handler, so the signal
        // always lands mid-request rather than racing the dispatch.
        for ($attempt = 0; $attempt < 200; $attempt++) {
            if (str_contains($this->readState(), 'slow-started')) {
                return $socket;
            }
            usleep(10000);
        }
        $this->fail('the slow request never reached the handler; log: ' . $this->readLog());
    }

    /**
     * Upgrade a real socket to a real WebSocket and verify the real handshake.
     *
     * @return resource The upgraded socket.
     */
    private function openWebSocket()
    {
        $socket = @stream_socket_client("tcp://127.0.0.1:{$this->serverPort}", $errno, $errstr, 2.0);
        $this->assertIsResource($socket, "could not open the WebSocket connection: {$errstr} ({$errno})");

        $key = base64_encode(random_bytes(16));
        fwrite(
            $socket,
            "GET /ws HTTP/1.1\r\n"
            . "Host: 127.0.0.1:{$this->serverPort}\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$key}\r\n"
            . "Sec-WebSocket-Version: 13\r\n\r\n"
        );

        $handshake = '';
        $deadline = microtime(true) + 5.0;
        stream_set_blocking($socket, false);
        while (microtime(true) < $deadline && !str_contains($handshake, "\r\n\r\n")) {
            $chunk = @fread($socket, 4096);
            if ($chunk === false) {
                break;
            }
            $handshake .= $chunk;
            if ($chunk === '') {
                usleep(10000);
            }
        }

        $this->assertStringContainsString('101', $handshake, "the upgrade must succeed; got: {$handshake}");
        $this->assertStringContainsString(
            base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true)),
            $handshake,
            'the server must answer with a real RFC 6455 Sec-WebSocket-Accept'
        );

        return $socket;
    }

    /** Read the slow response to EOF. */
    private function readResponse($socket): string
    {
        $body = $this->readUntilClose($socket, self::SLOW_SECONDS + 8.0);
        @fclose($socket);

        return $body;
    }

    /**
     * Connect to the server's port until a connect is refused or the budget runs out.
     *
     * The same probe as the Python master's _connect_refused. Each process
     * closes its listeners in its own signal handler, and a worker pool's
     * socket is gone only once the supervisor and every worker have closed
     * their copies, so WHEN refusals start is up to the scheduler. One probe
     * after a fixed sleep guessed that moment and lost on a loaded runner: the
     * idle worker ran late and served the probe. A connection accepted while a
     * listener is still open is closed unused and the port is tried again; a
     * reset during the handshake (the close landing mid-handshake) is tried
     * again up to three times. Anything else ends the probe and is reported.
     *
     * @param string $host A loopback address as a stream URL host: 127.0.0.1 or [::1].
     * @param int    $port The port to probe.
     * @return array{0: string, 1: float} The verdict ("refused: ...", "reset: ...",
     *                                    "connect-failed: ..." or "still-accepting")
     *                                    and the seconds it took.
     */
    private function awaitRefusal(string $host, int $port): array
    {
        $started = microtime(true);
        $resets = 0;
        while (true) {
            $socket = @stream_socket_client(
                "tcp://{$host}:{$port}",
                $errno,
                $errstr,
                self::PROBE_CONNECT_SECONDS
            );
            $waited = microtime(true) - $started;
            if ($socket === false) {
                if (in_array($errno, self::ECONNREFUSED, true)) {
                    return ["refused: {$errstr} ({$errno})", $waited];
                }
                if (in_array($errno, self::ECONNRESET, true) && ++$resets <= 3) {
                    continue;
                }

                return [(in_array($errno, self::ECONNRESET, true) ? 'reset' : 'connect-failed')
                    . ": {$errstr} ({$errno})", $waited];
            }
            fclose($socket);
            if ($waited >= self::REFUSAL_BUDGET_SECONDS) {
                return ['still-accepting', $waited];
            }
            usleep(20000);
        }
    }

    /**
     * Probe each host in turn with awaitRefusal().
     *
     * @param list<string> $hosts Loopback hosts, as listeningLoopbacks() returns them.
     * @param int          $port  The port to probe.
     * @return array<string, string> host:port => "verdict after N.NNs".
     */
    private function awaitRefusalOn(array $hosts, int $port): array
    {
        $verdicts = [];
        foreach ($hosts as $host) {
            [$verdict, $waited] = $this->awaitRefusal($host, $port);
            $verdicts["{$host}:{$port}"] = sprintf('%s after %.2fs', $verdict, $waited);
        }

        return $verdicts;
    }

    /**
     * Every probed listener must have refused cleanly.
     *
     * @param array<string, string> $verdicts From awaitRefusalOn().
     */
    private function assertEveryListenerRefused(array $verdicts): void
    {
        foreach ($verdicts as $listener => $verdict) {
            $this->assertStringStartsWith(
                'refused',
                $verdict,
                "a connection to {$listener} arriving after the signal must get a clean CONNECTION REFUSED; "
                . "got: {$verdict}; all: " . json_encode($verdicts)
            );
        }
    }

    /**
     * The loopback addresses the server answers on right now: 127.0.0.1, and
     * [::1] when its sibling listener is bound (on a host with IPv6 loopback).
     *
     * @return list<string>
     */
    private function listeningLoopbacks(): array
    {
        $hosts = ['127.0.0.1'];
        $sibling = @stream_socket_client("tcp://[::1]:{$this->serverPort}", $errno, $errstr, 1.0);
        if ($sibling !== false) {
            fclose($sibling);
            $hosts[] = '[::1]';
        }

        return $hosts;
    }

    /** Send "ping" to the raw TCP service on a new connection and return the reply line. */
    private function tcpRoundTrip(int $port): string
    {
        $socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 2.0);
        $this->assertIsResource($socket, "could not connect to the raw TCP service: {$errstr} ({$errno})");
        fwrite($socket, "ping\n");
        $line = $this->readLine($socket, 2.0);
        fclose($socket);

        return $line;
    }

    /** Read one newline-terminated line, or what arrived before the deadline. */
    private function readLine($socket, float $timeoutSeconds): string
    {
        stream_set_blocking($socket, false);
        $deadline = microtime(true) + $timeoutSeconds;
        $line = '';
        while (!str_ends_with($line, "\n") && microtime(true) < $deadline) {
            $chunk = @fread($socket, 1);
            if ($chunk === false || ($chunk === '' && feof($socket))) {
                break;
            }
            if ($chunk === '') {
                usleep(10000);
                continue;
            }
            $line .= $chunk;
        }

        return $line;
    }

    /** Drain a socket until the peer closes it or the deadline passes. */
    private function readUntilClose($socket, float $timeoutSeconds): string
    {
        stream_set_blocking($socket, false);
        $deadline = microtime(true) + $timeoutSeconds;
        $buffer = '';
        while (microtime(true) < $deadline) {
            $chunk = @fread($socket, 65536);
            if ($chunk === false) {
                break;
            }
            if ($chunk !== '') {
                $buffer .= $chunk;
                continue;
            }
            if (feof($socket)) {
                break;
            }
            usleep(10000);
        }

        return $buffer;
    }

    /**
     * Ask the REAL server process to shut down gracefully, the way its platform does.
     *
     * POSIX: SIGTERM. Windows: CTRL_BREAK_EVENT to the child's console process
     * group, which is what a console's Ctrl+Break and a service manager send.
     */
    private function sendGracefulShutdown(): void
    {
        if (!self::isWindows()) {
            $this->signalServer(SIGTERM);
            return;
        }
        $this->assertTrue(
            sapi_windows_generate_ctrl_event(PHP_WINDOWS_EVENT_CTRL_BREAK, $this->serverPid),
            "could not send CTRL_BREAK_EVENT to the server process group {$this->serverPid}"
        );
    }

    /**
     * Deliver a POSIX signal, or the platform's graceful shutdown when null.
     *
     * @param int|null $signal A POSIX signal number, or null.
     */
    private function deliver(?int $signal): void
    {
        if ($signal === null) {
            $this->sendGracefulShutdown();
            return;
        }
        $this->signalServer($signal);
    }

    /** True on Windows, where there is no pcntl/posix and shutdown arrives as a console ctrl event. */
    private static function isWindows(): bool
    {
        return PHP_OS_FAMILY === 'Windows';
    }

    /** Send a REAL signal to the REAL server process. */
    private function signalServer(int $signal): void
    {
        $this->assertTrue(
            posix_kill($this->serverPid, $signal),
            "could not signal the server pid {$this->serverPid}"
        );
    }

    /**
     * Wait for the server to exit and return its FINAL status.
     *
     * proc_get_status() reports the real exitcode only on the first call after
     * the process stops, so the status is cached the moment running goes false.
     *
     * @return array<string, mixed>
     */
    private function awaitExit(
        float $timeoutSeconds = self::EXIT_WAIT_SECONDS,
        string $what = 'the server'
    ): array {
        $deadline = microtime(true) + $timeoutSeconds;
        while (microtime(true) < $deadline) {
            $status = proc_get_status($this->process);
            if (!$status['running']) {
                $this->finalStatus = $status;
                return $status;
            }
            usleep(20000);
        }

        $this->fail(
            "{$what} did not exit within {$timeoutSeconds}s of the signal — the signal was swallowed; log: "
            . $this->readLog()
        );
    }

    /**
     * Kill anything still running and prove the PORT is free. Idempotent.
     *
     * The kill is UNCONDITIONAL — "the process handle looks dead" is not proof
     * the listener is, and a reap that only fires when the handle still looks
     * alive is how orphans survive a finished test. The exact pid is signalled
     * rather than the process GROUP: proc_open's array form puts no shell in
     * between, so the child sits in the TEST RUNNER's own group and a
     * negative-pid kill would take phpunit down with it. The array form is
     * chosen precisely so there is no wrapper that could die while the real
     * server lives on.
     */
    private function reapServer(): void
    {
        if (self::isWindows()) {
            // No posix_kill: TerminateProcess the exact php process (array form,
            // no shell in between), then prove the PORT is free.
            if (is_resource($this->process)) {
                if (proc_get_status($this->process)['running']) {
                    proc_terminate($this->process);
                }
                @proc_close($this->process);
            }
            $this->process = null;
            $this->finalStatus = null;
            for ($attempt = 0; $attempt < 40 && $this->serverPort > 0; $attempt++) {
                if (!self::isListening($this->serverPort)) {
                    break;
                }
                usleep(50000);
            }
            $this->serverPort = 0;
            $this->serverPid = 0;

            return;
        }

        // A request process the server failed to stop would otherwise outlive
        // the test. Killing the GROUP is safe only when the fixture leads its
        // own; otherwise it is PHPUnit's group.
        if ($this->ownGroup && $this->serverPid > 0) {
            @posix_kill(-$this->serverPid, \PosixSignal::KILL);
        }
        if ($this->requestPid > 0 && self::isProcessRunning($this->requestPid)) {
            @posix_kill($this->requestPid, \PosixSignal::KILL);
        }
        $this->ownGroup = false;
        $this->requestPid = 0;

        if (is_resource($this->process)) {
            if ($this->serverPid > 0) {
                @posix_kill($this->serverPid, \PosixSignal::TERM);
            }
            for ($attempt = 0; $attempt < 60; $attempt++) {
                $status = proc_get_status($this->process);
                if (!$status['running']) {
                    break;
                }
                if ($attempt === 20 && $this->serverPid > 0) {
                    @posix_kill($this->serverPid, \PosixSignal::KILL);
                }
                usleep(50000);
            }
            @proc_close($this->process);
        }
        $this->process = null;
        $this->finalStatus = null;

        // Verify the PORT, not the handle. Escalate once more if something is
        // still listening after the handle has gone.
        for ($attempt = 0; $attempt < 40 && $this->serverPort > 0; $attempt++) {
            if (!self::isListening($this->serverPort)) {
                break;
            }
            if ($attempt === 20 && $this->serverPid > 0) {
                @posix_kill($this->serverPid, \PosixSignal::KILL);
            }
            usleep(50000);
        }
        $this->serverPort = 0;
        $this->serverPid = 0;
    }

    /**
     * Nothing this class started may still be listening when the class ends.
     *
     * A self-enforcing hygiene gate: every port handed to a fixture server is
     * remembered and re-checked here, so an orphaned listener fails the suite
     * instead of quietly holding a port for days.
     */
    public static function tearDownAfterClass(): void
    {
        $stillListening = array_values(array_filter(
            self::$portsUsed,
            static fn (int $port) => self::isListening($port)
        ));
        self::$portsUsed = [];

        self::assertSame(
            [],
            $stillListening,
            'these fixture server ports are still held after the suite: ' . implode(', ', $stillListening)
        );
    }

    /** True while something still accepts on a localhost port. */
    private static function isListening(int $port): bool
    {
        $probe = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 0.1);
        if ($probe === false) {
            return false;
        }
        fclose($probe);

        return true;
    }

    /** Everything the fixture recorded so far. */
    private function readState(): string
    {
        clearstatcache(true, $this->stateFile);

        return is_file($this->stateFile) ? (string)file_get_contents($this->stateFile) : '';
    }

    /** Everything the server wrote to stdout/stderr. */
    private function readLog(): string
    {
        clearstatcache(true, $this->logFile);

        return is_file($this->logFile) ? trim((string)file_get_contents($this->logFile)) : '';
    }

    /** Reserve a free localhost TCP port. */
    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $name = (string)stream_socket_get_name($socket, false);
        fclose($socket);

        return (int)substr($name, strrpos($name, ':') + 1);
    }
}
