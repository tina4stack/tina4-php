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
 * Tina4 — The Intelligent Native Application 4ramework
 * Copyright (c) 2026 Code Infinity
 * License: MPL-2.0 https://mozilla.org/MPL/2.0/
 *
 * THE PRE-FORKED WORKER POOL.
 *
 * TINA4_SERVE_WORKERS > 1 makes the parent bind once, fork N long-lived
 * workers that all accept on that same socket, and supervise them. It replaces
 * fork-per-request for pooled deployments, where paying a fork() per request
 * measured 893 req/s against php-fpm's 1526 on the same box.
 *
 * What these lock in, and why each one is here rather than assumed:
 *
 *   - requests are really served by SEVERAL processes, not one. A pool that
 *     forks and then serves everything from the parent would look identical
 *     from the outside and be worth nothing.
 *   - a worker that DIES is replaced, because a pool that silently shrinks to
 *     zero is worse than no pool.
 *   - reaping a child that is NOT a worker (an adopted orphan) does not grow
 *     the pool, because PID 1 in a container reaps every orphan it is given.
 *   - TINA4_SERVE_MAX_REQUESTS really recycles a worker.
 *   - the pool REFUSES to start in debug mode, because the dashboard, hot
 *     reload and the WebSocket registry are all per-process.
 *   - shutdown takes the workers with it and frees the port.
 *
 * NO MOCKS: a real server, real forks, real sockets. The property under test is
 * the process topology, and only real processes have one.
 */

use PHPUnit\Framework\TestCase;

class ServerWorkerPoolTest extends TestCase
{
    private const WORKERS = 4;

    private string $appDir = '';
    /** @var resource|null */
    private $proc = null;
    private int $port = 0;
    /** @var int[] Supervisor children that are not workers (see the orphan test). */
    private array $strayPids = [];

