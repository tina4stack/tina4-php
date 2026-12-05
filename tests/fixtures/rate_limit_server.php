<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * A real Tina4 built-in server for RateLimiterSettingsTest: the app boots as an
 * index.php does (App::start() attaches the global limiter from the
 * environment) and serves GET /ping.
 *
 * usage: php rate_limit_server.php <port> <basePath>
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Tina4\Request;
use Tina4\Response;
use Tina4\Router;

$port = (int)($argv[1] ?? 0);
$basePath = $argv[2] ?? '';
if ($port === 0 || $basePath === '') {
    fwrite(STDERR, "usage: rate_limit_server.php <port> <basePath>\n");
    exit(2);
}

$app = new \Tina4\App(basePath: $basePath);
Router::get('/ping', static fn(Request $request, Response $response) => $response->json(['pong' => true]));
$app->run('127.0.0.1', $port);
