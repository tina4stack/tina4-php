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
 * A hand-built child environment that still lets the child run on Windows.
 *
 * Tests build a MINIMAL environment on purpose (so no stray TINA4_* from the
 * runner leaks into the child). On Linux that is enough. On Windows a process
 * without SystemRoot cannot even initialise Winsock (WSAEPROVIDERFAILEDINIT), so
 * a child server never binds, and one without TEMP/TMP writes its temp files
 * into C:\Windows. platform() supplies ONLY those OS plumbing variables, never a
 * Tina4 setting, so the test's isolation is unchanged.
 */
final class ChildEnv
{
    /** OS plumbing a Windows process needs; none of them is a Tina4 setting. */
    private const WINDOWS_ESSENTIALS = [
        'SystemRoot', 'SystemDrive', 'WINDIR', 'COMSPEC', 'PATHEXT', 'TEMP', 'TMP',
    ];

    /**
     * The Windows plumbing variables from this process's environment, or []
     * off Windows. Spread it into a hand-built env:
     * `[...\ChildEnv::platform(), 'PATH' => ..., 'TINA4_X' => ...]`.
     *
     * @return array<string, string>
     */
    public static function platform(): array
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return [];
        }
        $env = [];
        foreach (self::WINDOWS_ESSENTIALS as $name) {
            $value = getenv($name);
            if ($value !== false) {
                $env[$name] = $value;
            }
        }

        return $env;
    }
}
