<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

namespace Tina4\Middleware;

/**
 * The CORS warn-once ledger: keyed by REASON only (unconfigured, denied,
 * wildcard-credentials), never by origin, so a scripted probe cannot flood the
 * log or grow the ledger (ADR-0048, ADR-0066 s5).
 *
 * Tina4's socket server forks a child per request, and a child's memory dies
 * with it, so an in-memory ledger alone warned once per REQUEST. Before it
 * forks, the serving process calls share(): a private directory the children
 * record a reason in by creating a file named after it, exclusively, so
 * exactly one child logs each reason. It holds at most one file per reason and
 * never an origin, and the serving process removes it when it stops.
 */
final class CorsReasonLedger
{
    private const REASONS = ['unconfigured', 'denied', 'wildcard-credentials'];

    /** @var array<string, true> */
    private static array $seen = [];
    private static ?string $dir = null;
    private static int $owner = 0;

    /** True the first time $reason is recorded in this serving process. */
    public static function record(string $reason): bool
    {
        if (isset(self::$seen[$reason])) {
            return false;
        }
        self::$seen[$reason] = true;
        if (self::$dir === null) {
            return true;
        }
        $marker = @fopen(self::$dir . DIRECTORY_SEPARATOR . $reason, 'x');
        if ($marker === false) {
            return false;
        }
        fclose($marker);
        return true;
    }

    /** @return list<string> the reasons recorded so far - never an origin */
    public static function reasons(): array
    {
        $reasons = array_keys(self::$seen);
        foreach (self::REASONS as $reason) {
            if (self::$dir !== null && !in_array($reason, $reasons, true) && is_file(self::$dir . DIRECTORY_SEPARATOR . $reason)) {
                $reasons[] = $reason;
            }
        }
        return $reasons;
    }

    /** Forget every recorded reason (test seam). */
    public static function reset(): void
    {
        self::$seen = [];
        self::removeMarkers();
    }

    /** Share the ledger with the request children this process is about to fork. */
    public static function share(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tina4-cors-ledger-' . getmypid() . '-' . bin2hex(random_bytes(6));
        if (!@mkdir($dir, 0700)) {
            return; // the in-memory ledger still bounds each child
        }
        foreach (array_keys(self::$seen) as $reason) {
            @touch($dir . DIRECTORY_SEPARATOR . $reason);
        }
        self::$dir = $dir;
        self::$owner = getmypid();
    }

    /** Remove the shared directory; only the serving process that made it does. */
    public static function release(): void
    {
        if (self::$dir === null || getmypid() !== self::$owner) {
            return;
        }
        self::removeMarkers();
        @rmdir(self::$dir);
        self::$dir = null;
    }

    /** The shared directory, or null when this process does not fork. */
    public static function path(): ?string
    {
        return self::$dir;
    }

    private static function removeMarkers(): void
    {
        foreach (self::$dir === null ? [] : self::REASONS as $reason) {
            @unlink(self::$dir . DIRECTORY_SEPARATOR . $reason);
        }
    }
}
