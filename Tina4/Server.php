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
 * Server — Custom HTTP server with WebSocket support, for development.
 * Replaces `php -S`. Uses stream_socket_server + stream_select. Zero external
 * dependencies.
 *
 * CONCURRENT CONNECTIONS, AND - where the OS allows it - CONCURRENT EXECUTION.
 * The sockets are non-blocking and many connections are multiplexed through one
 * stream_select, so hundreds can be OPEN at once. Multiplexed I/O is not the
 * same property as concurrent HANDLING though, and the two used to be confused
 * here: processHttpBuffer() dispatched the route handler INLINE, so while a
 * handler ran the loop was not in stream_select and nothing else advanced.
 *
 * A handler that BLOCKED therefore froze the whole server for its duration.
 * Measured on 3.13.94 with `sleep(10)` at the top of a route: the slow route
 * answered correctly at 10.008s, and a trivial route requested one second later
 * took 8.999s instead of its usual 0.007s. In a browser that reads as "the
 * server is dead", because the favicon, the dev-toolbar poll and every asset
 * queue behind it. Nothing was hung and nothing timed out - it was strictly
 * serial, which is why the reporter saw "no response" from a route that was in
 * fact working perfectly.
 *
 * FORK PER REQUEST fixes that, and it is ON by default wherever pcntl and posix
 * exist - Linux and macOS, which is every platform this dev server is used on.
 * handleHttp() forks before dispatch: the child owns the accepted socket, runs
 * the handler, writes the response and dies; the parent drops its copy of the
 * client and goes straight back to stream_select. Same measurement after the
 * change: the trivial route answers in 0.004s while the 10s sleep is still
 * running, and the slow route still returns correctly at 10.006s.
 *
 * WHAT STAYS IN THE PARENT, and why /__dev is deliberately NOT forked. DevAdmin
 * keeps its message log and request inspector in PROCESS-STATIC arrays
 * (DevAdmin::$messages, DevAdmin::$requests), and the WebSocket registry
 * ($wsClients, used by the dev-reload broadcast) lives in this parent process.
 * A child's writes to those go to a copy that dies with it. shouldForkRequest()
 * therefore keeps every /__dev path in the parent, so the dashboard still fills
 * and hot reload still fires. A WebSocket upgrade never reaches the fork at all
 * - handleHttp() hands it to handleWebSocketUpgrade() and returns long before
 * that point - so $wsClients is only ever touched by this process. Application
 * routes have no such shared state; a child that mutates a static array was
 * already not sharing it with the next request.
 *
 * A forked child must not run the parent's shutdown work. endRequestChild()
 * leaves via posix_kill(SIGKILL) rather than exit(), because exit() runs every
 * registered shutdown function and destructor in a process that shares the
 * PARENT's file descriptors - see that method for what breaks. This is not
 * theoretical: the same trap was measured earlier in this codebase when 60
 * pcntl_fork children each ran the test bootstrap's temp-sandbox reaper and
 * deleted the directory the parent was still using. Ruby's at_exit + fork
 * behaves identically.
 *
 * SIGCHLD is reaped with a WNOHANG waitpid loop so a long-running dev session
 * cannot accumulate zombies (measured: 0 after the pair above).
 *
 * SHUTDOWN follows ADR-0047 in this mode too. The parent keeps the pid of every
 * request child; on SIGTERM/SIGINT it stops accepting, waits for those children
 * until the drain deadline (TINA4_SHUTDOWN_TIMEOUT minus the cleanup reserve),
 * kills whatever is still running then, runs the cleanup and exits 0. A child catches SIGTERM/SIGINT and carries on, so
 * a signal to the whole process group (a terminal's Ctrl+C) drains it instead
 * of dropping the request mid-write.
 *
 * TINA4_SERVE_FORK=false restores the old serial behaviour. It is an escape
 * hatch, not a mode: reach for it when a debugger, a profiler or an xdebug
 * session needs every request in one pid. Where pcntl or posix is absent
 * (Windows, or a build without them) the server stays serial with no config,
 * exactly as before, and everything in the paragraph above about a blocking
 * handler applies again.
 *
 * Python's server still has the old property (asyncio, one loop: 9.004s under
 * the same test) and is the parity item owed here. Ruby's never did, because
 * Puma runs handlers on threads (0.0005s). PHP has no threads, and Fibers do
 * not help: sleep() never yields, so a Fiber blocks its thread exactly the same
 * way. Fork is the only mechanism PHP actually offers.
 *
 * Blocking work still belongs off the request path: `$app->background()` for
 * periodic work, `Tina4\Queue` for jobs. In production run behind php-fpm
 * (`tina4 serve --production`), which uses a real worker pool.
 *
 * Features:
 *   - HTTP/1.1 request parsing with keep-alive
 *   - WebSocket upgrade detection and RFC 6455 handshake
 *   - WebSocket frame encoding/decoding (text, ping/pong, close)
 *   - Routes HTTP requests through the Tina4 Router
 *   - Dev toolbar injection when TINA4_DEBUG=true
 *   - Serves static files via StaticFiles
 */

namespace Tina4;

class Server
{
    /**
     * Seconds to wait for socket writability when the send buffer is full
     * before treating the client as gone. See writeFully().
     */
    private const WRITE_STALL_TIMEOUT = 5;

    /**
     * Seconds a client may stay silent before its connection is closed, when
     * TINA4_REQUEST_TIMEOUT says nothing usable. 0 disables the reaper.
     *
     * This bounds slowloris: a peer that opens a connection and dribbles, or
     * stops entirely, no longer holds a slot forever. It also closes idle
     * keep-alive connections, which is normal and what every other HTTP server
     * does (nginx keepalive_timeout defaults to 75s).
     *
     * It times the CLIENT only (ADR-0068). It is not a limit on how long a
     * route handler may run: a handler that is still working is never cut off
     * by it, in this or any other Tina4 server. How long a shutdown waits for
     * running work is a separate setting, TINA4_SHUTDOWN_TIMEOUT (ADR-0017;
     * see stop()).
     */
    private const DEFAULT_REQUEST_TIMEOUT = 30;

    /**
     * Bytes of request headers accepted before answering 431, when
     * TINA4_MAX_REQUEST_HEADER says nothing usable.
     *
     * The read path appends to a string with no ceiling, so without this a
     * client streaming an endless header block grows it until the process dies.
     * 64KB is roughly what nginx (large_client_header_buffers) and Apache
     * (LimitRequestFieldSize) allow.
     */
    private const DEFAULT_MAX_REQUEST_HEADER = 65536;

    /**
     * Bytes of request BODY accepted before answering 413, when
     * TINA4_MAX_REQUEST_BODY says nothing usable. Matches the documented
     * TINA4_MAX_UPLOAD_SIZE default; this is the raw-socket layer beneath it.
     */
    private const DEFAULT_MAX_REQUEST_BODY = 10485760;

    /**
     * Seconds a rejected connection is drained (read and discarded) after its
     * answer, so closing it does not reset the answer away (ADR-0068).
     */
    private const DRAIN_SECONDS = 2.0;

    /** Longest chunk-size line accepted in a chunked body before it is 400. */
    private const MAX_CHUNK_SIZE_LINE = 4096;

    /** @var resource|null Server socket */
    private $socket = null;

    /**
     * @var array<int, resource> Extra listeners on the MAIN port for the
     * sibling loopback family, keyed by resource id.
     *
     * `localhost` resolves to ::1 (IPv6) first on Windows, so a server bound
     * only to 127.0.0.1 refused the browser even though it was serving.
     * Binding both loopback families closes that gap. These are accepted
     * exactly like $socket and are closed alongside it.
     */
    private array $extraListenSockets = [];

    /**
     * Serve each request in a forked child, so a blocking handler cannot freeze
     * the server. Resolved once at start(); false where pcntl is unavailable.
     */
    private bool $forkPerRequest = false;

    /** True inside a forked request child, so it exits instead of looping. */
    private bool $inRequestChild = false;

    /** Worker processes serving requests; more than 1 means a pre-forked pool. */
    private int $workerCount = 1;

    /**
     * @var array<int, true> Connections that have had response bytes written
     *      for the request in hand, so the safety net never writes a 500 into
     *      the middle of a response (see failConnection()).
     */
    private array $responseStarted = [];

    /**
     * @var array<int, true> Forked request children still serving, pid => true.
     *
     * The shutdown drain waits for these and kills what is left at the drain
     * deadline (ADR-0047). Untracked, a SIGTERM to the server alone let it exit
     * at once while each child ran on with no bound.
     */
    private array $requestChildren = [];

    /**
     * This process's shutdown lifecycle (ADR-0047): the budget, the state
     * machine and the cleanup order. App::run() hands in the app's own, so
     * App::onShutdown() hooks run here; a bare Server gets a fresh one.
     */
    private ShutdownCoordinator $coordinator;

    /** True once start() has handed the framework's own resources to the coordinator. */
    private bool $closeablesRegistered = false;

    /** True in the pool supervisor, which serves nothing. */
    private bool $isPoolParent = false;

    /** True in a pool worker, which serves everything. */
    private bool $isPoolWorker = false;

    /** @var array<int, true> Live worker pids, in the supervisor only. */
    private array $workerPids = [];

    /** Requests this worker has served, for TINA4_SERVE_MAX_REQUESTS. */
    private int $requestsServed = 0;

    /** Requests a worker serves before it is recycled; 0 disables. */
    private int $maxRequestsPerWorker = 0;

    /** @var array<int, resource> All connected client sockets */
    private array $clients = [];

    /** @var array<int, string> Read buffers keyed by socket resource ID */
    private array $buffers = [];

    /**
     * @var array<int, float> Last time each HTTP client sent us anything.
     *
     * Only WebSocket clients had this before, so an HTTP connection that opened
     * and never finished its request kept its slot and its buffer for the life
     * of the process. See reapIdleHttpClients().
     */
    private array $httpActivity = [];

    /**
     * @var array<int, string> Raw socket peer address keyed by resource ID.
     *
     * Captured at accept() via stream_socket_get_name() so each request can
     * see its REAL TCP client even though stream_socket_server bypasses the
     * PHP SAPI (where $_SERVER['REMOTE_ADDR'] would otherwise be set). The
     * MCP loopback/remote authorisation gate relies on this — without it a
     * 0.0.0.0-bound debug box would treat every remote caller as loopback.
     */
    private array $peerNames = [];

    /**
     * @var self|null The running server instance.
     *
     * Set in start(). Lets in-request handlers (notably POST
     * /__dev/api/reload) reach the live WebSocket client registry and
     * broadcast directly — mirroring Python's module-level `_ws_manager`
     * which `_api_reload` broadcasts through. Single-process server, so a
     * single static handle is sufficient (and is null outside a running
     * server, e.g. PHPUnit).
     */
    private static ?self $instance = null;

    /** Return the running server instance, or null when none is running. */
    public static function getInstance(): ?self
    {
        return self::$instance;
    }

    /**
     * True when every request is served by this one process, so in-memory
     * state one request leaves is there for the next. False with per-request
     * forking or a worker pool.
     */
    public function servesFromOneProcess(): bool
    {
        return !$this->forkPerRequest && $this->workerCount <= 1;
    }

    /**
     * Write the server's own console output: the startup banner, port notices.
     *
     * Never `echo`. The CLI SAPI hardcodes output_buffering=0, so the first
     * echo marks headers as sent for the whole life of the process, and PHP
     * then refuses session_start() and session_regenerate_id() for every
     * request the server goes on to handle. Under `tina4 serve` the banner
     * alone was enough to stop the router's native session from ever starting.
     * A write to the stdout stream bypasses PHP's output layer, as
     * Log::writeStdout() does, so headers_sent() stays false and the terminal
     * shows the same text.
     */
    public static function console(string $text): void
    {
        if (defined('STDOUT')) {
            @fwrite(\STDOUT, $text);
            @fflush(\STDOUT);
            return;
        }
        $stdout = @fopen('php://stdout', 'w');
        if (is_resource($stdout)) {
            @fwrite($stdout, $text);
            @fflush($stdout);
            @fclose($stdout);
        }
    }

    /** @var array<string, array{socket: resource, path: string, buffer: string, id: string}> WebSocket clients keyed by connection ID */
    private array $wsClients = [];

    /** @var array<int, string> Map socket resource ID => WebSocket connection ID */
    private array $wsSocketMap = [];

    /** @var resource|null AI port server socket (port+1, debug mode only) */
    private $aiSocket = null;

    /** @var array<int, true> Socket resource IDs that connected via the AI port */
    private array $aiPortConnections = [];

    /** @var int AI port number (port+1 when active, 0 otherwise) */
    private int $aiPort = 0;

    /** @var bool Server running flag */
    private bool $running = false;

    /**
     * @var bool True once cleanup() has torn the server down.
     *
     * pcntl_async_signals(true) lets a handler fire at ANY instruction boundary,
     * so the SIGALRM fuse (onShutdownDeadline -> cleanup -> exit) can fire WHILE the
     * normal exit path is already inside cleanup(). Without this guard the second
     * entry runs the whole teardown again over already-closed sockets and an
     * already Log::reset()-ed sink, which fatals the process (exit 255) on a
     * signal that was supposed to drain and exit 0. cleanup() runs its body once.
     */
    private bool $cleanedUp = false;

    /**
     * True once start() has actually INSTALLED the SIGALRM handler.
     *
     * stop() arms pcntl_alarm() to bound the drain, but the handler that catches
     * that alarm is registered only inside start(). Calling stop() on a server
     * that was never started therefore lit a real 30-second fuse in the calling
     * process with NO handler attached, and SIGALRM's default action is to
     * terminate. In the PHPUnit parent that killed the entire run 30 seconds
     * later, at whatever unrelated test happened to be executing - exit 142
     * (128 + SIGALRM), no summary, no failing test named.
     */
    private bool $shutdownAlarmArmable = false;

    /** True once start() has installed the Windows ctrl handler and its drain-fuse shutdown function. */
    private bool $windowsDrainFuseArmable = false;

    /** True once stop() has armed the Windows drain fuse (set_time_limit). */
    private bool $windowsDrainFuseLit = false;

    /** Monotonic time the Windows fuse is due to fire (ShutdownCoordinator::now()). */
    private float $windowsFuseDueAt = 0.0;

    /** @var int Seconds of client silence tolerated; 0 disables the reaper. */
    private int $requestTimeout = self::DEFAULT_REQUEST_TIMEOUT;

    /** @var int Header bytes accepted before 431. */
    private int $maxRequestHeader = self::DEFAULT_MAX_REQUEST_HEADER;

    /** @var int PHP's extra ceiling on a DECLARED Content-Length (TINA4_MAX_REQUEST_BODY), 413 past it. */
    private int $maxRequestBody = self::DEFAULT_MAX_REQUEST_BODY;

    /**
     * @var int The body cap (TINA4_MAX_UPLOAD_SIZE), the same one in all four
     * frameworks (ADR-0068). A declared Content-Length over it is 413 before a
     * body byte is read; a chunked body is 413 the moment its running count
     * passes it, so neither is ever buffered whole.
     */
    private int $maxUploadSize = self::DEFAULT_MAX_REQUEST_BODY;

    /** @var array<int, float> Rejected connections being drained: resource id => close deadline. */
    private array $draining = [];

    /** @var bool Cached debug mode flag (avoid parsing env on every request) */
    private bool $isDebug = false;

    /** @var bool Cached flag — the framework's own file watcher stands down (see reloadPlan()) */
    private bool $noReload = false;

    /** @var string Host to bind to */
    private string $host;

    /** @var int Port to listen on */
    private int $port;

    // ── Hot reload ──────────────────────────────────────────────
    /** @var array<string, int> Tracked file modification times */
    private array $fileMtimes = [];

    /** @var bool True if the most recent file-change scan saw a .php file change */
    private bool $phpChangeDetected = false;

    /** True once the first scan has primed fileMtimes (later unseen files are NEW). */
    private bool $fileMapPrimed = false;

    /** .php files that appeared after the first scan; PHP needs a restart to load them. */
    private array $newPhpFiles = [];

    /** @var float Last time we scanned files for changes */
    private float $lastFileCheck = 0;

    /** @var float Seconds between file change scans */
    private float $fileCheckInterval = 1.0;

    /** @var string[] WebSocket connection IDs subscribed to reload events */
    private array $reloadSubscribers = [];

    /** @var array<string, array<string>> Rooms: roomName => [clientId, ...] */
    private array $wsRooms = [];

    /** @var WebSocketBackplaneManager|null Lazily wired on first WS broadcast. */
    private ?WebSocketBackplaneManager $wsBackplane = null;

    /** @var float Last idle-reaper sweep timestamp (WS connections). */
    private float $wsLastReaperSweep = 0.0;

    /** @var array<array{callback: callable, interval: float, lastRun: float}> Registered tick callbacks */
    private array $tickCallbacks = [];

    /**
     * @param string|null $host Host to bind to. If null, reads TINA4_HOST (default '0.0.0.0').
     * @param int    $port Port to listen on (default: 7145, matching the documented default in
     *   bin/tina4php and App::resolveBindPort — every real caller passes an explicit port, so this
     *   default only matters to a direct `new Server()`, but it must not disagree — DUALPORT-DEC-02).
     * @param ShutdownCoordinator|null $coordinator The process's shutdown coordinator; App::run() passes
     *   the app's own so its onShutdown() hooks run on a signal. Null creates one.
     */
    public function __construct(?string $host = null, int $port = 7145, ?ShutdownCoordinator $coordinator = null)
    {
        $this->coordinator = $coordinator ?? new ShutdownCoordinator();
        if ($host === null || $host === '') {
            $envHost = DotEnv::getEnv('TINA4_HOST');
            $host = ($envHost !== null && $envHost !== '') ? $envHost : '0.0.0.0';
        }
        $this->host = $host;
        $this->port = $port;
    }

    /**
     * Reclaim *port* from a stale Tina4 dev server via the shared, guarded path.
     *
     * This is the runtime bind-failure fallback. It used to SIGTERM whatever held
     * the port with NONE of the CLI's guards -- no identity check, no container
     * guard, no PID-safety filter -- so a foreign holder (another dev server, a
     * database) was killed on any bind failure. It now routes through the SAME
     * identity-checked helper the CLI uses (TAKEOVER-DEC-02), so only a
     * PID-file-confirmed Tina4 dev server is ever signalled.
     *
     * @throws \RuntimeException when the port is held by a non-Tina4 process (or
     *   takeover is opted out / disabled outside dev), so the bind fails loudly
     *   with a clear message instead of killing an innocent process.
     */
    private function freePort(int $port): void
    {
        $result = PortTakeover::takeOverPort(
            $port,
            PortTakeover::isDev(),
            PortTakeover::noTakeoverOptedOut()
        );
        if ($result['status'] === PortTakeover::KILLED) {
            self::console("  {$result['message']}\n");
            return;
        }
        if (in_array($result['status'], PortTakeover::REFUSALS, true)) {
            throw new \RuntimeException($result['message']);
        }
        // NOTHING / container: nothing to reclaim -- let the real bind decide.
    }

