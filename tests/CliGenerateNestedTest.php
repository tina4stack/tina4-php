<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * `generate <what> reports/sales`: parent folders were never created, the
 * writer printed "Created ..." after a failed write and exited 0, and a route
 * could be left half-scaffolded. Mirror of tina4-nodejs test/cliGenerateNested.
 *
 * Contract (same in all four frameworks):
 *  - `generate route` takes a nested name (it is a URL path); folders are made
 *    and the co-emitted test (flattened name) is written and runs.
 *  - Every other generator refuses a nested name BEFORE writing anything.
 *  - Empty / . / .. segments, backslashes and colons are refused.
 *  - A generate that fails part-way rolls back: the tree is as before.
 *  - --dry-run reports a target that cannot be written.
 *
 * NO MOCKS: the real bin/tina4php in a real temp project, real tree diffs.
 */

use PHPUnit\Framework\TestCase;

class CliGenerateNestedTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/tina4-nested-' . getmypid() . '-' . uniqid();
        mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void
    {
        self::removeDir($this->dir);
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            @unlink($dir);
            return;
        }
        foreach (scandir($dir) as $item) {
            if ($item !== '.' && $item !== '..') {
                self::removeDir($dir . DIRECTORY_SEPARATOR . $item);
            }
        }
        @rmdir($dir);
    }

    /** @return array{0: int, 1: string, 2: string} [exit, stdout, stderr] */
    private function cli(string ...$args): array
    {
        $env = getenv();
        unset($env['PHPRC'], $env['PHP_INI_SCAN_DIR']);
        $env['TINA4_NO_BROWSER'] = 'true';
        $bin = realpath(__DIR__ . '/../bin/tina4php');
        $p = proc_open(array_merge([PHP_BINARY, $bin], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->dir, $env);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($p), (string)$out, (string)$err];
    }

    /** Every file and folder under the project, relative, sorted. */
    private function tree(string $rel = ''): array
    {
        $out = [];
        $items = scandir($this->dir . ($rel === '' ? '' : '/' . $rel));
        sort($items);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $r = $rel === '' ? $item : $rel . '/' . $item;
            $out[] = $r;
            if (is_dir($this->dir . '/' . $r)) {
                array_push($out, ...$this->tree($r));
            }
        }
        return $out;
    }

    public function testNestedRouteIsGenerated(): void
    {
        [$code, $out, $err] = $this->cli('generate', 'route', 'reports/sales');
        $this->assertSame(0, $code, $out . $err);
        $this->assertFileExists($this->dir . '/src/routes/reports/sales.php');
        $this->assertFileExists($this->dir . '/tests/ReportsSalesTest.php');
        $this->assertStringNotContainsString('Warning', $out . $err);
        $this->assertStringContainsString("Router::get(\"/reports/sales\"", file_get_contents($this->dir . '/src/routes/reports/sales.php'));
        $this->assertSame(0, $this->lint($this->dir . '/src/routes/reports/sales.php'));
        $this->assertSame(0, $this->lint($this->dir . '/tests/ReportsSalesTest.php'));
        $this->assertTrue($this->runEmitted('tests/ReportsSalesTest.php'), 'the co-emitted nested route test must pass');
    }

    public function testNestedRouteWithModelCoEmitsAValidFlattenedTest(): void
    {
        [$code, $out, $err] = $this->cli('generate', 'model', 'Sale');
        $this->assertSame(0, $code, $out . $err);
        [$code, $out, $err] = $this->cli('generate', 'route', 'reports/sales', '--model', 'Sale');
        $this->assertSame(0, $code, $out . $err);
        $test = $this->dir . '/tests/ReportsSalesTest.php';
        $this->assertFileExists($test);
        $this->assertSame(0, $this->lint($test));
        $this->assertStringContainsString('class ReportsSalesTest', file_get_contents($test));
        $this->assertStringContainsString("/../src/routes/reports/sales.php", file_get_contents($test));
        $this->assertTrue($this->runEmitted('tests/ReportsSalesTest.php'), 'the co-emitted secure-gate test must pass');
    }

    public function testFlatRouteIsUnchanged(): void
    {
        [$code, $out, $err] = $this->cli('generate', 'route', 'sales');
        $this->assertSame(0, $code, $out . $err);
        $this->assertFileExists($this->dir . '/src/routes/sales.php');
        $this->assertFileExists($this->dir . '/tests/SalesTest.php');
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function refusedProvider(): array
    {
        $cases = [];
        foreach ([
            ['model', 'reports/Sale'], ['crud', 'reports/Sale'], ['migration', 'reports/add_sale'],
            ['middleware', 'reports/Sale'], ['test', 'reports/sales'], ['form', 'reports/Sale'],
            ['view', 'reports/Sale'], ['service', 'reports/Sale'], ['validator', 'reports/Sale'],
            ['seeder', 'reports/Sale'],
        ] as [$what, $name]) {
            $cases["{$what} {$name}"] = [$what, $name];
        }
        return $cases;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedProvider')]
    public function testNestedNameIsRefusedForIdentifierGenerators(string $what, string $name): void
    {
        $before = $this->tree();
        [$code, $out, $err] = $this->cli('generate', $what, $name);
        $this->assertNotSame(0, $code, $out . $err);
        $text = $out . $err;
        $this->assertMatchesRegularExpression('/nested names .* are not supported/', $text);
        $this->assertStringContainsString('Nothing was written', $text);
        $this->assertSame($before, $this->tree());
    }

    /** @return array<string, array{0: string}> */
    public static function badRouteNameProvider(): array
    {
        $cases = [];
        foreach (['../escape', 'a/../b', 'a//b', 'a/', 'a\\b', 'C:/x'] as $bad) {
            $cases[$bad] = [$bad];
        }
        return $cases;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badRouteNameProvider')]
    public function testUnsafeRouteNamesAreRefused(string $bad): void
    {
        $before = $this->tree();
        [$code, $out, $err] = $this->cli('generate', 'route', $bad);
        $this->assertNotSame(0, $code, $out . $err);
        $this->assertSame($before, $this->tree());
    }

    public function testSlugGeneratorsStillTakeANestedName(): void
    {
        foreach ([
            ['queue', 'reports/sales', 'src/services/reports_sales_consumer.php'],
            ['websocket', 'reports/sales', 'src/routes/ws_reports_sales.php'],
            ['listener', 'reports/sales', 'src/listeners/reports_sales.php'],
        ] as [$what, $name, $file]) {
            [$code, $out, $err] = $this->cli('generate', $what, $name);
            $this->assertSame(0, $code, "{$what}: " . $out . $err);
            $this->assertFileExists($this->dir . '/' . $file, $what);
        }
    }

    public function testAFailurePartWayLeavesNothingBehind(): void
    {
        file_put_contents($this->dir . '/tests', 'a file where the tests folder should go');
        $before = $this->tree();
        [$code, $out, $err] = $this->cli('generate', 'route', 'reports/sales');
        $text = $out . $err;
        $this->assertNotSame(0, $code, $text);
        $this->assertStringContainsString('Nothing was written', $text);
        $this->assertStringNotContainsString('Created', $text);
        $this->assertSame($before, $this->tree());
        $this->assertDirectoryDoesNotExist($this->dir . '/src');
    }

    /**
     * A failure the dry run cannot foresee, because it only exists in the real
     * tree: `tests` cannot be created, so the route files land first and the
     * co-emitted test then fails. The generate must roll the route back, exit
     * non-zero and never claim "Created".
     */
    public function testAWriteFailureAfterEarlierWritesRollsBack(): void
    {
        $restore = $this->blockTestsFolder();
        try {
            $before = $this->tree();
            [$code, $out, $err] = $this->cli('generate', 'route', 'reports/sales');
            $text = $out . $err;
            $this->assertNotSame(0, $code, $text);
            $this->assertStringContainsString('Nothing was written', $text);
            $this->assertSame($before, $this->tree(), 'route files must be rolled back');
            $this->assertDirectoryDoesNotExist($this->dir . '/src');
        } finally {
            $restore();
        }
    }

    /**
     * Make `tests/` impossible to create, even for root (CI containers): POSIX
     * gets a symlink in its place that points under a file, Windows (no unprivileged symlinks) a
     * read-only existing folder. Returns the undo.
     */
    private function blockTestsFolder(): callable
    {
        $tests = $this->dir . '/tests';
        if (PHP_OS_FAMILY !== 'Windows') {
            // The link points UNDER a regular file, so no PHP version can create it
            // (a plain dangling link is created through by some versions).
            file_put_contents($this->dir . '/blocker', 'a file');
            // PHP's symlink() refuses a target under a file; ln does not.
            exec('ln -s ' . escapeshellarg($this->dir . '/blocker/tests') . ' ' . escapeshellarg($tests) . ' 2>&1', $o, $rc);
            $this->assertSame(0, $rc, 'ln -s failed: ' . implode(' ', $o));
            return fn() => @unlink($tests);
        }
        mkdir($tests);
        $user = (string)getenv('USERNAME');
        exec('icacls ' . escapeshellarg($tests) . ' /deny ' . escapeshellarg($user . ':(OI)(CI)(WD,AD)') . ' 2>&1');
        $undo = fn() => exec('icacls ' . escapeshellarg($tests) . ' /remove:d ' . escapeshellarg($user) . ' 2>&1');
        if (@file_put_contents($tests . '/.probe', 'x') !== false) {
            $undo();
            $this->fail('could not make tests/ read-only on this host');
        }
        return $undo;
    }

    public function testDryRunReportsAnUnwritableTarget(): void
    {
        file_put_contents($this->dir . '/tests', 'a file where the tests folder should go');
        $before = $this->tree();
        [$code, $out, $err] = $this->cli('generate', 'route', 'reports/sales', '--dry-run', '--json');
        $this->assertNotSame(0, $code, $out . $err);
        $this->assertSame($before, $this->tree());
    }

    public function testDryRunOfAGoodNestedRouteListsTheTestAndWritesNothing(): void
    {
        $before = $this->tree();
        [$code, $out, $err] = $this->cli('generate', 'route', 'reports/sales', '--dry-run', '--json');
        $this->assertSame(0, $code, $out . $err);
        $env = json_decode($out, true);
        $this->assertContains('tests/ReportsSalesTest.php', $env['resolution']['test_paths'] ?? []);
        $this->assertSame($before, $this->tree());
    }

    /** Run an emitted test with real phpunit (same invocation as CliGenerateCoemitsTest). */
    private function runEmitted(string $rel): bool
    {
        $cmd = escapeshellarg((string)realpath(__DIR__ . '/../vendor/bin/phpunit'))
            . ' --no-configuration --bootstrap ' . escapeshellarg((string)realpath(__DIR__ . '/bootstrap.php'))
            . ' ' . escapeshellarg($this->dir . '/' . $rel) . ' 2>&1';
        exec($cmd, $out, $code);
        return $code === 0;
    }

    private function lint(string $file): int
    {
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $o, $rc);
        return $rc;
    }
}
