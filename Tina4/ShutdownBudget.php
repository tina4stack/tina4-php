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
 * TINA4_SHUTDOWN_TIMEOUT split into a bounded drain and a guaranteed cleanup
 * reserve (ADR-0047).
 *
 * The timeout is the TOTAL budget, counted on a monotonic clock from the moment
 * shutdown starts. In-flight work drains for `timeout - reserve`; the hooks,
 * the database close and the final log flush then get `min(5s, timeout / 4)`,
 * so a slow request can never eat the time cleanup needs.
 */
final class ShutdownBudget
{
    public const ENV_NAME = 'TINA4_SHUTDOWN_TIMEOUT';

    public const DEFAULT_TIMEOUT_SECONDS = 30.0;

    public const MAX_RESERVE_SECONDS = 5.0;

    /**
     * Plain decimal seconds and nothing else: the same grammar in all four
     * frameworks. PHP's own numeric parsing accepts a superset (exponents, a
     * leading sign, surrounding junk), so it is never used to decide.
     */
    private const DECIMAL = '/\A[0-9]+(?:\.[0-9]+)?\z/';

    /**
     * @param float $timeoutSeconds The whole shutdown budget.
     * @param float $reserveSeconds The part kept for cleanup.
     * @param float $drainSeconds   The part in-flight work may use.
     */
    public function __construct(
        public readonly float $timeoutSeconds,
        public readonly float $reserveSeconds,
        public readonly float $drainSeconds,
    ) {
    }

    /**
     * Split a raw TINA4_SHUTDOWN_TIMEOUT value into drain and reserve.
     *
     * @param string|null $raw The value as read from the environment; null or blank selects 30 seconds.
     * @return self
     * @throws ShutdownConfigError When the value is not a plain positive decimal number of seconds.
     */
    public static function resolve(?string $raw): self
    {
        $text = $raw === null ? '' : trim($raw, " \t\r\n");
        if ($text === '') {
            $timeout = self::DEFAULT_TIMEOUT_SECONDS;
        } else {
            if (preg_match(self::DECIMAL, $text) !== 1 || (float)$text <= 0.0) {
                throw new ShutdownConfigError(sprintf(
                    "%s='%s' is not valid: set it to a positive number of seconds (for example 30 or 7.5), "
                    . 'or leave it unset for %g.',
                    self::ENV_NAME,
                    $raw,
                    self::DEFAULT_TIMEOUT_SECONDS
                ));
            }
            $timeout = (float)$text;
        }
        $reserve = min(self::MAX_RESERVE_SECONDS, $timeout / 4);

        return new self($timeout, $reserve, $timeout - $reserve);
    }

    /**
     * Read TINA4_SHUTDOWN_TIMEOUT from the environment (.env included) and split it.
     *
     * @return self
     * @throws ShutdownConfigError When the configured value is not a plain positive decimal number of seconds.
     */
    public static function fromEnvironment(): self
    {
        return self::resolve(DotEnv::getEnv(self::ENV_NAME));
    }

    /**
     * The drain for a knob that takes whole seconds (pcntl_alarm, set_time_limit).
     *
     * Rounded UP and never below 1: rounding down would grant less grace than
     * the operator asked for, and a sub-second drain rounded down is no grace.
     *
     * @return int ceil(drain_seconds), at least 1.
     */
    public function drainWholeSeconds(): int
    {
        return self::wholeSeconds($this->drainSeconds);
    }

    /**
     * Round a span of seconds up to a whole number a whole-second knob accepts.
     *
     * @param float $seconds Seconds, possibly fractional or already past (negative).
     * @return int At least 1, at most what alarm() can hold.
     */
    public static function wholeSeconds(float $seconds): int
    {
        return (int)max(1.0, min(2147483647.0, ceil($seconds)));
    }
}
