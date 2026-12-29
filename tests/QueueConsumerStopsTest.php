<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

use PHPUnit\Framework\TestCase;
use Tina4\ServiceContext;
use Tina4\ServiceRunner;

/**
 * The consumer `generate queue` writes takes jobs until its service stops.
 *
 * No doubles: the REAL generator writes the consumer, the test fills its
 * AI-FILL stub the way a developer edits the file, and the consumer runs on the
 * REAL ServiceRunner against the REAL file-backed Queue. Before the fix it
 * handed Queue::process() a closure typed `array $job` while process() passes a
 * Job, so every job was nacked; process() also returns once the queue is empty,
 * so the daemon ended after one pass; and the context's `running` was a plain
 * true that nothing changed, so a handler had no way to see a stop.
 *
 * A daemon started by name runs inline (start() blocks until the handler
 * returns), so the scenario runs in a child php process with a deadline: a
 * consumer that ignores the stop is ended by the parent, by its own PID, and
 * the case fails instead of hanging the suite.
 *
 * Mirrors tina4-python tests/test_cli_generate.py
 * TestQueueGenerator::test_consumer_handles_a_job_then_stops_with_the_runner.
 */
class QueueConsumerStopsTest extends TestCase
{
    private static string $bin;
    private static string $autoload;
    private string $origCwd;
    private string $tempDir;

    public static function setUpBeforeClass(): void
    {
        self::$bin = realpath(__DIR__ . '/../bin/tina4php');
        self::$autoload = realpath(__DIR__ . '/../vendor/autoload.php');
    }

    protected function setUp(): void
    {
        $this->origCwd = getcwd();
        $this->tempDir = sys_get_temp_dir() . '/tina4-qconsumer-' . getmypid() . '-' . uniqid();
        mkdir($this->tempDir, 0755, true);
        chdir($this->tempDir);
        ServiceRunner::reset();
    }

    protected function tearDown(): void
    {
        ServiceRunner::reset();
        chdir($this->origCwd);
        $this->removeTree($this->tempDir);
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        ) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }

    private function generate(string $args): string
    {
        return (string)shell_exec('php ' . escapeshellarg(self::$bin) . ' generate ' . $args . ' 2>&1');
    }

    public function testNextStepsNameTheTopicNotTheFileSlug(): void
    {
        $out = $this->generate('queue send-email');
        $this->assertStringContainsString('tina4php queue work send-email', $out);
        $this->assertStringContainsString('tina4php queue stats send-email', $out);
        $this->assertStringNotContainsString('queue work send_email', $out);
        $this->assertFileExists($this->tempDir . '/src/services/send_email_consumer.php');
    }

    public function testContextRunningFollowsTheRunnersStopState(): void
    {
        $ctx = ServiceRunner::createContext('live-running', 1000);
        $this->assertInstanceOf(ServiceContext::class, $ctx);
        $this->assertSame('live-running', $ctx->name);
        $this->assertSame(1000, $ctx->lastRun);
        $this->assertTrue($ctx->running);
        $this->assertTrue(isset($ctx->running));

        ServiceRunner::shutdown();
        $this->assertFalse($ctx->running, 'running must read the stop state live');

        ServiceRunner::reset();
        $this->assertTrue($ctx->running);

        $ctx->running = false;   // a handler ending itself
        $this->assertFalse($ctx->running);

        $ctx->custom = 'kept';   // handlers could add properties to the old plain object
        $this->assertSame('kept', $ctx->custom);
    }

    public function testConsumerHandlesJobsUntilTheServiceStops(): void
    {
        $this->generate('queue send-email');
        $path = $this->tempDir . '/src/services/send_email_consumer.php';
        $src = file_get_contents($path);
        $this->assertSame(1, preg_match('/^\s*throw new \\\\?RuntimeException\(.*$/m', $src, $stub));
        // Fill the AI-FILL body the way a developer does: edit the generated file.
        // It records the payload and, after the first job, stops the service.
        $fill = '    file_put_contents(__DIR__ . "/../../seen.jsonl", json_encode($data) . "\n", FILE_APPEND);' . "\n"
            . '    \Tina4\ServiceRunner::shutdown();';
        file_put_contents($path, str_replace($stub[0], $fill, $src));

        $child = $this->tempDir . '/run_consumer.php';
        file_put_contents($child, '<?php
require ' . var_export(self::$autoload, true) . ';
chdir(' . var_export($this->tempDir, true) . ');
$desc = require ' . var_export($path, true) . ';
$q = new \Tina4\Queue(topic: "send-email");
$q->push(["to" => "first@b.c"]);
$q->push(["to" => "second@b.c"]);
\Tina4\ServiceRunner::setPidDir(' . var_export($this->tempDir . '/pids', true) . ');
\Tina4\ServiceRunner::register($desc["name"], $desc["handler"], ["daemon" => true]);
\Tina4\ServiceRunner::start($desc["name"]);   // inline: returns when the handler does
echo json_encode(["pending" => $q->size("pending"), "returned" => true]), "\n";
');

        $outFile = $this->tempDir . '/child.out';
        $errFile = $this->tempDir . '/child.err';
        $proc = proc_open(
            [PHP_BINARY, $child],
            [1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'w']],
            $pipes,
            $this->tempDir
        );
        $this->assertIsResource($proc);
        $deadline = microtime(true) + 20;
        while (proc_get_status($proc)['running'] && microtime(true) < $deadline) {
            usleep(50000);
        }
        $timedOut = proc_get_status($proc)['running'];
        if ($timedOut) {
            // Only the child this test started, through its own process handle.
            proc_terminate($proc, 9);
        }
        proc_close($proc);
        $out = (string)file_get_contents($outFile);
        $err = (string)file_get_contents($errFile);

        $this->assertFalse($timedOut, "the consumer kept polling after the service stopped\n" . $err);
        $seenFile = $this->tempDir . '/seen.jsonl';
        $seen = is_file($seenFile) ? array_map('json_decode', file($seenFile, FILE_IGNORE_NEW_LINES)) : [];
        $this->assertEquals([(object)['to' => 'first@b.c']], $seen,
            "the consumer must hand the first job's payload to the handler, then stop\n" . $err);

        $lines = array_values(array_filter(explode("\n", trim($out)), fn($l) => str_starts_with($l, '{')));
        $result = json_decode((string)end($lines), true);
        $this->assertTrue($result['returned'] ?? false, "start() never returned\n" . $out . $err);
        $this->assertSame(1, $result['pending'], 'the job after the stop stays queued');
    }
}