    protected function setUp(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->markTestSkipped('[needs:os=posix] the worker pool is a POSIX-only server mode (pcntl_fork + posix), absent on Windows');
        }
        $this->appDir = \TempPath::dir('tina4_pool_');
    }

    protected function tearDown(): void
    {
        foreach ($this->strayPids as $pid) {
            @posix_kill($pid, \PosixSignal::KILL);
        }
        $this->strayPids = [];
        $this->stopServer();
    }

    private function stopServer(): void
    {
        if (!is_resource($this->proc)) {
            return;
        }
        $status = proc_get_status($this->proc);
        if (($status['running'] ?? false) && function_exists('posix_kill')) {
            // Kill the GROUP: the supervisor has workers of its own.
            @posix_kill(-$status['pid'], \PosixSignal::TERM);
            @posix_kill($status['pid'], \PosixSignal::TERM);
        }
        proc_terminate($this->proc, \PosixSignal::TERM);
        @proc_close($this->proc);
        $this->proc = null;
    }

    /**
     * Boot a server. $env adds or overrides .env lines.
     *
     * @param array<string, string> $env
     * @param string $preRun PHP run in the supervisor process before the server starts.
     */
    private function startServer(array $env = [], string $preRun = ''): int
    {
        $port = \FreePort::get();

        mkdir($this->appDir . '/src/routes', 0755, true);
        file_put_contents($this->appDir . '/src/routes/pool.php', <<<'PHP'
<?php
// Reports the pid that served it. That is the whole instrument: with a pool,
// repeated calls must come back with more than one distinct pid.
\Tina4\Router::get("/pid", function ($request, $response) {
    return $response((string)getmypid(), 200, "text/plain");
});
// Same, but holds the worker busy briefly. Firing several of these AT ONCE
// forces the pool to answer from several workers: a worker serves one
// connection at a time, so one still sleeping here cannot also take the next
// concurrent request. That makes "served by more than one process"
// deterministic instead of racing the kernel's accept() scheduling.
\Tina4\Router::get("/pid-hold", function ($request, $response) {
    usleep(250000);
    return $response((string)getmypid(), 200, "text/plain");
});
PHP);

        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        file_put_contents($this->appDir . '/index.php', <<<PHP
<?php
require '{$autoload}';
{$preRun}
\$app = new \\Tina4\\App(__DIR__);
\$app->run('127.0.0.1', {$port});
PHP);

        $env = array_merge([
            'TINA4_OVERRIDE_CLIENT' => 'true',
            'TINA4_NO_BROWSER'      => 'true',
            'TINA4_DEBUG'           => 'false',
            'TINA4_SECRET'           => 'tina4-php-test-suite-secret-0123456789abcdef',
            'TINA4_SERVE_WORKERS'   => (string)self::WORKERS,
        ], $env);
        $lines = '';
        foreach ($env as $k => $v) {
            $lines .= "{$k}={$v}\n";
        }
        file_put_contents($this->appDir . '/.env', $lines);

        $this->proc = proc_open(
            [PHP_BINARY, 'index.php'],
            [1 => ['file', $this->appDir . '/server.log', 'w'], 2 => ['file', $this->appDir . '/server.log', 'a']],
            $pipes,
            $this->appDir
        );
        $this->assertIsResource($this->proc, 'could not start the test server');

        $deadline = microtime(true) + 20;
        while (microtime(true) < $deadline) {
            $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.3);
            if ($sock) {
                fclose($sock);
                $this->port = $port;
                return $port;
            }
            usleep(150000);
        }
        $this->fail('the pool never accepted on port ' . $port
            . ' - log: ' . @file_get_contents($this->appDir . '/server.log'));
    }

    private function get(string $path, float $timeout = 10.0): ?string
    {
        $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'ignore_errors' => true]]);
        $body = @file_get_contents("http://127.0.0.1:{$this->port}{$path}", false, $ctx);
        return $body === false ? null : $body;
    }

    /**
     * The supervisor's live child processes, straight from the OS.
     *
     * More honest than inferring the pool from response bodies: this is the
     * process table, so a pool that had silently shrunk cannot hide behind a
     * worker that happens to still answer.
     *
     * @return string[]
     */
    private function liveWorkerPids(): array
    {
        $status = proc_get_status($this->proc);
        $supervisor = (int)($status['pid'] ?? 0);
        if ($supervisor <= 0) {
            return [];
        }
        $out = (string)@shell_exec('pgrep -P ' . $supervisor . ' 2>/dev/null');
        return array_values(array_filter(array_map('trim', explode("\n", $out))));
    }

    /**
     * Block until the supervisor has forked its full pool, returning the live
     * worker pids (never more than $timeoutSecs).
     *
     * Reading the pool's strength from the OS process table is deterministic;
     * inferring it from the distinct pids seen over a burst of requests is not.
     * The kernel is free to hand a run of accept()s to a single already-warm
     * worker, so under load a healthy pool can transiently answer every request
     * from one pid. Callers that only need "a real pool is up" wait on this
     * rather than counting response pids.
     *
     * @return string[]
     */
    private function waitForWorkers(int $want, float $timeoutSecs = 15.0): array
    {
        $deadline = microtime(true) + $timeoutSecs;
        $pids = [];
        do {
            $pids = $this->liveWorkerPids();
            if (count($pids) >= $want) {
                return $pids;
            }
            usleep(150000);
        } while (microtime(true) < $deadline);
        return $pids;
    }

    /** @return string[] Distinct pids seen over $n requests. */
    private function collectPids(int $n): array
    {
        $seen = [];
        for ($i = 0; $i < $n; $i++) {
            $pid = $this->get('/pid');
            if ($pid !== null && $pid !== '') {
                $seen[$pid] = true;
            }
        }
        return array_keys($seen);
    }

    /**
     * Distinct server pids seen when $connections requests are IN FLIGHT AT ONCE.
     *
     * Every connection is opened and its request sent BEFORE any response is
     * read, so the workers accept them concurrently. A pre-forked pool serves
     * one connection per worker at a time, so N simultaneous connections to a
     * handler that briefly holds the worker are answered by N distinct workers.
     * That is what makes "served by more than one process" deterministic: a
     * SEQUENTIAL burst can be answered entirely by one already-warm worker
     * before its siblings get a turn (the kernel may re-hand accept() to the
     * same process), which is the timing that made a distinct-pid count flaky
     * under load.
     *
     * @return string[]
     */
    private function collectPidsConcurrently(int $connections, string $path, float $timeout = 15.0): array
    {
        $sockets = [];
        for ($i = 0; $i < $connections; $i++) {
            $sock = @stream_socket_client("tcp://127.0.0.1:{$this->port}", $errno, $errstr, $timeout);
            if (is_resource($sock)) {
                fwrite($sock, "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
                $sockets[] = $sock;
            }
        }

        $pids = [];
        $deadline = microtime(true) + $timeout;
        foreach ($sockets as $sock) {
            $raw = '';
            while (!feof($sock) && microtime(true) < $deadline) {
                $chunk = fread($sock, 8192);
                if ($chunk === false) {
                    break;
                }
                $raw .= $chunk;
            }
            fclose($sock);
            $split = strpos($raw, "\r\n\r\n");
            $body = $split === false ? '' : trim(substr($raw, $split + 4));
            if ($body !== '') {
                $pids[$body] = true;
            }
        }
        return array_keys($pids);
    }

    // ── POSITIVE ────────────────────────────────────────────────────────────

    /**
     * Requests are served by MORE THAN ONE process.
     *
     * This is the test the whole feature stands on. Anything less - "it starts",
     * "it answers" - a single-process server also satisfies.
     */
    public function testRequestsAreServedBySeveralWorkerProcesses(): void
    {
        $this->startServer();
        // A real pool is up first — asserted from the OS process table, which is
        // deterministic (see waitForWorkers), not inferred from response pids.
        $this->assertCount(
            self::WORKERS,
            $this->waitForWorkers(self::WORKERS),
            'the pool did not start at strength'
        );

        // Fire the requests CONCURRENTLY at a handler that holds each worker
        // busy, so the pool MUST answer from several workers (see
        // collectPidsConcurrently). A sequential burst could come back entirely
        // from one already-warm worker, which is what made this flaky under load.
        $pids = $this->collectPidsConcurrently(self::WORKERS, '/pid-hold');

        $this->assertNotEmpty($pids, 'the pool served nothing under a concurrent burst');
        $this->assertGreaterThan(
            1,
            count($pids),
            'concurrent requests were all served by the SAME pid, so nothing is pooled: '
            . implode(',', $pids)
        );
        $this->assertLessThanOrEqual(
            self::WORKERS,
            count($pids),
            'more distinct pids than workers were configured, so something is still '
            . 'forking per request: ' . implode(',', $pids)
        );
    }

    // ── NEGATIVE / CONTROL ──────────────────────────────────────────────────

    /**
     * The control that stops the test above passing for the wrong reason.
     *
     * "Several distinct pids" alone does NOT prove a pool - fork-per-request
     * produces a fresh pid for EVERY request and would sail through it. The
     * discriminator is the SIZE of the set: a pool of N reuses N pids no matter
     * how many requests you send; fork-per-request grows without bound.
     *
     * Measured on this machine over 25 requests: WORKERS=1 gives 25 distinct
     * pids, WORKERS=1 with TINA4_SERVE_FORK=false gives 1, and WORKERS=4 gives
     * 4. This asserts the first of those, because it is the one that would have
     * made the positive test meaningless.
     */
    public function testWithoutThePoolEveryRequestGetsItsOwnProcess(): void
    {
        $this->startServer(['TINA4_SERVE_WORKERS' => '1']);

        $n = 25;
        $pids = $this->collectPids($n);

        $this->assertGreaterThan(
            self::WORKERS,
            count($pids),
            'with the pool off and fork-per-request on, the pid set must grow with the '
            . 'request count - if it does not, the positive test is not measuring a pool'
        );
    }

    /**
     * The other half of the control: one process really can mean one pid.
     *
     * Turning BOTH the pool and per-request forking off must give exactly one
     * pid, which pins the two mechanisms apart.
     */
    public function testWithNeitherPoolNorForkEveryRequestSharesOneProcess(): void
    {
        $this->startServer(['TINA4_SERVE_WORKERS' => '1', 'TINA4_SERVE_FORK' => 'false']);

        $this->assertCount(
            1,
            $this->collectPids(25),
            'with no pool and no per-request fork the server must serve from one process'
        );
    }

    /**
     * A pool must never quietly shrink.
     *
     * A worker is killed outright - SIGKILL, no chance to clean up, the way a
     * real crash or an OOM kill arrives. The supervisor has to notice and
     * replace it, or any crash-inducing bug drains the pool to nothing while
     * the server still looks alive.
     */
    public function testAWorkerThatDiesIsReplaced(): void
    {
        $this->startServer();
        $this->collectPids(10);   // let every worker take a turn

        $before = $this->liveWorkerPids();
        $this->assertCount(
            self::WORKERS,
            $before,
            'the pool did not start at strength: ' . implode(',', $before)
        );

        $victim = (int)$before[0];
        posix_kill($victim, \PosixSignal::KILL);

        $replaced = false;
        $deadline = microtime(true) + 15;
        while (microtime(true) < $deadline) {
            $now = $this->liveWorkerPids();
            if (count($now) === self::WORKERS && !in_array((string)$victim, $now, true)) {
                $replaced = true;
                break;
            }
            usleep(200000);
        }

        $this->assertTrue(
            $replaced,
            'the supervisor did not replace worker ' . $victim . ' - the pool now has '
            . implode(',', $this->liveWorkerPids())
        );
        $this->assertNotEmpty($this->collectPids(10), 'the pool stopped serving after a worker died');
    }

    /**
     * Reaping a child that is NOT a worker must not grow the pool (#358).
     *
     * The supervisor reaps with waitpid(-1), which collects ANY child of the
     * process, not just the workers it forked. As PID 1 in a container (or a
     * subreaper) every orphan in the container is re-parented to it, and a
     * supervisor that respawned on every reap added one worker per orphan that
     * exited - 8 grew to 15 in a day in production.
     *
     * The stray children here are real: the supervisor process itself forks
     * three `sleep` processes before the server starts, so they are its own
     * children that the pool never spawned - the same position an adopted
     * orphan is in. Killing them makes the supervisor reap three pids that are
     * not workers. The pool must then still be exactly the original workers
     * (no replacements), the strays must be reaped (no zombies), and a REAL
     * worker dying afterwards must still be replaced.
     */
    public function testReapingAChildThatIsNotAWorkerDoesNotGrowThePool(): void
    {
        $strays = 3;
        $this->startServer([], <<<PHP
// Children of the supervisor that are NOT pool workers.
\$__strays = [];
for (\$__i = 0; \$__i < {$strays}; \$__i++) {
    \$__pid = pcntl_fork();
    if (\$__pid === 0) {
        pcntl_exec('/bin/sleep', ['300']);
        posix_kill(posix_getpid(), \PosixSignal::KILL);   // exec failed: die without PHP shutdown
    }
    \$__strays[] = \$__pid;
}
file_put_contents(__DIR__ . '/strays.txt', implode(',', \$__strays));
PHP);

        $this->strayPids = array_map('intval', explode(',', (string)file_get_contents($this->appDir . '/strays.txt')));
        $this->assertCount($strays, $this->strayPids, 'the supervisor did not fork its stray children');
        $strayStrings = array_map('strval', $this->strayPids);

        $children = $this->waitForWorkers(self::WORKERS + $strays);
        $this->assertCount(
            self::WORKERS + $strays,
            $children,
            'expected the pool plus the stray children under the supervisor: ' . implode(',', $children)
        );
        foreach ($strayStrings as $stray) {
            $this->assertContains($stray, $children, "stray {$stray} is not a child of the supervisor");
        }
        $workers = array_values(array_diff($children, $strayStrings));
        sort($workers);
        $this->assertCount(self::WORKERS, $workers, 'the pool did not start at strength');

        // The strays exit; the supervisor reaps three pids it never spawned.
        foreach ($this->strayPids as $stray) {
            posix_kill($stray, \PosixSignal::KILL);
        }

        // Wait until every stray is gone from the process table, which means
        // the supervisor REAPED it (an unreaped child stays listed as a zombie).
        $reaped = false;
        $deadline = microtime(true) + 15;
        while (microtime(true) < $deadline) {
            if (array_intersect($strayStrings, $this->liveWorkerPids()) === []) {
                $reaped = true;
                break;
            }
            usleep(100000);
        }
        $this->assertTrue($reaped, 'the supervisor never reaped its non-worker children: '
            . implode(',', $this->liveWorkerPids()));
        $this->strayPids = [];

        // Give a respawn every chance to happen: the supervisor polls every
        // 100ms and the buggy one forked in the same loop pass as the reap.
        usleep(1000000);

        $after = $this->liveWorkerPids();
        sort($after);
        $this->assertSame(
            $workers,
            $after,
            'reaping ' . $strays . ' children that were not workers changed the pool from '
            . count($workers) . ' to ' . count($after) . ' processes ('
            . implode(',', $workers) . ' -> ' . implode(',', $after) . '): the supervisor '
            . 'respawned a worker for every reaped pid, so adopted orphans grow the pool without limit'
        );

        // The guard must not have cost the real job: a WORKER that dies is
        // still replaced, back to exactly the configured size.
        $victim = $workers[0];
        posix_kill((int)$victim, \PosixSignal::KILL);
        $replaced = false;
        $deadline = microtime(true) + 15;
        while (microtime(true) < $deadline) {
            $now = $this->liveWorkerPids();
            if (count($now) === self::WORKERS && !in_array($victim, $now, true)) {
                $replaced = true;
                break;
            }
            usleep(100000);
        }
        $this->assertTrue($replaced, 'the supervisor did not replace worker ' . $victim
            . ' - the pool now has ' . implode(',', $this->liveWorkerPids()));

        usleep(500000);
        $this->assertCount(self::WORKERS, $this->liveWorkerPids(), 'the pool overshot after replacing a worker');
        $this->assertNotEmpty($this->collectPids(5), 'the pool stopped serving');
    }

    /**
     * TINA4_SERVE_MAX_REQUESTS recycles a worker.
     *
     * With a low cap, sustained traffic must keep producing pids that were not
     * in the original set. A cap that did nothing would keep the first N pids
     * forever.
     */
    public function testWorkersAreRecycledAfterTheRequestCap(): void
    {
        $this->startServer(['TINA4_SERVE_MAX_REQUESTS' => '5']);

        $first = $this->liveWorkerPids();
        $this->assertCount(self::WORKERS, $first, 'the pool did not start at strength');

        // Well past 5 requests per worker.
        $this->collectPids(60);
        usleep(500000);

        $later = $this->liveWorkerPids();
        $this->assertCount(self::WORKERS, $later, 'the pool did not stay at strength while recycling');
        $this->assertNotEmpty(
            array_diff($later, $first),
            'every original worker pid is still alive after 60 requests with a cap of 5, '
            . 'so TINA4_SERVE_MAX_REQUESTS is not recycling anything'
        );
    }

    /**
     * Debug mode must refuse the pool rather than break the dashboard.
     *
     * DevAdmin's log, the reload flag and the WebSocket registry are all
     * per-process. A pool in debug mode would show one worker's traffic, reload
     * one worker, and broadcast to one worker's sockets - each of which reads
     * as a framework bug to the developer hitting it.
     */
    public function testThePoolIsRefusedInDebugMode(): void
    {
        $this->startServer(['TINA4_DEBUG' => 'true']);

        $this->assertSame(
            [],
            $this->liveWorkerPids(),
            'TINA4_DEBUG=true must not pre-fork a pool: the dashboard, hot reload and '
            . 'the WebSocket registry are all per-process'
        );
        $log = (string)@file_get_contents($this->appDir . '/server.log');
        $this->assertStringContainsString(
            'TINA4_SERVE_WORKERS is ignored',
            $log,
            'the refusal must be said out loud, or an operator will think the pool is on'
        );
    }

    // ── SHUTDOWN ────────────────────────────────────────────────────────────

    /**
     * Stopping the supervisor stops the workers and frees the port.
     *
     * A pool that left orphans behind would hold the port and break the next
     * deploy - the same class of defect as a child holding the listening
     * socket.
     */
    public function testShutdownTakesEveryWorkerWithIt(): void
    {
        $port = $this->startServer();
        // Precondition: a real pool is up. Assert it from the OS process table
        // (the supervisor's actual children) rather than from the distinct pids
        // seen over a burst of requests, which is load-balancing- and timing-
        // dependent and can transiently read as a single worker under load -
        // making this guard flaky in a full-suite run even though shutdown, the
        // property actually under test below, is unaffected.
        $this->assertCount(
            self::WORKERS,
            $this->waitForWorkers(self::WORKERS),
            'need a real pool first'
        );

        $this->stopServer();

        $freed = false;
        $deadline = microtime(true) + 20;
        while (microtime(true) < $deadline) {
            $probe = @stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $errstr);
            if ($probe) {
                fclose($probe);
                $freed = true;
                break;
            }
            usleep(250000);
        }

        $this->assertTrue(
            $freed,
            "port {$port} was still held after the supervisor stopped, so at least one "
            . 'worker outlived it'
        );
    }
}
