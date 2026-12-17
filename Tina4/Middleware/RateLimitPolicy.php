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
use Tina4\Server;
use Tina4\TrustedProxy;

/**
 * The rate limiter's policy (ADR-0049, amended 2026-12-08: OFF by default),
 * the same in all four frameworks and read once, at startup:
 *
 *   TINA4_RATE_LIMIT      off when unset, empty, 0, false, off or no; true, on
 *                         or yes turn it on at 240 per window; a positive whole
 *                         number turns it on at that limit.
 *   TINA4_RATE_WINDOW     seconds, a decimal greater than zero (default 60).
 *                         Checked even while limiting is off.
 *   TINA4_RATE_LIMIT_URL  memory:// (default, one process) or
 *                         redis://[[user]:password@]host[:port][/db][?prefix=name]
 *                         (valkey:// too) to share one quota between processes.
 *   TINA4_TRUSTED_PROXIES checked here too, since it decides the client key.
 *
 * A value that cannot work throws RateLimitConfigError naming the setting; a
 * URL password never appears in the message.
 */
final class RateLimitPolicy
{
    public const DEFAULT_LIMIT = 240;
    public const DEFAULT_WINDOW = 60;
    public const DEFAULT_URL = 'memory://';
    public const DEFAULT_PREFIX = 'tina4:rl';
    public const SAFE_INTEGER_MAX = 9007199254740991;

    /** Stands for "every request runs in its own process" in effectiveWorkers(). */
    public const FRESH_PROCESS = PHP_INT_MAX;

    /** The values that switch limiting off, as for every Tina4 opt-out (ADR-0101). */
    private const OFF_VALUES = ['false', '0', 'no', 'off'];

    /** The values that switch it on at the default limit. */
    private const ON_VALUES = ['true', 'on', 'yes'];

    /**
     * @param bool $enabled The dispatcher limits every request
     * @param bool $off The operator switched limiting off, so a registered limiter stands down too
     * @param int $limit Requests per window, the bucket's capacity
     * @param int|float $window Seconds for a full refill
     * @param string $url The TINA4_RATE_LIMIT_URL as given (memory:// when unset)
     * @param array<string, true> $probePaths Health and readiness paths, never counted
     */
    public function __construct(
        public readonly bool $enabled,
        public readonly bool $off,
        public readonly int $limit,
        public readonly int|float $window,
        public readonly string $url,
        public readonly array $probePaths,
    ) {
    }

    /**
     * Read the policy from an environment. Every setting is checked whether or
     * not limiting is on, so a typo is found the day it is written.
     *
     * @param array<string, string>|null $env The settings, or null for the process environment
     * @return self
     * @throws RateLimitConfigError naming the setting that cannot work
     */
    public static function parse(?array $env = null): self
    {
        $read = static fn(string $name): string => $env === null
            ? (string)(DotEnv::getEnv($name) ?? '')
            : (string)($env[$name] ?? '');

        [$enabled, $off, $limit] = self::parseLimit($read('TINA4_RATE_LIMIT'));
        $window = self::parseWindow($read('TINA4_RATE_WINDOW'));
        $url = self::parseUrl($read('TINA4_RATE_LIMIT_URL'));
        TrustedProxy::parse($read('TINA4_TRUSTED_PROXIES')); // TrustedProxyConfigError is a RateLimitConfigError
        return new self($enabled, $off, $limit, $window, $url['raw'], self::probePaths($read));
    }

    /** @return array{0: bool, 1: bool, 2: int} enabled, off, limit */
    private static function parseLimit(string $raw): array
    {
        $value = trim($raw);
        $lowered = strtolower($value);
        if ($lowered === '' || in_array($lowered, self::OFF_VALUES, true)) {
            return [false, $lowered !== '', self::DEFAULT_LIMIT];
        }
        if (in_array($lowered, self::ON_VALUES, true)) {
            return [true, false, self::DEFAULT_LIMIT];
        }
        if (ctype_digit($value) && strlen(ltrim($value, '0')) <= 16) {
            $limit = (int)$value;
            if ($limit > 0 && $limit <= self::SAFE_INTEGER_MAX) {
                return [true, false, $limit];
            }
        }
        throw new RateLimitConfigError(
            "TINA4_RATE_LIMIT='{$raw}' is not valid: set it to a positive whole number of requests per "
            . 'window, to true to limit at 240, or to off.'
        );
    }

