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
 * Boots a REAL Tina4 App on the REAL socket event loop (App::run ->
 * Server::start -> stream_select) so GracefulShutdownTest can send it a REAL
 * POSIX signal and observe what the REAL server does.
 *
 * NO MOCKS: a real listening socket, a real HTTP route, a real WebSocket
 * route, a real SQLite connection, a real background tick callback.
 *
 * The /slow route is a WALL-CLOCK DEADLINE LOOP, never a single usleep(). A
 * signal makes a blocking sleep return early (EINTR), which truncates the
 * handler and makes the framework look like it drained a request when it was
 * only interrupted. That produced a false measurement once already, so the
 * deadline loop is load-bearing, not style.
 *
 * Usage:
 *   php graceful_shutdown_server.php <port> <stateFile> <slowSeconds> [flags]
 *
 * flags is a comma-separated set:
 *   background — register a real $app->background() tick callback
 *   database   — open a real SQLite connection and bind it to the app
 *   own-group  — lead a new process group, so the test can signal the whole
 *                group (the server AND its forked request children) the way a
 *                terminal's Ctrl+C does, without signalling PHPUnit itself
 *   gated      — /slow holds after `slow-started` until <stateFile>.release
 *                exists, then runs its slowSeconds. The test writes the release
 *                only AFTER it has signalled, so the request is in flight when
 *                the signal lands however loaded the machine is
 *   tcp        — register a real raw TCP service on the port in GS_TCP_PORT.
 *                A line "ping" is answered "pong"; a line "bye" makes the
 *                server close that connection
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Tina4\Request;
use Tina4\Response;
use Tina4\Router;

$port        = (int)($argv[1] ?? 0);
$stateFile   = $argv[2] ?? '';
$slowSeconds = (float)($argv[3] ?? 2.0);
$flags       = array_filter(explode(',', $argv[4] ?? ''));

if ($port === 0 || $stateFile === '') {
    fwrite(STDERR, "usage: graceful_shutdown_server.php <port> <stateFile> <slowSeconds> [flags]\n");
    exit(2);
}

/**
 * Append one line of observable state for the test to read.
 *
 * @param string $file Path to the state file.
 * @param string $line Line to append (a newline is added).
 */
function recordState(string $file, string $line): void
{
    file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX);
}

if (in_array('own-group', $flags, true)) {
    posix_setpgid(0, 0);
}

$app = new \Tina4\App(basePath: sys_get_temp_dir());

if (in_array('database', $flags, true)) {
    // A REAL SQLite connection on a REAL file, bound exactly as an app binds it.
    // `sqlite:` + an absolute path, NOT `sqlite://` — the two-slash form eats the
    // leading slash and silently creates the file relative to the cwd.
    $databaseFile = $stateFile . '.sqlite';
    $database = \Tina4\Database\Database::create('sqlite:' . $databaseFile);
    $database->execute('create table if not exists shutdown_probe (id integer primary key, note varchar(50))');
    $database->insert('shutdown_probe', ['note' => 'in flight']);
    \Tina4\App::setDatabase($database);

    // An onShutdown() hook runs BEFORE the framework closes the database
    // (ADR-0047), so it can still use it. SQLite keeps its -wal/-shm sidecars
    // for exactly as long as a connection is open, so the hook records, from
    // inside the live process, that the connection is still open for it.
    $app->onShutdown(static function () use ($stateFile, $databaseFile) {
        clearstatcache();
        recordState($stateFile, 'database-open-in-hook ' . (
            (file_exists($databaseFile . '-wal') || file_exists($databaseFile . '-shm')) ? 'yes' : 'no'
        ));
    });
    recordState($stateFile, 'database-open');
}

Router::get('/ping', static function (Request $request, Response $response) {
    return $response('pong');
});

$gated = in_array('gated', $flags, true);

Router::get('/slow', static function (Request $request, Response $response) use ($stateFile, $slowSeconds, $gated) {
    // The pid names the process really serving the request: a forked request
    // child under fork-per-request, the server itself otherwise.
    recordState($stateFile, 'slow-started ' . round(microtime(true), 3) . ' pid '
        . (function_exists('posix_getpid') ? posix_getpid() : getmypid()));
    if ($gated) {
        // Wall-clock bounded like the loop below; 30s is far past any test.
        $releaseBy = microtime(true) + 30.0;
        while (!file_exists($stateFile . '.release') && microtime(true) < $releaseBy) {
            usleep(20000);
        }
        recordState($stateFile, 'slow-released ' . round(microtime(true), 3));
    }
    // Wall-clock bounded — a signal must not be able to cut this short and
    // make an interrupted handler look like a drained one.
    $end = microtime(true) + $slowSeconds;
    while (microtime(true) < $end) {
        usleep(20000);
    }
    recordState($stateFile, 'slow-finished ' . round(microtime(true), 3));

    return $response('slow-done');
});

Router::websocket('/ws', static function ($connection, $data, $event) {
    // No-op: the test only needs a live upgraded connection to observe the
    // RFC 6455 close frame the server sends it on shutdown.
});

if (in_array('tcp', $flags, true)) {
    \Tina4\Tcp::service((int)getenv('GS_TCP_PORT'), [
        'name' => 'shutdown-probe',
        'on_line' => static function (\Tina4\TcpConnection $connection, string $line) {
            if ($line === 'ping') {
                $connection->send("pong\n");
            } elseif ($line === 'bye') {
                $connection->close();
            }
        },
    ]);
}

if (in_array('background', $flags, true)) {
    $app->background(static function () use ($stateFile) {
        $server = \Tina4\Server::getInstance();
        if ($server !== null) {
            recordState($stateFile, 'tick ' . $server->tickCallbackCount());
        }
    }, 0.2);
}

$app->run('127.0.0.1', $port);

if (in_array('database', $flags, true)) {
    // run() returns once the server's cleanup has finished: the framework must
    // have released the connection by now, not left it to process exit.
    clearstatcache();
    recordState($stateFile, 'database-still-open ' . (
        (file_exists($databaseFile . '-wal') || file_exists($databaseFile . '-shm')) ? 'yes' : 'no'
    ));
    // Closing an already-closed connection must be survivable, not fatal.
    \Tina4\App::closeDatabase();
    recordState($stateFile, 'second-close-survived');
}
recordState($stateFile, 'run-returned');