    /**
     * Start the server event loop.
     * Blocks indefinitely, handling HTTP and WebSocket connections.
     */
    public function start(): void
    {
        // Require tina4 CLI (or TINA4_OVERRIDE_CLIENT=true in .env)
        $isManaged = in_array('--managed', $_SERVER['argv'] ?? [], true);
        if (!$isManaged && getenv('TINA4_OVERRIDE_CLIENT') !== 'true') {
            echo PHP_EOL;
            echo str_repeat('=', 60) . PHP_EOL;
            echo PHP_EOL;
            echo "  Tina4 must be started with the tina4 CLI:" . PHP_EOL;
            echo PHP_EOL;
            echo "    tina4 serve              (development)" . PHP_EOL;
            echo "    tina4 serve --production (production)" . PHP_EOL;
            echo PHP_EOL;
            echo "  Install: cargo install tina4" . PHP_EOL;
            echo "  Docs:    https://tina4.com" . PHP_EOL;
            echo PHP_EOL;
            echo "  To run directly, add to .env:" . PHP_EOL;
            echo "    TINA4_OVERRIDE_CLIENT=true" . PHP_EOL;
            echo PHP_EOL;
            echo str_repeat('=', 60) . PHP_EOL;
            echo PHP_EOL;
            exit(1);
        }

        // The shutdown budget is fixed before the port opens: a value that cannot
        // be one throws ShutdownConfigError naming TINA4_SHUTDOWN_TIMEOUT and the
        // server never listens (ADR-0047). App::start() has normally resolved it.
        $this->coordinator->budget();

        $this->openListenSockets();
        $this->running = true;
        self::$instance = $this;
        $this->registerFrameworkCloseables();
        $this->coordinator->markRunning();
        // Record THIS process as the Tina4 dev server on the main port, so a
        // later `tina4 serve` can identify it as reclaimable (TAKEOVER-DEC-01).
        PortTakeover::writePidfile($this->port);
        $this->isDebug = DotEnv::isTruthy(DotEnv::getEnv('TINA4_DEBUG', 'false'));
        $reloadPlan = self::reloadPlan(
            $_SERVER['argv'] ?? [],
            $this->isDebug,
            DotEnv::isTruthy(DotEnv::getEnv('TINA4_NO_RELOAD', 'false'))
        );
        $this->noReload = !$reloadPlan['watcher'];

        // AI dual-port: open port+1 when TINA4_DEBUG=true and TINA4_NO_AI_PORT is not set
        $noAiPort = DotEnv::isTruthy(DotEnv::getEnv('TINA4_NO_AI_PORT', 'false'));
        if ($this->isDebug && !$noAiPort) {
            $this->aiPort = $this->port + 1000;
            try {
                // PortBind: exclusive on Windows, so a busy AI port is SKIPPED
                // rather than silently bound on top of its holder.
                $this->aiSocket = PortBind::listen(
                    $this->host,
                    $this->aiPort,
                    ['backlog' => 128, 'so_reuseport' => true, 'tcp_nodelay' => true]
                );
                if ($this->aiSocket) {
                    stream_set_blocking($this->aiSocket, false);
                    self::console("  Test Port: http://localhost:{$this->aiPort} (stable — no hot-reload)\n");
                } else {
                    // stream_socket_server() returns FALSE on failure, not null.
                    // $this->aiSocket must stay exactly null (its declared default)
                    // on a skip, never false: acceptLoop()'s read-set builder tests
                    // `$this->aiSocket !== null`, and false !== null is true, so an
                    // unreset false was fed straight into stream_select() as an
                    // invalid stream resource -- crashing the WHOLE server (base
                    // port included) the instant the accept loop next ran. A busy
                    // AI port must warn and skip, never take the base port down
                    // with it (the opposite of takeover, feature 129).
                    $this->aiSocket = null;
                    self::console("  Test Port: SKIPPED (port {$this->aiPort} in use)\n");
                }
            } catch (\Throwable $e) {
                $this->aiSocket = null;
                self::console("  Test Port: SKIPPED ({$e->getMessage()})\n");
            }
        }

        // Register built-in hot reload WebSocket endpoint (dev mode only, unless TINA4_NO_RELOAD=true)
        if ($reloadPlan['socket']) {
            Router::websocket('/__dev_reload', function ($connection, $data, $event) {
                // No-op handler — clients just connect to receive reload signals
            });
        }

        // Build initial file map — only when the framework is the one watching.
        if (!$this->noReload) {
            $this->detectFileChanges();
        }

        // Register signal handlers for graceful shutdown.
        //
        // SIGHUP is deliberately NOT trapped: the Rust CLI owns file watching
        // and production logs go to stdout, so neither Puma's log-reopen nor
        // gunicorn's config-reload use for SIGHUP is a Tina4 need.
        if (function_exists('pcntl_signal')) {
            // Deliver the handler at the next VM instruction boundary instead of
            // at the top of the accept loop. That is what lets the LISTENING
            // socket close WHILE a slow request is still being served: with
            // top-of-loop dispatch the listener stayed open for the rest of the
            // in-flight request, so every connection arriving in that window was
            // accepted into the kernel backlog and then RESET when the socket
            // finally closed — a transport error the client cannot tell apart
            // from a network fault. The request handler itself consults neither
            // flag, so it still runs to completion.
            if (function_exists('pcntl_async_signals')) {
                pcntl_async_signals(true);
            }
            if (defined('SIGTERM')) {
                pcntl_signal(SIGTERM, function () {
                    $this->stop('SIGTERM');
                });
            }
            if (defined('SIGINT')) {
                pcntl_signal(SIGINT, function () {
                    $this->stop('SIGINT');
                });
            }
            // Armed by stop() to bound the drain, and by cleanup() to bound the
            // cleanup reserve - see onShutdownDeadline().
            if (defined('SIGALRM')) {
                pcntl_signal(SIGALRM, function () {
                    $this->onShutdownDeadline();
                });
                $this->shutdownAlarmArmable = true;
            }
            // Reap finished request children. Without this every served request
            // leaves a zombie and the process table fills. A handler is used
            // rather than SIG_IGN because SIG_IGN also discards the exit status
            // of proc_open()/exec() children an APPLICATION starts, which would
            // silently break any code that reads their return code.
            if (defined('SIGCHLD')) {
                pcntl_signal(SIGCHLD, function () {
                    while (($pid = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
                        unset($this->requestChildren[$pid]);
                    }
                });
            }
        } elseif (PHP_SAPI === 'cli' && function_exists('sapi_windows_set_ctrl_handler')) {
            $this->armWindowsCtrlHandler();
        }

        $this->forkPerRequest = $this->resolveForkPerRequest();
        $this->requestTimeout = self::resolveLimit('TINA4_REQUEST_TIMEOUT', self::DEFAULT_REQUEST_TIMEOUT, true);
        $this->maxRequestHeader = self::resolveLimit('TINA4_MAX_REQUEST_HEADER', self::DEFAULT_MAX_REQUEST_HEADER);
        $this->maxRequestBody = self::resolveLimit('TINA4_MAX_REQUEST_BODY', self::DEFAULT_MAX_REQUEST_BODY);
        $this->maxUploadSize = self::resolveLimit('TINA4_MAX_UPLOAD_SIZE', self::DEFAULT_MAX_REQUEST_BODY);
        $this->maxRequestsPerWorker = self::resolveLimit('TINA4_SERVE_MAX_REQUESTS', 0, true);


        // ONE process or MANY. TINA4_SERVE_WORKERS=1 (the default) keeps the
        // single-process server every existing deployment already runs; more
        // than one pre-forks a pool of long-lived workers that each accept on
        // this same listening socket.
        $workers = $this->resolveWorkerCount();
        $this->workerCount = $workers;
        if ($workers > 1) {
            $this->runWorkerPool($workers);
            $this->cleanup();
            return;
        }

        // One process forking a child per request: the children share the CORS
        // warn-once ledger through the serving process, so one reason still
        // logs one line per serving process (ADR-0066 s5).
        if ($this->forkPerRequest) {
            Middleware\CorsReasonLedger::share();
        }

        $this->acceptLoop();
        $this->drainRequestChildren();
        $this->cleanup();
    }

    /**
     * Open the main listening socket, plus a sibling loopback listener so
     * `localhost` is reachable on both IPv4 and IPv6.
     *
     * The primary bind keeps its port-takeover retry and its fail-closed
     * throw (which the CLI catches to fall back to `php -S`). The sibling
     * binds are best-effort — see openLoopbackSiblings().
     *
     * @throws \RuntimeException when the main port cannot be bound.
     */
    private function openListenSockets(): void
    {
        $options = [
            'backlog' => 1024,
            'so_reuseport' => true,
            'tcp_nodelay' => true,
        ];

        // PortBind: on Windows an EXCLUSIVE bind, so a port another server
        // already listens on is refused instead of silently shared.
        $this->socket = PortBind::listen($this->host, $this->port, $options, $error);

        if (!$this->socket) {
            // Port is in use — kill the occupying process and try once more.
            $this->freePort($this->port);
            $this->socket = PortBind::listen($this->host, $this->port, $options, $error);
        }

        if (!$this->socket) {
            throw new \RuntimeException(
                "Could not free port {$this->port}: {$error}"
            );
        }

        stream_set_blocking($this->socket, false);

        $this->openLoopbackSiblings();
    }

    /**
     * Also listen on the sibling loopback family, best-effort.
     *
     * Only fires for a loopback or wildcard host — an explicit LAN address
     * is bound exactly as asked. The sibling context deliberately omits
     * so_reuseport: a family the primary socket already answers then fails
     * to re-bind and is skipped, instead of stacking a duplicate listener
     * on the same address (which SO_REUSEPORT would otherwise allow).
     */
    private function openLoopbackSiblings(): void
    {
        $siblings = self::loopbackBindHosts($this->host);

        if ($siblings === []) {
            return;
        }

        foreach ($siblings as $host) {
            $sibling = PortBind::listen($host, $this->port, ['backlog' => 1024, 'tcp_nodelay' => true]);

            if (!$sibling) {
                // Already answered by the primary bind, or the family is
                // unavailable — either way there is nothing to add.
                continue;
            }

            stream_set_blocking($sibling, false);
            $this->extraListenSockets[(int)$sibling] = $sibling;
        }
    }

    /**
     * Sibling loopback addresses to ALSO listen on, so `localhost` reaches
     * this server whether it resolves to IPv4 (127.0.0.1) or IPv6 (::1).
     *
     * Returns only the families a direct bind of $host does not already
     * cover. A host that is neither loopback nor a wildcard yields an empty
     * list — an explicit address is left exactly as asked.
     *
     * @param string $host The host the main socket binds.
     *
     * @return string[] Extra bind addresses (possibly empty).
     */
    public static function loopbackBindHosts(string $host): array
    {
        $normalized = strtolower(trim($host, " \t[]"));

        return match ($normalized) {
            'localhost' => ['127.0.0.1', '[::1]'],
            '127.0.0.1', '0.0.0.0' => ['[::1]'],
            '::1', '::' => ['127.0.0.1'],
            default => [],
        };
    }

    /**
     * Accept and serve until stopped.
     *
     * Extracted from start() so a pool worker can run the same loop the
     * single-process server runs. There is deliberately ONE accept loop: a
     * second implementation for workers would drift from this one, and the
     * whole point of the pool is that a worker serves requests identically.
     */
    private function acceptLoop(): void
    {
            // Raw TCP services (feature 142, ADR-0102 D1) fold into THIS accept
            // loop — same process as HTTP, no second loop, no forked worker per
            // connection. Each binds its own port; a worker that finds the port
            // already bound skips silently (single-owner, SO_REUSEPORT off).
            Tcp::startAll($this->host);
            while ($this->running) {
                // Dispatch pending signals
                if (function_exists('pcntl_signal_dispatch')) {
                    pcntl_signal_dispatch();
                }

                // Recycle this worker once it has served its quota. Checked here,
            // between connections, so an in-flight response is never cut off.
            // The supervisor replaces it immediately, which is what makes this
            // safe: the pool never drops below strength.
            if ($this->isPoolWorker
                && $this->maxRequestsPerWorker > 0
                && $this->requestsServed >= $this->maxRequestsPerWorker
            ) {
                break;
            }

            // A forked request child must NEVER reach this loop. It has
                // already dropped its listening socket, so $read would start with
                // null and stream_select() would die with "supplied argument is
                // not a valid stream resource" - taking the process with it.
                //
                // This is DEFENSIVE, and honestly labelled as such: an intermittent
                // crash with exactly that signature was seen in the concurrency
                // suite, but its cause is NOT established. The obvious suspect was
                // an exception unwinding past handleHttp()'s two endRequestChild()
                // calls; that was tested and is wrong - the framework catches a
                // throwing handler, answers 500, and the child exits normally
                // (measured: /boom -> 500, then /fast -> 200, server healthy).
                //
                // The guard stays because the invariant is true regardless of how
                // a child might get here, and it costs one boolean per iteration.
                // Do not treat it as a fix for the flake until the flake is
                // reproduced.
                if ($this->inRequestChild) {
                    $this->endRequestChild();
                }

                $read = array_merge(
                    [$this->socket],
                    $this->extraListenSockets,
                    $this->clients
                );

                if ($this->aiSocket !== null) {
                    $read[] = $this->aiSocket;
                }
                // Raw TCP service listen + client sockets share this select set.
                foreach (Tcp::readResources() as $tcpResourceId => $tcpSocket) {
                    $read[$tcpResourceId] = $tcpSocket;
                }
                $write = null;
                $except = null;

                // 1ms timeout when idle — low latency without CPU spin
                try {
                    $changed = @stream_select($read, $write, $except, 0, 1000);
                } catch (\TypeError|\ValueError $e) {
                    // pcntl_async_signals runs the SIGTERM/SIGINT handler at any
                    // opcode boundary. If it ran after $read was built, stop() has
                    // closed the listeners in it, and stream_select() throws on a
                    // closed resource (`@` does not suppress that). That is the
                    // shutdown we asked for, so leave the loop and drain; outside
                    // a shutdown it is a real fault and still propagates.
                    if ($this->running) {
                        throw $e;
                    }
                    break;
                }
                if ($changed === false) {
                    // false here is almost always EINTR — a signal (SIGCHLD,
                    // SIGTERM, alarm, etc.) interrupted the syscall. Bailing
                    // out of the accept loop on EINTR kills the server while
                    // it's mid-request, which surfaces to the user as
                    // "spinner appears, then dies, no answer". Retry instead.
                    // pcntl_signal_dispatch() picks up any queued signals.
                    if (\function_exists('pcntl_signal_dispatch')) {
                        \pcntl_signal_dispatch();
                    }
                    continue;
                }
                if ($changed === 0) {
                    // Run registered tick callbacks (background tasks)
                    $this->runTickCallbacks();

                    // Single-threaded: drain any cluster broadcasts from the
                    // backplane + reap idle WS connections on idle ticks. poll()
                    // returns immediately when nothing is pending, so neither
                    // blocks the accept loop.
                    $this->wsBackplane?->poll();
                    $this->reapIdleWebSocketClients();
                    $this->reapIdleHttpClients();
                    // Raw TCP services: flush pending writes + reap idle device
                    // connections on the same idle tick.
                    Tcp::onIdleAll();

                    // Check for pending reload from Rust CLI (POST /__dev/api/reload)
                    if (DevAdmin::$pendingReload) {
                        DevAdmin::$pendingReload = false;
                        $this->broadcastReload();
                    }
                    continue;
                }

                foreach ($read as $socket) {
                    // A shutdown signal closes the listeners mid-sweep (see stop()),
                    // and a handler can close its own client, so a handle chosen by
                    // stream_select may already be gone by the time we reach it.
                    if (!is_resource($socket)) {
                        continue;
                    }

                    // Raw TCP service traffic (accept on a listener, read on a
                    // client) is dispatched before the HTTP branches and never
                    // forks — the handler runs synchronously in this loop.
                    $tcpService = Tcp::serviceForSocket($socket);
                    if ($tcpService !== null) {
                        $tcpService->handleReadable($socket);
                        continue;
                    }

                    if (
                        $socket === $this->socket
                        || isset($this->extraListenSockets[(int)$socket])
                    ) {
                        // Accept new connection (main port, any loopback family)
                        $client = @stream_socket_accept($socket, 0, $peerName);
                        if ($client) {
                            stream_set_blocking($client, false);
                            $resourceId = (int)$client;
                            $this->clients[$resourceId] = $client;
                            $this->buffers[$resourceId] = '';
                            // Capture the raw TCP peer once at accept — the socket
                            // SAPI never sets $_SERVER['REMOTE_ADDR'], so this is
                            // the only place the real client address is available.
                            $this->peerNames[$resourceId] = self::peerIp($peerName);
                            $this->httpActivity[$resourceId] = microtime(true);
                        }
                    } elseif ($socket === $this->aiSocket) {
                        // Accept new AI port connection
                        $client = @stream_socket_accept($this->aiSocket, 0, $peerName);
                        if ($client) {
                            stream_set_blocking($client, false);
                            $resourceId = (int)$client;
                            $this->clients[$resourceId] = $client;
                            $this->buffers[$resourceId] = '';
                            $this->aiPortConnections[$resourceId] = true;
                            $this->peerNames[$resourceId] = self::peerIp($peerName);
                            $this->httpActivity[$resourceId] = microtime(true);
                        }
                    } elseif ($this->isWebSocketClient($socket)) {
                        // WebSocket data. A message handler's own throw is caught
                        // in dispatchWebSocketMessage(); this nets the rest.
                        try {
                            $this->handleWebSocketFrame($socket);
                        } catch (\Throwable $e) {
                            $this->failConnection($socket, $e, false);
                        }
                    } else {
                        $this->readHttpClient($socket);
                    }
                }
            }
    }

    /**
     * Read what an accepted HTTP connection sent and serve every complete request in it.
     *
     * Reads are bounded at 64KiB, and processHttpBuffer() refuses a head or
     * body past its cap before buffering any more of it. A connection already
     * answered with a transport rejection only has its input discarded.
     *
     * @param resource $socket An accepted HTTP client connection
     * @return void
     */
    private function readHttpClient($socket): void
    {
        if (isset($this->draining[(int)$socket])) {
            $this->drainRejected($socket);
            return;
        }
        $data = @fread($socket, 65536);
        if ($data === '' || $data === false) {
            $this->removeClient($socket);
            return;
        }
        $resourceId = (int)$socket;
        $this->buffers[$resourceId] = ($this->buffers[$resourceId] ?? '') . $data;
        $this->httpActivity[$resourceId] = microtime(true);
        $this->processHttpBuffer($socket);
    }


    /**
     * Begin a graceful shutdown (ADR-0047): QUIESCING, then DRAINING.
     *
     * Stops ACCEPTING first: the listening sockets close here rather than at the
     * end in cleanup(), so a connection arriving after this point gets a clean
     * CONNECTION REFUSED instead of being accepted into the kernel backlog and
     * then reset. Sockets that were already accepted are untouched, so a request
     * being served runs to completion and writes its whole response.
     *
     * The drain that follows is bounded by the DRAIN deadline, TINA4_SHUTDOWN_TIMEOUT
     * minus the cleanup reserve, via SIGALRM (onShutdownDeadline()) or, on
     * Windows, via the wall-clock execution-time limit (armWindowsCtrlHandler()).
     * The pool supervisor serves nothing and arms neither: it polls the deadline
     * while it waits for its workers.
     *
     * Idempotent: the coordinator enters QUIESCING once, so a second signal while
     * a shutdown is already under way is a no-op that cannot re-arm the fuse.
     *
     * @param string $reason What asked for the shutdown, named in the log line.
     * @return void
     */
    public function stop(string $reason = 'stop()'): void
    {
        // This runs from an async signal handler (pcntl_async_signals), so a throw
        // here would escape at an arbitrary VM point and fatal the process (exit
        // 255) on a signal that must drain and exit 0. The coordinator never
        // throws once its budget is fixed (start() fixes it before listening),
        // and its log lines swallow a failing sink; everything else is guarded.
        try {
            if (!$this->coordinator->begin($reason)) {
                return;
            }
        } catch (\Throwable $e) {
            // Only a never-started server can get here (no budget yet, and an
            // invalid TINA4_SHUTDOWN_TIMEOUT). Stop the loop; there is nothing to drain.
            $this->running = false;
            self::console('Graceful shutdown could not start: ' . $e->getMessage() . "\n");
            return;
        }
        $this->running = false;

        try {
            $this->closeListeners();
            // Raw TCP listeners stop accepting at the same moment as HTTP.
            Tcp::stopAcceptingAll();
            // Drop our identity marker so a later takeover does not match a dead
            // PID. A pool worker leaves it to the supervisor that wrote it.
            if (!$this->isPoolWorker) {
                PortTakeover::removePidfile($this->port);
            }
        } catch (\Throwable $e) {
            self::console('Graceful shutdown step failed (continuing to drain): ' . $e->getMessage() . "\n");
        }
        $this->coordinator->enterDraining();

        if (!$this->isPoolParent) {
            $this->armShutdownFuse($this->coordinator->drainDeadline());
        }
    }

    /**
     * True once this server has begun its graceful shutdown.
     *
     * @return bool
     */
    public function shuttingDown(): bool
    {
        return $this->coordinator->shuttingDown();
    }

    /**
     * The coordinator that owns this process's shutdown.
     *
     * @return ShutdownCoordinator
     */
    public function shutdownCoordinator(): ShutdownCoordinator
    {
        return $this->coordinator;
    }

    /**
     * Arm the whole-second fuse that fires at $deadline (monotonic): SIGALRM on
     * POSIX, the wall-clock execution-time limit on Windows. Rounded UP, never
     * 0: pcntl_alarm(0) and set_time_limit(0) would CANCEL the bound.
     *
     * Never armed without its handler: start() installs the SIGALRM handler,
     * and SIGALRM's default action terminates, so a stop() on a server that was
     * never started would otherwise kill its caller when the fuse fired.
     */
    private function armShutdownFuse(float $deadline): void
    {
        $seconds = ShutdownBudget::wholeSeconds($deadline - ShutdownCoordinator::now());
        if ($this->shutdownAlarmArmable && function_exists('pcntl_alarm') && defined('SIGALRM')) {
            pcntl_alarm($seconds);
        } elseif ($this->windowsDrainFuseArmable) {
            // Windows has no SIGALRM. Its execution-time limit is measured in
            // WALL-CLOCK time (on POSIX it counts CPU time only), so it serves as
            // the bound: it fires as a "Maximum execution time" fatal at the next
            // VM instruction, and the shutdown function armWindowsCtrlHandler()
            // registered turns that into the same outcome onShutdownDeadline()
            // gives POSIX.
            $this->windowsDrainFuseLit = true;
            $this->windowsFuseDueAt = ShutdownCoordinator::now() + $seconds;
            set_time_limit($seconds);
        }
    }

    /** Disarm the fuse armShutdownFuse() lit, if any. */
    private function disarmShutdownFuse(): void
    {
        if (function_exists('pcntl_alarm')) {
            pcntl_alarm(0);
        } elseif ($this->windowsDrainFuseLit) {
            set_time_limit(0);
        }
    }

    /**
     * Trap Ctrl+C and Ctrl+Break on Windows and run the graceful shutdown.
     *
     * ext-pcntl does not exist on Windows, so without this the built-in server
     * had no graceful shutdown there at all: Ctrl+C, Ctrl+Break and the
     * CTRL_BREAK_EVENT a console or service manager sends a process group all
     * killed it mid-request (exit 0xC000013A), with no drain and no clean exit.
     *
     * PHP runs the handler at the next VM instruction boundary in the main
     * thread, the same delivery pcntl_async_signals(true) gives POSIX, so the
     * listeners close while a request handler is still running and that
     * handler still runs to completion.
     *
     * The drain and the cleanup reserve are bounded through set_time_limit()
     * (see armShutdownFuse()). Two limits remain that POSIX does not have. The
     * fuse fires only at a VM instruction, so a handler blocked inside one long
     * C call (a single sleep(), a slow query) overruns the bound until that
     * call returns. And PHP's Windows socket close waits up to 500ms for a socket to become
     * writable before closing it, which a listening socket never does, so each
     * listener takes 500ms to close: a connection arriving in that window is
     * accepted and then reset instead of refused.
     */
    private function armWindowsCtrlHandler(): void
    {
        try {
            $installed = sapi_windows_set_ctrl_handler(function (int $event): void {
                $this->stop($event === PHP_WINDOWS_EVENT_CTRL_BREAK ? 'SIGBREAK' : 'SIGINT');
            });
        } catch (\Throwable $e) {
            $installed = false;
        }

        if (!$installed) {
            return;
        }

        $this->windowsDrainFuseArmable = true;
        register_shutdown_function(function (): void {
            // Only a fuse this server lit, and not after a cleanup that finished.
            $inCleanup = $this->coordinator->state() === 'CLEANUP';
            if (!$this->windowsDrainFuseLit || ($this->cleanedUp && !$inCleanup)) {
                return;
            }
            // The fuse is "Maximum execution time" - unless a fatal-error
            // recorder that ran before this function hit a warning of its own,
            // which replaces error_get_last(); the due time still tells.
            $error = error_get_last();
            $timedOut = ($error !== null && str_starts_with($error['message'], 'Maximum execution time'))
                || ShutdownCoordinator::now() >= $this->windowsFuseDueAt - 0.25;
            if (!$timedOut) {
                return;
            }
            // A deadline passed. Tear down (or, in CLEANUP, close what is left),
            // then exit 0 from a shutdown function registered NOW, so it runs
            // after every other one instead of cutting the queue short.
            if ($inCleanup) {
                $this->coordinator->abandonCleanup();
            } else {
                $this->forceTeardown();
            }
            register_shutdown_function(static function (): void {
                exit(0);
            });
        });
    }

    /**
     * Close the listening sockets so the OS stops accepting on our ports.
     *
     * Split out of cleanup() because it has to happen the instant a shutdown
     * signal is handled, while requests are still draining. Idempotent —
     * cleanup() calls it again and finds nothing left to close.
     */
    private function closeListeners(): void
    {
        if ($this->socket !== null) {
            @fclose($this->socket);
            $this->socket = null;
        }

        foreach ($this->extraListenSockets as $id => $sibling) {
            if (is_resource($sibling)) {
                @fclose($sibling);
            }

            unset($this->extraListenSockets[$id]);
        }

        if ($this->aiSocket !== null) {
            @fclose($this->aiSocket);
            $this->aiSocket = null;
        }
    }

    /**
     * The SIGALRM fuse armed by stop() (drain deadline) or cleanup() (end of
     * the cleanup reserve) has fired.
     *
     * It fires even while a request handler or a hook is still running: PHP
     * serves a request synchronously, so there is no point at which a running
     * handler could be asked to stop cooperatively. Exits 0 either way - the
     * signal was handled, not fatal.
     */
    private function onShutdownDeadline(): void
    {
        $state = $this->coordinator->state();
        if ($state === 'QUIESCING' || $state === 'DRAINING') {
            $this->forceTeardown();
            exit(0);
        }
        if ($state === 'CLEANUP') {
            // A hook or resource overran the reserve: close the framework's own
            // resources and logging (best effort) and leave.
            $this->coordinator->abandonCleanup();
            exit(0);
        }
    }

    /**
     * The drain deadline passed: log shutdown_timeout, force-close what is
     * still in flight and run the cleanup inside the reserve, never throwing.
     *
     * Shared by the POSIX SIGALRM fuse and the Windows execution-time fuse;
     * each exits 0 afterwards.
     */
    private function forceTeardown(): void
    {
        // Runs from the async SIGALRM handler. A throw here would escape at an
        // arbitrary VM point and fatal the process (exit 255) on a handled signal;
        // the contract is exit 0. Degrade on any teardown error and still exit 0.
        // cleanup() is re-entrancy-guarded, so this is safe even if the normal exit
        // path is already mid-cleanup. console() is @-guarded (never throws).
        try {
            $this->coordinator->drainTimedOut($this->drainCutMessage(sprintf(
                'http_connections=%d request_processes=%d - forcing them closed',
                count($this->clients),
                count($this->requestChildren)
            )));
            $this->cleanup();
        } catch (\Throwable $e) {
            self::console('Force-shutdown teardown failed (exiting cleanly): ' . $e->getMessage() . "\n");
        }
    }

    /** The shutdown_timeout detail: the budget that ran out, then what is being cut. */
    private function drainCutMessage(string $what): string
    {
        $budget = $this->coordinator->budget();

        return sprintf(
            'TINA4_SHUTDOWN_TIMEOUT=%gs drain_seconds=%g %s',
            $budget->timeoutSeconds,
            $budget->drainSeconds,
            $what
        );
    }

    /**
     * Hand the framework's own resources to the coordinator, once (ADR-0047).
     *
     * They close in reverse registration order after the onShutdown() hooks,
     * so a hook still has its database; logging is pinned last so every step
     * before it can still log. Registered before a pool forks, so every worker
     * closes its own copies.
     */
    private function registerFrameworkCloseables(): void
    {
        if ($this->closeablesRegistered) {
            return;
        }
        $this->closeablesRegistered = true;

        // Graceful shutdown owns the final call to reset() (Decision 24 /
        // LOG-I02): the last record, then flush+close the owned sinks, once.
        $this->coordinator->registerCloseable('logging', static function (): void {
            Log::info('Server stopped.');
            Log::reset();
        }, logging: true);
        // Release the database connection so the engine sees a clean disconnect
        // instead of reaping an abandoned session. A driver that fails to close
        // is logged by closeDatabase(), never fatal.
        $this->coordinator->registerCloseable('database', static function (): void {
            App::closeDatabase();
        });
        // The WebSocket backplane subscription, wired lazily on first broadcast.
        $this->coordinator->registerCloseable('websocket-backplane', function (): void {
            $this->wsBackplane?->close();
        });
    }

    /**
     * Dispatch a Request through the Tina4 Router and return a Response.
     *
     * Useful for testing and embedding — does not require an active socket
     * connection. Cross-framework parity with Python and Node.js.
     *
     * rawSocket: true — a caller of this method transports the Response
     * itself (there is no PHP SAPI involved), same reasoning as the real
     * per-connection dispatch below; see Response::isRawSocket().
     *
     * @param Request $request The request to handle
     * @return Response The response from the router
     */
    public function handle(Request $request): Response
    {
        return Router::dispatch($request, new Response(rawSocket: true));
    }

    /**
     * Check if a socket connected via the AI port.
     */
    private function isAiPortConnection($socket): bool
    {
        return isset($this->aiPortConnections[(int)$socket]);
    }

    /**
     * Check if a socket is a WebSocket client.
     */
    private function isWebSocketClient($socket): bool
    {
        $resourceId = (int)$socket;
        return isset($this->wsSocketMap[$resourceId]);
    }

    /**
     * Process the HTTP read buffer for a client.
     * Detects complete HTTP requests by looking for the header/body boundary.
     */
    /**
     * Extract the bare host from a stream_socket_get_name() peer string.
     *
     * The peer name is "address:port" — IPv4 "127.0.0.1:54321", bracketed
     * IPv6 "[::1]:54321", or bare IPv6 "::1:54321" on some platforms. A port
     * is always appended, so stripping the final ":port" segment yields the
     * address in every case. Returns "" for a null/empty peer.
     */
    private static function peerIp(?string $peerName): string
    {
        if ($peerName === null || $peerName === '') {
            return '';
        }
        $peerName = trim($peerName);
        // Bracketed IPv6: [::1]:port
        if ($peerName[0] === '[') {
            $end = strpos($peerName, ']');
            return $end !== false ? substr($peerName, 1, $end - 1) : $peerName;
        }
        $lastColon = strrpos($peerName, ':');
        return $lastColon === false ? $peerName : substr($peerName, 0, $lastColon);
    }

    private function processHttpBuffer($client): void
    {
        $resourceId = (int)$client;
        $frame = $this->frameHttpRequest($this->buffers[$resourceId] ?? '');

        if ($frame[0] === 'reject') {
            $this->rejectRequest($client, $frame[1], $frame[2]);
            return;
        }
        if ($frame[0] === 'incomplete') {
            return;
        }

        // Extract this request and keep any remaining data in buffer
        [, $rawRequest, $consumed] = $frame;
        $this->buffers[$resourceId] = substr($this->buffers[$resourceId], $consumed);

        unset($this->responseStarted[$resourceId]);
        try {
            $this->handleHttp($client, $rawRequest);
        } catch (\Throwable $e) {
            $this->failConnection($client, $e, true);
        }
    }

    /**
     * The per-connection safety net: one connection's failure ends that
     * connection, never the server.
     *
     * handleHttp() parses a request in this process before it forks, and a
     * WebSocket frame is always handled here, so a throw from either used to
     * unwind into acceptLoop() and end the process for every client. The
     * framework already turns a throwing route handler into a 500; this
     * catches what fails around it. Logged without the request body or the
     * trace (its arguments can hold request data). An HTTP connection gets a
     * 500 unless response bytes already went out, then it is closed. In a
     * forked request child, endRequestChild() ends the child here, so it never
     * returns to the accept loop.
     *
     * @param resource $client
     */
    private function failConnection($client, \Throwable $e, bool $http): void
    {
        try {
            Log::error(sprintf(
                'Connection closed after an unhandled %s: %s (%s:%d)',
                $e::class,
                $e->getMessage(),
                $e->getFile(),
                $e->getLine()
            ));
        } catch (\Throwable) {
            self::console('Connection closed after an unhandled ' . $e::class . "\n");
        }
        if ($http && is_resource($client) && !isset($this->responseStarted[(int)$client])) {
            try {
                $this->writeFully($client, $this->transportRejection(500, 'Internal Server Error'));
            } catch (\Throwable) {
                // The net must never throw: closing the connection is enough.
            }
        }
        $this->removeClient($client);
        $this->endRequestChild();
    }

    /**
     * Decide what the bytes buffered on one connection are (ADR-0068 section 3).
     *
     * Returns one of:
     *   ['incomplete']                              wait for more bytes
     *   ['reject', int $status, string $message]    answer with a transport rejection
     *   ['request', string $rawRequest, int $consumed]
     *
     * The limits are checked on what has arrived so far, never after the whole
     * request is buffered: a head past TINA4_MAX_REQUEST_HEADER is 431 whether
     * or not its blank line has turned up, a declared Content-Length over the
     * cap is 413 before a body byte is read, and a chunked body is 413 the
     * moment its running count passes the cap. A chunked request reaches the
     * router as an ordinary one: the decoded body with a Content-Length.
     *
     * @return array{0: string, 1?: mixed, 2?: mixed}
     */
    private function frameHttpRequest(string $buffer): array
    {
        $headerEnd = strpos($buffer, "\r\n\r\n");
        $headBytes = $headerEnd === false ? strlen($buffer) : $headerEnd + 4;
        if ($headBytes > $this->maxRequestHeader) {
            return ['reject', 431, sprintf(
                'Request header fields exceed TINA4_MAX_REQUEST_HEADER (%d bytes)',
                $this->maxRequestHeader
            )];
        }

        // A bare CR, a bare LF or a NUL in the head: a proxy in front may split
        // the lines differently from us, so the request means two things.
        // A partial head may legitimately end on the CR of a CRLF.
        if ($headerEnd !== false) {
            $head = substr($buffer, 0, $headerEnd);
        } else {
            $head = str_ends_with($buffer, "\r") ? substr($buffer, 0, -1) : $buffer;
        }
        if (preg_match('/\x00|\r(?!\n)|(?<!\r)\n/', $head) === 1) {
            return ['reject', 400, 'Malformed request head'];
        }
        if ($headerEnd === false) {
            return ['incomplete'];
        }

        $contentLengths = [];
        $transferEncodings = [];
        foreach (array_slice(explode("\r\n", $head), 1) as $line) {
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $fieldName = strtolower(trim(substr($line, 0, $colon)));
            $fieldValue = trim(substr($line, $colon + 1), " \t");
            if ($fieldName === 'content-length') {
                $contentLengths[] = $fieldValue;
            } elseif ($fieldName === 'transfer-encoding') {
                $transferEncodings[] = $fieldValue;
            }
        }

        if ($transferEncodings !== []) {
            if ($contentLengths !== [] || strtolower(implode(', ', $transferEncodings)) !== 'chunked') {
                return ['reject', 400, 'Invalid Transfer-Encoding'];
            }
            return $this->frameChunkedRequest($buffer, $head, $headerEnd + 4);
        }

        // Exactly one Content-Length of ASCII digits. A second one is refused
        // even when it agrees (maintainer ruling on ADR-0068, the same in all
        // four frameworks - node:http's parser refuses any pair): two framing
        // headers are how a request is smuggled past a proxy that reads the
        // other one.
        $declared = '0';
        if ($contentLengths !== []) {
            if (count($contentLengths) > 1 || preg_match('/^[0-9]+$/D', $contentLengths[0]) !== 1) {
                return ['reject', 400, 'Invalid Content-Length'];
            }
            $declared = ltrim($contentLengths[0], '0') ?: '0';
        }
        // More than 18 digits cannot fit an int; it is over any cap either way.
        $declaredBytes = strlen($declared) > 18 ? PHP_INT_MAX : (int)$declared;

        $refusal = $this->declaredBodyRefusal($head, $declared, $declaredBytes);
        if ($refusal !== null) {
            return $refusal;
        }
        // PHP's extra ceiling on the declared length (ADR-0068 section 3).
        if ($this->maxRequestBody > 0 && $declaredBytes > $this->maxRequestBody) {
            return ['reject', 413, self::bodyTooLargeMessage($declared, 'TINA4_MAX_REQUEST_BODY', $this->maxRequestBody)];
        }

        $total = $headerEnd + 4 + $declaredBytes;
        if (strlen($buffer) < $total) {
            return ['incomplete'];
        }
        return ['request', substr($buffer, 0, $total), $total];
    }

    /**
     * Frame a `Transfer-Encoding: chunked` body (RFC 9112 section 7.1).
     *
     * Re-walks the chunks already buffered on every read: that is O(chunks),
     * not O(bytes), because each step jumps over the chunk's data. A chunk that
     * would take the running count past TINA4_MAX_UPLOAD_SIZE is refused on its
     * size line, before its data is buffered.
     *
     * @return array{0: string, 1?: mixed, 2?: mixed}
     */
    private function frameChunkedRequest(string $buffer, string $head, int $bodyStart): array
    {
        $length = strlen($buffer);
        $position = $bodyStart;
        $received = 0;
        $pieces = [];
        [$bodyLimit, $bodyLimitSource] = $this->bodyLimitFor($head);

        while (true) {
            $lineEnd = strpos($buffer, "\r\n", $position);
            if ($lineEnd === false) {
                return ($length - $position) > self::MAX_CHUNK_SIZE_LINE
                    ? ['reject', 400, 'Invalid Transfer-Encoding']
                    : ['incomplete'];
            }
            // chunk-size [ ; chunk-ext ] - extensions are allowed and ignored.
            $sizeField = trim(explode(';', substr($buffer, $position, $lineEnd - $position), 2)[0], " \t");
            if (preg_match('/^[0-9A-Fa-f]{1,15}$/D', $sizeField) !== 1) {
                return ['reject', 400, 'Invalid Transfer-Encoding'];
            }
            $size = (int)hexdec($sizeField);

            if ($size === 0) {
                // Optional trailer fields, then the blank line that ends the body.
                $trailerStart = $lineEnd + 2;
                if (substr($buffer, $trailerStart, 2) === "\r\n") {
                    $end = $trailerStart + 2;
                    break;
                }
                $trailerEnd = strpos($buffer, "\r\n\r\n", $trailerStart);
                if ($trailerEnd === false) {
                    return ($length - $trailerStart) > $this->maxRequestHeader
                        ? ['reject', 400, 'Invalid Transfer-Encoding']
                        : ['incomplete'];
                }
                $end = $trailerEnd + 4;
                break;
            }

            if ($received + $size > $bodyLimit) {
                return ['reject', 413, self::bodyTooLargeMessage(
                    (string)($received + $size),
                    $bodyLimitSource,
                    $bodyLimit
                )];
            }
            $dataStart = $lineEnd + 2;
            if ($length < $dataStart + $size + 2) {
                return ['incomplete'];
            }
            if (substr($buffer, $dataStart + $size, 2) !== "\r\n") {
                return ['reject', 400, 'Invalid Transfer-Encoding'];
            }
            $pieces[] = substr($buffer, $dataStart, $size);
            $received += $size;
            $position = $dataStart + $size + 2;
        }

        // Hand the router an ordinary request: the decoded body, its length,
        // and no Transfer-Encoding left to misread.
        $body = implode('', $pieces);
        $lines = [];
        foreach (explode("\r\n", $head) as $index => $line) {
            $colon = strpos($line, ':');
            if ($index > 0 && $colon !== false && strtolower(trim(substr($line, 0, $colon))) === 'transfer-encoding') {
                continue;
            }
            $lines[] = $line;
        }
        $lines[] = 'Content-Length: ' . strlen($body);
        return ['request', implode("\r\n", $lines) . "\r\n\r\n" . $body, $end];
    }

    /** The one 413 wording (ADR-0068 section 4): it names the setting that fixes it. */
    private static function bodyTooLargeMessage(string $bytes, string $variable, int $limit): string
    {
        return BodyLimit::message($bytes, $variable, $limit);
    }

    /**
     * The body cap for the request whose head this is, and the name to report
     * it under: the route's maxBodySize, else TINA4_MAX_UPLOAD_SIZE. The
     * method and path come out of the head exactly as handleHttp() reads them,
     * so the request is measured against the route that will serve it.
     *
     * @return array{0: int, 1: string}
     */
    private function bodyLimitFor(string $head): array
    {
        $requestLine = WebSocket::parseHttpHeaders($head);
        return BodyLimit::forRequest(
            strtoupper($requestLine['_method'] ?? 'GET'),
            self::pathWithoutQuery($requestLine['_path'] ?? '/'),
            $this->maxUploadSize
        );
    }

    /**
     * The 413 for a declared Content-Length over the request's cap, or null.
     *
     * The cap is the matched route's maxBodySize, else TINA4_MAX_UPLOAD_SIZE
     * (ADR-0121), found from the head before a body byte is read. A request
     * with no body needs no lookup.
     *
     * @return array{0: string, 1: int, 2: string}|null
     */
    private function declaredBodyRefusal(string $head, string $declared, int $declaredBytes): ?array
    {
        if ($declaredBytes === 0) {
            return null;
        }
        [$bodyLimit, $bodyLimitSource] = $this->bodyLimitFor($head);
        return $declaredBytes > $bodyLimit
            ? ['reject', 413, self::bodyTooLargeMessage($declared, $bodyLimitSource, $bodyLimit)]
            : null;
    }

    /** The request target with its query string dropped: the path as sent. */
    private static function pathWithoutQuery(string $target): string
    {
        return explode('?', $target, 2)[0];
    }

    /**
     * The Content-Length to send. RESPECT an explicit Content-Length the
     * response already carries: a HEAD answer is stripped to an empty body but
     * keeps the length the GET would have sent (Router::dispatch, RFC 9110
     * s9.3.2), and a static file pins its own. Overwriting with strlen('')
     * reported Content-Length: 0 on every routed HEAD, defeating the size
     * estimate a link checker / monitor / cache validator probes for. Only
     * compute from the body when no explicit length was declared, or when a
     * body is actually present (so a normal GET and a compressed body stay
     * correct).
     *
     * @param array<string,mixed> $responseHeaders
     */
    private static function contentLengthFor(array $responseHeaders, string $responseBody): string
    {
        $declaredLength = null;
        foreach ($responseHeaders as $headerName => $headerValue) {
            if (strcasecmp((string) $headerName, 'Content-Length') === 0) {
                $declaredLength = $headerValue;
            }
        }
        if ($declaredLength === null || $responseBody !== '') {
            return (string) strlen($responseBody);
        }
        return (string) $declaredLength;
    }

    /**
     * The fields a buffered or file response is written with: no
     * Content-Length on 204, 205 or 304 (RFC 9110 s8.6), the file's own
     * length for a file, and the body's length otherwise.
     *
     * @param array<string,mixed> $responseHeaders
     * @return array<string,mixed>
     */
    private static function framedHeaders(Response $response, array $responseHeaders, string $responseBody): array
    {
        if (ResponseFinaliser::isBodylessStatus($response->getStatusCode())) {
            return array_filter(
                $responseHeaders,
                static fn ($name): bool => strcasecmp((string)$name, 'Content-Length') !== 0,
                ARRAY_FILTER_USE_KEY
            );
        }
        if (!$response->isFile()) {
            $responseHeaders['Content-Length'] = self::contentLengthFor($responseHeaders, $responseBody);
        }
        return $responseHeaders;
    }

    /**
     * Stream a file representation to the client in bounded chunks. A short
     * write means the client went away, and ends it.
     *
     * @param resource $client Client socket
     */
    private function writeFileBody($client, Response $response): void
    {
        foreach ($response->fileChunks() as $chunk) {
            if ($this->writeFully($client, $chunk) < strlen($chunk)) {
                break;
            }
        }
    }

    /**
     * Handle an HTTP request. Detects WebSocket upgrade requests.
     *
     * @param resource $client     Client socket
     * @param string   $rawRequest Raw HTTP request data
     */
    private function handleHttp($client, string $rawRequest): void
    {
        $headers = WebSocket::parseHttpHeaders($rawRequest);
        $method = $headers['_method'] ?? 'GET';
        $rawPath = $headers['_path'] ?? '/';

        // Check for WebSocket upgrade
        if (strtolower($headers['upgrade'] ?? '') === 'websocket') {
            // Block /__dev_reload on the AI port — no live reload for AI clients.
            // Compared in the form the WebSocket router matches, so an escaped
            // spelling or a query string cannot slip past it.
            [$upgradePath] = WebSocket::splitPathQuery($headers['_path'] ?? '/');
            if ($this->isAiPortConnection($client) && DevAdmin::gatePath($upgradePath) === '/__dev_reload') {
                $this->sendHttpError($client, 404, 'No WebSocket handler registered for this path');
                return;
            }
            $this->handleWebSocketUpgrade($client, $headers);
            return;
        }

        // Parse path and query string. The path stays exactly as sent (still
        // percent-encoded), as PHP-FPM hands it over in REQUEST_URI: routes
        // match the raw path and each captured parameter is decoded on its
        // own (Router::matchInTable). Decoding the whole path first let %2F
        // split a parameter in two, %0A slip past an anchored route, %3F start
        // a query and "+" turn into a space.
        $path = self::pathWithoutQuery($rawPath);
        $queryString = explode('?', $rawPath, 2)[1] ?? '';

        // Parse query parameters
        $queryParams = $queryString !== '' ? Request::parseQueryString($queryString) : [];

        // Extract body
        $headerEnd = strpos($rawRequest, "\r\n\r\n");
        $body = $headerEnd !== false ? substr($rawRequest, $headerEnd + 4) : '';

        // Parse body content based on content type
        $contentType = $headers['content-type'] ?? '';
        $parsedBody = $body;
        if (str_contains($contentType, 'application/json') && $body !== '') {
            $decoded = json_decode($body, true);
            if (is_array($decoded)) {
                $parsedBody = $decoded;
            }
        } elseif (str_contains($contentType, 'application/x-www-form-urlencoded') && $body !== '') {
            $parsedBody = Request::parseQueryString($body);
        } elseif (str_contains($contentType, 'multipart/form-data') && $body !== '') {
            // PHP's SAPI layer doesn't run under stream_socket_server,
            // so $_FILES is always empty. Parse multipart manually.
            $parsed = self::parseMultipartBody($body, $contentType);
            $parsedBody = $parsed['fields'];
            $parsedFiles = $parsed['files'];
        }

        // Raw TCP peer captured at accept() — the only trustworthy client
        // address under the socket SAPI. Feeds Request::$remoteIp (and the
        // MCP loopback/remote gate) so a remote caller can't be mistaken for
        // localhost on a 0.0.0.0 bind.
        $peerIp = $this->peerNames[(int)$client] ?? '';

        // Populate PHP superglobals so user code that reads $_COOKIE, $_GET,
        // $_POST, $_SERVER, or calls header() works correctly under the built-in
        // socket server (stream_socket_server bypasses the PHP SAPI layer).
        // FIRST, before the Request is built: this process outlives every
        // request, so until this runs the superglobals still describe the
        // PREVIOUS request, and anything the Request falls back to would
        // belong to someone else.
        self::populateSuperglobals(
            $method,
            $rawPath,
            $queryString,
            $queryParams,
            $parsedBody,
            $headers,
            $this->host,
            $this->port,
            $peerIp
        );

        // Build the Request from THIS request's bytes alone: the query string
        // and the raw body are passed explicitly, so neither is ever read from
        // $_SERVER or php://input (always empty under this server).
        $request = new Request(
            method: strtoupper($method),
            path: $path,
            query: $queryParams,
            body: $parsedBody,
            headers: $this->buildHeaderArray($headers),
            files: $parsedFiles ?? [],
            remoteIp: $peerIp,
            queryString: $queryString,
            rawBody: $body,
        );

        // Recycle bookkeeping. Counted here, at the top, so EVERY request the
        // worker accepted is counted - including ones that end early. A leak
        // does not care how the request finished.
        if ($this->isPoolWorker) {
            $this->requestsServed++;
        }

        // ── Serve this request in a child, so a blocking handler cannot freeze
        // the server ────────────────────────────────────────────────────────
        //
        // Everything below this point may block for as long as the handler
        // wants: sleep(), a slow query, a remote call. In one process that
        // stalls stream_select and therefore every other connection. Measured
        // before this existed: sleep(10) in one route made a trivial route take
        // 8.999s instead of 0.007s.
        //
        // The fork is here, not at accept(), because the two things that MUST
        // stay in the parent are only knowable once the request is parsed: a
        // WebSocket upgrade (handled and returned above) and /__dev (see
        // shouldForkRequest).
        if ($this->shouldForkRequest($path)) {
            // The rate limiter's coordinator lives in THIS process: take the
            // request's decision here, before the fork, so a memory:// count
            // and an outage's degraded state outlive the child (ADR-0049).
            // The child inherits the decision.
            \Tina4\Middleware\RateLimit::decideBeforeFork($request);
            $pid = @pcntl_fork();
            if ($pid > 0) {
                // Parent: the child owns this connection now. Closing our
                // descriptor does NOT close the connection - the child holds
                // its own copy - it just stops us reading a socket somebody
                // else is answering on. The pid is kept so a shutdown can
                // drain this child and bound it (drainRequestChildren).
                $this->requestChildren[$pid] = true;
                $this->removeClient($client);
                return;
            }
            if ($pid === 0) {
                $this->becomeRequestChild($client);
            }
            // $pid === -1 (fork failed, e.g. process limit): fall through and
            // serve it in the parent. A slow response beats a dropped one.
        }

        // Suppress hot-reload script for AI port connections
        if ($this->isAiPortConnection($client)) {
            DevAdmin::$suppressReload = true;
        }

        // Dispatch through Tina4 Router. rawSocket: true -- this Response IS
        // really transported (writeFully() below writes it to the client
        // socket), but by us, not a PHP SAPI: header()/setcookie() have no
        // client to reach, so headers_sent() never legitimately flips true
        // here. Router::emitSessionCookie() reads this to attach a
        // first-time session cookie onto the Response instead of calling
        // native setcookie() into the void (real-bug pre-merge, 3.13.99).
        $response = Router::dispatch($request, new Response(rawSocket: true));

        // Restore reload suppression flag
        DevAdmin::$suppressReload = false;

        // A streamed body (SSE) is written chunk-by-chunk as the generator
        // yields, not buffered into one payload. PHP's header()/echo output
        // layer is not connected to this socket at all, so the server has to
        // emit the stream itself — see streamToClient().
        if ($response->isStreaming()) {
            $this->streamToClient($client, $response);
            $this->endRequestChild();
            return;
        }

        // Build HTTP response
        $statusCode = $response->getStatusCode();
        $statusText = $this->getStatusText($statusCode);
        $responseBody = $response->getBody();
        $responseHeaders = $response->getHeaders();

        // Dev toolbar injection (uses cached flag — no env parsing per request)
        if ($this->isDebug && str_contains($response->getContentType() ?? '', 'text/html')) {
            // Toolbar is already injected by Router::dispatch
        }

        $responseHeaders = self::framedHeaders($response, $responseHeaders, $responseBody);

        // Connection handling
        $keepAlive = strtolower($headers['connection'] ?? '') === 'keep-alive';
        $responseHeaders['Connection'] = $keepAlive ? 'keep-alive' : 'close';

        // Build raw response. The header block is checked again here, just
        // before it is written (ADR-0068 section 2): Response refuses an unsafe
        // header at the call site, but a header can reach this list by another
        // path, and this is the last point it can be stopped.
        $headerBlock = $this->renderHeaderBlock($responseHeaders, $response);
        if ($headerBlock === null) {
            $this->refuseUnsafeResponse($client);
            $this->endRequestChild();
            return;
        }
        $httpResponse = "HTTP/1.1 {$statusCode} {$statusText}\r\n" . $headerBlock . "\r\n";
        $httpResponse .= $responseBody;

        // Write the full payload, tolerating a non-blocking send buffer, then
        // a file representation in bounded chunks (never the whole file).
        if ($this->writeFully($client, $httpResponse) === strlen($httpResponse)) {
            $this->writeFileBody($client, $response);
        }

        if (!$keepAlive) {
            $this->removeClient($client);
        }

        $this->endRequestChild();
    }

    /**
     * Should this request be served in its own process?
     *
     * WebSocket upgrades never reach here - handleHttp() returns before the
     * fork - so the parent keeps every live socket and hot reload still works.
     *
     * /__dev is excluded on purpose. Those routes READ AND WRITE parent state:
     * DevAdmin::$pendingReload is set by POST /__dev/api/reload and consumed by
     * the accept loop, and the dashboard reports on the parent's own sockets. A
     * child would set the flag on a copy that is discarded a millisecond later,
     * so live reload would stop working with nothing to show for it. These
     * requests never block for long, so serving them inline costs nothing.
     */
    private function shouldForkRequest(string $path): bool
    {
        if (!$this->forkPerRequest) {
            return false;
        }
        if (str_starts_with(DevAdmin::gatePath($path), '/__dev')) {
            return false;
        }
        // Once shutdown has begun a probe is answered here, so the connection
        // it came on stays open for the next one: readiness runs no checks while
        // draining and liveness never blocks (ADR-0046).
        if ($this->coordinator->shuttingDown() && Health::isSystemPath(rtrim($path, '/') ?: '/')) {
            return false;
        }
        return true;
    }

    /**
     * Decide once whether per-request forking is available.
     *
     * ON by default wherever the platform can do it, which is Linux and macOS.
     * Windows has no fork, so it keeps the previous serial behaviour and the
     * blocking-handler caveat with it - there is no way to give it the same
     * guarantee from PHP.
     *
     * TINA4_SERVE_FORK=false is an escape hatch for the one case forking is
     * genuinely wrong: a handler that mutates process state a LATER request is
     * meant to see (an in-memory cache or session store built inside the
     * server). That state now dies with the child.
     */
    private function resolveForkPerRequest(): bool
    {
        $raw = DotEnv::getEnv('TINA4_SERVE_FORK');
        if ($raw !== null && $raw !== '') {
            if (!DotEnv::isTruthy($raw)) {
                return false;
            }
        }

        return function_exists('pcntl_fork')
            && function_exists('pcntl_waitpid')
            && function_exists('posix_kill')
            && function_exists('posix_getpid');
    }

    /**
     * How many worker processes to pre-fork. 1 means the single-process server.
     *
     * Default is 1, so nothing any existing deployment does changes. The pool
     * is opt-in because it is not free: each worker is a separate process with
     * its OWN copy of anything the framework keeps in a static, and three of
     * those matter.
     *
     *   - DevAdmin's message log and request inspector. The dashboard would
     *     show you one worker's traffic and nothing else.
     *   - DevAdmin::$pendingReload, set by POST /__dev/api/reload and read by
     *     the accept loop. One worker would reload; the rest would not.
     *   - $wsClients. A WebSocket lives in whichever worker accepted it, so a
     *     broadcast reaches that worker's clients only, unless
     *     TINA4_WS_BACKPLANE is configured to carry it between them.
     *
     * None of that matters in production, where TINA4_DEBUG is false and the
     * dashboard is off. All of it matters in development, so the pool REFUSES
     * to start in debug mode rather than quietly breaking the dashboard and
     * hot reload - a developer would blame the framework, correctly.
     */
    private function resolveWorkerCount(): int
    {
        $workers = self::resolveLimit('TINA4_SERVE_WORKERS', 1);
        if ($workers <= 1) {
            return 1;
        }

        if (!self::canForkWorkers()) {
            Log::warning(
                'TINA4_SERVE_WORKERS is set but pcntl/posix are unavailable, so a worker '
                . 'pool cannot be started - serving from one process instead'
            );
            return 1;
        }

        if ($this->isDebug) {
            Log::warning(
                'TINA4_SERVE_WORKERS is ignored while TINA4_DEBUG is true: the dev '
                . 'dashboard, hot reload and the WebSocket registry are per-process, and '
                . 'a pool would silently break all three. Serving from one process.'
            );
            return 1;
        }

        return $workers;
    }

    /**
     * How many worker processes start() would pre-fork, read without starting
     * anything or logging: TINA4_SERVE_WORKERS, or 1 where a pool cannot run
     * (no pcntl/posix, or TINA4_DEBUG). The rate limiter checks its topology
     * against it at boot (ADR-0049).
     *
     * @return int The pool size, 1 for the single-process server
     */
    public static function plannedWorkerCount(): int
    {
        $raw = trim((string)(DotEnv::getEnv('TINA4_SERVE_WORKERS') ?? ''));
        $workers = is_numeric($raw) ? (int)$raw : 1;
        if ($workers <= 1 || !self::canForkWorkers() || DotEnv::isTruthy(DotEnv::getEnv('TINA4_DEBUG', 'false'))) {
            return 1;
        }
        return $workers;
    }

    /** Everything the pool needs from the OS. */
    private static function canForkWorkers(): bool
    {
        return function_exists('pcntl_fork')
            && function_exists('pcntl_waitpid')
            && function_exists('pcntl_signal')
            && function_exists('posix_kill')
            && function_exists('posix_getpid');
    }

    /**
     * Pre-fork $count workers and supervise them until shutdown.
     *
     * The classic Unix pre-fork model, and the same one php-fpm, nginx, Puma
     * and Gunicorn use: the parent binds the listening socket ONCE, forks
     * workers that inherit it, and every worker runs accept() on that same
     * socket. The kernel decides which worker gets each connection, so there is
     * no dispatcher to become a bottleneck and no socket passing.
     *
     * This replaces fork-per-request for pooled deployments, and that is the
     * whole point: fork-per-request paid a fork() for every single request,
     * which measured 893 req/s against php-fpm's 1526 on the same box. A worker
     * is forked once and serves thousands.
     *
     * The parent serves NOTHING. It waits, restarts a worker that dies, and
     * forwards shutdown. Keeping it out of the request path means a wedged
     * request can never take the supervisor with it.
     */
    private function runWorkerPool(int $count): void
    {
        $this->isPoolParent = true;

        // The parent must not run the per-request fork path, and neither must
        // the workers: the pool IS the concurrency now.
        $this->forkPerRequest = false;

        // TAKE BACK SIGCHLD. start() installs a handler that blind-drains every
        // exited child with waitpid(-1, WNOHANG) - correct for fork-per-request,
        // where the children are throwaway request handlers nobody waits for,
        // and fatal here: it consumed each worker's death before the supervisor
        // loop below could see it, so nothing was ever respawned.
        //
        // Measured before this line existed: kill one worker of four and the
        // pool stays at three forever; run 60 requests with
        // TINA4_SERVE_MAX_REQUESTS=5 and the pool drains to ZERO while still
        // looking alive.
        //
        // SIG_DFL leaves an exited worker as a zombie until the supervisor's own
        // pcntl_waitpid() collects it, which is exactly the handoff we want.
        // There are no request children to reap here - forkPerRequest is off.
        if (function_exists('pcntl_signal') && defined('SIGCHLD')) {
            pcntl_signal(SIGCHLD, SIG_DFL);
        }

        for ($i = 0; $i < $count; $i++) {
            $this->spawnWorker();
        }

        Log::info(sprintf('Worker pool: %d workers on %s:%d', $count, $this->host, $this->port));

        while ($this->running) {
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }

            // Reap and replace. A worker that dies - crashed, OOM-killed, or
            // recycled at TINA4_SERVE_MAX_REQUESTS - is replaced immediately,
            // so the pool stays at strength without operator involvement.
            //
            // waitpid(-1) also reaps children that are NOT workers: orphans
            // re-parented to this process when it is PID 1 in a container (or
            // a subreaper), and anything the application forked here before
            // the pool started. Those are reaped and nothing more - replacing
            // them would grow the pool by one worker per reaped orphan, forever.
            while (($pid = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
                if (!isset($this->workerPids[$pid])) {
                    continue;
                }
                unset($this->workerPids[$pid]);
                if ($this->running) {
                    $this->spawnWorker();
                }
            }

            usleep(100000);   // 100ms: the parent has nothing to be fast about
        }

        $this->stopWorkers();
    }

    /**
     * Fork one worker, which runs the ordinary accept loop and never returns.
     */
    private function spawnWorker(): void
    {
        $pid = @pcntl_fork();

        if ($pid > 0) {
            $this->workerPids[$pid] = true;
            return;
        }

        if ($pid < 0) {
            Log::error('Could not fork a pool worker; the pool is running under strength');
            return;
        }

        // ── child ──────────────────────────────────────────────────────────
        $this->isPoolParent = false;
        $this->isPoolWorker = true;
        $this->workerPids = [];
        $this->requestsServed = 0;

        // The parent decides when the pool stops, forwards SIGTERM, and kills
        // a worker still running when the whole budget is spent. A worker
        // inheriting the parent's handler would try to supervise a pool it
        // does not own; one left on the default SIGINT died mid-request on a
        // signal to the whole process group (a terminal's Ctrl+C), with no
        // drain. Either signal now runs this worker's own graceful shutdown
        // (ADR-0047): stop accepting - the workers share the listening socket,
        // so the parent closing its copy is not enough - finish the request it
        // holds inside the drain deadline, run its cleanup, exit 0.
        if (defined('SIGTERM')) {
            pcntl_signal(SIGTERM, function (): void {
                $this->stop('SIGTERM');
            });
            pcntl_signal(SIGINT, function (): void {
                $this->stop('SIGINT');
            });
            if (defined('SIGCHLD')) {
                pcntl_signal(SIGCHLD, SIG_DFL);
            }
        }

        $this->acceptLoop();
        // Out of the loop without a signal: recycled at TINA4_SERVE_MAX_REQUESTS.
        if (!$this->coordinator->shuttingDown()) {
            $this->coordinator->begin('worker recycled');
        }
        $this->cleanup();
        exit(0);
    }

    /**
     * Stop every worker, wait for them, and kill only the stragglers (ADR-0047).
     *
     * SIGTERM to each worker runs that worker's own graceful shutdown: it
     * drains inside its drain deadline and cleans up inside its reserve. The
     * supervisor waits for them all until the WHOLE budget is spent - a worker
     * needs its reserve too - never respawns one, and SIGKILLs only a worker
     * still running then, because a stuck worker must not hold the port open
     * for the next deploy.
     */
    private function stopWorkers(): void
    {
        foreach (array_keys($this->workerPids) as $pid) {
            @posix_kill($pid, SIGTERM);
        }

        $deadline = $this->coordinator->deadline();
        while ($this->workerPids !== [] && ShutdownCoordinator::now() < $deadline) {
            while (($pid = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
                unset($this->workerPids[$pid]);
            }
            usleep(50000);
        }

        if ($this->workerPids !== []) {
            $this->coordinator->drainTimedOut($this->drainCutMessage(sprintf(
                'workers=%d - killing the stragglers',
                count($this->workerPids)
            )));
        }
        $this->killPoolWorkers();
    }

    /**
     * SIGKILL every pool worker still running, then reap it.
     *
     * Called by stopWorkers() at the deadline and again by cleanup(), so a
     * worker can never outlive the supervisor as an orphan with no bound.
     */
    private function killPoolWorkers(): void
    {
        foreach (array_keys($this->workerPids) as $pid) {
            if (pcntl_waitpid($pid, $status, WNOHANG) !== 0) {
                unset($this->workerPids[$pid]);   // already gone (or not ours)
                continue;
            }
            @posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
            unset($this->workerPids[$pid]);
        }
    }

    /**
     * Resolve a numeric limit from the environment, falling back to a default.
     *
     * A non-numeric or negative value is refused with a named warning rather
     * than silently becoming 0, because 0 means "no limit" for two of these
     * three and a typo must never be the thing that disables a DoS guard.
     *
     * @param bool $zeroAllowed True when 0 is a legitimate "disabled" value.
     */
    private static function resolveLimit(string $name, int $default, bool $zeroAllowed = false): int
    {
        $raw = DotEnv::getEnv($name);
        if ($raw === null || trim($raw) === '') {
            return $default;
        }
        if (!is_numeric($raw)) {
            Log::warning(sprintf('%s=%s is not a number - using %d', $name, $raw, $default));
            return $default;
        }
        $value = (int)$raw;
        if ($value < 0 || ($value === 0 && !$zeroAllowed)) {
            Log::warning(sprintf('%s=%s is not a usable limit - using %d', $name, $raw, $default));
            return $default;
        }
        return $value;
    }

    /**
     * Close HTTP connections that have gone silent past TINA4_REQUEST_TIMEOUT.
     *
     * WebSocket clients are skipped: they are long-lived by design and have
     * their own reaper on TINA4_WS_IDLE_TIMEOUT. Everything else is a request
     * in flight, and a request in flight that has stopped speaking is either a
     * dead peer or a slowloris. Neither deserves a slot.
     *
     * A partial request gets a 408 first, so a merely slow client learns why;
     * a connection with nothing buffered is closed silently, because there is
     * no request to answer.
     */
    private function reapIdleHttpClients(): void
    {
        // A rejected connection that neither closed nor went past its drain
        // window while sending is closed here once the window is over.
        $now = microtime(true);
        foreach ($this->draining as $resourceId => $deadline) {
            if ($now < $deadline) {
                continue;
            }
            $socket = $this->clients[$resourceId] ?? null;
            if (is_resource($socket)) {
                $this->removeClient($socket);
            } else {
                unset($this->draining[$resourceId]);
            }
        }

        if ($this->requestTimeout <= 0) {
            return;
        }
        $now = microtime(true);
        foreach ($this->httpActivity as $resourceId => $last) {
            if (isset($this->wsSocketMap[$resourceId])) {
                continue;   // WebSockets have their own idle policy
            }
            if (($now - $last) < $this->requestTimeout) {
                continue;
            }
            $socket = $this->clients[$resourceId] ?? null;
            if (!is_resource($socket)) {
                unset($this->httpActivity[$resourceId]);
                continue;
            }
            // sendHttpError() closes the socket itself. Closing it a second
            // time here threw a TypeError (fclose on a closed resource) out of
            // the accept loop and took the whole server down: one stalled
            // request stopped `tina4 serve` for everyone.
            if (($this->buffers[$resourceId] ?? '') !== '') {
                $this->sendHttpError($socket, 408, 'Request timed out before it was complete');
            } else {
                $this->removeClient($socket);
            }
        }
    }

    /**
     * Answer a request with a transport rejection and stop reading it.
     *
     * The client may still be sending (a 413 is answered on the first packet
     * of an upload). Closing with unread bytes in the kernel buffer sends a
     * reset, and the client would never see the answer, so the write side is
     * half-closed and the connection is drained - its bytes discarded - for at
     * most DRAIN_SECONDS before it is closed (ADR-0068 section 4). The drain
     * rides the accept loop, so it never blocks another connection.
     */
    private function rejectRequest($client, int $status, string $message): void
    {
        $this->writeFully($client, $this->transportRejection($status, $message));
        $resourceId = (int)$client;
        if ($this->inRequestChild) {
            $this->removeClient($client);
            return;
        }
        @stream_socket_shutdown($client, STREAM_SHUT_WR);
        $this->buffers[$resourceId] = '';
        unset($this->httpActivity[$resourceId]);
        $this->draining[$resourceId] = microtime(true) + self::DRAIN_SECONDS;
    }

    /**
     * Read and discard from a rejected connection; close it at EOF or once its
     * drain window has passed.
     */
    private function drainRejected($socket): void
    {
        $resourceId = (int)$socket;
        $data = @fread($socket, 65536);
        if ($data === '' || $data === false || microtime(true) >= ($this->draining[$resourceId] ?? 0)) {
            $this->removeClient($socket);
        }
    }

    /**
     * The one shape of every transport rejection (ADR-0068 section 4): the
     * exact JSON body, Content-Type, Content-Length, Connection: close and the
     * canonical security headers. No Strict-Transport-Security: a rejection is
     * written before the request's scheme is known.
     */
    private function transportRejection(int $code, string $message): string
    {
        [$headers, $body] = self::transportRejectionParts($message);
        $head = "HTTP/1.1 {$code} {$this->getStatusText($code)}\r\n";
        foreach ($headers as $name => $value) {
            $head .= "{$name}: {$value}\r\n";
            if ($name === 'Content-Length') {
                $head .= "Connection: close\r\n";
            }
        }
        return $head . "\r\n" . $body;
    }

    /**
     * The headers and body of a transport rejection (ADR-0068 section 4),
     * without the status line and Connection: close, which only this server
     * writes. App uses it too for a refusal under a host SAPI (php -S,
     * PHP-FPM, Apache), so both answer with the same headers and body.
     *
     * @param string $message The error text, sent as {"error": $message}
     * @return array{0: array<string, string>, 1: string} [headers in order, body]
     */
    public static function transportRejectionParts(string $message): array
    {
        $body = (string)json_encode(['error' => $message], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headers = [
            'Content-Type' => 'application/json',
            'Content-Length' => (string)strlen($body),
        ];
        $canonical = Middleware\SecurityHeadersMiddleware::canonicalHeaders();
        // ADR-0088: name a fresh per-response nonce in style-src/script-src here
        // too, so a transport rejection carries the same CSP shape as every other
        // response (the body has no inline content, but the header stays uniform).
        $canonical['Content-Security-Policy'] = Csp::resolveCspHeader(Csp::generateNonce());
        foreach ($canonical as $name => $value) {
            // A broken environment override must not break the rejection itself.
            if (!Response::hasLineBreakOrNul($value)) {
                $headers[$name] = $value;
            }
        }
        return [$headers, $body];
    }

    /**
     * Close every socket a forked child inherited but does not own.
     *
     * A child gets a COPY of every open descriptor, and a socket stays open
     * until the LAST copy closes. Two things break if it keeps them:
     *
     * 1. The LISTENING sockets: the main port, its loopback sibling ([::1] for
     *    a 127.0.0.1 server), the AI port, and every raw TCP service. The
     *    parent closing its copy on SIGTERM does not free a port while any
     *    child still holds one - the kernel keeps the listen queue, so a
     *    connection arriving after shutdown is ACCEPTED and then RESET instead
     *    of getting a clean CONNECTION REFUSED, and the port stays bound until
     *    the last child exits. Both symptoms were measured on the first version
     *    of the fork: GracefulShutdownTest saw "accepted-then-reset" and
     *    reported port 39785 still held after the run. The loopback sibling
     *    and the raw TCP listeners were added after that fix and were missed
     *    here until GracefulShutdownTest probed them too.
     *
     * 2. Every OTHER in-flight client, raw TCP clients included. The parent
     *    answers and closes those, but the peer sees no FIN while this child
     *    holds a copy, so an unrelated request hangs for as long as this one
     *    runs - which is precisely the blocking the fork exists to remove.
     *
     * @param resource $keep The accepted socket this child is answering on.
     */
    private function dropInheritedSockets($keep): void
    {
        foreach ($this->clients as $id => $client) {
            if ($client === $keep) {
                continue;   // the one we are answering on stays registered
            }
            if (is_resource($client)) {
                @fclose($client);
            }
            unset($this->clients[$id], $this->buffers[$id]);
        }

        $this->closeListeners();
        Tcp::releaseInheritedAll();
    }

    /**
     * End a forked request child, immediately and without cleanup.
     *
     * SIGKILL to self rather than exit(), and that is deliberate. exit() runs
     * destructors and shutdown functions, and this process shares the parent's
     * file descriptors: a database destructor here would send a real QUIT on
     * the connection the PARENT is still using, killing a session it believes
     * it owns. The response bytes are already in the kernel's send buffer by
     * this point (writeFully returned), and killing a process does not discard
     * what the kernel has accepted, so the client still gets its answer.
     */
    private function endRequestChild(): void
    {
        if (!$this->inRequestChild) {
            return;
        }
        posix_kill(posix_getpid(), SIGKILL);
    }

    /**
     * Turn a freshly forked process into a request child.
     *
     * Children must not run the parent's signal handlers: a SIGINT to the
     * process group would otherwise have every in-flight child try to run
     * stop() on the parent's socket list. Nor may they die of the signal,
     * because the PARENT owns the shutdown: a terminal's Ctrl+C or a
     * supervisor signalling the whole group reaches the children too, and the
     * default disposition dropped the request on the spot with no drain. The
     * signal is caught and nothing more; the parent waits for this child and
     * kills it at the TINA4_SHUTDOWN_TIMEOUT deadline. Caught rather than
     * SIG_IGN on purpose: an ignored signal stays ignored across exec(), so a
     * program the handler starts would inherit it, while a caught one is
     * reset to the default there.
     *
     * @param resource $client The connection this child now owns.
     */
    private function becomeRequestChild($client): void
    {
        $this->inRequestChild = true;
        $this->requestChildren = [];
        if (function_exists('pcntl_signal') && defined('SIGTERM')) {
            $parentOwnsShutdown = static function (): void {
            };
            pcntl_signal(SIGTERM, $parentOwnsShutdown);
            pcntl_signal(SIGINT, $parentOwnsShutdown);
            if (defined('SIGCHLD')) {
                pcntl_signal(SIGCHLD, SIG_DFL);
            }
        }
        $this->dropInheritedSockets($client);
    }

    /**
     * Wait for the forked request children to finish, up to the drain deadline.
     *
     * The fork-per-request half of the drain (ADR-0047): the accept loop has
     * stopped, but the in-flight requests run in children, so the server stays
     * up until they have written their responses. Whatever is still running at
     * the drain deadline is logged as shutdown_timeout and killed, so the
     * cleanup reserve is still there for the hooks.
     *
     * While it waits, connections accepted BEFORE the signal are still served:
     * the listener is closed, so nothing new arrives, but a load balancer's
     * pooled health-check connection gets readiness's 503 instead of an answer
     * that never comes (ADR-0046 readiness.draining). Everything that ends when
     * the in-flight work does; cleanup() then closes what is left open.
     */
    private function drainRequestChildren(): void
    {
        if ($this->requestChildren === []) {
            return;
        }
        $deadline = $this->coordinator->drainDeadline();
        while ($this->collectRequestChildren() && ShutdownCoordinator::now() < $deadline) {
            $this->serveOpenConnections(20000);
        }
        if ($this->collectRequestChildren()) {
            $this->coordinator->drainTimedOut($this->drainCutMessage(sprintf(
                'request_processes=%d - killing them',
                count($this->requestChildren)
            )));
            $this->killRequestChildren();
        }
    }

    /**
     * Wait up to $microseconds for the already-accepted HTTP connections and
     * serve what they send. WebSockets are left to cleanup()'s going-away frame.
     *
     * @param int $microseconds How long to wait for input
     * @return void
     */
    private function serveOpenConnections(int $microseconds): void
    {
        $read = array_values(array_filter(
            $this->clients,
            fn ($socket): bool => is_resource($socket) && !$this->isWebSocketClient($socket)
        ));
        if ($read === []) {
            usleep($microseconds);
            return;
        }
        $write = null;
        $except = null;
        if (@stream_select($read, $write, $except, 0, $microseconds) < 1) {
            return;
        }
        foreach ($read as $socket) {
            if (is_resource($socket)) {
                $this->readHttpClient($socket);
            }
        }
    }

    /**
     * Forget every request child that has exited; true while any still runs.
     *
     * waitpid() on the exact pid, never a blind kill: it answers 0 only for a
     * child of THIS process that is still running, so a pid the SIGCHLD
     * handler already collected (and the kernel may since have reused) is
     * dropped rather than signalled.
     */
    private function collectRequestChildren(): bool
    {
        foreach (array_keys($this->requestChildren) as $pid) {
            if (pcntl_waitpid($pid, $status, WNOHANG) !== 0) {
                unset($this->requestChildren[$pid]);
            }
        }

        return $this->requestChildren !== [];
    }

    /**
     * Kill the request children still running when the drain is over.
     *
     * Their clients lose the response, which is what the deadline means: an
     * orchestrator would SIGKILL them a moment later anyway, with no log line.
     */
    private function killRequestChildren(): void
    {
        if (!$this->collectRequestChildren()) {
            return;
        }
        foreach (array_keys($this->requestChildren) as $pid) {
            @posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
        }
        $this->requestChildren = [];
    }

    /**
     * Render the header lines of a response, Set-Cookie lines included, or
     * return null when any of them is unsafe to write (ADR-0068 section 2): a
     * name that is not an HTTP token, or a value carrying CR, LF or NUL. The
     * offending header is logged by name; none of the response is written.
     *
     * Cookies: setcookie() writes into the SAPI header list, which is never
     * sent on a raw socket, so the socket server serialises $response->cookie()
     * itself - via the one shared value-builder, Response::cookieHeaderLines(),
     * so a cookie set twice renders identically here and through TestClient
     * (feature 131, TC-DEC-02).
     *
     * @param array<string, mixed> $headers
     * @return string|null "Name: value\r\n" lines, or null when one is unsafe.
     */
    private function renderHeaderBlock(array $headers, Response $response): ?string
    {
        $lines = [];
        // A list value (Set-Cookie given several times) is one line per entry.
        foreach ($headers as $name => $value) {
            foreach (is_array($value) ? $value : [$value] as $one) {
                $lines[] = [(string)$name, is_scalar($one) ? (string)$one : "\0"];
            }
        }
        foreach ($response->cookieHeaderLines() as $cookie) {
            $lines[] = ['Set-Cookie', $cookie];
        }

        $block = '';
        foreach ($lines as [$name, $value]) {
            if (!Response::isHeaderToken($name) || Response::hasLineBreakOrNul($value)) {
                Log::error('Refusing to write an unsafe response header ' . Response::quoteHeaderName($name)
                    . ': the name is not an HTTP token or the value contains CR, LF or NUL');
                return null;
            }
            $block .= "{$name}: {$value}\r\n";
        }
        return $block;
    }

    /** Answer 500 instead of writing a response whose headers are unsafe. */
    private function refuseUnsafeResponse($client): void
    {
        $this->writeFully($client, $this->transportRejection(500, 'Invalid response header'));
        $this->removeClient($client);
    }

    /**
     * Write a streamed (SSE) response to a client socket, chunk by chunk.
     *
     * The socket server owns the wire, so it emits the status line and headers
     * itself and then flushes every chunk the moment the generator yields it.
     * A streamed body has no known length up front: no Content-Length and no
     * chunked framing is sent, so the body is delimited by EOF — hence
     * `Connection: close` and closing the socket once the source is exhausted.
     * A client that has gone away shows up as a short write and ends the
     * stream, the socket-level equivalent of connection_aborted().
     *
     * @param resource $client Client socket (non-blocking)
     */
    private function streamToClient($client, Response $response): void
    {
        $statusCode = $response->getStatusCode();
        $headers = $response->getHeaders();

        // Length is unknown while streaming, and the body ends at EOF.
        unset($headers['Content-Length']);
        $headers['Connection'] = 'close';

        $headerBlock = $this->renderHeaderBlock($headers, $response);
        if ($headerBlock === null) {
            $this->refuseUnsafeResponse($client);
            return;
        }
        $head = "HTTP/1.1 {$statusCode} {$this->getStatusText($statusCode)}\r\n" . $headerBlock . "\r\n";

        if ($this->writeFully($client, $head) === strlen($head)) {
            foreach ($response->streamChunks() as $chunk) {
                if ($chunk === '') {
                    continue;
                }
                if ($this->writeFully($client, $chunk) < strlen($chunk)) {
                    break; // client disconnected mid-stream
                }
            }
        }

        $this->removeClient($client);
    }

    /**
     * Write a payload in full to a non-blocking client socket.
     *
     * fwrite() on a non-blocking stream socket returns a SHORT count — or
     * exactly 0 (EAGAIN, "try again") — when the OS send buffer fills
     * (~200KB-1MB depending on platform). A `0` return is NOT a closed
     * socket: it means the buffer is momentarily full and the kernel has
     * not yet drained it onto the wire.
     *
     * Pre-v3.13.12 the loop treated `$n === 0` as fatal and `break`ed,
     * silently truncating any response larger than the send buffer. A
     * ~4MB attachment download returned 200 with the correct
     * Content-Length but only ~1-2MB of body, so nginx logged
     * "upstream prematurely closed connection while reading upstream"
     * and the browser showed a failed download. The cutoff varied run
     * to run because it depended on how much fit before the first 0.
     *
     * The fix: on `0`, block on writability (with a no-progress timeout)
     * and retry; only give up on a real error (`false`) or a client that
     * has genuinely stopped reading. substr() is bounded to 512KB chunks
     * so we don't recopy the entire remaining tail every iteration
     * (O(n) total instead of O(n^2)).
     *
     * @param resource $client Client socket (non-blocking)
     * @param string   $data   Full payload (headers + body)
     * @return int Bytes actually written
     */
    private function writeFully($client, string $data): int
    {
        $this->responseStarted[(int)$client] = true;
        $total = strlen($data);
        $written = 0;
        $chunkSize = 524288; // 512KB

        while ($written < $total) {
            $n = @fwrite($client, substr($data, $written, $chunkSize));

            if ($n === false) {
                // Real write error (socket closed / reset) — stop.
                break;
            }

            if ($n === 0) {
                // Send buffer full (EAGAIN). Wait for the kernel to drain
                // it before retrying. stream_select needs by-ref vars.
                // A 5s window with no writability means the peer is gone.
                $sr = [];
                $sw = [$client];
                $se = [];
                if (@stream_select($sr, $sw, $se, self::WRITE_STALL_TIMEOUT) === 0) {
                    break; // timed out waiting for writability — client gone
                }
                continue;
            }

            $written += $n;
        }

        return $written;
    }

    /**
     * Perform WebSocket upgrade handshake.
     *
     * @param resource $client  Client socket
     * @param array    $headers Parsed HTTP headers
     */
    private function handleWebSocketUpgrade($client, array $headers): void
    {
        $wsKey = $headers['sec-websocket-key'] ?? null;
        if (!$wsKey) {
            $this->sendHttpError($client, 400, 'Bad Request: Missing Sec-WebSocket-Key');
            return;
        }

        // ADR-0082: the dev reload socket answers only a loopback / TINA4_HOST
        // Host, the same rule the /__dev HTTP gate applies (DNS rebinding).
        // Classified on the path the WebSocket router matches (escapes decoded),
        // so "/__d%65v_reload" cannot skip the gate and still open the socket.
        $devPath = str_starts_with(DevAdmin::gatePath((string) ($headers['_path'] ?? '/')), '/__dev');
        if ($devPath && !DevAdmin::devHostAllowed($headers)) {
            $this->sendHttpError($client, 403, 'Forbidden: Host not allowed');
            return;
        }

        // ...and only from a raw socket peer the /__dev HTTP gate would let in,
        // so a remote caller that claims "Host: localhost" cannot open it.
        if ($devPath && !DevAdmin::devPeerAllowed($this->peerNames[(int) $client] ?? '')) {
            $this->sendHttpError($client, 403, 'Forbidden: peer not allowed');
            return;
        }

        // Origin allow-list (opt-in via TINA4_WS_ALLOWED_ORIGINS). Unset = allow
        // all so existing deployments are unaffected. Shared with the standalone
        // server via WebSocket::originAllowed().
        if (!WebSocket::originAllowed($headers)) {
            $this->sendHttpError($client, 403, 'Forbidden: Origin not allowed');
            return;
        }

        // The request path may carry a query string (?token=...). Split it so
        // the route is matched on the bare path and the query is available for
        // token extraction. Mirrors Python reading the query from _path.
        [$path, $queryString] = WebSocket::splitPathQuery($headers['_path'] ?? '/');

        // Match the WS route, extracting {param} values (e.g. /ws/rtc/{room},
        // /ws/chat/{channel}). Pattern matching + params mirror the HTTP router
        // and Python's Router.match_ws — the built-in server previously matched
        // WS routes by exact string equality only, so parameterised paths 404'd
        // and $connection->params was always empty.
        [$matchedRoute, $wsParams] = Router::matchWebSocket($path);

        if ($matchedRoute === null) {
            $this->sendHttpError($client, 404, 'No WebSocket handler registered for this path');
            return;
        }
        $matchedHandler = $matchedRoute['handler'];

        // Per-route authentication. A WS route is PUBLIC by default; a secured
        // route (the matched route carries auth_required, set by an @secured
        // handler docblock OR Router::websocket(..., secure: true)) needs a
        // valid JWT via the Authorization header, the `bearer` subprotocol, or
        // ?token=. Checked AFTER the origin allow-list and BEFORE accepting the
        // handshake — a missing/invalid token rejects the upgrade with 401.
        // Public routes always pass (non-breaking). Mirrors Python ws_authorized.
        [$authPayload, $ok] = WebSocket::wsAuthorized($matchedRoute, $headers, $queryString);
        if (!$ok) {
            $this->sendHttpError($client, 401, 'Unauthorized: WebSocket route requires a valid token');
            return;
        }

        // Connection cap (TINA4_WS_MAX_CONNECTIONS, default 10000): past it the
        // upgrade is answered 503 before the handshake; a closed connection
        // frees its slot. Counted in this process, which owns the sockets: a
        // per-request fork happens only after an upgrade is handled here, and
        // in a TINA4_SERVE_WORKERS pool each worker holds its own connections,
        // so the ceiling is per worker. Mirrors Python.
        if (WebSocket::atConnectionCap(count($this->wsClients))) {
            $this->sendHttpError($client, 503, 'Service Unavailable: WebSocket connection limit reached');
            return;
        }

        // Echo the `bearer` subprotocol back when the client offered it (browser
        // token transport: new WebSocket(url, ['bearer', token])).
        $acceptProto = WebSocket::acceptedSubprotocol($headers);

        // Send handshake response
        $response = WebSocket::buildHandshakeResponse($wsKey, $acceptProto);
        @fwrite($client, $response);

        // Register as WebSocket client
        $connectionId = bin2hex(random_bytes(8));
        $resourceId = (int)$client;

        $this->wsClients[$connectionId] = [
            'socket' => $client,
            'path' => $path,
            'buffer' => '',
            'id' => $connectionId,
            'handler' => $matchedHandler,
            'lastActivity' => microtime(true),
            'fragments' => '',
            'fragmentOpcode' => 0,
        ];
        $this->wsSocketMap[$resourceId] = $connectionId;

        // Create WebSocketConnection object and persist it for callback reuse.
        // The verified JWT payload (or null on a public route) is exposed as
        // $connection->auth — mirrors Python's connection.auth. Its ip is the
        // raw TCP peer captured at accept(), the same source HTTP requests use.
        $peerIp = $this->peerNames[(int)$client] ?? '';
        $connection = new WebSocketConnection($connectionId, $path, $client, $this, $peerIp, $headers, $wsParams, $authPayload);
        $this->wsClients[$connectionId]['connection'] = $connection;

        // The upgrade returned before handleHttp() fills the superglobals, so
        // without this the handler would read the PREVIOUS HTTP request's
        // $_COOKIE / $_SERVER - another client's.
        $this->bindWebSocketGlobals($connection);

        // Fire the handler with 'open' message
        try {
            $matchedHandler($connection, null, 'open');
        } catch (\Throwable $e) {
            Log::error('WebSocket open handler error: ' . $e->getMessage());
        }
    }

    /**
     * Handle an incoming WebSocket frame from a client.
     *
     * @param resource $socket Client socket
     */
    private function handleWebSocketFrame($socket): void
    {
        $resourceId = (int)$socket;
        $connectionId = $this->wsSocketMap[$resourceId] ?? null;

        if ($connectionId === null || !isset($this->wsClients[$connectionId])) {
            $this->removeClient($socket);
            return;
        }

        $wsClient = &$this->wsClients[$connectionId];

        $data = @fread($socket, 65536);
        if ($data === false || $data === '') {
            $this->removeWebSocketClient($connectionId);
            return;
        }

        $wsClient['buffer'] .= $data;
        $wsClient['lastActivity'] = microtime(true); // mark activity for the idle reaper

        while (true) {
            try {
                $frame = WebSocket::decodeFrame($wsClient['buffer'], WebSocket::maxFrameSize());
            } catch (\LengthException $e) {
                Log::warning('WebSocket connection closed: ' . $e->getMessage());
                $this->removeWebSocketClient($connectionId);
                return;
            }
            if ($frame === null) {
                break;
            }

            $wsClient['buffer'] = substr($wsClient['buffer'], $frame['length']);

            switch ($frame['opcode']) {
                case WebSocket::OP_CONTINUATION:
                    // RFC 6455 §5.4 fragmentation: append to the fragments
                    // started by a non-FIN TEXT/BINARY frame; only dispatch
                    // once the FIN bit arrives (continuation frames carry no
                    // type, so the original opcode governs decoding).
                    $wsClient['fragments'] .= $frame['payload'];
                    if ($frame['fin']) {
                        $full = $wsClient['fragments'];
                        $wsClient['fragments'] = '';
                        $wsClient['fragmentOpcode'] = 0;
                        $this->dispatchWebSocketMessage($connectionId, $socket, $full);
                        // The handler may have closed the connection — the
                        // &$wsClient reference would then dangle, so stop.
                        if (!isset($this->wsClients[$connectionId])) {
                            return;
                        }
                    }
                    break;

                case WebSocket::OP_TEXT:
                case WebSocket::OP_BINARY:
                    if ($frame['fin']) {
                        // Unfragmented message — dispatch immediately.
                        $this->dispatchWebSocketMessage($connectionId, $socket, $frame['payload']);
                        if (!isset($this->wsClients[$connectionId])) {
                            return;
                        }
                    } else {
                        // Start of a fragmented message — buffer until FIN.
                        $wsClient['fragmentOpcode'] = $frame['opcode'];
                        $wsClient['fragments'] = $frame['payload'];
                    }
                    break;

                case WebSocket::OP_PING:
                    $pong = WebSocket::buildFrame($frame['payload'], WebSocket::OP_PONG);
                    @fwrite($socket, $pong);
                    break;

                case WebSocket::OP_PONG:
                    // Ignore unsolicited pongs
                    break;

                case WebSocket::OP_CLOSE:
                    // Echo close frame back
                    $closeFrame = WebSocket::buildFrame(
                        $frame['payload'],
                        WebSocket::OP_CLOSE
                    );
                    @fwrite($socket, $closeFrame);
                    $this->removeWebSocketClient($connectionId);
                    return;
            }
        }
    }

    /**
     * Point the superglobals at one WebSocket connection's upgrade request.
     *
     * $_COOKIE, $_GET and $_SERVER (headers, REQUEST_URI, REMOTE_ADDR) then
     * describe the client this handler is serving, exactly as they would for
     * an HTTP request. Called from the event loop before an `open` or
     * `message` handler runs, never from inside an HTTP request.
     *
     * @param WebSocketConnection $connection The connection about to be handled
     * @return void
     */
    private function bindWebSocketGlobals(WebSocketConnection $connection): void
    {
        $rawPath = (string)($connection->headers['_path'] ?? $connection->path);
        [, $queryString] = WebSocket::splitPathQuery($rawPath);
        $queryParams = $queryString !== '' ? Request::parseQueryString($queryString) : [];
        self::populateSuperglobals(
            (string)($connection->headers['_method'] ?? 'GET'),
            $rawPath,
            $queryString,
            $queryParams,
            null,
            $connection->headers,
            $this->host,
            $this->port,
            $connection->ip
        );
    }

    /**
     * Dispatch a fully-assembled WebSocket message (single-frame OR reassembled
     * from continuation fragments) to its route handler.
     */
    private function dispatchWebSocketMessage(string $connectionId, $socket, string $payload): void
    {
        $wsClient = $this->wsClients[$connectionId] ?? null;
        if ($wsClient === null) {
            return;
        }
        // Reuse the persisted connection so route-style callbacks survive.
        $connection = $wsClient['connection']
            ?? new WebSocketConnection($connectionId, $wsClient['path'], $socket, $this);
        // HTTP requests from other clients have refilled the superglobals since
        // this connection opened; point them back at its own upgrade request.
        $this->bindWebSocketGlobals($connection);
        try {
            ($wsClient['handler'])($connection, $payload, 'message');
        } catch (\Throwable $e) {
            Log::error('WebSocket message handler error: ' . $e->getMessage());
        }
    }

    // ── Backplane (multi-instance scaling) ──────────────────────
    //
    // The RedisBackplane/NATSBackplane/factory already existed but were never
    // wired into a broadcast, so a broadcast only reached this process and
    // multi-instance scaling was dead. We now lazily wire the backplane on the
    // first broadcast: deliver to LOCAL connections, then publish an envelope
    // to the shared "tina4:ws" channel for sibling instances. Inbound sibling
    // messages are drained by the event-loop idle tick (poll()) and relayed to
    // LOCAL connections only (never re-published — that would loop the cluster).
    // See {@see WebSocketBackplaneManager} for the envelope shape + origin guard.

    /** Lazily wire the backplane (idempotent, best-effort) on first broadcast. */
    private function ensureWebSocketBackplane(): void
    {
        if ($this->wsBackplane === null) {
            $this->wsBackplane = new WebSocketBackplaneManager(
                fn(string $kind, ?string $room, ?string $path, ?string $exclude, string $message)
                    => $this->relayWebSocketLocal($kind, $room, $path, $exclude, $message)
            );
        }
        $this->wsBackplane->ensure();
    }

    /**
     * Relay sink for the backplane: deliver a remote-originated message to
     * LOCAL connections only, by kind. Never re-publishes.
     */
    private function relayWebSocketLocal(string $kind, ?string $room, ?string $path, ?string $exclude, string $message): void
    {
        if ($kind === 'room') {
            if ($room !== null) {
                $this->deliverToRoomLocal($room, $message, $exclude !== null ? [$exclude] : null);
            }
        } elseif ($kind === 'path') {
            $this->deliverWebSocketLocal($message, $path, $exclude);
        } else { // 'all' (and anything unknown)
            $this->deliverWebSocketLocal($message, null, $exclude);
        }
    }

    /**
     * Deliver to LOCAL clients (optionally path-filtered), resiliently: a
     * failed write detects + prunes the dead client and delivery continues to
     * the rest. One dead/slow client never aborts the broadcast. Never
     * publishes to the backplane.
     */
    private function deliverWebSocketLocal(string $message, ?string $path, ?string $excludeId): void
    {
        $frame = WebSocket::buildFrame($message);
        $dead = [];
        foreach ($this->wsClients as $id => $client) {
            if ($excludeId !== null && $id === $excludeId) {
                continue;
            }
            if ($path !== null && ($client['path'] ?? '/') !== $path) {
                continue;
            }
            if (!$this->safeWriteWebSocket($client['socket'], $frame)) {
                $dead[] = $id;
            }
        }
        foreach ($dead as $id) {
            $this->removeWebSocketClient($id);
        }
    }

    /**
     * Deliver to LOCAL members of a room, resiliently (prune dead clients).
     *
     * @param string[]|null $excludeIds
     */
    private function deliverToRoomLocal(string $roomName, string $message, ?array $excludeIds): void
    {
        $members = $this->wsRooms[$roomName] ?? [];
        $frame = WebSocket::buildFrame($message);
        $dead = [];
        foreach ($members as $clientId) {
            if ($excludeIds !== null && in_array($clientId, $excludeIds, true)) {
                continue;
            }
            if (!isset($this->wsClients[$clientId])) {
                continue;
            }
            if (!$this->safeWriteWebSocket($this->wsClients[$clientId]['socket'], $frame)) {
                $dead[] = $clientId;
            }
        }
        foreach ($dead as $id) {
            $this->removeWebSocketClient($id);
        }
    }

    /**
     * Write a frame to a client socket, returning false if the write fails (so
     * the caller prunes the dead client). A closed/invalid resource or a failed
     * fwrite both mean the peer is gone — one dead client never aborts a
     * broadcast to the rest.
     */
    private function safeWriteWebSocket($socket, string $frame): bool
    {
        if (!is_resource($socket)) {
            return false;
        }
        return @fwrite($socket, $frame) !== false;
    }

    /**
     * Reap WebSocket connections idle past TINA4_WS_IDLE_TIMEOUT seconds.
     * Opt-in/non-breaking: 0/unset disables the reaper. Throttled to one sweep
     * per second (this runs on every idle tick).
     *
     * @return int Number reaped.
     */
    public function reapIdleWebSocketClients(): int
    {
        $timeout = (float)(
            $_ENV['TINA4_WS_IDLE_TIMEOUT']
            ?? getenv('TINA4_WS_IDLE_TIMEOUT')
            ?: 0
        );
        if ($timeout <= 0) {
            return 0;
        }
        $now = microtime(true);
        if (($now - $this->wsLastReaperSweep) < 1.0) {
            return 0;
        }
        $this->wsLastReaperSweep = $now;

        $stale = [];
        foreach ($this->wsClients as $id => $client) {
            $last = $client['lastActivity'] ?? $now;
            if (($now - $last) > $timeout) {
                $stale[] = $id;
            }
        }
        foreach ($stale as $id) {
            $this->sendWebSocketGoingAway($id, 'idle timeout');
            $this->removeWebSocketClient($id);
        }
        if (!empty($stale)) {
            Log::info('WebSocket idle reaper closed ' . count($stale) . ' connection(s)');
        }
        return count($stale);
    }

    /**
     * Broadcast a WebSocket message to all clients on a given path.
     *
     * Delivers to LOCAL connections first (resilient — a dead client never
     * aborts delivery to the rest), then publishes to sibling instances over
     * the backplane when TINA4_WS_BACKPLANE is configured.
     *
     * @param string      $message   Message to send
     * @param string|null $path      Only broadcast to clients on this path (null = all)
     * @param string|null $excludeId Connection ID to exclude
     */
    public function broadcastWebSocket(string $message, ?string $path = null, ?string $excludeId = null): void
    {
        $this->ensureWebSocketBackplane();
        $this->deliverWebSocketLocal($message, $path, $excludeId);
        $this->wsBackplane?->publish($path !== null ? 'path' : 'all', $message, null, $path, $excludeId);
    }

    /**
     * Join a WebSocket room.
     */
    public function joinRoom(string $clientId, string $roomName): void
    {
        if (!isset($this->wsRooms[$roomName])) {
            $this->wsRooms[$roomName] = [];
        }
        if (!in_array($clientId, $this->wsRooms[$roomName], true)) {
            $this->wsRooms[$roomName][] = $clientId;
        }
    }

    /**
     * Leave a WebSocket room.
     */
    public function leaveRoom(string $clientId, string $roomName): void
    {
        if (isset($this->wsRooms[$roomName])) {
            $this->wsRooms[$roomName] = array_values(array_filter(
                $this->wsRooms[$roomName],
                fn($id) => $id !== $clientId
            ));
            if (empty($this->wsRooms[$roomName])) {
                unset($this->wsRooms[$roomName]);
            }
        }
    }

    /**
     * Broadcast a message to all members of a room.
     *
     * Delivers to LOCAL room members first (resilient — prunes dead clients),
     * then fans out over the backplane: a room can span instances, so each one
     * delivers to its own members.
     */
    public function broadcastToRoom(string $roomName, string $message, ?array $excludeIds = null): void
    {
        $this->ensureWebSocketBackplane();
        $this->deliverToRoomLocal($roomName, $message, $excludeIds);
        $exclude = (is_array($excludeIds) && count($excludeIds) === 1) ? $excludeIds[0] : null;
        $this->wsBackplane?->publish('room', $message, $roomName, null, $exclude);
    }

    /**
     * Get rooms a client belongs to.
     */
    public function getClientRooms(string $clientId): array
    {
        $result = [];
        foreach ($this->wsRooms as $roomName => $members) {
            if (in_array($clientId, $members, true)) {
                $result[] = $roomName;
            }
        }
        return $result;
    }

    /**
     * Return the live WebSocketConnection objects currently in a room.
     *
     * Each carries its verified ->auth payload, so a handler can build a
     * presence roster (mirrors Python's WebSocketManager.get_room_connections).
     * Local members only — cross-instance presence rides the backplane.
     *
     * @return WebSocketConnection[]
     */
    public function getRoomConnections(string $roomName): array
    {
        $connections = [];
        foreach ($this->wsRooms[$roomName] ?? [] as $clientId) {
            $conn = $this->wsClients[$clientId]['connection'] ?? null;
            if ($conn !== null) {
                $connections[] = $conn;
            }
        }
        return $connections;
    }

    /**
     * Send RFC 6455 close code 1001 ("going away") to a live WebSocket client.
     *
     * The peer then knows the server is leaving and can reconnect deliberately,
     * instead of seeing the socket vanish as an abrupt transport error. Best
     * effort by design — a peer that has already gone must never abort the sweep
     * that is closing it.
     *
     * @param string $connectionId Connection to notify.
     * @param string $reason       Close reason carried in the frame payload.
     */
    private function sendWebSocketGoingAway(string $connectionId, string $reason): void
    {
        $socket = $this->wsClients[$connectionId]['socket'] ?? null;
        if (!is_resource($socket)) {
            return;
        }

        @fwrite($socket, WebSocket::buildFrame(
            pack('n', WebSocket::CLOSE_GOING_AWAY) . $reason,
            WebSocket::OP_CLOSE
        ));
    }

    /**
     * Remove a WebSocket client by connection ID.
     * Called by WebSocketConnection::close() and internally.
     */
    public function removeWebSocketClient(string $connectionId): void
    {
        if (!isset($this->wsClients[$connectionId])) {
            return;
        }

        $wsClient = $this->wsClients[$connectionId];
        $socket = $wsClient['socket'];
        $resourceId = (int)$socket;

        // Fire close event — reuse persisted connection so route-style callbacks survive
        $connection = $wsClient['connection']
            ?? new WebSocketConnection($connectionId, $wsClient['path'], $socket, $this);
        try {
            ($wsClient['handler'])($connection, null, 'close');
        } catch (\Throwable $e) {
            // Ignore errors in close handler
        }

        // Remove from all rooms
        foreach ($this->wsRooms as $roomName => $members) {
            $this->wsRooms[$roomName] = array_values(array_filter(
                $members,
                fn($id) => $id !== $connectionId
            ));
            if (empty($this->wsRooms[$roomName])) {
                unset($this->wsRooms[$roomName]);
            }
        }

        // Clean up
        unset($this->wsClients[$connectionId]);
        unset($this->wsSocketMap[$resourceId]);
        unset($this->clients[$resourceId]);
        unset($this->buffers[$resourceId]);
        unset($this->aiPortConnections[$resourceId]);
        unset($this->peerNames[$resourceId]);
        unset($this->httpActivity[$resourceId]);
        // Guard the close: a pruned dead client's socket may already be closed,
        // and fclose() on a non-resource raises an uncatchable TypeError in
        // PHP 8 — which would crash the very broadcast that is pruning it.
        if (is_resource($socket)) {
            @fclose($socket);
        }
    }

    /**
     * Remove a regular HTTP client socket.
     */
    public function removeClient($socket): void
    {
        $resourceId = (int)$socket;

        // If it's a WebSocket client, use the WebSocket removal
        if (isset($this->wsSocketMap[$resourceId])) {
            $this->removeWebSocketClient($this->wsSocketMap[$resourceId]);
            return;
        }

        unset($this->clients[$resourceId]);
        unset($this->buffers[$resourceId]);
        unset($this->aiPortConnections[$resourceId]);
        unset($this->peerNames[$resourceId]);
        unset($this->httpActivity[$resourceId]);
        unset($this->draining[$resourceId]);
        unset($this->responseStarted[$resourceId]);
        // Idempotent: in PHP 8 fclose() on an already-closed resource throws a
        // TypeError that @ does not suppress.
        if (is_resource($socket)) {
            @fclose($socket);
        }
    }

    /**
     * Send a transport rejection and close the connection at once. For a
     * client that has finished sending (a stalled request, a WebSocket
     * upgrade); a request that may still be arriving goes through
     * rejectRequest(), which drains before it closes.
     */
    private function sendHttpError($client, int $code, string $message): void
    {
        $this->writeFully($client, $this->transportRejection($code, $message));
        $this->removeClient($client);
    }

    /**
     * Build a clean header array from parsed headers (exclude internal keys).
     */
    /**
     * Populate PHP superglobals ($_GET, $_POST, $_COOKIE, $_SERVER, $_FILES)
     * for the current request. Idempotent and safe to call repeatedly across
     * the same persistent process — every call fully resets all keys that
     * could leak from a prior request.
     *
     * SECURITY: $_SERVER is process-global under stream_socket_server. Without
     * wiping HTTP_* keys from the previous request, headers like Authorization,
     * Cookie, If-None-Match, X-API-Key, etc. leak across requests — an
     * unauthenticated request following an authenticated one would observe
     * the previous user's bearer token. Reported by 24now / 24call-agent and
     * patched in 3.11.17 (with a backport to v2 main).
     *
     * Apps that read parsed headers via $request->headers were unaffected;
     * the leak only ever surfaced for code reading $_SERVER directly.
     *
     * @param string                $method       HTTP method (GET, POST, ...)
     * @param string                $rawPath      Original request URI (with query string)
     * @param string                $queryString  Query string portion (no leading ?)
     * @param array                 $queryParams  Parsed query parameters
     * @param array|string|null     $parsedBody   Parsed body (array for JSON/form, string otherwise)
     * @param array<string, string> $headers      Request headers (lowercase keys; _path/_method etc. ignored)
     * @param string                $host         Server host
     * @param int                   $port         Server port
     */
    public static function populateSuperglobals(
        string $method,
        string $rawPath,
        string $queryString,
        array $queryParams,
        $parsedBody,
        array $headers,
        string $host,
        int $port,
        string $remoteIp = ''
    ): void {
        // SECURITY: wipe all HTTP_* keys from the previous request before we
        // populate this one. $_SERVER survives across requests because
        // stream_socket_server runs one PHP process for the whole socket
        // lifetime — without this, every header sent by request N persists
        // into request N+1 unless N+1 happens to overwrite the same key.
        foreach (array_keys($_SERVER) as $__leakKey) {
            if (strncmp($__leakKey, 'HTTP_', 5) === 0) {
                unset($_SERVER[$__leakKey]);
            }
        }
        // Defense-in-depth: $_FILES is not populated by the socket server
        // (we use $request->files instead), but reset it anyway so user
        // code that reads $_FILES cannot accidentally see stale state.
        $_FILES = [];

        $_GET = $queryParams;
        $_POST = is_array($parsedBody) && in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            ? $parsedBody
            : [];
        // The same parser as Request::$cookies, so both agree on every name.
        // Names are literal (never decoded) and the first of a repeated name
        // wins; values are url-decoded, as PHP's own $_COOKIE does.
        $_COOKIE = Request::parseCookieHeader((string)($headers['cookie'] ?? ''), decodeValues: true);

        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $rawPath;
        $_SERVER['QUERY_STRING'] = $queryString;
        $_SERVER['SERVER_NAME'] = $host;
        $_SERVER['SERVER_PORT'] = (string)$port;
        $_SERVER['HTTP_HOST'] = $headers['host'] ?? "{$host}:{$port}";
        // Real TCP peer captured at accept(). Empty when unknown - never a
        // made-up loopback address, which would make an unknown client look
        // local to every loopback gate (ADR-0079 s4). User code reading
        // $_SERVER['REMOTE_ADDR'] sees the true client too.
        $_SERVER['REMOTE_ADDR'] = $remoteIp;
        foreach ($headers as $hk => $hv) {
            if ($hk === '' || $hk[0] === '_') {
                continue;
            }
            $key = 'HTTP_' . strtoupper(str_replace('-', '_', $hk));
            // HTTP_PROXY is configuration, not a header: under the CLI SAPI,
            // HTTP clients read it as the operator's outgoing proxy, so a
            // request never sets it (the CGI servers leave it out too). The
            // header itself stays on $request->headers['proxy'].
            if ($key === 'HTTP_PROXY') {
                continue;
            }
            $_SERVER[$key] = $hv;
        }
    }

    /**
     * Parse multipart/form-data body into fields and files.
     *
     * The stream_socket_server bypasses PHP's SAPI layer so $_FILES is
     * always empty. This parses the raw body using boundary scanning.
     *
     * @return array{fields: array, files: array}
     */
    public static function parseMultipartBody(string $body, string $contentType): array
    {
        $fields = [];
        $texts = [];
        $files = [];

        // Extract boundary from Content-Type header
        $boundary = null;
        foreach (explode(';', $contentType) as $part) {
            $part = trim($part);
            if (str_starts_with($part, 'boundary=')) {
                $boundary = trim(substr($part, 9), '"');
                break;
            }
        }

        if ($boundary === null) {
            return ['fields' => $fields, 'files' => $files];
        }

        $delimiter = "--{$boundary}";
        $closeDelimiter = "--{$boundary}--";

        // Split body on boundary
        $parts = explode($delimiter, $body);

        foreach ($parts as $part) {
            // Skip preamble and closing boundary
            $part = ltrim($part, "\r\n");
            if ($part === '' || $part === '--' || str_starts_with($part, '--')) {
                continue;
            }

            // Separate headers from content (double CRLF)
            $headerEnd = strpos($part, "\r\n\r\n");
            if ($headerEnd === false) {
                continue;
            }

            $headerSection = substr($part, 0, $headerEnd);
            $content = substr($part, $headerEnd + 4);

            // Remove trailing CRLF from content
            if (str_ends_with($content, "\r\n")) {
                $content = substr($content, 0, -2);
            }

            // Parse headers
            $name = null;
            $filename = null;
            $fileType = 'application/octet-stream';

            foreach (explode("\r\n", $headerSection) as $line) {
                if (stripos($line, 'Content-Disposition') !== false) {
                    if (preg_match('/name="([^"]+)"/', $line, $m)) {
                        $name = $m[1];
                    }
                    if (preg_match('/filename="([^"]*)"/', $line, $m)) {
                        $filename = $m[1];
                    }
                } elseif (stripos($line, 'Content-Type') !== false) {
                    $fileType = trim(explode(':', $line, 2)[1] ?? $fileType);
                }
            }

            if ($name === null) {
                continue;
            }

            if ($filename !== null) {
                // File upload — matches normaliseFiles() format in Request.php
                $descriptor = [
                    'fieldName' => $name,
                    'filename' => $filename,
                    'type' => $fileType,
                    'content' => $content,  // raw binary
                    'size' => strlen($content),
                ];
                // Repeated field name -> collect ALL descriptors into a list;
                // never silently keep only the last (the multi-file data-loss
                // bug). A single occurrence stays a plain descriptor. A single
                // descriptor carries a 'filename' key; a list of them does not.
                if (isset($files[$name])) {
                    if (isset($files[$name]['filename'])) {
                        $files[$name] = [$files[$name], $descriptor];
                    } else {
                        $files[$name][] = $descriptor;
                    }
                } else {
                    $files[$name] = $descriptor;
                }
            } else {
                $texts[] = [$name, $content];
            }
        }

        // Text fields: `tags[]` collects a list and `user[name]` nests, as
        // parse_str and $_POST nest the same form urlencoded. Past
        // FORM_FIELD_LIMIT fields nothing nests, so a crafted body cannot turn
        // each small field into a deep structure.
        $nest = count($texts) <= self::FORM_FIELD_LIMIT;
        foreach ($texts as [$name, $content]) {
            if ($nest) {
                self::nestFormField($fields, $name, $content);
            } else {
                $fields[$name] = $content;
            }
        }

        return ['fields' => $fields, 'files' => $files];
    }

    /** A form field name nested this deep or deeper keeps its flat key. */
    private const FORM_DEPTH_LIMIT = 32;

    /** A multipart form with more text fields than this is not nested at all. */
    private const FORM_FIELD_LIMIT = 4096;

    /** A form field name longer than this (in bytes) keeps its flat key. */
    private const FORM_NAME_LIMIT = 1024;

    /**
     * Store one form field under its bracketed name the way parse_str does
     * (`a[]` appends, `a[b]` nests, a later value wins), without parse_str's
     * max_input_vars cut-off or its renaming of `.` and spaces in the name.
     */
    private static function nestFormField(array &$fields, string $name, string $value): void
    {
        $open = strpos($name, '[');
        // Counted before the regex, so a name of millions of brackets is never matched out.
        if ($open === false || $open === 0 || strlen($name) > self::FORM_NAME_LIMIT
            || substr_count($name, '[') >= self::FORM_DEPTH_LIMIT
            || !preg_match_all('/\G\[([^\]]*)\]/', substr($name, $open), $m)) {
            $fields[$name] = $value;
            return;
        }
        $slot = &$fields[substr($name, 0, $open)];
        foreach ($m[1] as $key) {
            if (!is_array($slot)) {
                $slot = [];
            }
            if ($key === '') {
                try {
                    $slot[] = null;
                } catch (\Error) {
                    // `a[9223372036854775807]` then `a[]`: there is no next index.
                    unset($slot);
                    $fields[$name] = $value;
                    return;
                }
                $key = array_key_last($slot);
            }
            $slot = &$slot[$key];
        }
        $slot = $value;
    }

    private function buildHeaderArray(array $headers): array
    {
        $clean = [];
        foreach ($headers as $key => $value) {
            if (!str_starts_with($key, '_')) {
                $clean[$key] = $value;
            }
        }
        return $clean;
    }

    /**
     * RFC 7231 / RFC 9110 status reason phrases. We use this to write a
     * correct HTTP status line in the dev server — previously the server
     * wrote "HTTP/1.1 404 OK" for unknown codes which is malformed.
     *
     * @var array<int, string>
     */
    private const HTTP_REASON_PHRASES = [
        100 => 'Continue', 101 => 'Switching Protocols',
        200 => 'OK', 201 => 'Created', 202 => 'Accepted', 204 => 'No Content',
        206 => 'Partial Content',
        301 => 'Moved Permanently', 302 => 'Found', 303 => 'See Other',
        304 => 'Not Modified', 307 => 'Temporary Redirect', 308 => 'Permanent Redirect',
        400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden',
        404 => 'Not Found', 405 => 'Method Not Allowed', 406 => 'Not Acceptable',
        408 => 'Request Timeout',
        409 => 'Conflict', 410 => 'Gone', 413 => 'Content Too Large',
        415 => 'Unsupported Media Type', 422 => 'Unprocessable Content',
        429 => 'Too Many Requests', 431 => 'Request Header Fields Too Large',
        500 => 'Internal Server Error', 501 => 'Not Implemented',
        502 => 'Bad Gateway', 503 => 'Service Unavailable', 504 => 'Gateway Timeout',
    ];

    /**
     * Return the canonical HTTP reason phrase for $status.
     *
     * Falls back to a sensible label when an exotic status is used. Never
     * returns an empty string — the HTTP/1.1 status line requires a phrase.
     */
    public static function httpReason(int $status): string
    {
        if (isset(self::HTTP_REASON_PHRASES[$status])) {
            return self::HTTP_REASON_PHRASES[$status];
        }
        return ($status >= 200 && $status < 300) ? 'OK' : 'Error';
    }

    /**
     * Get HTTP status text for a code.
     */
    private function getStatusText(int $code): string
    {
        return self::httpReason($code);
    }

    /**
     * End the drain and run the cleanup: CLEANUP -> STOPPED (ADR-0047).
     *
     * Network teardown first - request children and pool workers still running
     * past the drain, WebSocket going-away frames, client sockets, raw TCP
     * services, listeners. Then the coordinator, inside the cleanup reserve:
     * onShutdown() hooks newest first while the database is still open, then
     * the framework's resources (backplane, database), the shutdown_completed
     * line, and logging last.
     *
     * Safe to call after stop() has already closed the listeners, and safe to
     * call twice: the SIGALRM fuse and the normal end-of-loop path share it.
     */
    private function cleanup(): void
    {
        // The drain is over; a pending drain fuse must not fire into the cleanup.
        // Cancel on every entry so it is disarmed even on a re-entrant call.
        $this->disarmShutdownFuse();

        // Run the teardown body exactly once. pcntl_async_signals(true) lets the
        // SIGALRM fuse (onShutdownDeadline -> cleanup -> exit) re-enter here while
        // the normal exit path is already mid-cleanup; a second teardown over
        // already-freed sockets and an already Log::reset()-ed sink fatals the
        // process (exit 255) on a signal that was meant to drain and exit 0.
        if ($this->cleanedUp) {
            return;
        }
        $this->cleanedUp = true;

        // Request children and pool workers still running past the drain go
        // first, so none outlives the server or uses the database it is about
        // to close.
        $this->killRequestChildren();
        $this->killPoolWorkers();
        Middleware\CorsReasonLedger::release();

        // Tell every live WebSocket it is going away (RFC 6455 close code 1001)
        // before its socket disappears. A half-closed socket can throw mid-send
        // during an async teardown — a going-away notice must never be the reason
        // a handled signal exits non-zero, so each notice degrades on failure.
        foreach (array_keys($this->wsClients) as $id) {
            try {
                $this->sendWebSocketGoingAway($id, 'server shutting down');
            } catch (\Throwable $e) {
                Log::error('WebSocket going-away notice failed during shutdown: ' . $e->getMessage());
            }
            $this->removeWebSocketClient($id);
        }

        // Close all HTTP clients
        foreach ($this->clients as $client) {
            if (is_resource($client)) {
                @fclose($client);
            }
        }
        $this->clients = [];
        $this->buffers = [];
        $this->peerNames = [];
        $this->aiPortConnections = [];

        // Raw TCP services drain their live device connections (firing on_close)
        // alongside the HTTP drain, within the same deadline.
        Tcp::drainAll();

        // Normally already closed by stop(); this covers the paths that reach
        // cleanup() without a signal.
        $this->closeListeners();

        // CLEANUP inside the reserve. The fuse cuts a hook that never returns at
        // the end of the whole budget (at least 1s away); the coordinator then
        // still closes the database and the log. A cleanup that runs inside the
        // drain fuse's own handler cannot be cut again: PHP does not nest
        // signal handlers.
        $this->armShutdownFuse($this->coordinator->deadline());
        $this->coordinator->runCleanup();
        $this->disarmShutdownFuse();

        if (self::$instance === $this) {
            self::$instance = null;
        }
    }

    /**
     * Get the number of active WebSocket connections.
     */
    public function getWebSocketClientCount(): int
    {
        return count($this->wsClients);
    }

    /**
     * Get information about connected WebSocket clients.
     *
     * @return array<int, array{id: string, path: string}>
     */
    public function getWebSocketClients(): array
    {
        $result = [];
        foreach ($this->wsClients as $client) {
            $result[] = [
                'id' => $client['id'],
                'path' => $client['path'],
            ];
        }
        return $result;
    }

    /**
     * Register an already-upgraded WebSocket client directly.
     *
     * Used by the live upgrade path and by tests/embedders that want to attach
     * a socket without driving the HTTP handshake. The handler defaults to a
     * no-op so a test can register a pair and broadcast to it.
     *
     * @param string        $connectionId Unique connection id
     * @param resource       $socket       The (upgraded) socket resource
     * @param string        $path         WebSocket route path
     * @param callable|null $handler      Route handler ($conn, $data, $event)
     */
    public function registerWebSocketClient(string $connectionId, $socket, string $path = '/', ?callable $handler = null): void
    {
        $handler ??= function ($conn, $data, $event) {};
        $this->wsClients[$connectionId] = [
            'socket' => $socket,
            'path' => $path,
            'buffer' => '',
            'id' => $connectionId,
            'handler' => $handler,
            'lastActivity' => microtime(true),
            'fragments' => '',
            'fragmentOpcode' => 0,
        ];
        if (is_resource($socket)) {
            $this->wsSocketMap[(int)$socket] = $connectionId;
        }
    }

    /**
     * Inject a backplane manager (test seam — lets a test attach a
     * {@see WebSocketBackplaneManager} wired to a fake bus, exactly as
     * ensureWebSocketBackplane() would in production).
     */
    public function setWebSocketBackplane(WebSocketBackplaneManager $manager): void
    {
        $this->wsBackplane = $manager;
    }

    /** Return the wired backplane manager (or null). Test/introspection seam. */
    public function getWebSocketBackplane(): ?WebSocketBackplaneManager
    {
        return $this->wsBackplane;
    }

    /**
     * Get the host this server is bound to.
     */
    public function getHost(): string
    {
        return $this->host;
    }

    /**
     * Get the port this server is listening on.
     */
    public function getPort(): int
    {
        return $this->port;
    }

    /**
     * Check if the server is running.
     */
    public function isRunning(): bool
    {
        return $this->running;
    }

    // ── Tick Callbacks (background tasks) ────────────────────────

    /**
     * Register a callback to run periodically on idle server ticks.
     * Matches Python's threading.Thread(target=fn, daemon=True) pattern
     * but runs cooperatively in the event loop.
     *
     * @param callable $callback  Function to call (no arguments)
     * @param float    $interval  Minimum seconds between invocations (default: 1.0)
     */
    public function onTick(callable $callback, float $interval = 1.0): void
    {
        $this->tickCallbacks[] = [
            'callback' => $callback,
            'interval' => $interval,
            'lastRun' => 0.0,
        ];
    }

    /**
     * Stop a registered tick callback and DEREGISTER it.
     *
     * Matching is by identity on the callable, so only the FIRST registration of
     * that exact callable is removed and no sibling task is disturbed. Safe to
     * call from inside a tick callback — including one stopping itself.
     *
     * Idempotent — stopping an already-stopped callback is a safe no-op.
     *
     * @param  callable $callback The exact callable passed to onTick()
     * @return bool True if a callback was removed, false if none matched
     */
    public function stopTick(callable $callback): bool
    {
        foreach ($this->tickCallbacks as $key => $tick) {
            if ($tick['callback'] === $callback) {
                // unset() WITHOUT reindexing. runTickCallbacks() iterates this
                // array by reference, and PHP skips an unset element that it has
                // not reached yet — but renumbering the array mid-sweep would
                // shift every later entry onto a different key and run the wrong
                // callback. Leaving a hole is what keeps a mid-sweep stop safe.
                unset($this->tickCallbacks[$key]);
                return true;
            }
        }

        return false;
    }

    /**
     * Number of REGISTERED tick callbacks (stopped ones are already removed).
     *
     * @return int Count of currently-registered background tasks
     */
    public function tickCallbackCount(): int
    {
        return count($this->tickCallbacks);
    }

    /**
     * Run any due tick callbacks. Called from the idle branch of the event loop.
     * Includes a safety timeout — if a callback takes longer than its interval,
     * a warning is logged to help developers identify blocking code.
     */
    private function runTickCallbacks(): void
    {
        $now = microtime(true);
        foreach ($this->tickCallbacks as &$tick) {
            if ($now - $tick['lastRun'] >= $tick['interval']) {
                $tick['lastRun'] = $now;
                $start = microtime(true);
                try {
                    ($tick['callback'])();
                } catch (\Throwable $e) {
                    Log::error('Background task error: ' . $e->getMessage());
                }
                $elapsed = microtime(true) - $start;
                if ($elapsed > $tick['interval']) {
                    Log::warning(sprintf(
                        'Background task took %.2fs (interval: %.2fs) — this blocks the server. '
                        . 'Use non-blocking calls (e.g. $queue->pop() instead of $queue->consume()).',
                        $elapsed, $tick['interval']
                    ));
                }
            }
        }
        unset($tick);
    }

    // ── Hot Reload ─────────────────────────────────────────────────

    /**
     * What a run does about live reload: whether to serve the reload socket,
     * and whether to run the framework's own file watcher.
     *
     * These are two different questions that used to share one flag.
     * `--managed` (how the Rust CLI always launches us) means the CLI owns
     * file watching, SCSS compilation and change detection — running ours as
     * well causes double reloads and SCSS recompile loops, so the watcher
     * stands down. But the socket is not the watcher: it is the channel the
     * CLI's own POST /__dev/api/reload broadcasts on (DevAdmin::registerRoutes
     * → Server::broadcastWebSocket($payload, '/__dev_reload')). Skipping its
     * registration under --managed left that broadcast with no route to reach
     * on every run `tina4 serve` produces, while the dev toolbar and the
     * /__dev dashboard bundle kept dialling it and reconnecting on every
     * close, for ever.
     *
     * TINA4_NO_RELOAD=true (`tina4php serve --no-reload`) is the developer
     * opting out of live reload altogether, so it turns both off — including
     * under --managed.
     *
     * @param  list<string> $argv        process arguments, as $_SERVER['argv']
     * @param  bool         $isDebug     TINA4_DEBUG
     * @param  bool         $noReloadEnv TINA4_NO_RELOAD
     * @return array{socket: bool, watcher: bool}
     */
    public static function reloadPlan(array $argv, bool $isDebug, bool $noReloadEnv): array
    {
        $isManaged = in_array('--managed', $argv, true);
        $reloadWanted = $isDebug && !$noReloadEnv;

        return [
            'socket' => $reloadWanted,
            'watcher' => $reloadWanted && !$isManaged,
        ];
    }

    /**
     * Scan watched directories for file changes.
     * Compares filemtime() against stored map. Returns true if anything changed
     * and sets $this->phpChangeDetected to true if any .php file was among the
     * changes (used by onFilesChanged() to decide whether a full restart is needed).
     */
    private function detectFileChanges(): bool
    {
        $dirs = ['src', 'migrations'];
        $extensions = ['php', 'twig', 'html', 'scss', 'css', 'js', 'json'];
        $changed = false;
        $this->phpChangeDetected = false;
        $this->newPhpFiles = [];

        // Also watch .env
        $envFile = '.env';
        if (file_exists($envFile)) {
            $mtime = filemtime($envFile);
            if (isset($this->fileMtimes[$envFile]) && $this->fileMtimes[$envFile] !== $mtime) {
                $changed = true;
                Log::info("Hot reload: .env changed");
                // Reload env vars
                DotEnv::loadEnv($envFile);
            }
            $this->fileMtimes[$envFile] = $mtime;
        }

        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (!$file->isFile()) {
                    continue;
                }
                $ext = strtolower($file->getExtension());
                if (!in_array($ext, $extensions, true)) {
                    continue;
                }
                $path = $file->getPathname();
                $mtime = $file->getMTime();
                if ($this->fileMapPrimed && !isset($this->fileMtimes[$path]) && $ext === 'php') {
                    // A NEW .php file (e.g. src/routes/new.php) never loads into a running
                    // PHP process, so it must raise the same restart signal an edit does.
                    $changed = true;
                    $this->phpChangeDetected = true;
                    $this->newPhpFiles[] = $path;
                    Log::info("Hot reload: {$path} added");
                }
                if (isset($this->fileMtimes[$path]) && $this->fileMtimes[$path] !== $mtime) {
                    $changed = true;
                    if ($ext === 'php') {
                        $this->phpChangeDetected = true;
                    }
                    Log::info("Hot reload: {$path} changed");
                }
                $this->fileMtimes[$path] = $mtime;
            }
        }

        $this->fileMapPrimed = true;

        return $changed;
    }

    /**
     * Called when file changes are detected.
     *
     * For template/CSS/JS/HTML edits: just broadcast a reload signal to the
     * browser. Frond re-reads templates in dev mode and static files are
     * served from disk each request, so nothing else is needed — and touching
     * the router would blow away the dev toolbar injection path.
     *
     * For .php file edits: log a warning. PHP cannot safely re-evaluate a
     * previously-included file (classes cannot be redeclared), and
     * include_once on an already-included file is a no-op, so the only
     * correct way to pick up PHP changes is a full process restart.
     */
    private function onFilesChanged(): void
    {
        if ($this->newPhpFiles !== []) {
            Log::warning(
                "Hot reload: new .php file added (" . implode(', ', $this->newPhpFiles) . ") — " .
                "restart required: a new route/model file is not registered until the server restarts."
            );
        }
        if ($this->phpChangeDetected) {
            Log::warning(
                "Hot reload: .php file changed — PHP code changes require a full server restart. " .
                "Template/CSS/JS edits hot-reload automatically."
            );
        }

        // Notify all reload subscribers via WebSocket
        $this->broadcastReload();
    }

    /**
     * Send a reload signal to all connected dev clients via WebSocket.
     *
     * Emits the same {type, file, mtime} payload shape as the
     * POST /__dev/api/reload handler so both the toolbar client and the
     * dev-admin dashboard react identically. This path covers the idle-tick
     * fallback ($pendingReload) and the internal file watcher
     * (onFilesChanged) — file/mtime come from the last reported reload.
     */
    private function broadcastReload(): void
    {
        $message = json_encode([
            'type' => 'reload',
            'file' => DevAdmin::getReloadFile(),
            'mtime' => DevAdmin::getReloadMtime(),
        ]);
        $this->broadcastWebSocket($message, '/__dev_reload');
        Log::info("Hot reload: browser refresh sent to " . count($this->wsClients) . " client(s)");
    }

    /**
     * Register a WebSocket client as a reload subscriber.
     * Called when a client connects to /__dev_reload.
     */
    public function addReloadSubscriber(string $connectionId): void
    {
        $this->reloadSubscribers[$connectionId] = true;
    }

    /**
     * Remove a reload subscriber.
     */
    public function removeReloadSubscriber(string $connectionId): void
    {
        unset($this->reloadSubscribers[$connectionId]);
    }
}
