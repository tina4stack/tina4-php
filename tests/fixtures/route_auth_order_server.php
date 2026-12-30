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
 * Fixture for RouteAuthLastCallWinsTest: a real App on Tina4's own socket
 * server, with routes that chain ->noAuth() and ->secure() in both orders.
 * The last of the two calls decides whether the route needs a token.
 *
 * Usage:
 *   php route_auth_order_server.php <port>
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Tina4\GraphQL;
use Tina4\Request;
use Tina4\Response;
use Tina4\Router;

$port = (int)($argv[1] ?? 0);
if ($port === 0) {
    fwrite(STDERR, "usage: route_auth_order_server.php <port>\n");
    exit(2);
}

$ok = fn(Request $request, Response $response) => $response(['ok' => true]);

// A write route is protected by default; a read route is public by default.
// Each is chained both ways round.
Router::post('/order/post/noauth-secure', $ok)->noAuth()->secure();
Router::post('/order/post/secure-noauth', $ok)->secure()->noAuth();
Router::get('/order/get/noauth-secure', $ok)->noAuth()->secure();
Router::get('/order/get/secure-noauth', $ok)->secure()->noAuth();

// any() registers one route per method; the chain reaches every one of them.
Router::any('/order/any/noauth-secure', $ok)->noAuth()->secure();
Router::any('/order/any/secure-noauth', $ok)->secure()->noAuth();

// A role guard needs a token whatever order ->noAuth() is chained in.
Router::get('/order/role-noauth', $ok)->role('admin')->noAuth();

// The built-in GraphQL route is public until ->secure() is chained on it.
$gql = new GraphQL();
$gql->addQuery('ping', [], 'String', fn() => 'pong');
// The route hands the resolver the request, so the verified caller is on it.
$gql->addQuery('caller', [], 'String', fn($root, $args, $context) => $context['request']->user['sub'] ?? null);
$gql->register('/order/graphql/public');
$gql->register('/order/graphql/secure')->secure();
$gql->register('/order/graphql/reopened')->secure()->noAuth();

$app = new \Tina4\App(basePath: sys_get_temp_dir() . '/authorder-app-' . $port);
$app->run('127.0.0.1', $port);
