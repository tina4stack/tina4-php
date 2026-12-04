<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


declare(strict_types=1);

namespace Tina4;

/**
 * The two shell-string idioms that differ between /bin/sh and cmd.exe.
 *
 * shell_exec()/exec() hand a string to /bin/sh on POSIX and to cmd.exe on
 * Windows, and two idioms the framework leaned on are POSIX-only:
 *
 *   - `2>/dev/null`: cmd.exe reads it as a redirect to a `\dev\null` file, which
 *     fails BEFORE the command runs, so the command silently never happens and
 *     its output reads as empty (e.g. "not a git repository").
 *   - `cd DIR && ...`: cmd.exe's `cd` does not change DRIVE without `/d`, so a
 *     project on D: run from C: executed the command in the wrong directory.
 */
final class Shell
{
    private static function isWindows(): bool
    {
        return PHP_OS_FAMILY === 'Windows';
    }

    /** The null device: `NUL` on Windows, `/dev/null` elsewhere. */
    public static function nullDevice(): string
    {
        return self::isWindows() ? 'NUL' : '/dev/null';
    }

    /** A redirect that discards stderr, in the running shell's syntax. */
    public static function discardStderr(): string
    {
        return '2>' . self::nullDevice();
    }

    /**
     * `$command` run with `$directory` as its working directory, as one shell
     * string: `cd /d "dir" && cmd` on Windows, `cd 'dir' && cmd` elsewhere.
     */
    public static function inDirectory(string $directory, string $command): string
    {
        return 'cd ' . (self::isWindows() ? '/d ' : '') . escapeshellarg($directory) . ' && ' . $command;
    }
}
