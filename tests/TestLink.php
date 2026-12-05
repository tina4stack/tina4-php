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

use PHPUnit\Framework\Assert;

/**
 * Real filesystem links for tests, on every OS.
 *
 * symlink() is enough on Linux and macOS. On Windows it is not: PHP calls
 * CreateSymbolicLinkW WITHOUT SYMBOLIC_LINK_FLAG_ALLOW_UNPRIVILEGED_CREATE and
 * refuses a target that does not exist yet (php-src win32/ioutil.c, PHP 8.4), so
 * outside an elevated shell it fails with "Permission denied" even when Windows
 * Developer Mode allows unprivileged links, and it can never make a dangling
 * link. `mklink` passes that flag and takes any target, so it is the fallback.
 *
 * A host that can make neither (Windows without Developer Mode and without the
 * SeCreateSymbolicLinkPrivilege) skips with the machine-readable tag
 * [needs:symlink-privilege]; Linux CI always supplies it. Never a silent pass.
 */
final class TestLink
{
    /**
     * Create a symbolic link at $link pointing at $target (which may not exist).
     *
     * @param bool|null $directory whether the target is a directory; null = look
     */
    public static function symlink(string $target, string $link, ?bool $directory = null): void
    {
        if (@symlink($target, $link)) {
            return;
        }
        $why = error_get_last()['message'] ?? 'unknown error';

        if (PHP_OS_FAMILY === 'Windows') {
            $directory ??= is_dir($target);
            // mklink wants backslashes; a relative target stays relative to the link.
            $cmd = 'mklink ' . ($directory ? '/D ' : '')
                . '"' . str_replace('/', '\\', $link) . '" "' . str_replace('/', '\\', $target) . '" 2>&1';
            exec($cmd, $out, $rc);
            if ($rc === 0 && is_link($link)) {
                return;
            }
            $why .= '; mklink: ' . trim(implode(' ', $out));
        }

        Assert::markTestSkipped(
            "[needs:symlink-privilege] this host cannot create a symbolic link ({$why}). "
            . 'On Windows enable Developer Mode or run elevated; Linux CI always can.'
        );
    }

    /**
     * Make $link a directory that resolves to $target, for a test that only
     * needs a shared directory (e.g. a project's vendor/), not a symlink per se.
     *
     * Windows gets a directory junction, which needs no privilege at all.
     */
    public static function directory(string $target, string $link): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            if (!symlink($target, $link)) {
                throw new \RuntimeException("could not link {$link} -> {$target}");
            }
            return;
        }
        $cmd = 'mklink /J "' . str_replace('/', '\\', $link) . '" "' . str_replace('/', '\\', $target) . '" 2>&1';
        exec($cmd, $out, $rc);
        if ($rc !== 0 || !file_exists($link)) {
            throw new \RuntimeException("could not junction {$link} -> {$target}: " . implode(' ', $out));
        }
    }

    /**
     * Remove a link made by symlink() or directory() WITHOUT touching its target.
     *
     * A Windows junction or directory symlink reports neither is_link() nor
     * is_dir() to PHP and unlink() refuses it; rmdir() removes the link alone.
     * Never recurse into a link: that deletes the real target (e.g. vendor/).
     */
    public static function remove(string $link): void
    {
        if (@unlink($link)) {
            return;
        }
        @rmdir($link);
    }
}
