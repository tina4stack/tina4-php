<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


declare(strict_types=1);

// Global namespace, like PgTestEnv: this repo maps PSR-4 Tina4\ -> Tina4/, so a
// Tina4\Tests\... class here would never autoload. tests/bootstrap.php requires
// this file, so every test can just use it.

/**
 * The ONE place the suite reads the live MSSQL coordinate (ADR-0038).
 *
 * TINA4_TEST_MSSQL_URL is canonical; the TINA4_TEST_MSSQL_HOST / _PORT /
 * _USERNAME / _PASSWORD / _DB parts are the fallback when it is unset, and the
 * CI defaults are the last resort. Every MSSQL test builds its connection from
 * here, so a URL option set by the environment reaches every case.
 *
 * Why that matters: on Windows PHP connects through ext-sqlsrv and ODBC Driver
 * 18, which encrypts by default and VERIFIES the server certificate, so a dev
 * server with a self-signed certificate is refused unless the coordinate opts
 * in with `?trustServerCertificate=true` (ADR-0113). Tests that rebuilt the
 * URL from the parts dropped that option and could never connect there.
 */
final class MssqlTestEnv
{
    private const DEFAULT_HOST = '127.0.0.1';
    private const DEFAULT_PORT = 1433;
    private const DEFAULT_USER = 'sa';
    private const DEFAULT_PASSWORD = 'TinaSQL123!Secure';
    private const DEFAULT_DB = 'tina4_test';

    private static function env(string $name): ?string
    {
        $value = getenv($name);

        return $value === false || trim($value) === '' ? null : trim($value);
    }

    /** @return array{host:string, port:int, user:string, pass:string, db:string, query:string} */
    private static function parts(): array
    {
        $url = self::env('TINA4_TEST_MSSQL_URL');
        if ($url !== null) {
            $p = parse_url($url) ?: [];

            return [
                'host' => (string)($p['host'] ?? self::DEFAULT_HOST),
                'port' => (int)($p['port'] ?? self::DEFAULT_PORT),
                'user' => isset($p['user']) ? rawurldecode($p['user']) : self::DEFAULT_USER,
                'pass' => isset($p['pass']) ? rawurldecode($p['pass']) : self::DEFAULT_PASSWORD,
                'db' => ltrim((string)($p['path'] ?? ''), '/') ?: self::DEFAULT_DB,
                'query' => (string)($p['query'] ?? ''),
            ];
        }

        $password = getenv('TINA4_TEST_MSSQL_PASSWORD');

        return [
            'host' => self::env('TINA4_TEST_MSSQL_HOST') ?? self::DEFAULT_HOST,
            'port' => (int)(self::env('TINA4_TEST_MSSQL_PORT') ?? self::DEFAULT_PORT),
            'user' => self::env('TINA4_TEST_MSSQL_USERNAME') ?? self::DEFAULT_USER,
            'pass' => $password !== false ? $password : self::DEFAULT_PASSWORD,
            'db' => self::env('TINA4_TEST_MSSQL_DB') ?? self::DEFAULT_DB,
            'query' => '',
        ];
    }

    public static function host(): string
    {
        return self::parts()['host'];
    }

    public static function port(): int
    {
        return self::parts()['port'];
    }

    public static function username(): string
    {
        return self::parts()['user'];
    }

    public static function password(): string
    {
        return self::parts()['pass'];
    }

    public static function database(): string
    {
        return self::parts()['db'];
    }

    /** True when a TCP connect to the server succeeds. */
    public static function reachable(float $timeout = 1.0): bool
    {
        $socket = @fsockopen(self::host(), self::port(), $errno, $errstr, $timeout);
        if ($socket === false) {
            return false;
        }
        fclose($socket);

        return true;
    }

    /**
     * `mssql://host:port/<db>[?options]` WITHOUT credentials, for the tests that
     * pass username/password separately. $database overrides the coordinate's.
     */
    public static function url(?string $database = null): string
    {
        $p = self::parts();
        $url = sprintf('mssql://%s:%d/%s', $p['host'], $p['port'], $database ?? $p['db']);

        return $p['query'] !== '' ? $url . '?' . $p['query'] : $url;
    }

    /** The same URL with the credentials embedded (userinfo, percent-encoded). */
    public static function urlWithCredentials(?string $database = null): string
    {
        $p = self::parts();
        $url = sprintf(
            'mssql://%s:%s@%s:%d/%s',
            rawurlencode($p['user']),
            rawurlencode($p['pass']),
            $p['host'],
            $p['port'],
            $database ?? $p['db']
        );

        return $p['query'] !== '' ? $url . '?' . $p['query'] : $url;
    }
}
