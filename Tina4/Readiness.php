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
 * The readiness check registry (ADR-0046).
 *
 * A check is a zero-argument callable that returns exactly `true` when the
 * dependency can serve. `false`, a throw, or any other value (null, a string,
 * an array: a malformed result) is an error. A check must be cheap and side
 * effect free.
 *
 *     use Tina4\Readiness;
 *
 *     Readiness::register('payments', fn() => $payments->ping() === 'pong');
 *     Readiness::unregister('database');   // downgrade an optional dependency
 *
 * PHP has no in-process concurrency, so the checks run one after another in
 * name order against ONE shared deadline of TINA4_READINESS_TIMEOUT seconds. A
 * check that would start after the deadline is reported as error without
 * running; one that finishes after it is reported as error with its latency.
 * PHP cannot interrupt a blocking call inside a C driver, so a check must bound
 * its own I/O: the framework's database check sets each driver's own timeout
 * to {@see remainingSeconds()}, and an application check should do the same.
 *
 * Activated framework dependencies register themselves (owner "framework"):
 * opening a Database registers "database", and rate limiting on with a shared
 * provider registers "rate_limit". A draining process (ADR-0047) is not ready
 * whatever its checks say: Health answers 503 without running them.
 */
final class Readiness
{
    private const NAME = '/^[a-z][a-z0-9_-]*\z/';

    /** @var array<string, array{check: callable, owner: string}> */
    private static array $checks = [];

    /** @var array<string, true> Framework checks the application removed: never registered again. */
    private static array $downgraded = [];

    /** hrtime(true) of the running request's deadline; null when no readiness run is in progress. */
    private static int|float|null $deadline = null;

    /**
     * Register an application check.
     *
     * @param string   $name  Lowercase letters, digits, '_' and '-', starting with a letter
     * @param callable $check Returns exactly true when the dependency can serve
     * @return void
     * @throws \InvalidArgumentException When the name is invalid or already registered
     */
    public static function register(string $name, callable $check): void
    {
        self::add($name, $check, 'application');
    }

    /**
     * Register a framework-owned check once, unless the application downgraded it.
     *
     * A second registration under the same name is ignored: the first one stands.
     *
     * @param string   $name  The canonical dependency name (database, cache, session, queue)
     * @param callable $check Returns exactly true when the dependency can serve
     * @return void
     * @throws \InvalidArgumentException When the name is invalid
     */
    public static function registerFramework(string $name, callable $check): void
    {
        if (isset(self::$checks[$name]) || isset(self::$downgraded[$name])) {
            return;
        }
        self::add($name, $check, 'framework');
    }

    /**
     * Remove a check. Removing a framework check downgrades that dependency: it
     * is not registered again, so its outage no longer withdraws traffic.
     *
     * @param string $name The check to remove
     * @return bool True when a check was removed
     */
    public static function unregister(string $name): bool
    {
        if (!isset(self::$checks[$name])) {
            return false;
        }
        if (self::$checks[$name]['owner'] === 'framework') {
            self::$downgraded[$name] = true;
        }
        unset(self::$checks[$name]);
        return true;
    }

    /**
     * The registered checks, sorted by name. Never the check itself.
     *
     * @return array<int, array{name: string, owner: string}>
     */
    public static function list(): array
    {
        $names = array_keys(self::$checks);
        sort($names, SORT_STRING);
        return array_map(static fn(string $name): array => ['name' => $name, 'owner' => self::$checks[$name]['owner']], $names);
    }

    /**
     * Remove every application check; framework checks stay.
     *
     * @return void
     */
    public static function clearApplicationChecks(): void
    {
        self::$checks = array_filter(self::$checks, static fn(array $entry): bool => $entry['owner'] === 'framework');
    }

    /**
     * Forget every check and every downgrade (for tests that boot more than once in-process).
     *
     * @return void
     */
    public static function reset(): void
    {
        self::$checks = [];
        self::$downgraded = [];
        self::$deadline = null;
    }

    /**
     * Run every check, in name order, against ONE deadline.
     *
     * Nothing about WHY a check failed is returned: exception text can carry a
     * host or a credential, and the probe is unauthenticated.
     *
     * @param float|null $timeout Seconds for the whole run; null reads TINA4_READINESS_TIMEOUT
     * @return array{0: bool, 1: array<string, array{status: string, latency_ms: int}>}
     *         Whether every check passed, and each check's result keyed by name in ascending byte order
     * @throws SystemRouteError When $timeout is null and TINA4_READINESS_TIMEOUT is invalid
     */
    public static function run(?float $timeout = null): array
    {
        $timeout ??= Health::currentTimeout();
        $entries = self::$checks;
        ksort($entries, SORT_STRING);

        $outer = self::$deadline;
        $deadline = hrtime(true) + (int)round($timeout * 1e9);
        self::$deadline = $deadline;
        $results = [];
        $ready = true;
        try {
            foreach ($entries as $name => $entry) {
                $started = hrtime(true);
                if ($started >= $deadline) {
                    // Out of time before it began: it never runs.
                    $results[(string)$name] = ['status' => 'error', 'latency_ms' => 0];
                    $ready = false;
                    continue;
                }
                try {
                    $ok = ($entry['check'])() === true;
                } catch (\Throwable) {
                    $ok = false;
                }
                $finished = hrtime(true);
                $ok = $ok && $finished <= $deadline;
                $results[(string)$name] = [
                    'status' => $ok ? 'ok' : 'error',
                    'latency_ms' => max(0, (int)round(($finished - $started) / 1e6)),
                ];
                $ready = $ready && $ok;
            }
        } finally {
            self::$deadline = $outer;
        }
        return [$ready, $results];
    }

    /**
     * Seconds left before the running readiness request's deadline, or null
     * when no readiness run is in progress.
     *
     * A check bounds its own blocking calls with this: the framework database
     * check hands it to each driver's connect and statement timeout.
     *
     * @return float|null Seconds remaining (0 when the deadline has passed), or null
     */
    public static function remainingSeconds(): ?float
    {
        if (self::$deadline === null) {
            return null;
        }
        return max(0.0, (self::$deadline - hrtime(true)) / 1e9);
    }

    private static function add(string $name, callable $check, string $owner): void
    {
        if (preg_match(self::NAME, $name) !== 1) {
            throw new \InvalidArgumentException(
                'readiness check name ' . var_export($name, true) . ' is not valid: use lowercase letters, '
                . "digits, '_' and '-', starting with a letter"
            );
        }
        if (isset(self::$checks[$name])) {
            throw new \InvalidArgumentException("readiness check '{$name}' is already registered");
        }
        self::$checks[$name] = ['check' => $check, 'owner' => $owner];
    }
}
