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

namespace Tina4\Database;

/**
 * One connection-string parser for the URL adapters whose parse differs ONLY by
 * default port, instead of one copy per adapter.
 *
 * MySQL and MSSQL parsed a `driver://user:pass@host:port/dbname` URL — or a bare
 * host — into the same {host, port, username, password, database} shape, byte
 * for byte, apart from the default port each supplied. That copy is collapsed
 * here; each adapter keeps a one-line parseConnection() that names its own
 * default port.
 *
 * The consuming adapter provides the private connection fields the bare-host
 * branch falls back to: $username, $password, $port and $database (the
 * constructor-promoted properties MySQLAdapter and MSSQLAdapter already declare).
 *
 * Firebird is deliberately NOT a consumer: its parse adds a host default of "",
 * a TINA4_DATABASE_FIREBIRD_PATH override and path normalisation, and its
 * adapters declare no $port/$database property — engine-specific concerns that
 * live in {@see FirebirdAdapter::parseFirebirdConnection()} instead. PostgreSQL
 * and ODBC build a libpq / PDO DSN string rather than this array, so they are
 * not consumers either.
 */
trait ParsesConnectionTrait
{
    /**
     * Parse a connection string (URL or bare host) into connection params.
     *
     * A `driver://user:pass@host:port/dbname` URL is decomposed field by field,
     * falling back to the constructor credentials when the URL omits them and to
     * $defaultPort when it omits the port. A bare host string uses the
     * constructor params wholesale.
     *
     * @param string $input       A connection URL, or a bare host, or ''
     * @param int    $defaultPort The engine's default port when the URL omits one
     * @return array{host:string, port:int, username:string, password:string, database:string, options:array<string, list<string>>}
     */
    private function parseUrlConnection(#[\SensitiveParameter] string $input, int $defaultPort): array
    {
        if (self::isUrlShaped($input)) {
            $parts = $this->strictUrlParts($input);
            return [
                'host' => $parts['host'] ?? 'localhost',
                'port' => $parts['port'] ?? $defaultPort,
                'username' => isset($parts['user']) ? urldecode($parts['user']) : $this->username,
                'password' => isset($parts['pass']) ? urldecode($parts['pass']) : $this->password,
                'database' => ltrim($parts['path'] ?? '', '/'),
                // ADR-0109: the query is connection options, never the
                // database name. The adapter decides which it honours.
                'options' => \Tina4\DatabaseUrl::queryOptions($parts['query'] ?? null),
            ];
        }

        return [
            'host' => $input ?: 'localhost',
            'port' => $this->port,
            'username' => $this->username,
            'password' => $this->password,
            'database' => $this->database,
            'options' => [],
        ];
    }

    /**
     * Anything URL-shaped goes through the framework's one URL rule -
     * including "mysql:/u:pw@h" and "u:pw@h", which used to fall to the
     * bare-host branch and reach the connect error (and mysqli's own
     * "getaddrinfo for <host> failed") as the raw HOST string, password
     * included (GHSA-h2mr-m3v3-cq8c).
     */
    private static function isUrlShaped(#[\SensitiveParameter] string $input): bool
    {
        return str_contains($input, '@')
            || preg_match('#^[A-Za-z][A-Za-z0-9+.\-]*(?:://|:/|//)#', $input) === 1;
    }

    /**
     * DatabaseUrl::parseParts(), refused without echoing the value.
     *
     * @return array<string, int|string>
     */
    private function strictUrlParts(#[\SensitiveParameter] string $input): array
    {
        try {
            return \Tina4\DatabaseUrl::parseParts($input);
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException(
                (new \ReflectionClass($this))->getShortName() . ': invalid connection URL - ' . $e->getMessage()
            );
        }
    }
}
