<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

namespace Tina4\Middleware;

use Tina4\Middleware;
use Tina4\MiddlewareConfigError;
use Tina4\Request;
use Tina4\Response;
use Tina4\Router;

/**
 * A middleware class without a hook never opens a route (ADR-0123).
 *
 * App::start() calls {@see assertAll()}; the dispatcher calls {@see refuse()} for
 * a class the boot did not see.
 */
class HookCheck
{
    /**
     * Whether the dispatcher finds any before* / after* hook on the class.
     *
     * @param string $class Fully-qualified class name
     */
    public static function hasHooks(string $class): bool
    {
        return Middleware::discoverMethods($class, 'before') !== [] || Middleware::discoverMethods($class, 'after') !== [];
    }

    /**
     * Refuse a middleware class that would never run, at boot (ADR-0123).
     *
     * A guard whose hook is misnamed, or not `public static`, is never called, so
     * the route it was attached to was served to everybody. Covers the global
     * middleware and every route's own. A name that resolves to no class keeps its
     * own rule: the request is refused ({@see Middleware::missing500()}).
     *
     * @throws MiddlewareConfigError Naming the class, where it is used and what it has
     */
    public static function assertAll(): void
    {
        $used = array_fill_keys(Middleware::getGlobal(), 'global') + Router::classMiddlewareInUse();
        foreach ($used as $class => $where) {
            if (class_exists($class) && !self::hasHooks($class)) {
                throw self::error($class, $where);
            }
        }
    }

    /**
     * The error for a class nothing would ever call, naming what it does have.
     *
     * @param string $class Fully-qualified class name
     * @param string $where The route it is attached to, or "global"; '' when unknown
     */
    private static function error(string $class, string $where = ''): MiddlewareConfigError
    {
        $found = array_slice(get_class_methods($class), 0, 5);
        return new MiddlewareConfigError(
            'Middleware ' . (new \ReflectionClass($class))->getShortName() . ($where === '' ? '' : " ({$where})")
            . ' has no public static before* or after* hook, so it would never run and would guard nothing. '
            . 'Name a hook such as beforeCheck'
            . ($found === [] ? '.' : '; its methods are: ' . implode(', ', $found) . '.')
        );
    }

    /**
     * Build the 500 for a class without a hook that the boot did not see: one
     * registered later, or dispatched without App::start(). It must not open the
     * route. Same log line and generic body as {@see Middleware::middleware500()}.
     *
     * @param Response     $response The response to build the 500 on
     * @param string       $class    The middleware class
     * @param Request|null $request  The request, for HTML/JSON negotiation
     */
    public static function refuse(Response $response, string $class, ?Request $request = null): Response
    {
        return Middleware::middleware500($response, $class, 'before*', self::error($class), $request);
    }
}
