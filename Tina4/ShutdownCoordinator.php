<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

namespace Tina4;

/**
 * The single lifecycle owner of one process (ADR-0047).
 *
 * Walks STARTING -> RUNNING -> QUIESCING -> DRAINING -> CLEANUP -> STOPPED
 * exactly once. The server owns the listeners and the drain; the coordinator
 * owns the order of what happens around them:
 *
 *   - application hooks (onShutdown) run in reverse registration order, BEFORE
 *     any framework resource closes, so a hook can still use the database;
 *   - framework resources close in reverse registration order, logging last,
 *     so every step before it can still log;
 *   - a hook or resource that throws is logged as shutdown_resource_error and
 *     the next one still runs;
 *   - a log sink that fails never stops the shutdown it is logging.
 *
 * The shared contract is tina4-documentation plan/v3/fixtures/
 * shutdown_contract.json; tests/ShutdownContractTest.php is the PHP runner.
 */
final class ShutdownCoordinator
{
    public const STATES = ['STARTING', 'RUNNING', 'QUIESCING', 'DRAINING', 'CLEANUP', 'STOPPED'];

    private string $state = 'STARTING';

    /** @var list<string> */
    private array $history = ['STARTING'];

    private ?string $reason = null;

    private ?float $startedAt = null;

    private string $outcome = 'drained';

    /** @var list<object{name: string, call: callable, logging: bool}> */
    private array $hooks = [];

    /** @var list<object{name: string, call: callable, logging: bool}> */
    private array $closeables = [];

    /** @var list<array{string, object}> The cleanup steps, fixed when CLEANUP begins. */
    private array $steps = [];

    /** Index of the cleanup step running now, or -1. */
    private int $stepIndex = -1;

    private int $closed = 0;

    private bool $completed = false;

    private ?\Closure $log;

    /**
     * @param ShutdownBudget|null $budget The budget; null resolves TINA4_SHUTDOWN_TIMEOUT on first use.
     * @param callable|null       $log    A sink called as fn(string $level, string $line); null writes to Tina4\Log.
     */
    public function __construct(private ?ShutdownBudget $budget = null, ?callable $log = null)
    {
        $this->log = $log === null ? null : \Closure::fromCallable($log);
    }

    /**
     * A monotonic clock in seconds, shared by every deadline the server polls.
     *
     * @return float Seconds since an arbitrary fixed point.
     */
    public static function now(): float
    {
        return hrtime(true) / 1e9;
    }

    // ── state ───────────────────────────────────────────────────────────

    /**
     * The current state.
     *
     * @return string One of self::STATES.
     */
    public function state(): string
    {
        return $this->state;
    }

    /**
     * Every state entered since the coordinator was created, in order.
     *
     * @return list<string>
     */
    public function history(): array
    {
        return $this->history;
    }

    /**
     * What asked for the shutdown, or null while none has begun.
     *
     * @return string|null
     */
    public function reason(): ?string
    {
        return $this->reason;
    }

    /**
     * "drained", or "forced" once a deadline cut work off.
     *
     * @return string
     */
    public function outcome(): string
    {
        return $this->outcome;
    }

    /**
     * Move STARTING -> RUNNING; any other state is left alone.
     *
     * @return void
     */
    public function markRunning(): void
    {
        if ($this->state === 'STARTING') {
            $this->enter('RUNNING');
        }
    }

    /**
     * True from QUIESCING onward.
     *
     * @return bool
     */
    public function shuttingDown(): bool
    {
        return $this->state !== 'STARTING' && $this->state !== 'RUNNING';
    }

    /**
     * The budget, resolved from TINA4_SHUTDOWN_TIMEOUT the first time it is needed.
     *
     * @return ShutdownBudget
     * @throws ShutdownConfigError When no budget was given and the configured value is invalid.
     */
    public function budget(): ShutdownBudget
    {
        return $this->budget ??= ShutdownBudget::fromEnvironment();
    }

    /**
     * Fix the budget. Ignored once shutdown has begun: the deadline never moves mid-shutdown.
     *
     * @param ShutdownBudget $budget The budget to use.
     * @return void
     */
    public function useBudget(ShutdownBudget $budget): void
    {
        if (!$this->shuttingDown()) {
            $this->budget = $budget;
        }
    }