    private static function parseWindow(string $raw): int|float
    {
        $value = trim($raw);
        if ($value === '') {
            return self::DEFAULT_WINDOW;
        }
        if (preg_match('/^[0-9]+(\.[0-9]+)?$/D', $value) === 1) {
            $number = (float)$value;
            if (is_finite($number) && $number > 0) {
                return floor($number) === $number && $number <= self::SAFE_INTEGER_MAX ? (int)$number : $number;
            }
        }
        throw new RateLimitConfigError(
            "TINA4_RATE_WINDOW='{$raw}' is not valid: set it to a number of seconds greater than zero, "
            . 'e.g. 60 or 0.5.'
        );
    }

    /**
     * The URL with any password replaced by ***, safe for a log line or an error.
     *
     * @param string $raw A provider URL
     * @return string The URL with its userinfo password (or a lone password) masked
     */
    public static function redactUrl(string $raw): string
    {
        return (string)preg_replace_callback(
            '#^([A-Za-z][A-Za-z0-9+.\-]*://)([^/?\#]*)@#',
            static function (array $match): string {
                $colon = strpos($match[2], ':');
                return $match[1] . ($colon === false ? '***' : substr($match[2], 0, $colon) . ':***') . '@';
            },
            $raw
        );
    }

    /**
     * Parse TINA4_RATE_LIMIT_URL.
     *
     * @param string $raw The setting's value; empty means memory://
     * @return array{scheme: string, host: string, port: int, db: int, username: ?string, password: ?string, prefix: string, raw: string}
     * @throws RateLimitConfigError naming TINA4_RATE_LIMIT_URL, with any password redacted
     */
    public static function parseUrl(string $raw): array
    {
        $text = trim($raw);
        if ($text === '' || $text === self::DEFAULT_URL) {
            return ['scheme' => 'memory', 'host' => '', 'port' => 0, 'db' => 0, 'username' => null,
                'password' => null, 'prefix' => self::DEFAULT_PREFIX, 'raw' => self::DEFAULT_URL];
        }

        if (preg_match('#^([A-Za-z][A-Za-z0-9+.\-]*)://(.*)$#sD', $text, $match) !== 1) {
            throw self::urlError($text, 'it has no scheme');
        }
        $scheme = strtolower($match[1]);
        if (!in_array($scheme, ['redis', 'valkey'], true)) {
            throw self::urlError($text, "{$scheme}:// is not a rate-limit provider");
        }
        [$rest, $query] = array_pad(explode('?', $match[2], 2), 2, '');
        [$authority, $path] = array_pad(explode('/', $rest, 2), 2, '');
        $at = strrpos($authority, '@');
        [$username, $password] = self::splitUserinfo($at === false ? '' : substr($authority, 0, $at));
        [$host, $portText] = self::splitHostPort($text, $at === false ? $authority : substr($authority, $at + 1));
        $dbText = trim($path, '/');
        self::checkUrlParts($text, $host, $portText, $dbText);
        return ['scheme' => $scheme, 'host' => $host, 'port' => (int)($portText ?: 6379), 'db' => (int)$dbText,
            'username' => $username, 'password' => $password, 'prefix' => self::prefixFrom($query), 'raw' => $text];
    }

    /** The key prefix from the URL's query (?prefix=name), else tina4:rl. */
    private static function prefixFrom(string $query): string
    {
        parse_str($query, $params);
        $prefix = $params['prefix'] ?? null;
        return is_string($prefix) && $prefix !== '' ? $prefix : self::DEFAULT_PREFIX;
    }

    /** The error for a URL that cannot work, its password redacted. */
    private static function urlError(string $text, string $reason): RateLimitConfigError
    {
        return new RateLimitConfigError(
            "TINA4_RATE_LIMIT_URL='" . self::redactUrl($text) . "' is not valid: {$reason}. Use memory:// for "
            . 'one process, or redis://[[user]:password@]host[:port][/db][?prefix=name] (valkey:// too).'
        );
    }

    /**
     * [username, password] from "user:password", ":password" or a lone "password".
     *
     * @return array{0: ?string, 1: ?string}
     */
    private static function splitUserinfo(string $userinfo): array
    {
        if ($userinfo === '') {
            return [null, null];
        }
        $colon = strpos($userinfo, ':');
        if ($colon === false) {
            // redis://secret@host is the password form many clients accept.
            return [null, rawurldecode($userinfo)];
        }
        $user = rawurldecode(substr($userinfo, 0, $colon));
        return [$user !== '' ? $user : null, rawurldecode(substr($userinfo, $colon + 1))];
    }

