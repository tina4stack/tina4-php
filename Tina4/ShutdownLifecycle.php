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
 * The state machine and the budget clock behind ShutdownCoordinator (ADR-0047).
 *
 * STARTING -> RUNNING -> QUIESCING -> DRAINING -> CLEANUP -> STOPPED, each
 * entered once, with the monotonic start, the drain and total deadlines and
 * the lifecycle log lines. ShutdownCoordinator adds the hooks, the framework
 * resources and the cleanup that runs them.
 */
abstract class ShutdownLifecycle
{
    public const STATES = ['STARTING', 'RUNNING', 'QUIESCING', 'DRAINING', 'CLEANUP', 'STOPPED'];

    protected string $state = 'STARTING';

    /** @var list<string> */
    protected array $history = ['STARTING'];

    protected ?string $reason = null;

    protected ?float $startedAt = null;

    protected string $outcome = 'drained';

    protected ?\Closure $log;

    /**
     * @param ShutdownBudget|null $budget The budget; null resolves TINA4_SHUTDOWN_TIMEOUT on first use.
     * @param callable|null       $log    A sink called as fn(string $level, string $line); null writes to Tina4\Log.
     */
    public function __construct(protected ?ShutdownBudget $budget = null, ?callable $log = null)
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

    protected function enter(string $state): void
    {
        $this->state = $state;
        $this->history[] = $state;
    }

    protected function elapsedMs(): int
    {
        return (int)((self::now() - ($this->startedAt ?? self::now())) * 1000);
    }

    /** Log a line; a failing sink must never stop the shutdown. */
    protected function write(string $level, string $line): void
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