    /**
     * Monotonic time (self::now()) the drain must end by.
     *
     * @return float
     */
    public function drainDeadline(): float
    {
        return ($this->startedAt ?? self::now()) + $this->budget()->drainSeconds;
    }

    /**
     * Monotonic time (self::now()) the whole shutdown must end by.
     *
     * @return float
     */
    public function deadline(): float
    {
        return ($this->startedAt ?? self::now()) + $this->budget()->timeoutSeconds;
    }

    // ── registration ────────────────────────────────────────────────────

    /**
     * Register an application hook: it runs once, newest first, before framework resources close.
     *
     * @param callable $callback Called with no arguments during cleanup.
     * @return ShutdownHandle Removes this one registration.
     * @throws \RuntimeException When shutdown has already begun.
     */
    public function onShutdown(callable $callback): ShutdownHandle
    {
        if ($this->shuttingDown()) {
            throw new \RuntimeException('onShutdown() cannot register a hook once shutdown has begun');
        }

        return $this->add('hooks', self::describe($callback), $callback, false);
    }

    /**
     * Register a framework-owned resource; they close in reverse order after the hooks.
     *
     * @param string   $name    Stable name used in log lines.
     * @param callable $close   Closes the resource; must be safe to call once at shutdown.
     * @param bool     $logging True pins it last, after the shutdown_completed line.
     * @return ShutdownHandle Removes this one registration.
     */
    public function registerCloseable(string $name, callable $close, bool $logging = false): ShutdownHandle
    {
        return $this->add('closeables', $name, $close, $logging);
    }

    /** @param 'hooks'|'closeables' $owner */
    private function add(string $owner, string $name, callable $call, bool $logging): ShutdownHandle
    {
        $entry = (object)['name' => $name, 'call' => $call, 'logging' => $logging];
        $this->{$owner}[] = $entry;

        return new ShutdownHandle(function () use ($entry, $owner): void {
            // Identity, not equality: the same callback twice is two registrations.
            foreach ($this->{$owner} as $index => $candidate) {
                if ($candidate === $entry) {
                    array_splice($this->{$owner}, $index, 1);
                    return;
                }
            }
        });
    }

    // ── the phases ──────────────────────────────────────────────────────

    /**
     * Enter QUIESCING and log shutdown_started. True only for the request that started shutdown.
     *
     * @param string $reason What asked for the shutdown (a signal name, "application", ...).
     * @return bool False when shutdown had already begun: a repeated request is a no-op.
     * @throws ShutdownConfigError When no budget was given and the configured value is invalid.
     */
    public function begin(string $reason = 'application'): bool
    {
        if ($this->shuttingDown()) {
            return false;
        }
        $budget = $this->budget();
        $this->reason = $reason;
        $this->startedAt = self::now();
        $this->enter('QUIESCING');
        $this->write('info', sprintf(
            'shutdown_started reason=%s pid=%d timeout_seconds=%g drain_seconds=%g reserve_seconds=%g',
            $reason,
            function_exists('posix_getpid') ? posix_getpid() : (int)getmypid(),
            $budget->timeoutSeconds,
            $budget->drainSeconds,
            $budget->reserveSeconds
        ));

        return true;
    }

    /**
     * Move QUIESCING -> DRAINING once admission has stopped.
     *
     * @return void
     */
    public function enterDraining(): void
    {
        if ($this->state === 'QUIESCING') {
            $this->enter('DRAINING');
        }
    }

    /**
     * Record that the drain deadline passed with work still in flight (logged once).
     *
     * @param string $remaining What was still running and what happens to it, for the log line.
     * @return void
     */
    public function drainTimedOut(string $remaining = ''): void
    {
        if ($this->outcome === 'forced') {
            return;
        }
        $this->outcome = 'forced';
        $this->write('warning', rtrim(sprintf('shutdown_timeout elapsed_ms=%d %s', $this->elapsedMs(), $remaining)));
    }

