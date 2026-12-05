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

    /**
     * Run a program with an argument list and no shell in between.
     *
     * Each element of `$argv` reaches the program as exactly one argument, so
     * a value taken from a request (a package name, a scaffold name) is never
     * parsed by /bin/sh or cmd.exe: `&`, `;`, `|`, quotes and newlines in it
     * are just characters. stdin is the null device, so a child that would
     * prompt reads EOF instead of waiting; stderr is merged into stdout.
     *
     * @param list<string> $argv program first, then its arguments
     * @return array{output: string, exit: int} exit is -1 when it could not start
     */
    public static function run(array $argv, ?string $cwd = null): array
    {
        $descriptors = [
            0 => ['file', self::nullDevice(), 'r'],
            1 => ['pipe', 'w'],
            2 => ['redirect', 1],
        ];
        $proc = @proc_open(array_values($argv), $descriptors, $pipes, $cwd);
        if (!is_resource($proc)) {
            return ['output' => 'could not start ' . ($argv[0] ?? ''), 'exit' => -1];
        }
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return ['output' => $output, 'exit' => proc_close($proc)];
    }

    /**
     * The PHP interpreter to start a child script with: this one when it is
     * the CLI (or the built-in server's), else `php` from PATH.
     */
    public static function php(): string
    {
        return in_array(PHP_SAPI, ['cli', 'cli-server', 'phpdbg'], true) && PHP_BINARY !== ''
            ? PHP_BINARY
            : 'php';
    }

    /**
     * The argv prefix that starts Composer without a shell.
     *
     * POSIX: `composer` (execvp searches PATH). Windows: CreateProcess finds
     * only .exe files and runs a .bat through cmd.exe, so prefer the
     * composer.phar that Composer's installer puts on PATH and run it with
     * PHP; fall back to a composer.exe, then to `composer`.
     *
     * @return list<string>
     */
    public static function composer(): array
    {
        if (!self::isWindows()) {
            return ['composer'];
        }
        $dirs = array_filter(explode(PATH_SEPARATOR, (string) getenv('PATH')), 'strlen');
        foreach (['composer.phar', 'composer.exe'] as $file) {
            foreach ($dirs as $dir) {
                $path = rtrim($dir, '\/') . DIRECTORY_SEPARATOR . $file;
                if (is_file($path)) {
                    return $file === 'composer.phar' ? [self::php(), $path] : [$path];
                }
            }
        }
        return ['composer'];
    }
}
