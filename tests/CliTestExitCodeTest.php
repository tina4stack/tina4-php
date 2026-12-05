<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


/**
 * Tina4 — The Intelligent Native Application 4ramework
 * Copyright (c) 2026 Code Infinity
 * License: MPL-2.0 https://mozilla.org/MPL/2.0/
 */

use PHPUnit\Framework\TestCase;

/**
 * Pins the exit-code contract of `tina4php test` (PHP parity of python#96).
 *
 * Before the fix, the `test` case called passthru() WITHOUT capturing its
 * result code and then `break`ed, so `tina4php test` always exited 0 — a red
 * suite sailed past a `tina4php test || exit 1` CI gate. These tests spawn the
 * REAL bin/tina4php as a child process (no doubles) with cwd pointed at a temp
 * project, and assert the runner's exit code is propagated verbatim.
 *
 * The test_v3_smoke.php branch is used deliberately: it exercises the exact
 * passthru -> exit path with no phpunit bootstrap needed. The temp project has
 * no vendor/, so the CLI autoloads against THIS framework's vendor (its
 * autoload search falls through to the binary-relative path) — real boot, real
 * child spawn.
 */
class CliTestExitCodeTest extends TestCase
{
    private string $tmpDir;
    private string $binPath;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/tina4_cli_test_exit_' . uniqid();
        mkdir($this->tmpDir . '/tests', 0755, true);
        $this->binPath = realpath(__DIR__ . '/../bin/tina4php');
        $this->assertNotFalse($this->binPath, 'bin/tina4php not found');
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        // The vendor link goes first, by name: a Windows junction answers
        // false to both is_link() and is_dir(), so the loop below cannot tell.
        \TestLink::remove($dir . '/vendor');
        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            // A symlink to a directory reports is_dir() === true; recursing into
            // it would delete the REAL target (e.g. the repo's vendor/ that the
            // phpunit-branch tests symlink in). Always unlink the link itself.
            if (is_link($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                $this->removeDir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }

    /**
     * Write the temp project's tests/test_v3_smoke.php with the given body.
     */
    private function writeSmokeTest(string $body): void
    {
        file_put_contents($this->tmpDir . '/tests/test_v3_smoke.php', "<?php\n" . $body . "\n");
    }

    /**
     * Spawn the real `bin/tina4php test` with cwd = the temp project and
     * return [exitCode, combinedOutput]. Uses proc_open so we read the true
     * child exit code (proc_close's return value).
     */
    private function runCli(): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $cmd = [PHP_BINARY, $this->binPath, 'test'];
        $proc = proc_open($cmd, $descriptors, $pipes, $this->tmpDir);
        $this->assertIsResource($proc, 'failed to spawn CLI');

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        return [$exitCode, $stdout . $stderr];
    }

    /**
     * NEGATIVE case — a failing smoke test must yield a non-zero exit code.
     * This is the case that fails against the pre-fix CLI (which exited 0).
     *
     * Superseded by feature 132 (inline testing, ADR-backed
     * inlinetesting_contract.json, ratified 2026-08-11, INLINE-DEC-01): `test`
     * now runs TWO stages — inline @tests discovery, then the external smoke/
     * PHPUnit runner — and FOLDS both outcomes into one process exit code: 0
     * when everything passed, non-zero otherwise. The exact numeric code a
     * single external runner exited with is no longer verbatim-propagated
     * (there is no longer one sub-process whose code could be), so exit(3)
     * here proves only that a specific non-zero code still yields SOME
     * non-zero code, matching "tina4 test exits non zero when the inline test
     * fails" in the shared fixture.
     */
    public function testCliPropagatesNonZeroWhenTestsFail(): void
    {
        $this->writeSmokeTest('echo "smoke: FAIL\n"; exit(3);');

        [$exitCode, $output] = $this->runCli();

        $this->assertNotSame(0, $exitCode, 'CLI must exit non-zero when the runner fails; output was: ' . $output);
    }