    /**
     * Run CLEANUP -> STOPPED once: hooks newest first, then resources newest
     * first, then the shutdown_completed line, then logging. Begins the
     * shutdown first when nothing has.
     *
     * @return void
     */
    public function runCleanup(): void
    {
        if (!$this->shuttingDown()) {
            $this->begin('application');
        }
        if ($this->state === 'CLEANUP' || $this->state === 'STOPPED') {
            return;
        }
        $this->enter('CLEANUP');
        $this->steps = array_merge(
            array_map(static fn (object $hook): array => ['hook', $hook], array_reverse($this->hooks)),
            array_map(
                static fn (object $c): array => ['resource', $c],
                array_values(array_filter(array_reverse($this->closeables), static fn (object $c): bool => !$c->logging))
            ),
            array_map(
                static fn (object $c): array => ['logging', $c],
                array_values(array_filter(array_reverse($this->closeables), static fn (object $c): bool => $c->logging))
            )
        );
        $this->runStepsFrom(0, true);
    }

    /**
     * The cleanup reserve ran out while a step was still running: log it,
     * skip the remaining hooks, close the framework resources and logging
     * (best effort), and end in STOPPED. Called from the server's cleanup fuse;
     * the caller exits the process afterwards.
     *
     * @return void
     */
    public function abandonCleanup(): void
    {
        if ($this->state !== 'CLEANUP') {
            return;
        }
        $this->outcome = 'forced';
        [$kind, $entry] = $this->steps[$this->stepIndex] ?? ['cleanup', (object)['name' => 'unknown']];
        $this->write('warning', sprintf(
            'shutdown_timeout elapsed_ms=%d %s=%s did not finish inside the cleanup reserve',
            $this->elapsedMs(),
            $kind,
            $entry->name
        ));
        $this->runStepsFrom($this->stepIndex + 1, false);
    }

    /**
     * The whole lifecycle for a process with nothing to drain: begin, drain, clean up.
     *
     * @param string $reason What asked for the shutdown.
     * @return bool False (and nothing happens) when shutdown had already begun.
     * @throws ShutdownConfigError When no budget was given and the configured value is invalid.
     */
    public function shutdown(string $reason = 'application'): bool
    {
        if (!$this->begin($reason)) {
            return false;
        }
        $this->enterDraining();
        $this->runCleanup();

        return true;
    }

    private function runStepsFrom(int $from, bool $withHooks): void
    {
        for ($index = $from, $count = count($this->steps); $index < $count; $index++) {
            [$kind, $entry] = $this->steps[$index];
            if ($kind === 'hook' && !$withHooks) {
                continue;
            }
            if ($kind === 'logging') {
                $this->complete();
            }
            $this->stepIndex = $index;
            try {
                ($entry->call)();
                if ($kind !== 'hook') {
                    $this->closed++;
                }
            } catch (\Throwable $error) {
                $this->write('error', sprintf(
                    'shutdown_resource_error %s=%s error=%s: %s',
                    $kind,
                    $entry->name,
                    get_class($error),
                    $error->getMessage()
                ));
            }
        }
        $this->stepIndex = -1;
        $this->complete();
        if ($this->state !== 'STOPPED') {
            $this->enter('STOPPED');
        }
    }

    private function complete(): void
    {
        if ($this->completed) {
            return;
        }
        $this->completed = true;
        $this->write('info', sprintf(
            'shutdown_completed elapsed_ms=%d outcome=%s resources_closed=%d',
            $this->elapsedMs(),
            $this->outcome,
            $this->closed
        ));
    }

    private function enter(string $state): void
    {
        $this->state = $state;
        $this->history[] = $state;
    }

    private function elapsedMs(): int
    {
        return (int)((self::now() - ($this->startedAt ?? self::now())) * 1000);
    }

    /** A readable name for a hook in log lines. */
    private static function describe(callable $callback): string
    {
        if (is_string($callback)) {
            return $callback;
        }
        if (is_array($callback)) {
            return (is_object($callback[0]) ? get_class($callback[0]) : (string)$callback[0]) . '::' . $callback[1];
        }
        if ($callback instanceof \Closure) {
            $function = new \ReflectionFunction($callback);
            return $function->getName() . '@' . basename((string)$function->getFileName()) . ':' . $function->getStartLine();
        }

        return get_class($callback) . '::__invoke';
    }

    /** Log a line; a failing sink must never stop the shutdown. */
    private function write(string $level, string $line): void
    {
        try {
            if ($this->log !== null) {
                ($this->log)($level, $line);
                return;
            }
            match ($level) {
                'warning' => Log::warning($line),
                'error' => Log::error($line),
                default => Log::info($line),
            };
        } catch (\Throwable) {
            // A broken log sink must not stop the shutdown it is logging.
        }
    }
}
