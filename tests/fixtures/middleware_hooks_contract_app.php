<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * A real Tina4 app for MiddlewareHooksContractTest (ADR-0123).
 *
 * usage: php middleware_hooks_contract_app.php <port> <basePath> <global|route|fine>
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Tina4\Middleware;
use Tina4\Router;

/** Reads like a guard, but a hook has to be static. */
class HookContractGuard
{
    public function beforeCheck($request, $response)
    {
        return $response->json(['error' => 'no'], 403);
    }
}

class HookContractOnlyBefore
{
    public static function beforeCheck($request, $response): mixed
    {
        return null;
    }
}

class HookContractOnlyAfter
{
    public static function afterCheck($request, $response): mixed
    {
        $response->header('X-After', 'ran');
        return null;
    }
}

class HookContractInherits extends HookContractOnlyAfter
{
}

[, $port, $basePath, $mode] = $argv;
$page = fn($request, $response) => $response('the page');

Router::get('/fine', fn($request, $response) => $response('fine'))->middleware([
    HookContractOnlyBefore::class,
    HookContractInherits::class,
    fn($request, $response, $next) => $next($request, $response),
    'ResponseCache:1',
]);
Router::get('/attach', function ($request, $response) use ($page) {
    Router::get('/late', $page)->middleware([HookContractGuard::class]);
    return $response('attached');
});
if ($mode === 'global') {
    Middleware::use(HookContractGuard::class);
}
if ($mode === 'route') {
    Router::get('/admin', $page)->middleware([HookContractGuard::class]);
}

(new \Tina4\App(basePath: $basePath))->run('127.0.0.1', (int) $port);