    /**
     * POSITIVE case — a passing smoke test must exit 0.
     */
    public function testCliExitsZeroWhenTestsPass(): void
    {
        $this->writeSmokeTest('echo "smoke: OK\n"; exit(0);');

        [$exitCode, $output] = $this->runCli();

        $this->assertSame(0, $exitCode, 'CLI must exit 0 when the runner passes; output was: ' . $output);
    }

    /**
     * A missing test runner is itself a failure: a CI gate must exit non-zero
     * when it cannot run the tests, never silently pass.
     *
     * Message text updated for feature 132 (inline testing, 2026-08-12,
     * commit e797e9b1): the old single-stage "No test runner found. Install
     * phpunit or create tests/test_v3_smoke.php" became "No tests found..."
     * once the CLI also checks for inline @tests before falling through to
     * the external smoke/PHPUnit runners.
     */
    public function testCliExitsNonZeroWhenNoRunnerFound(): void
    {
        // Temp project has no tests/test_v3_smoke.php and no vendor/bin/phpunit.
        [$exitCode, $output] = $this->runCli();

        $this->assertNotSame(0, $exitCode, 'CLI must exit non-zero when no test runner is found; output was: ' . $output);
        $this->assertStringContainsString('No tests found', $output);
    }

    /**
     * Turn the temp project into one whose `test` command takes the PHPUnit
     * elseif branch ($cwd/vendor/bin/phpunit), running the REAL PHPUnit (no
     * mock): symlink this framework's vendor in, drop a minimal phpunit.xml,
     * and write one $passing (or failing) PHPUnit test into $tmp/tests. No
     * tests/test_v3_smoke.php exists, so the smoke branch is skipped.
     *
     * This guards the flag fix: with the PHPUnit-removed `--verbose` present,
     * PHPUnit exits 2 even on a green suite, so the propagated code turned a
     * passing run into a false failure. `--colors=always` keeps it at 0.
     */
    private function makePhpunitProject(bool $passing): void
    {
        \TestLink::directory(dirname(__DIR__) . '/vendor', $this->tmpDir . '/vendor');

        file_put_contents(
            $this->tmpDir . '/phpunit.xml',
            '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"' . "\n"
            . '         colors="true" cacheDirectory=".phpunit.cache">' . "\n"
            . '    <testsuites>' . "\n"
            . '        <testsuite name="temp"><directory>tests</directory></testsuite>' . "\n"
            . '    </testsuites>' . "\n"
            . '</phpunit>' . "\n"
        );

        $assertion = $passing ? 'assertTrue(true)' : 'assertTrue(false)';
        file_put_contents(
            $this->tmpDir . '/tests/SampleProjectTest.php',
            "<?php\n"
            . "use PHPUnit\\Framework\\TestCase;\n"
            . "class SampleProjectTest extends TestCase {\n"
            . "    public function testSample(): void { \$this->{$assertion}; }\n"
            . "}\n"
        );
    }

    /**
     * POSITIVE (phpunit branch) — a green PHPUnit suite must exit 0. This is
     * the case that goes RED with the old `--verbose` flag (PHPUnit exit 2),
     * so it genuinely locks in the flag fix.
     */
    public function testPhpunitBranchExitsZeroWhenSuitePasses(): void
    {
        $this->makePhpunitProject(true);

        [$exitCode, $output] = $this->runCli();

        $this->assertSame(0, $exitCode, 'CLI must exit 0 when the PHPUnit suite passes; output was: ' . $output);
        $this->assertStringContainsString('OK', $output);
    }

    /**
     * NEGATIVE (phpunit branch) — a red PHPUnit suite must propagate non-zero.
     */
    public function testPhpunitBranchExitsNonZeroWhenSuiteFails(): void
    {
        $this->makePhpunitProject(false);

        [$exitCode, $output] = $this->runCli();

        $this->assertNotSame(0, $exitCode, 'CLI must exit non-zero when the PHPUnit suite fails; output was: ' . $output);
        $this->assertStringContainsString('FAILURES', $output);
    }
}
