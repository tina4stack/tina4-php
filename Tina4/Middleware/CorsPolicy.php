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

/**
 * The one CORS policy a server runs with (ADR-0048).
 *
 * App::start() calls load() after .env: the six TINA4_CORS_* settings are read
 * and validated once, and every request uses the result. An unset key, or one
 * that is empty, takes its default. A list takes a comma-separated string or a
 * JSON array of strings; an empty entry is an error, never dropped. Origins are
 * stored as scheme://host[:port]. A value that cannot work throws
 * CorsConfigError naming the setting; '*' with credentials names both.
 */
final class CorsPolicy
{
    private const TRUE_VALUES = ['true', '1', 'yes', 'on'];
    private const FALSE_VALUES = ['false', '0', 'no', 'off'];
    private const MAX_AGE_LIMIT = 9007199254740991; // the largest integer every runtime holds exactly
    private const TOKEN = '/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/';

    private static ?CorsMiddleware $current = null;

    /** Resolve, validate and keep the policy (App::start()). */
    public static function load(): CorsMiddleware
    {
        return self::$current = self::resolve();
    }

    /** The policy load() kept, or null before any start. */
    public static function current(): ?CorsMiddleware
    {
        return self::$current;
    }

    /** Forget the kept policy (Middleware::reset(), for tests). */
    public static function forget(): void
    {
        self::$current = null;
    }

    /**
     * Read and validate the six settings into a middleware instance.
     *
     * @throws CorsConfigError naming the setting when a value cannot work
     */
    public static function resolve(): CorsMiddleware
    {
        $origins = self::origins();
        $credentials = self::credentials();
        if ($credentials && $origins === ['*']) {
            throw new CorsConfigError(
                "TINA4_CORS_ORIGINS='*' with TINA4_CORS_CREDENTIALS=true cannot work: the Fetch Standard refuses "
                . 'Access-Control-Allow-Origin: * on a credentialed request. List the exact origins instead, e.g. '
                . 'TINA4_CORS_ORIGINS=https://app.example.com, or set TINA4_CORS_CREDENTIALS=false.'
            );
        }
        return new CorsMiddleware(
            implode(',', $origins),
            self::tokens('TINA4_CORS_METHODS', 'GET,POST,PUT,PATCH,DELETE,OPTIONS', 'an HTTP method name', ','),
            self::tokens('TINA4_CORS_HEADERS', 'Content-Type,Authorization,X-Request-ID', 'a header name', ','),
            self::maxAge(),
            $credentials,
            self::tokens('TINA4_CORS_EXPOSE_HEADERS', 'X-Request-ID', "a header name ('*' is not accepted here)", ', '),
        );
    }

    /** The setting's value, or null when it is unset or blank. */
    private static function raw(string $key): ?string
    {
        $value = DotEnv::getEnv($key);
        return ($value === null || trim($value) === '') ? null : $value;
    }

    /** @return list<string> the configured origins, normalised and deduplicated */
    private static function origins(): array
    {
        $value = self::raw('TINA4_CORS_ORIGINS');
        if ($value === null) {
            return [];
        }
        $origins = [];
        foreach (self::settingList('TINA4_CORS_ORIGINS', $value) as $entry) {
            $origin = self::configuredOrigin($entry);
            if ($origin === null) {
                throw new CorsConfigError(
                    "TINA4_CORS_ORIGINS entry '{$entry}' is not an origin: write it as scheme://host[:port] "
                    . "(http or https, no path, query or wildcard host), or null, or '*' on its own."
                );
            }
            $origins[$origin] = true;
        }
        if (isset($origins['*']) && count($origins) > 1) {
            throw new CorsConfigError(
                "TINA4_CORS_ORIGINS='{$value}' is not valid: '*' allows every origin and must be the only "
                . "entry. List the origins, or use '*' alone."
            );
        }
        return array_keys($origins);
    }

    /** A list of RFC 9110 tokens, deduplicated case-insensitively, joined by $glue. */
    private static function tokens(string $key, string $default, string $what, string $glue): string
    {
        $value = self::raw($key);
        if ($value === null) {
            return $default;
        }
        $unique = [];
        foreach (self::settingList($key, $value) as $item) {
            if (!preg_match(self::TOKEN, $item) || ($key === 'TINA4_CORS_EXPOSE_HEADERS' && $item === '*')) {
                throw new CorsConfigError("{$key} entry '{$item}' is not {$what}.");
            }
            $unique[strtolower($item)] ??= $item;
        }
        return implode($glue, $unique);
    }

    private static function credentials(): bool
    {
        $value = self::raw('TINA4_CORS_CREDENTIALS');
        if ($value === null) {
            return false;
        }
        $flag = strtolower(trim($value));
        if (!in_array($flag, [...self::TRUE_VALUES, ...self::FALSE_VALUES], true)) {
            throw new CorsConfigError("TINA4_CORS_CREDENTIALS='{$value}' is not valid: set it to true or false.");
        }
        return in_array($flag, self::TRUE_VALUES, true);
    }

    private static function maxAge(): int
    {
        $value = self::raw('TINA4_CORS_MAX_AGE');
        if ($value === null) {
            return 86400;
        }
        $digits = ltrim(trim($value), '0');
        if (!preg_match('/^[0-9]*$/', trim($value)) || strlen($digits) > 16 || (int) $digits > self::MAX_AGE_LIMIT) {
            throw new CorsConfigError(
                "TINA4_CORS_MAX_AGE='{$value}' is not valid: set it to a whole number of seconds, 0 or more."
            );
        }
        return (int) $digits;
    }

    /**
     * A list setting: a JSON array of strings, or a comma-separated string.
     *
     * @return list<string>
     */
    private static function settingList(string $key, string $value): array
    {
        $text = trim($value);
        $items = str_starts_with($text, '[') ? json_decode($text, true) : explode(',', $text);
        $strings = is_array($items) && array_is_list($items) && count(array_filter($items, 'is_string')) === count($items);
        if (!$strings) {
            throw new CorsConfigError("{$key}='{$value}' is not valid: a list in [...] must be a JSON array of strings.");
        }
        $items = array_map('trim', $items);
        if (in_array('', $items, true)) {
            throw new CorsConfigError("{$key}='{$value}' is not valid: it has an empty entry. Remove the extra comma.");
        }
        return $items;
    }

    /** scheme://host[:port] for a configured origin, '*' or 'null', or null when it is not one. */
    private static function configuredOrigin(string $entry): ?string
    {
        if ($entry === '*' || $entry === 'null') {
            return $entry;
        }
        if (!preg_match('#^(https?)://([^/:?\#@*\s]+|\[[^\]]+\])(?::([0-9]{1,5}))?/?$#i', $entry, $m)) {
            return null;
        }
        $scheme = strtolower($m[1]);
        $port = isset($m[3]) ? (int) $m[3] : null;
        $default = $scheme === 'http' ? 80 : 443;
        return $scheme . '://' . strtolower($m[2]) . ($port === null || $port === $default ? '' : ':' . $port);
    }
}
