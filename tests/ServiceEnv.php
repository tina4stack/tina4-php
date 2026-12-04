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
 * Live-service coordinates for tests, read from the canonical TINA4_TEST_*
 * names (ADR-0038; tests/fixtures/test_env_contract.json), with CI's default
 * as the fallback only.
 *
 * A test that dials 127.0.0.1:6379 (or 11211, 27017, 1883 ...) directly works
 * only where the service happens to sit on its default port. Anywhere else (the
 * Windows lab, a developer box with its own Redis) it either fails to connect
 * or, worse, talks to some other program on that port.
 */
final class ServiceEnv
{
    /** CI's coordinates (tests/fixtures/test_env_contract.json defaults). */
    private const DEFAULTS = [
        'REDIS' => 'redis://127.0.0.1:6379',
        'REDIS_AUTH' => 'redis://:s3cret@127.0.0.1:6381',
        'VALKEY' => 'redis://127.0.0.1:6380',
        'MEMCACHED' => 'memcached://127.0.0.1:11211',
        'MONGO' => 'mongodb://127.0.0.1:27017',
        'MQTT' => 'mqtt://127.0.0.1:1883',
    ];

    private static function env(string $name): ?string
    {
        $value = getenv($name);

        return $value === false || trim($value) === '' ? null : trim($value);
    }

    public static function redisUrl(): string
    {
        return self::env('TINA4_TEST_REDIS_URL') ?? self::DEFAULTS['REDIS'];
    }

    public static function redisAuthUrl(): string
    {
        return self::env('TINA4_TEST_REDIS_AUTH_URL') ?? self::DEFAULTS['REDIS_AUTH'];
    }

    public static function valkeyUrl(): string
    {
        return self::env('TINA4_TEST_VALKEY_URL') ?? self::DEFAULTS['VALKEY'];
    }

    public static function memcachedUrl(): string
    {
        return self::env('TINA4_TEST_MEMCACHED_URL') ?? self::DEFAULTS['MEMCACHED'];
    }

    public static function mongoUri(): string
    {
        return self::env('TINA4_TEST_MONGO_URI') ?? self::DEFAULTS['MONGO'];
    }

    public static function mqttUrl(): string
    {
        return self::env('TINA4_TEST_MQTT_URL') ?? self::DEFAULTS['MQTT'];
    }

    public static function host(string $url): string
    {
        return (string)(parse_url($url, PHP_URL_HOST) ?: '127.0.0.1');
    }

    public static function port(string $url): int
    {
        return (int)(parse_url($url, PHP_URL_PORT) ?: 0);
    }

    /** The Redis/Valkey database index a URL names (`redis://h:p/2` -> 2), 0 when none. */
    public static function db(string $url): int
    {
        return (int) ltrim((string) (parse_url($url, PHP_URL_PATH) ?? ''), '/');
    }

    /** True when a TCP connect to the URL's host:port succeeds. */
    public static function reachable(string $url, float $timeout = 1.0): bool
    {
        $socket = @fsockopen(self::host($url), self::port($url), $errno, $errstr, $timeout);
        if ($socket === false) {
            return false;
        }
        fclose($socket);

        return true;
    }

    /**
     * The URL re-spelled with $scheme, the same userinfo/host/port, and its own
     * path - or $defaultPath (e.g. '/1' for a Redis DB index) only when the URL
     * names none. The coordinate's DB index wins: the lab gives each framework
     * its own Redis/Valkey database, and a test that forced '/1' would share
     * it with every other suite. The lab spells Valkey `redis://`; the cache
     * factory wants `valkey://`.
     */
    public static function rebuild(string $url, ?string $scheme = null, ?string $defaultPath = null, ?string $userinfo = null): string
    {
        $p = parse_url($url) ?: [];
        $auth = $userinfo;
        if ($auth === null && (isset($p['user']) || isset($p['pass']))) {
            $auth = ($p['user'] ?? '') . (isset($p['pass']) ? ':' . $p['pass'] : '');
        }

        return ($scheme ?? ($p['scheme'] ?? 'tcp')) . '://'
            . ($auth !== null && $auth !== '' ? $auth . '@' : '')
            . self::host($url) . ':' . self::port($url)
            . ((isset($p['path']) && $p['path'] !== '' && $p['path'] !== '/') ? $p['path'] : ($defaultPath ?? ''));
    }
}
