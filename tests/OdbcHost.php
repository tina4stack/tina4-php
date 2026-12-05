<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


declare(strict_types=1);

// Global namespace, like FreePort and TestServer: this repo maps PSR-4
// Tina4\ -> Tina4/, so a Tina4\Tests\... class here would never autoload.
// tests/bootstrap.php requires this file, so every test can just use it.

use PHPUnit\Framework\Assert;

/**
 * Is the ODBC DRIVER named in a DSN installed on this host?
 *
 * The ODBC source (a PostgreSQL database) is a lab service; the client driver
 * (psqlODBC) is a HOST install that the lab cannot supply. When the driver
 * manager answers SQLSTATE IM002 ("data source name not found and no default
 * driver specified") the case cannot run on this host, and it says so with the
 * machine-readable tag [needs:odbc-driver]. Any other failure (a wrong password,
 * a down server) is NOT excused: it is left for the test to fail on.
 */
final class OdbcHost
{
    public static function requireDriverFor(string $dsn): void
    {
        if (!function_exists('odbc_connect')) {
            Assert::markTestSkipped('[needs:runtime=odbc] ext-odbc not loaded');
        }
        $link = @odbc_connect($dsn, '', '');
        if ($link !== false) {
            odbc_close($link);
            return;
        }
        if (odbc_error() === 'IM002') {
            $driver = preg_match('/DRIVER=\{([^}]*)\}/i', $dsn, $m) === 1 ? $m[1] : 'the DSN driver';
            Assert::markTestSkipped(
                "[needs:odbc-driver] the ODBC driver '{$driver}' is not installed on this host (SQLSTATE IM002)"
            );
        }
    }
}
