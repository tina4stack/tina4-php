<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Tina4\Shell;

/**
 * Tina4\Shell builds shell strings that run under /bin/sh AND cmd.exe.
 *
 * Every case runs a REAL shell (shell_exec) on whatever OS the suite is on, so
 * on Windows it proves the cmd.exe spelling and on Linux the POSIX one. The bug
 * it locks in: DevAdmin and the MCP git tools used `2>/dev/null`, which cmd.exe
 * cannot open, so the git command never ran and every project read as "not a
 * git repository"; and `cd DIR &&` without `/d` stayed on the wrong drive.
 */
final class ShellTest extends TestCase
{
    /** A php -r command line. Use single quotes in $code: cmd.exe escapeshellarg() blanks double quotes. */
    private static function php(string $code): string
    {
        return escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code);
    }

    public function testDiscardStderrStillRunsTheCommandAndKeepsStdout(): void
    {
        $out = shell_exec(self::php("fwrite(STDERR, 'noise'); echo 'signal';") . ' ' . Shell::discardStderr());

        $this->assertSame('signal', trim((string)$out), 'the command must run, with only stderr discarded');
    }

    public function testThePosixSpellingIsWhatBrokeOnWindows(): void
    {
        // The negative control: the literal old idiom, on this host's shell.
        $out = shell_exec(self::php("echo 'signal';") . ' 2>/dev/null');
        if (PHP_OS_FAMILY === 'Windows') {
            $this->assertNotSame('signal', trim((string)$out), 'cmd.exe cannot open /dev/null, so the command never runs');
        } else {
            $this->assertSame('signal', trim((string)$out));
        }
    }

    public function testNullDeviceIsWritable(): void
    {
        $handle = fopen(Shell::nullDevice(), 'w');
        $this->assertIsResource($handle);
        $this->assertSame(4, fwrite($handle, 'gone'));
        fclose($handle);
    }

    public function testInDirectoryRunsTheCommandThere(): void
    {
        $dir = \TempPath::dir('tina4_shell_cwd_');
        $out = shell_exec(Shell::inDirectory($dir, self::php('echo getcwd();')));

        $this->assertSame(realpath($dir), realpath(trim((string)$out)));
    }

    public function testInDirectoryChangesDriveOnWindows(): void
    {
        // The cross-drive case only exists where there is more than one drive;
        // on POSIX (one root) the same assertion runs against the temp dir.
        $dir = \TempPath::dir('tina4_shell_drive_');
        $start = getcwd();
        if (PHP_OS_FAMILY === 'Windows') {
            foreach (range('C', 'Z') as $letter) {
                if (strcasecmp($letter, $dir[0]) !== 0 && is_dir($letter . ':\\')) {
                    chdir($letter . ':\\');
                    break;
                }
            }
        }
        try {
            $out = shell_exec(Shell::inDirectory($dir, self::php('echo getcwd();')));
        } finally {
            chdir($start);
        }

        $this->assertSame(realpath($dir), realpath(trim((string)$out)));
    }
}
