<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


/**
 * Tina4 — The Intelligent Native Application 4ramework
 * Copyright (c) 2026 Code Infinity
 * License: MPL-2.0 https://mozilla.org/MPL/2.0/
 */

namespace Tina4;

/**
 * Secret-valued options in a connection URL's query string or a keyword DSN.
 *
 * An option is secret-valued when its name, case-insensitively, is
 * `password`, `pass`, `pwd`, `passwd` or `sslpassword`, or contains
 * `password`, `secret` or `token` (`api_token`, `client_secret`). Its VALUE is
 * shown as {@see DatabaseUrl::REDACTED} wherever Tina4 renders a URL; the key
 * and every other option (`sslmode`, `charset`) stay readable (ADR-0113).
 * {@see DatabaseUrl::redact()} is the one rule that uses it.
 *
 * @internal
 */
final class SecretUrlOptions
{
    /** The secret-valued option names, as a case-insensitive regex fragment. */
    public const KEY_PATTERN = '[A-Za-z0-9_.\\-]*(?:password|secret|token)[A-Za-z0-9_.\\-]*|pass|pwd|passwd';

    /** True when the (percent-decoded) option name is secret-valued. */
    public static function isSecret(string $key): bool
    {
        return (bool) preg_match('/^(?:' . self::KEY_PATTERN . ')$/i', rawurldecode($key));
    }

    /**
     * Mask the values of secret-valued options in a URL's query string: from
     * the first '?' at or after $from to a '#' or whitespace, each
     * '&'-separated pair whose key is secret-valued keeps its key and shows
     * REDACTED as its value.
     */
    public static function maskQuery(#[\SensitiveParameter] string $value, int $from): string
    {
        $query = strpos($value, '?', $from);
        if ($query === false) {
            return $value;
        }
        $end = $query + 1 + strcspn($value, "#\r\n\t ", $query + 1);
        $pairs = explode('&', substr($value, $query + 1, $end - $query - 1));
        foreach ($pairs as $i => $pair) {
            $eq = strpos($pair, '=');
            if ($eq !== false && self::isSecret(substr($pair, 0, $eq))) {
                $pairs[$i] = substr($pair, 0, $eq + 1) . DatabaseUrl::REDACTED;
            }
        }
        return substr($value, 0, $query + 1) . implode('&', $pairs) . substr($value, $end);
    }

    /**
     * Parsed options with every secret-valued option's values shown as REDACTED.
     *
     * @param array<string, list<string>> $options
     * @return array<string, list<string>>
     */
    public static function redact(array $options): array
    {
        foreach ($options as $key => $values) {
            if (self::isSecret((string) $key)) {
                $options[$key] = array_fill(0, count($values), DatabaseUrl::REDACTED);
            }
        }
        return $options;
    }

    /**
     * The secret-valued option values in a raw query, raw and decoded, three
     * characters or longer (a shorter one would mask every occurrence of those
     * letters in a message).
     *
     * @return list<string>
     */
    public static function valuesIn(#[\SensitiveParameter] ?string $query): array
    {
        $values = [];
        foreach (explode('&', (string) $query) as $pair) {
            $eq = strpos($pair, '=');
            if ($eq === false || !self::isSecret(substr($pair, 0, $eq))) {
                continue;
            }
            foreach ([substr($pair, $eq + 1), rawurldecode(substr($pair, $eq + 1))] as $secret) {
                if (strlen($secret) >= 3) {
                    $values[] = $secret;
                }
            }
        }
        return $values;
    }
}
