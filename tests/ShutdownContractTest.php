<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

/**
 * Graceful shutdown contract (Feature 39, ADR-0047 as accepted 2026-12-08).
 *
 * The PHP runner for tina4-documentation/plan/v3/fixtures/shutdown_contract.json
 * (a byte-identical copy lives in tests/fixtures/).
 *
 * No mocks, nothing patched:
 *
 *   - budget and coordinator cases drive the real ShutdownBudget and a real
 *     ShutdownCoordinator; hooks and closeables are real closures that record
 *     their own calls, and the log sink is a real closure that keeps each line;
 *   - process cases boot the real App on the real socket server in a child
 *     process (tests/fixtures/shutdown_contract_server.php), hold a real
 *     request open over a real TCP socket, and deliver a real signal to the
 *     exact server pid: POSIX SIGTERM, or on Windows the real CTRL_BREAK_EVENT
 *     a console or service manager sends, which runs the same shutdown. The
 *     worker-pool cases signal the PRIMARY pid only. The process group is
 *     killed only in the unconditional teardown.
 *
 * SD-H08 an_async_hook_is_awaited_before_resources_close applies to Python and
 * Node only (fixture applies_to): PHP has no async hooks, so it is not run here
 * and is not a skip.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\App;
use Tina4\ShutdownBudget;
use Tina4\ShutdownConfigError;
use Tina4\ShutdownCoordinator;
use Tina4\ShutdownHandle;
use Tina4\ShutdownLifecycle;

class ShutdownContractTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/fixtures/shutdown_contract.json';

    private const SERVER = __DIR__ . '/fixtures/shutdown_contract_server.php';

    private const SKIP_NO_POOL = '[needs:os=posix] the worker pool needs pcntl_fork() and a real SIGTERM to one '
        . 'pid, which Windows does not have';

    /** @var array<string, mixed>|null */
    private static ?array $fixture = null;

    /** @var array<string, array<string, mixed>> */
    private static array $cases = [];

    /** @var list<array{string, string}> Lines the coordinator under test logged. */
    private array $logged = [];

    /** @var resource|null */
    private $process = null;

    private int $pid = 0;

    private int $port = 0;

    private string $dir = '';

    private string $logFile = '';

    /** @var array<string, mixed>|null */
    private ?array $finalStatus = null;

    public static function setUpBeforeClass(): void
    {
        self::$fixture = json_decode((string)file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);
        self::$cases = [];
        foreach (self::$fixture['invariants'] as $invariant) {
            foreach ($invariant['cases'] as $case) {
                self::$cases[$case['id']] = $case;
            }
        }
    }

    protected function tearDown(): void
    {
        $this->reap();
        if ($this->dir !== '' && is_dir($this->dir)) {
            foreach (glob($this->dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->dir);
        }
        $this->dir = '';
    }

    public function testEveryFixtureCaseIsCarriedByThisRunner(): void
    {
        $source = (string)file_get_contents(__FILE__);
        $missing = [];
        foreach (self::$cases as $id => $case) {
            if (!in_array('php', $case['applies_to'] ?? ['php'], true)) {
                continue;
            }
            $method = 'test' . str_replace(' ', '', ucwords(str_replace('_', ' ', $case['name'])));
            if (!str_contains($source, $id) || !str_contains($source, "function {$method}(")) {
                $missing[] = "{$id} ({$method})";
            }
        }

        $this->assertSame([], $missing, 'fixture cases with no test in this runner');
        $this->assertSame(1, self::$fixture['version']);
        $this->assertCount(42, self::$cases);
    }

    // ════════════════════════════════════════════════════════════════════════
    // budget-split
    // ════════════════════════════════════════════════════════════════════════

    private function assertBudgetCase(string $id): void
    {
        $case = self::$cases[$id];
        $budget = ShutdownBudget::resolve($case['given']['raw']);
        $then = $case['then'];
        if (array_key_exists('drain_whole_seconds', $then)) {
            $this->assertSame($then['drain_whole_seconds'], $budget->drainWholeSeconds());
            return;
        }
        $tolerance = self::$fixture['constants']['budget_float_tolerance'];
        $this->assertEqualsWithDelta($then['timeout_seconds'], $budget->timeoutSeconds, $tolerance);
        $this->assertEqualsWithDelta($then['reserve_seconds'], $budget->reserveSeconds, $tolerance);
        $this->assertEqualsWithDelta($then['drain_seconds'], $budget->drainSeconds, $tolerance);
    }

    /** SD-T01 */
    public function testBudgetUnsetSelects30Seconds(): void
    {
        $this->assertBudgetCase('SD-T01');
    }

    /** SD-T02 */
    public function testBudgetBlankSelects30Seconds(): void
    {
        $this->assertBudgetCase('SD-T02');
    }

    /** SD-T03 */
    public function testBudgetReserveIsAQuarterBelow20Seconds(): void
    {
        $this->assertBudgetCase('SD-T03');
    }

    /** SD-T04 */
    public function testBudgetReserveCapsAt5Seconds(): void
    {
        $this->assertBudgetCase('SD-T04');
    }

    /** SD-T05 */
    public function testBudgetReserveMeetsTheCapAt20Seconds(): void
    {
        $this->assertBudgetCase('SD-T05');
    }

    /** SD-T06 */
    public function testBudgetAcceptsFractionalSeconds(): void
    {
        $this->assertBudgetCase('SD-T06');
    }

    /** SD-T07 */
    public function testBudgetTrimsSurroundingWhitespace(): void
    {
        $this->assertBudgetCase('SD-T07');
    }

    /** SD-T08 */
    public function testDrainWholeSecondsRoundsUp(): void
    {
        $this->assertBudgetCase('SD-T08');
    }

    /** SD-T09 */
    public function testDrainWholeSecondsNeverRoundsToZero(): void
    {
        $this->assertBudgetCase('SD-T09');
    }

    /** SD-T10 */
    public function testDrainWholeSecondsOfTheDefaultIs25(): void
    {
        $this->assertBudgetCase('SD-T10');
    }

    /**
     * ShutdownBudget::fromEnvironment() reads TINA4_SHUTDOWN_TIMEOUT itself: a
     * real child interpreter, so this process's environment is never touched.
     */
    public function testTheResolverReadsTheEnvironment(): void
    {
        $code = 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';'
            . '$b = \Tina4\ShutdownBudget::fromEnvironment();'
            . 'printf("%.3f %.3f %.3f", $b->timeoutSeconds, $b->reserveSeconds, $b->drainSeconds);';
        $process = proc_open(
            [PHP_BINARY, '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            sys_get_temp_dir(),
            $this->childEnvironment(['TINA4_SHUTDOWN_TIMEOUT' => '8'])
        );
        $this->assertIsResource($process);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $this->assertSame('8.000 2.000 6.000', trim((string)$out), (string)$err);
    }

    // ════════════════════════════════════════════════════════════════════════
    // invalid-timeout-fails
    // ════════════════════════════════════════════════════════════════════════

    private function assertRejected(string $id): void
    {
        $case = self::$cases[$id];
        try {
            ShutdownBudget::resolve($case['given']['raw']);
        } catch (ShutdownConfigError $error) {
            $this->assertStringContainsString($case['then']['message_contains'], $error->getMessage());
            return;
        }
        $this->fail("TINA4_SHUTDOWN_TIMEOUT={$case['given']['raw']} must be a configuration error");
    }

    /** SD-V01 */
    public function testBudgetRejectsZero(): void
    {
        $this->assertRejected('SD-V01');
    }

    /** SD-V02 */
    public function testBudgetRejectsZeroPointZero(): void
    {
        $this->assertRejected('SD-V02');
    }

    /** SD-V03 */
    public function testBudgetRejectsANegativeNumber(): void
    {
        $this->assertRejected('SD-V03');
    }

    /** SD-V04 */
    public function testBudgetRejectsWords(): void
    {
        $this->assertRejected('SD-V04');
    }

    /** SD-V05 */
    public function testBudgetRejectsAUnitSuffix(): void
    {
        $this->assertRejected('SD-V05');
    }

    /** SD-V06 */
    public function testBudgetRejectsExponentNotation(): void
    {
        $this->assertRejected('SD-V06');
    }

    /** SD-V07 */
    public function testBudgetRejectsInfinity(): void
    {
        $this->assertRejected('SD-V07');
    }

    /** SD-V08 */
    public function testBudgetRejectsNan(): void
    {
        $this->assertRejected('SD-V08');
    }

    /** SD-V09 */
    public function testBudgetRejectsALeadingPlus(): void
    {
        $this->assertRejected('SD-V09');
    }

    /** SD-V10 */
    public function testBootStopsOnAZeroTimeout(): void
    {
        $this->assertBootRefused('SD-V10');
    }

    /** SD-V11 */
    public function testBootStopsOnANegativeTimeout(): void
    {
        $this->assertBootRefused('SD-V11');
    }

    /** SD-V12 */
    public function testBootStopsOnAMalformedTimeout(): void
    {
        $this->assertBootRefused('SD-V12');
    }

    private function assertBootRefused(string $id): void
    {
        $case = self::$cases[$id];
        $this->spawn('single', $case['given']['env']);

        $accepted = false;
        $deadline = self::clock() + 30.0;
        while (self::clock() < $deadline) {
            $accepted = $accepted || self::portAccepts($this->port);
            $status = proc_get_status($this->process);
            if (!$status['running']) {
                $this->finalStatus = $status;
                break;
            }
            usleep(50000);
        }
        $this->assertNotNull($this->finalStatus, 'the server with a bad timeout never exited: ' . $this->readLog());

        $this->assertNotSame(0, $this->finalStatus['exitcode'], 'a bad timeout must stop the boot: ' . $this->readLog());
        $this->assertFalse($accepted, 'the port accepted a connection before the boot was refused');
        $this->assertStringContainsString($case['then']['output_contains'], $this->readLog());
    }

    // ════════════════════════════════════════════════════════════════════════
    // one-state-machine + lifo-hooks (a real coordinator, real callbacks)
    // ════════════════════════════════════════════════════════════════════════

    private function coordinator(): ShutdownCoordinator
    {
        $this->logged = [];

        return new ShutdownCoordinator(ShutdownBudget::resolve('4'), function (string $level, string $line): void {
            $this->logged[] = [$level, $line];
        });
    }

    private function loggedText(): string
    {
        return implode("\n", array_map(static fn (array $entry): string => $entry[1], $this->logged));
    }

    /** The coordinator is the shared six-state machine, in the fixture's order. */
    public function testTheCoordinatorIsTheShutdownLifecycleStateMachine(): void
    {
        $coordinator = $this->coordinator();

        $this->assertInstanceOf(ShutdownLifecycle::class, $coordinator);
        $this->assertSame(self::$fixture['constants']['states'], ShutdownLifecycle::STATES);
    }

    /** SD-S01 */
    public function testCoordinatorStartsInStarting(): void
    {
        $coordinator = $this->coordinator();

        $this->assertSame('STARTING', $coordinator->state());
        $this->assertFalse($coordinator->shuttingDown());
    }

    /** SD-S02 */
    public function testCoordinatorWalksTheSixStatesInOrder(): void
    {
        $coordinator = $this->coordinator();
        $coordinator->markRunning();

        $this->assertTrue($coordinator->shutdown('test'));
        $this->assertSame(self::$cases['SD-S02']['then']['history'], $coordinator->history());
        $this->assertSame(ShutdownCoordinator::STATES, $coordinator->history());
    }

    /** SD-S03 */
    public function testShuttingDownIsTrueFromQuiescing(): void
    {
        $coordinator = $this->coordinator();
        $coordinator->markRunning();
        $seen = [];
        $before = $coordinator->shuttingDown();
        $coordinator->onShutdown(function () use ($coordinator, &$seen): void {
            $seen[] = $coordinator->shuttingDown();
        });
        $coordinator->shutdown('test');

        $this->assertSame([false, [true], true], [$before, $seen, $coordinator->shuttingDown()]);
    }

    /** SD-S04 */
    public function testASecondShutdownRequestIsANoOp(): void
    {
        $coordinator = $this->coordinator();
        $coordinator->markRunning();
        $calls = [];
        $coordinator->onShutdown(function () use (&$calls): void {
            $calls[] = 'a';
        });

        $this->assertTrue($coordinator->shutdown('first'));
        $history = $coordinator->history();
        $this->assertFalse($coordinator->shutdown('second'));
        $this->assertSame(['a'], $calls);
        $this->assertSame($history, $coordinator->history());
        $this->assertSame('STOPPED', $coordinator->history()[count($history) - 1]);
        $this->assertSame(1, substr_count($this->loggedText(), 'shutdown_started'), 'one shutdown, one start line');
    }

    /** SD-H01 */
    public function testHooksRunInReverseRegistrationOrder(): void
    {
        $coordinator = $this->coordinator();
        $calls = [];
        foreach (['a', 'b', 'c'] as $name) {
            $coordinator->onShutdown(function () use ($name, &$calls): void {
                $calls[] = $name;
            });
        }
        $coordinator->shutdown();

        $this->assertSame(self::$cases['SD-H01']['then']['calls'], $calls);
    }

    /** SD-H02 */
    public function testARemovedHookDoesNotRun(): void
    {
        $coordinator = $this->coordinator();
        $calls = [];
        $ha = $coordinator->onShutdown(function () use (&$calls): void {
            $calls[] = 'a';
        });
        $coordinator->onShutdown(function () use (&$calls): void {
            $calls[] = 'b';
        });
        $this->assertInstanceOf(ShutdownHandle::class, $ha);
        $ha->remove();
        $ha->remove();   // a second remove is harmless
        $coordinator->shutdown();

        $this->assertSame(['b'], $calls);
    }

    /** SD-H03 */
    public function testTheSameCallbackRegisteredTwiceRunsTwice(): void
    {
        $coordinator = $this->coordinator();
        $calls = [];
        $a = function () use (&$calls): void {
            $calls[] = 'a';
        };
        $first = $coordinator->onShutdown($a);
        $coordinator->onShutdown($a);
        $coordinator->shutdown();
        $this->assertSame(['a', 'a'], $calls);

        // Identity, not equality: removing one registration leaves the other.
        $again = $this->coordinator();
        $calls = [];
        $one = $again->onShutdown($a);
        $again->onShutdown($a);
        $one->remove();
        $again->shutdown();
        $this->assertSame(['a'], $calls);
        unset($first);
    }

    /** SD-H04 */
    public function testAFailingHookDoesNotStopTheNext(): void
    {
        $coordinator = $this->coordinator();
        $calls = [];
        $coordinator->onShutdown(function () use (&$calls): void {
            $calls[] = 'a';
        });
        $coordinator->onShutdown(function () use (&$calls): void {
            $calls[] = 'raises';
            throw new \RuntimeException('hook exploded');
        });
        $coordinator->shutdown();

        $this->assertSame(['raises', 'a'], $calls);
        $this->assertStringContainsString('shutdown_resource_error hook=', $this->loggedText());
        $this->assertStringContainsString('hook exploded', $this->loggedText());
    }

    /** SD-H05 */
    public function testRegisteringAfterShutdownBeganFails(): void
    {
        $coordinator = $this->coordinator();
        $calls = [];
        $errors = [];
        $coordinator->onShutdown(function () use ($coordinator, &$calls, &$errors): void {
            try {
                $coordinator->onShutdown(function () use (&$calls): void {
                    $calls[] = 'b';
                });
            } catch (\RuntimeException $error) {
                $errors[] = $error->getMessage();
            }
        });
        $coordinator->shutdown();

        $this->assertSame([], $calls);
        $this->assertCount(1, $errors);
    }

    /** SD-H06 */
    public function testHooksRunBeforeFrameworkResourcesClose(): void
    {
        $coordinator = $this->coordinator();
        $calls = [];
        $record = static function (string $name) use (&$calls): \Closure {
            return static function () use ($name, &$calls): void {
                $calls[] = $name;
            };
        };
        $coordinator->registerCloseable('log', $record('close:log'), logging: true);
        $coordinator->registerCloseable('db', $record('close:db'));
        $coordinator->registerCloseable('queue', $record('close:queue'));
        $coordinator->onShutdown($record('a'));
        $coordinator->onShutdown($record('b'));
        $coordinator->shutdown();

        $this->assertSame(self::$cases['SD-H06']['then']['calls'], $calls);
        $this->assertMatchesRegularExpression(
            // db and queue: logging closes after the completed line it reports.
            '/shutdown_completed elapsed_ms=\d+ outcome=drained resources_closed=2/',
            $this->loggedText()
        );
    }

    /** SD-H07 */
    public function testAFailingCloseableDoesNotSkipTheRest(): void
    {
        $coordinator = $this->coordinator();
        $calls = [];
        $coordinator->registerCloseable('db', function () use (&$calls): void {
            $calls[] = 'close:db';
        });
        $coordinator->registerCloseable('broken', function () use (&$calls): void {
            $calls[] = 'close:broken';
            throw new \RuntimeException('close failed');
        });
        $coordinator->shutdown();

        $this->assertSame(['close:broken', 'close:db'], $calls);
        $this->assertStringContainsString('shutdown_resource_error resource=broken', $this->loggedText());
    }

    // SD-H08 an_async_hook_is_awaited_before_resources_close: Python and Node
    // only (no async hooks in PHP); see the class docblock.

    /** The started line names the budget split, in the same shape as Python's. */
    public function testShutdownStartedNamesTheBudgetSplit(): void
    {
        $coordinator = $this->coordinator();
        $coordinator->shutdown('test');

        $this->assertMatchesRegularExpression(
            '/^shutdown_started reason=test pid=\d+ timeout_seconds=4 drain_seconds=3 reserve_seconds=1$/m',
            $this->loggedText()
        );
    }

    /** A log sink that throws must never stop the shutdown it is logging. */
    public function testABrokenLogSinkDoesNotStopTheShutdown(): void
    {
        $calls = [];
        $coordinator = new ShutdownCoordinator(ShutdownBudget::resolve('4'), static function (): void {
            throw new \RuntimeException('sink is gone');
        });
        $coordinator->onShutdown(function () use (&$calls): void {
            $calls[] = 'hook';
            throw new \RuntimeException('and the hook fails too');
        });
        $coordinator->registerCloseable('db', function () use (&$calls): void {
            $calls[] = 'close:db';
        });

        $this->assertTrue($coordinator->shutdown('test'));
        $this->assertSame(['hook', 'close:db'], $calls);
        $this->assertSame('STOPPED', $coordinator->state());
    }

    /** App::onShutdown is the portable surface: removable handles, LIFO, on the app's coordinator. */
    public function testAppOnShutdownReturnsARemovableLifoRegistration(): void
    {
        $app = new App(basePath: sys_get_temp_dir());
        try {
            $calls = [];
            $app->onShutdown(function () use (&$calls): void {
                $calls[] = 'first';
            });
            $removed = $app->onShutdown(function () use (&$calls): void {
                $calls[] = 'removed';
            });
            $app->onShutdown(function () use (&$calls): void {
                $calls[] = 'second';
            });

            $this->assertInstanceOf(ShutdownHandle::class, $removed);
            $removed->remove();
            $this->assertFalse($app->shuttingDown());
            $this->assertTrue($app->shutdownCoordinator()->shutdown('test'));
            $this->assertSame(['second', 'first'], $calls);
            $this->assertTrue($app->shuttingDown());
        } finally {
            \AppTestSupport::releaseHandlers($app);
        }
    }

    // ════════════════════════════════════════════════════════════════════════
    // Process cases: a real server, a real socket, a real signal
    // ════════════════════════════════════════════════════════════════════════

    /**
     * The server's own request modes on this platform: serial (the request runs
     * inside the server process, so only the drain fuse can cut it) and, where
     * fork() exists, fork-per-request (the server waits for the request child).
     *
     * @return array<string, array{bool}>
     */
    public static function requestModes(): array
    {
        $modes = ['serial' => [false]];
        if (PHP_OS_FAMILY !== 'Windows' && function_exists('pcntl_fork')) {
            $modes['fork-per-request'] = [true];
        }

        return $modes;
    }

    /** SD-P01 */
    #[DataProvider('requestModes')]
    public function testSigtermDrainsTheInFlightRequestAndExits0(bool $fork): void
    {
        $this->boot('single', ['TINA4_SERVE_FORK' => $fork ? 'true' : 'false']);
        $socket = $this->beginRequest('/slow', 'slow');
        usleep(800000);
        $this->sendShutdownSignal();
        $reply = $this->readAll($socket, 30.0);
        $status = $this->awaitExit(30.0);
        $log = $this->readLog();

        $this->assertStringStartsWith('HTTP/1.1 200', $reply, $reply);
        $this->assertStringEndsWith('SLOW-DONE', $reply, 'the full body must be written');
        $this->assertSame(0, $status['exitcode'], $log);
        foreach (self::$cases['SD-P01']['then']['logged'] as $event) {
            $this->assertStringContainsString($event, $log);
        }
    }

    /** SD-P02 */
    public function testSigtermRunsHooksLifoBeforeTheDatabaseCloses(): void
    {
        $this->boot('single');
        $this->sendShutdownSignal();
        $status = $this->awaitExit(30.0);

        $this->assertSame(0, $status['exitcode'], $this->readLog());
        // Both hooks ran, newest first, and each found the database still open
        // and could query it.
        $this->assertSame(['second:open:7', 'first:open:7'], $this->markers(), $this->readLog());
        // ...and the framework closed it afterwards.
        $this->assertSame("database-closed-after-run yes\n", $this->readFile('after.txt'), $this->readLog());
    }

    /** SD-R01 */
    #[DataProvider('requestModes')]
    public function testASlowDrainCannotStarveTheHooks(bool $fork): void
    {
        $case = self::$cases['SD-R01'];
        $this->boot('single', $case['given']['env'] + ['TINA4_SERVE_FORK' => $fork ? 'true' : 'false']);
        $socket = $this->beginRequest('/very-slow', 'very-slow');
        usleep(500000);
        $signalled = self::clock();
        $this->sendShutdownSignal();
        $status = $this->awaitExit(30.0);
        $elapsed = self::clock() - $signalled;
        $this->readAll($socket, 2.0);
        $log = $this->readLog();
        $window = $case['then']['exit_after_signal_seconds'];

        $this->assertSame(0, $status['exitcode'], $log);
        $this->assertGreaterThanOrEqual($window['min'], $elapsed, "exited {$elapsed}s after the signal\n{$log}");
        $this->assertLessThanOrEqual($window['max'], $elapsed, "exited {$elapsed}s after the signal\n{$log}");
        $this->assertSame(['second:open:7', 'first:open:7'], $this->markers(), $log);
        foreach ($case['then']['logged'] as $event) {
            $this->assertStringContainsString($event, $log);
        }
    }

    /**
     * The cleanup reserve is a bound too: a hook that never returns is cut when
     * the whole budget is spent, the framework still closes the database and
     * logs, and the process still exits 0.
     */
    public function testAHookThatOverrunsTheReserveIsCutAndResourcesStillClose(): void
    {
        $this->boot('single', ['TINA4_SHUTDOWN_TIMEOUT' => '2', 'SHUTDOWN_PROBE_HANGING_HOOK' => '1']);
        $signalled = self::clock();
        $this->sendShutdownSignal();
        $status = $this->awaitExit(15.0);
        $elapsed = self::clock() - $signalled;
        $log = $this->readLog();

        $this->assertSame(0, $status['exitcode'], $log);
        $this->assertLessThan(4.0, $elapsed, "a hung hook must be cut at the budget; exit took {$elapsed}s\n{$log}");
        $this->assertSame(['hanging:started'], $this->markers(), $log);
        $this->assertMatchesRegularExpression('/shutdown_timeout .*hook=/', $log);
        $this->assertStringContainsString('outcome=forced', $log);
        $this->assertStringContainsString('Server stopped.', $log, 'logging still closes last');
        clearstatcache();
        $this->assertFileDoesNotExist($this->dir . '/probe.db-wal', 'the database must still be closed');
    }

    // ── worker-supervisor: SIGTERM to the PRIMARY pid only ──────────────────

    /**
     * Boot a pool of 2 workers, hold a 3s request open on one, SIGTERM the
     * primary pid alone and watch it through to the exit.
     *
     * @return array{reply: string, status: array<string, mixed>, workers: list<int>, seen: list<int>, ran: list<int>}
     */
    private function poolShutdown(): array
    {
        $this->boot('pool', ['TINA4_SERVE_WORKERS' => '2']);
        $workers = $this->waitForChildren(2);
        $socket = $this->beginRequest('/slow', 'slow');
        usleep(500000);

        $this->sendShutdownSignal();
        $seen = [];
        $deadline = self::clock() + 30.0;
        while (self::clock() < $deadline) {
            foreach (self::childPids($this->pid) as $child) {
                $seen[$child] = true;
            }
            $status = proc_get_status($this->process);
            if (!$status['running']) {
                $this->finalStatus = $status;
                break;
            }
            usleep(20000);
        }
        $this->assertNotNull($this->finalStatus, 'the primary never exited: ' . $this->readLog());
        $reply = $this->readAll($socket, 5.0);

        $ran = [];
        foreach ($this->markers() as $line) {
            if (preg_match('/:pid=(\d+)$/', $line, $match) === 1) {
                $ran[(int)$match[1]] = true;
            }
        }

        return [
            'reply' => $reply,
            'status' => $this->finalStatus,
            'workers' => $workers,
            'seen' => array_keys($seen),
            'ran' => array_keys($ran),
        ];
    }

    /** SD-W01 */
    public function testClusterSigtermToPrimaryLetsInFlightRequestFinish(): void
    {
        $this->requirePool();
        $run = $this->poolShutdown();

        $this->assertStringStartsWith('HTTP/1.1 200', $run['reply'], $run['reply'] . "\n" . $this->readLog());
        $this->assertStringEndsWith('SLOW-DONE', $run['reply'], 'the full body must be written');
    }

    /** SD-W02 */
    public function testClusterSigtermToPrimaryExits0(): void
    {
        $this->requirePool();
        $run = $this->poolShutdown();

        $this->assertFalse((bool)$run['status']['signaled'], 'the primary must handle SIGTERM, not die of it');
        $this->assertSame(0, $run['status']['exitcode'], $this->readLog());
    }

    /** SD-W03 */
    public function testClusterDoesNotRespawnWorkersDuringShutdown(): void
    {
        $this->requirePool();
        $run = $this->poolShutdown();
        $known = array_merge($run['workers'], [$this->pid]);

        $this->assertSame([], array_values(array_diff($run['seen'], $known)), 'a worker was forked after the signal');
        $this->assertSame(
            [],
            array_values(array_diff($run['ran'], $known)),
            'a process that was not an original worker ran the shutdown hooks: it was respawned. ' . $this->readLog()
        );
        $this->assertNotSame([], $run['ran'], 'the workers must run their own cleanup');
    }

    /** SD-W04 */
    public function testClusterLeavesNoWorkerRunning(): void
    {
        $this->requirePool();
        $run = $this->poolShutdown();
        $survivors = array_values(array_filter(
            array_unique(array_merge($run['workers'], $run['seen'], $run['ran'])),
            fn (int $pid): bool => $pid !== $this->pid && self::isProcessRunning($pid)
        ));

        $this->assertSame([], $survivors, 'worker pids still running after the primary exited');
    }

    /** SD-W05 */
    public function testClusterKillsOnlyStragglersAtTheDeadline(): void
    {
        $this->requirePool();
        $case = self::$cases['SD-W05'];
        $this->boot('pool', $case['given']['env'] + ['TINA4_SERVE_WORKERS' => '2']);
        $workers = $this->waitForChildren(2);
        $socket = $this->beginRequest('/stuck', 'stuck');
        $stuck = $this->servingPid('stuck');
        $this->assertContains($stuck, $workers, 'a pool worker must serve the stuck route');
        usleep(300000);

        $signalled = self::clock();
        $this->sendShutdownSignal();
        $status = $this->awaitExit(30.0);
        $elapsed = self::clock() - $signalled;
        @fclose($socket);
        $log = $this->readLog();

        $this->assertSame(0, $status['exitcode'], $log);
        $this->assertLessThanOrEqual($case['then']['exit_after_signal_seconds']['max'], $elapsed, $log);
        $survivors = array_values(array_filter($workers, static fn (int $pid): bool => self::isProcessRunning($pid)));
        $this->assertSame([], $survivors, "worker pids still running after the primary exited\n{$log}");
        $this->assertStringContainsString('shutdown_timeout', $log, 'the straggler kill must be logged');
        // Only the straggler was killed: the idle worker drained and ran its own hooks.
        $idle = array_values(array_diff($workers, [$stuck]));
        foreach ($idle as $pid) {
            $this->assertContains("first:pid={$pid}", $this->markers(), "the idle worker {$pid} must drain itself\n{$log}");
        }
        $this->assertNotContains("first:pid={$stuck}", $this->markers(), 'the stuck worker cannot have run its hooks');
    }

    // ── process plumbing ────────────────────────────────────────────────────

    private function requirePool(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            self::markTestSkipped(self::SKIP_NO_POOL);
        }
    }

    /**
     * The minimal environment a child server needs, plus $extra.
     *
     * @param array<string, string> $extra
     * @return array<string, string>
     */
    private function childEnvironment(array $extra = []): array
    {
        return $extra + [
            ...\ChildEnv::platform(),
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'HOME' => getenv('HOME') ?: sys_get_temp_dir(),
            'USERPROFILE' => getenv('USERPROFILE') ?: sys_get_temp_dir(),
            'TINA4_NO_BROWSER' => 'true',
            'TINA4_OVERRIDE_CLIENT' => 'true',
            'TINA4_SUPPRESS' => 'true',
            'TINA4_AUTO_MIGRATE' => 'false',
            'TINA4_NO_AI_PORT' => 'true',
            'TINA4_DEBUG' => 'false',
            'TINA4_SECRET' => 'tina4-php-test-suite-secret-0123456789abcdef',
        ];
    }

    /**
     * Start the fixture server as a real child process (array form: no shell,
     * so the recorded pid IS the server).
     *
     * @param array<string, string> $env
     */
    private function spawn(string $mode, array $env = []): void
    {
        $this->dir = sys_get_temp_dir() . '/tina4_sdc_' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0755, true);
        $this->port = \FreePort::get();
        $this->logFile = $this->dir . '/server.log';
        $windows = PHP_OS_FAMILY === 'Windows';

        $this->process = proc_open(
            [PHP_BINARY, self::SERVER, (string)$this->port, $this->dir, $mode],
            [
                0 => ['file', $windows ? 'NUL' : '/dev/null', 'r'],
                1 => ['file', $this->logFile, 'a'],
                2 => $windows ? ['redirect', 1] : ['file', $this->logFile, 'a'],
            ],
            $pipes,
            $this->dir,
            $this->childEnvironment($env),
            $windows ? ['create_process_group' => true] : null
        );
        $this->assertIsResource($this->process, 'the fixture server must start');
        $this->pid = (int)(proc_get_status($this->process)['pid'] ?? 0);
        $this->assertGreaterThan(0, $this->pid);
        $this->finalStatus = null;
    }

    /** @param array<string, string> $env */
    private function boot(string $mode, array $env = []): void
    {
        $this->spawn($mode, $env);
        $deadline = self::clock() + 30.0;
        while (self::clock() < $deadline) {
            $probe = @stream_socket_client("tcp://127.0.0.1:{$this->port}", $errno, $errstr, 0.5);
            if ($probe !== false) {
                fwrite($probe, "GET /ping HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
                $answer = $this->readAll($probe, 3.0);
                if (str_contains($answer, 'pong')) {
                    return;
                }
            }
            if (!proc_get_status($this->process)['running']) {
                break;
            }
            usleep(50000);
        }
        $this->fail("the fixture server never served /ping on port {$this->port}: " . $this->readLog());
    }

    /** @return resource The socket with a request in flight. */
    private function beginRequest(string $path, string $route)
    {
        $socket = @stream_socket_client("tcp://127.0.0.1:{$this->port}", $errno, $errstr, 5.0);
        $this->assertIsResource($socket, "could not connect: {$errstr}");
        fwrite($socket, "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
        $deadline = self::clock() + 10.0;
        while (self::clock() < $deadline) {
            if (str_contains($this->readFile('state.txt'), "{$route}-started")) {
                return $socket;
            }
            usleep(10000);
        }
        $this->fail("{$path} never reached its handler: " . $this->readLog());
    }

    private function servingPid(string $route): int
    {
        $this->assertSame(1, preg_match('/' . preg_quote($route, '/') . '-started pid=(\d+)/', $this->readFile('state.txt'), $m));

        return (int)$m[1];
    }

    /** POSIX: SIGTERM to the exact server pid. Windows: CTRL_BREAK_EVENT to its console group. */
    private function sendShutdownSignal(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->assertTrue(
                sapi_windows_generate_ctrl_event(PHP_WINDOWS_EVENT_CTRL_BREAK, $this->pid),
                'could not send CTRL_BREAK_EVENT to the server'
            );
            return;
        }
        $this->assertTrue(posix_kill($this->pid, \PosixSignal::TERM), "could not SIGTERM pid {$this->pid}");
    }

    /** @param resource $socket */
    private function readAll($socket, float $timeout): string
    {
        stream_set_blocking($socket, false);
        $deadline = self::clock() + $timeout;
        $buffer = '';
        while (self::clock() < $deadline) {
            $chunk = @fread($socket, 65536);
            if ($chunk === false) {
                break;
            }
            if ($chunk !== '') {
                $buffer .= $chunk;
                continue;
            }
            if (feof($socket)) {
                break;
            }
            usleep(10000);
        }
        @fclose($socket);

        return $buffer;
    }

    /** @return array<string, mixed> */
    private function awaitExit(float $timeout): array
    {
        $deadline = self::clock() + $timeout;
        while (self::clock() < $deadline) {
            $status = proc_get_status($this->process);
            if (!$status['running']) {
                $this->finalStatus = $status;
                return $status;
            }
            usleep(20000);
        }
        $this->fail("the server did not exit within {$timeout}s of the signal: " . $this->readLog());
    }

    /** @return list<int> */
    private function waitForChildren(int $want): array
    {
        $deadline = self::clock() + 15.0;
        do {
            $children = self::childPids($this->pid);
            if (count($children) >= $want) {
                sort($children);
                return $children;
            }
            usleep(100000);
        } while (self::clock() < $deadline);
        $this->fail("the pool never reached {$want} workers: " . $this->readLog());
    }

    /**
     * Live children of $parent from the kernel's process table.
     *
     * @return list<int>
     */
    private static function childPids(int $parent): array
    {
        $children = [];
        foreach (glob('/proc/[0-9]*/stat') ?: [] as $statFile) {
            $stat = @file_get_contents($statFile);
            if (!is_string($stat) || ($close = strrpos($stat, ')')) === false) {
                continue;
            }
            $fields = explode(' ', substr($stat, $close + 2));
            if ((int)($fields[1] ?? 0) === $parent && !in_array($fields[0] ?? '', ['Z', 'X'], true)) {
                $children[] = (int)basename(dirname($statFile));
            }
        }
        if ($children === [] && !is_dir('/proc/self')) {
            $out = (string)@shell_exec('pgrep -P ' . $parent . ' 2>/dev/null');
            $children = array_map('intval', array_filter(array_map('trim', explode("\n", $out))));
        }

        return array_values($children);
    }

    /** True while a pid is a live process; a zombie has finished and is not. */
    private static function isProcessRunning(int $pid): bool
    {
        $stat = @file_get_contents("/proc/{$pid}/stat");
        if (is_string($stat)) {
            $state = substr($stat, strrpos($stat, ')') + 2, 1);
            return $state !== 'Z' && $state !== 'X';
        }

        return $pid > 0 && function_exists('posix_kill') && @posix_kill($pid, 0);
    }

    /** Monotonic seconds: a wall-clock step (NTP, a VM resync) must not move a measured exit time. */
    private static function clock(): float
    {
        return hrtime(true) / 1e9;
    }

    private static function portAccepts(int $port): bool
    {
        $probe = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 0.2);
        if ($probe === false) {
            return false;
        }
        fclose($probe);

        return true;
    }

    /** @return list<string> */
    private function markers(): array
    {
        return array_values(array_filter(explode("\n", $this->readFile('hooks.txt'))));
    }

    private function readFile(string $name): string
    {
        clearstatcache();
        $path = $this->dir . '/' . $name;

        return is_file($path) ? (string)file_get_contents($path) : '';
    }

    private function readLog(): string
    {
        clearstatcache();

        return is_file($this->logFile) ? (string)file_get_contents($this->logFile) : '';
    }

    /**
     * Kill what this test started, unconditionally: the server pid, then its
     * process group (the fixture leads its own, so PHPUnit's is never hit).
     */
    private function reap(): void
    {
        if (!is_resource($this->process)) {
            return;
        }
        if (PHP_OS_FAMILY === 'Windows') {
            if (proc_get_status($this->process)['running']) {
                proc_terminate($this->process);
            }
        } elseif ($this->pid > 0) {
            @posix_kill(-$this->pid, \PosixSignal::KILL);
            @posix_kill($this->pid, \PosixSignal::KILL);
        }
        @proc_close($this->process);
        $this->process = null;
        $this->pid = 0;
    }
}
