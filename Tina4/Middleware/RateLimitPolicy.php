<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

namespace Tina4\Middleware;

use Tina4\DotEnv;
use Tina4\Log;

/**
 * The rate limiter's policy, read once at startup (App::start()), the same in
 * all four frameworks:
 *   TINA4_RATE_LIMIT   requests per window, default 100. Setting it switches the
 *                      global limiter on; `false`, `0`, `no` or `off` switches
 *                      every limiter that reads it off (logged once).
 *   TINA4_RATE_WINDOW  window in seconds, default 60.
 * Any other value that is not a positive whole number throws a
 * RateLimitConfigError naming the setting: the built-in server does not start,
 * and under a web server every request answers 500, as for a file that fails
 * to load (ADR-0112). Health and readiness probes are never counted.
 */
final class RateLimitPolicy
{
    public const DEFAULT_LIMIT = 100;
    public const DEFAULT_WINDOW = 60;

    /** The values that switch limiting off, as for every Tina4 opt-out (ADR-0101). */
    private const OFF_VALUES = ['false', '0', 'no', 'off'];

    /** @var array{enabled: bool, off: bool, limit: int, window: int, probes: array<string, true>}|null */
    private static ?array $policy = null;

    private static bool $offLogged = false;

    /**
     * The policy from the environment.
     *
     * `enabled`: App::start() attaches the global limiter. `off`: the operator
     * switched limiting off, so a registered limiter stands down too.
     *
     * @return array{enabled: bool, off: bool, limit: int, window: int, probes: array<string, true>}
     * @throws RateLimitConfigError naming the setting that cannot work
     */
    public static function parsePolicy(): array
    {
        $rawLimit = (string)(DotEnv::getEnv('TINA4_RATE_LIMIT') ?? '');
        $rawWindow = (string)(DotEnv::getEnv('TINA4_RATE_WINDOW') ?? '');
        $value = trim($rawLimit);
        $off = in_array(strtolower($value), self::OFF_VALUES, true);
        $limit = $off || $value === ''
            ? self::DEFAULT_LIMIT
            : self::positiveInt('TINA4_RATE_LIMIT', $rawLimit, 'requests per window');
        $window = trim($rawWindow) === ''
            ? self::DEFAULT_WINDOW
            : self::positiveInt('TINA4_RATE_WINDOW', $rawWindow, 'seconds');

        return [
            'enabled' => !$off && $value !== '',
            'off' => $off,
            'limit' => $limit,
            'window' => $window,
            'probes' => self::probePaths(),
        ];
    }

    /**
     * Read the policy once, at startup. Throws RateLimitConfigError.
     *
     * @return array{enabled: bool, off: bool, limit: int, window: int, probes: array<string, true>}
     */
    public static function loadPolicy(): array
    {
        self::$policy = self::parsePolicy();
        if (self::$policy['off'] && !self::$offLogged) {
            self::$offLogged = true;
            try {
                Log::warning('TINA4_RATE_LIMIT=' . DotEnv::getEnv('TINA4_RATE_LIMIT') . ': rate limiting disabled.');
            } catch (\Throwable) {
                // logging must never break a request
            }
        }
        return self::$policy;
    }

    /**
     * The policy read at startup. Before anything has started (a script, or a
     * test that dispatches without App::start()) it is read from the
     * environment each time, without being kept.
     *
     * @return array{enabled: bool, off: bool, limit: int, window: int, probes: array<string, true>}
     */
    public static function policy(): array
    {
        return self::$policy ?? self::parsePolicy();
    }

    private static function positiveInt(string $name, string $raw, string $what): int
    {
        $value = trim($raw);
        if (ctype_digit($value) && (int)$value > 0) {
            return (int)$value;
        }
        throw new RateLimitConfigError(
            "{$name}='{$raw}' is not valid: set it to a positive whole number of {$what}"
            . ($name === 'TINA4_RATE_LIMIT' ? ', or to off to switch rate limiting off.' : '.')
        );
    }

    /** @return array<string, true> */
    private static function probePaths(): array
    {
        $health = trim((string)(DotEnv::getEnv('TINA4_HEALTH_PATH') ?? '')) ?: '/__health';
        $ready = trim((string)(DotEnv::getEnv('TINA4_READINESS_PATH') ?? '')) ?: '/__ready';
        $paths = [];
        foreach ([$health, '/__health', '/health', $ready, '/__ready', '/ready'] as $path) {
            $paths[self::normalisePath($path)] = true;
        }
        return $paths;
    }

    private static function normalisePath(string $path): string
    {
        $trimmed = rtrim(explode('?', $path, 2)[0], '/');
        return $trimmed === '' ? '/' : $trimmed;
    }

    /** A health or readiness probe, which is never counted. */
    public static function isProbe(string $path): bool
    {
        return isset(self::policy()['probes'][self::normalisePath($path)]);
    }

    /** Forget the loaded policy and the logged-once flag (for tests). */
    public static function reset(): void
    {
        self::$policy = null;
        self::$offLogged = false;
    }
}