    /**
     * [host, port text] from "host", "host:port" or "[v6]:port".
     *
     * @return array{0: string, 1: string}
     */
    private static function splitHostPort(string $text, string $hostport): array
    {
        if (str_starts_with($hostport, '[')) {
            $close = strpos($hostport, ']');
            if ($close === false) {
                throw self::urlError($text, 'the host is malformed');
            }
            return [substr($hostport, 1, $close - 1), ltrim(substr($hostport, $close + 1), ':')];
        }
        $colon = strrpos($hostport, ':');
        return $colon === false ? [$hostport, ''] : [substr($hostport, 0, $colon), substr($hostport, $colon + 1)];
    }

    private static function checkUrlParts(string $text, string $host, string $portText, string $dbText): void
    {
        if ($host === '') {
            throw self::urlError($text, 'it has no host');
        }
        if ($portText !== '' && !(ctype_digit($portText) && (int)$portText > 0 && (int)$portText < 65536)) {
            throw self::urlError($text, "the port '{$portText}' is not a number from 1 to 65535");
        }
        if ($dbText !== '' && !ctype_digit($dbText)) {
            throw self::urlError($text, "the database '{$dbText}' is not a number");
        }
    }

    /**
     * How many serving processes share this policy (ADR-0049).
     *
     * A SAPI that runs each request with fresh PHP state (php-fpm, CGI, Apache
     * mod_php, `php -S`) counts as more than one, since a memory store cannot
     * outlive its request there. Tina4's own server counts the pool it starts
     * (TINA4_SERVE_WORKERS); its per-request fork does not, because the
     * decision is taken in the parent before the fork. Anything else that is
     * long-running declares itself in WEB_CONCURRENCY.
     *
     * @param array<string, string>|null $env The settings, or null for the process environment
     * @param string $sapi The PHP SAPI name
     * @return int The worker count, FRESH_PROCESS for a per-request SAPI
     */
    public static function effectiveWorkers(?array $env = null, string $sapi = PHP_SAPI): int
    {
        if (!in_array($sapi, ['cli', 'phpdbg', 'embed', 'micro'], true)) {
            return self::FRESH_PROCESS;
        }
        $pool = Server::plannedWorkerCount();
        if ($pool > 1) {
            return $pool;
        }
        $raw = trim($env === null ? (string)(DotEnv::getEnv('WEB_CONCURRENCY') ?? '') : (string)($env['WEB_CONCURRENCY'] ?? ''));
        return ctype_digit($raw) && (int)$raw > 0 ? (int)$raw : 1;
    }

    /**
     * Limiting on with memory:// and more than one worker stops startup: each
     * worker would count on its own and multiply the limit.
     *
     * @param bool $enabled Whether limiting is on
     * @param string $url The TINA4_RATE_LIMIT_URL
     * @param int $workers The serving processes, FRESH_PROCESS for a per-request SAPI
     * @return void
     * @throws RateLimitConfigError naming TINA4_RATE_LIMIT_URL
     */
    public static function validateTopology(bool $enabled, string $url, int $workers): void
    {
        if (!$enabled || $workers <= 1 || self::parseUrl($url)['scheme'] !== 'memory') {
            return;
        }
        $where = $workers === self::FRESH_PROCESS
            ? 'when every request runs in a fresh process (' . PHP_SAPI . ')'
            : "across {$workers} workers";
        throw new RateLimitConfigError(
            "TINA4_RATE_LIMIT_URL=memory:// cannot hold one quota {$where}: each process would count on its "
            . 'own and multiply the limit. Set TINA4_RATE_LIMIT_URL to a shared redis:// (or valkey://) URL, '
            . 'run one worker, or switch TINA4_RATE_LIMIT off.'
        );
    }

    /**
     * @param callable(string): string $read
     * @return array<string, true>
     */
    private static function probePaths(callable $read): array
    {
        $health = trim($read('TINA4_HEALTH_PATH')) ?: '/__health';
        $ready = trim($read('TINA4_READINESS_PATH')) ?: '/__ready';
        $paths = [];
        foreach ([$health, '/__health', '/health', $ready, '/__ready', '/ready'] as $path) {
            $paths[self::normalisePath($path)] = true;
        }
        return $paths;
    }

    /**
     * A path without its query and trailing slashes, "/" for the root.
     *
     * @param string $path A request path
     * @return string The normalised path
     */
    public static function normalisePath(string $path): string
    {
        $trimmed = rtrim(explode('?', $path, 2)[0], '/');
        return $trimmed === '' ? '/' : $trimmed;
    }

    /**
     * Whether a path is a health or readiness probe, which is never counted. Exact paths only.
     *
     * @param string $path The request path
     * @return bool True for a probe
     */
    public function isProbe(string $path): bool
    {
        return isset($this->probePaths[self::normalisePath($path)]);
    }
}
