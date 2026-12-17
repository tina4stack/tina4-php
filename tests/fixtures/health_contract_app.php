<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * A real Tina4 app on the real built-in server, for HealthContractTest
 * (ADR-0046). It boots as an index.php does and is shaped by TEST_* variables:
 *
 *   TEST_BLOCKING_MW=1     a dependency-style global middleware (pre-match AND
 *                          post-match, before and after hooks) that answers 503
 *                          and records every path it saw in TEST_HITS_FILE
 *   TEST_CONFLICT=M:/path  an application route on that exact path
 *   TEST_READY_MODES=a,b   readiness checks to register (see below)
 *
 * It always serves an ANY catch-all /{slug} ("cms page <slug>"),
 * GET /register-more, which registers five more routes at runtime,
 * GET /etag/no-store + GET /etag/stored, one JSON body with and without no-store,
 * and GET /slow, which records "slow started" and answers "drained" after 4s.
 *
 * usage: php health_contract_app.php <port> <basePath>
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Tina4\Database\Database;
use Tina4\Readiness;
use Tina4\Request;
use Tina4\Response;
use Tina4\Router;

$port = (int)($argv[1] ?? 0);
$basePath = $argv[2] ?? '';
if ($port === 0 || $basePath === '') {
    fwrite(STDERR, "usage: health_contract_app.php <port> <basePath>\n");
    exit(2);
}

/** Records a path in TEST_HITS_FILE: proof that application code ran. */
function healthContractHit(string $what): void
{
    $file = getenv('TEST_HITS_FILE');
    if ($file !== false && $file !== '') {
        file_put_contents($file, $what . "\n", FILE_APPEND | LOCK_EX);
    }
}

/** A dependency-style global middleware that runs before route matching. */
class HealthContractBlockerPre
{
    public static bool $preMatch = true;

    public static function beforeBlock(Request $request, Response $response): Response
    {
        healthContractHit('pre ' . $request->path);
        return $response->text('blocked by middleware', 503);
    }

    public static function afterBlock(Request $request, Response $response): Response
    {
        healthContractHit('after ' . $request->path);
        return $response;
    }
}

/** The same, after route matching. */
class HealthContractBlockerPost
{
    public static function beforeBlock(Request $request, Response $response): Response
    {
        healthContractHit('post ' . $request->path);
        return $response->text('blocked by middleware', 503);
    }
}

$app = new \Tina4\App(basePath: $basePath);

if (getenv('TEST_BLOCKING_MW') === '1') {
    Router::use(HealthContractBlockerPre::class);
    Router::use(HealthContractBlockerPost::class);
}

Router::get('/register-more', static function (Request $request, Response $response) {
    for ($n = 0; $n < 5; $n++) {
        Router::get("/late/{$n}", static fn(Request $request, Response $response) => $response->text('late'));
    }
    return $response->text('registered');
});

// The same JSON with and without no-store: the auto-ETag must skip the first only.
Router::get('/etag/no-store', static fn(Request $request, Response $response) => $response->json(['same' => 'body'])->header('Cache-Control', 'no-store'))->noAuth();
Router::get('/etag/stored', static fn(Request $request, Response $response) => $response->json(['same' => 'body']))->noAuth();

// An in-flight request for the drain case: it is still running when shutdown begins.
Router::get('/slow', static function (Request $request, Response $response) {
    healthContractHit('slow started');
    sleep(4);
    return $response->text('drained');
})->noAuth();

// Registered after the literal routes: the router matches in registration order.
Router::any('/{slug}', static fn(Request $request, Response $response, $slug) => $response->text('cms page ' . $slug))->noAuth();

$conflict = (string)getenv('TEST_CONFLICT');
if ($conflict !== '') {
    [$method, $path] = explode(':', $conflict, 2);
    Router::add($method, $path, static fn(Request $request, Response $response) => $response->text('app route'))->noAuth();
}

$modes = array_filter(explode(',', (string)getenv('TEST_READY_MODES')));
$has = static fn(string $mode): bool => in_array($mode, $modes, true);

if ($has('pass')) {
    Readiness::register('alpha', static fn() => true);
}
if ($has('fail')) {
    Readiness::register('beta', static fn() => false);
}
if ($has('throw')) {
    Readiness::register('gamma', static function (): bool {
        throw new \RuntimeException('db.internal.example:5432 password=hunter2');
    });
}
if ($has('malformed')) {
    Readiness::register('delta', static fn() => 'yes');
}
if ($has('nullish')) {
    Readiness::register('epsilon', static fn() => null);
}
if ($has('live_db')) {
    $live = Database::create((string)getenv('TEST_LIVE_URL'));
}
if ($has('dead_db')) {
    // A pool connects lazily, so the app boots and the probe meets the dead endpoint.
    $dead = Database::create((string)getenv('TEST_DEAD_URL'), pool: 1);
}
if ($has('pg_sleep')) {
    // An application check that is slow but finishes, then one that must never start.
    $sleeper = Database::create((string)getenv('TEST_PG_URL'));
    Readiness::register('a_slow', static fn() => $sleeper->fetchOne('SELECT pg_sleep(2) AS slept') !== null);
    Readiness::register('b_after', static function (): bool {
        healthContractHit('b_after ran');
        return true;
    });
}
if ($has('unregister_db')) {
    Readiness::unregister('database');
}

$app->run('127.0.0.1', $port);
