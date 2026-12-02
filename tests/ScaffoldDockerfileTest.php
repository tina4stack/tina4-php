<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

use PHPUnit\Framework\TestCase;

/**
 * The Dockerfile `tina4php init` writes must match the base image's rules.
 * No mocks: the real bin/tina4php runs as a subprocess and its output is read.
 *
 *  - NTS image, never `-cli-`: from PHP 8.6 the `-cli-` tag is the thread-safe
 *    build, and tina4 serve forks per request, so ZTS buys nothing.
 *  - mbstring is built (the 8.6 images no longer bundle it).
 *  - TINA4_OVERRIDE_CLIENT=true: without it the server prints "Tina4 must be
 *    started with the tina4 CLI" and the container exits 1 (found booting the
 *    generated image; the base image already sets it).
 */
class ScaffoldDockerfileTest extends TestCase
{
    private string $dir;
    private string $dockerfile = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/tina4-scaffold-' . getmypid() . '-' . uniqid();
        mkdir($this->dir, 0755, true);
        $bin = realpath(__DIR__ . '/../bin/tina4php');
        $this->assertNotFalse($bin, 'bin/tina4php not found');
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($bin) . ' init ' . escapeshellarg($this->dir) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertFileExists($this->dir . '/Dockerfile');
        $this->dockerfile = file_get_contents($this->dir . '/Dockerfile');
    }

    protected function tearDown(): void
    {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->dir);
    }

    public function testBothStagesUseTheNtsAlpineImage(): void
    {
        preg_match_all('/^FROM\s+(\S+)/mi', $this->dockerfile, $m);
        $this->assertCount(2, $m[1]);
        foreach ($m[1] as $image) {
            $this->assertMatchesRegularExpression('/^php:8\.6-nts-alpine\d/', $image);
            $this->assertStringNotContainsString('-cli', $image);
        }
    }

    public function testMbstringIsInstalledInBothStages(): void
    {
        $this->assertSame(2, preg_match_all('/install-php-extensions[^\n]*\bmbstring\b/', $this->dockerfile));
    }

    public function testContainerCanBootWithoutTheTina4Cli(): void
    {
        $this->assertStringContainsString('ENV TINA4_OVERRIDE_CLIENT=true', $this->dockerfile);
    }
}
