<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


declare(strict_types=1);

// Global namespace, like FreePort and TestServer: this repo maps PSR-4
// Tina4\ -> Tina4/, so a Tina4\Tests\... class here would never autoload.
// tests/bootstrap.php requires this file, so every test can just use it.

/**
 * POSIX signal numbers for proc_terminate() / posix_kill() in tests.
 *
 * SIGTERM, SIGKILL and friends are defined by ext-pcntl, which Windows PHP does
 * not have, so `proc_terminate($p, SIGKILL)` died there with "Undefined constant"
 * before it could stop anything. proc_terminate() itself is portable (Windows
 * ignores the number and calls TerminateProcess), so the tests name the numbers
 * here. They are NOT defined as the global constants: the framework checks
 * defined('SIGTERM') to decide whether it can install signal handlers, and the
 * test process must not change that answer.
 */
final class PosixSignal
{
    public const HUP = 1;
    public const INT = 2;
    public const KILL = 9;
    public const TERM = 15;
}
