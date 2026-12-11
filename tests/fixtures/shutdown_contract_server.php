<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


/**
 * The real application ShutdownContractTest boots for its process cases
 * (ADR-0047, plan/v3/fixtures/shutdown_contract.json).
 *
 * A real App on the real socket server (App::run -> Server::start), a real
 * SQLite file bound as the app database, and two real on_shutdown hooks. Every
 * route that "takes N seconds" is a monotonic deadline loop, never one sleep():
 * a signal makes a blocking sleep return early, and an interrupted handler
 * would then look like a drained one.
 *
 * Usage: php shutdown_contract_server.php <port> <dir> [single|pool]
 *
 *   <dir>/hooks.txt  one line per hook run: "<name>:<open|closed>:<id>" (single)
 *                    or "<name>:pid=<pid>" (pool, where each worker runs its own)
 *   <dir>/state.txt  "<route>-started pid=<pid>" when a slow route begins
 *   <dir>/after.txt  written after App::run() returns: is the database closed?
 *
 * SHUTDOWN_PROBE_HANGING_HOOK=1 adds a third hook, registered last so it runs
 * first, that never returns: the cleanup reserve has to cut it.
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Tina4\Request;
use Tina4\Response;
use Tina4\Router;

$port = (int)($argv[1] ?? 0);
$dir  = $argv[2] ?? '';
$mode = $argv[3] ?? 'single';

if ($port === 0 || $dir === '' || !is_dir($dir)) {
    fwrite(STDERR, "usage: shutdown_contract_server.php <port> <dir> [single|pool]\n");
    exit(2);
}

// Lead a process group of our own, so the test's unconditional teardown can
// kill the group (a worker the server failed to stop) without touching
// PHPUnit's. The signals under test still go to this one pid.
if (function_exists('posix_setpgid')) {
    posix_setpgid(0, 0);
}

function shutdownFixtureRecord(string $file, string $line): void
{
    file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX);
}

function shutdownFixturePid(): int
{
    return function_exists('posix_getpid') ? posix_getpid() : (int)getmypid();
}

$app = new \Tina4\App(basePath: $dir);
$marker = $dir . '/hooks.txt';
$state = $dir . '/state.txt';
$dbFile = $dir . '/probe.db';

if ($mode === 'single') {
    $db = \Tina4\Database\Database::create('sqlite:' . $dbFile);
    $db->execute('CREATE TABLE IF NOT EXISTS probe (id INTEGER)');
    $db->insert('probe', ['id' => 7]);
    \Tina4\App::setDatabase($db);

    $hook = static function (string $name) use ($db, $dbFile, $marker): \Closure {
        return static function () use ($name, $db, $dbFile, $marker): void {
            // Read whether the connection is still open BEFORE querying it. A
            // closed connection reopens lazily on the next query, so only this
            // witness shows Tina4 had not closed it yet. SQLite keeps its WAL
            // sidecar for exactly as long as a connection is open.
            clearstatcache();
            $open = file_exists($dbFile . '-wal') ? 'open' : 'closed';
            $row = $db->fetchOne('SELECT id FROM probe');
            shutdownFixtureRecord($marker, "{$name}:{$open}:" . ($row['id'] ?? 'none'));
        };
    };
} else {
    // Each pool worker runs its own cleanup: the hook records which process ran
    // it, so the test can tell an original worker from a respawned one.
    $hook = static function (string $name) use ($marker): \Closure {
        return static function () use ($name, $marker): void {
            shutdownFixtureRecord($marker, "{$name}:pid=" . shutdownFixturePid());
        };
    };
}

$app->onShutdown($hook('first'));
$app->onShutdown($hook('second'));

if (getenv('SHUTDOWN_PROBE_HANGING_HOOK') === '1') {
    $app->onShutdown(static function () use ($marker): void {
        shutdownFixtureRecord($marker, 'hanging:started');
        while (true) {
            usleep(20000);
        }
    });
}

$slow = static function (string $name, float $seconds, string $body) use ($state): \Closure {
    return static function (Request $request, Response $response) use ($name, $seconds, $body, $state) {
        shutdownFixtureRecord($state, "{$name}-started pid=" . shutdownFixturePid());
        $end = hrtime(true) / 1e9 + $seconds;
        while (hrtime(true) / 1e9 < $end) {
            usleep(20000);
        }

        return $response($body);
    };
};

Router::get('/ping', static fn (Request $request, Response $response) => $response('pong'));
Router::get('/slow', $slow('slow', 3.0, 'SLOW-DONE'));
Router::get('/very-slow', $slow('very-slow', 10.0, 'VERY-SLOW-DONE'));

// A worker that cannot drain: it blocks the signals that would stop it and
// spins. Only the supervisor's kill at the deadline ends it.
Router::get('/stuck', static function (Request $request, Response $response) use ($state) {
    if (function_exists('pcntl_sigprocmask')) {
        pcntl_sigprocmask(SIG_BLOCK, [SIGTERM, SIGINT, SIGALRM]);
    }
    shutdownFixtureRecord($state, 'stuck-started pid=' . shutdownFixturePid());
    $end = hrtime(true) / 1e9 + 60.0;
    $spins = 0;
    while (hrtime(true) / 1e9 < $end) {
        $spins++;
    }

    return $response('STUCK-DONE ' . $spins);
});

$app->run('127.0.0.1', $port);

if ($mode === 'single') {
    clearstatcache();
    shutdownFixtureRecord($dir . '/after.txt', 'database-closed-after-run '
        . ((file_exists($dbFile . '-wal') || file_exists($dbFile . '-shm')) ? 'no' : 'yes'));
}
