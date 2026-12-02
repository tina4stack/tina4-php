<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Tina4\Database;

/**
 * The connect hooks of one Database (ADR-0110, tina4-python#337).
 *
 * A hook restores session state - SET search_path, set_config(...) - on a
 * connection. Database::addConnectHook() runs it on every open connection and
 * on each new one, and an adapter that replaces a connection the server
 * dropped replays every hook on the new connection before any statement runs
 * on it. One instance is shared by the Database and all its adapters, so a
 * hook added later reaches adapters that already exist.
 */
final class ConnectHooks
{
    /** @var list<callable(DatabaseAdapter): mixed> */
    private array $hooks = [];

    /**
     * @param callable(DatabaseAdapter): mixed $hook
     */
    public function add(callable $hook): void
    {
        $this->hooks[] = $hook;
    }

    /**
     * Run every hook on $adapter, in the order they were added. A hook that
     * throws stops the replay and the exception propagates; the adapter decides
     * what that means for its connection.
     */
    public function run(DatabaseAdapter $adapter): void
    {
        foreach ($this->hooks as $hook) {
            $hook($adapter);
        }
    }

    /**
     * Whether a statement that hit a dropped connection is run again, once, on
     * the new one. TINA4_DB_RECONNECT_RETRY=false turns the silent re-run off:
     * the connection still heals, but the caller sees the error, so an app that
     * keeps per-request session state can restore it first (ADR-0110).
     */
    public static function retryEnabled(): bool
    {
        return \Tina4\DotEnv::isTruthy(\Tina4\DotEnv::getEnv('TINA4_DB_RECONNECT_RETRY', 'true') ?? 'true');
    }
}
