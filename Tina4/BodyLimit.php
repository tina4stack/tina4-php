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
 * The request body cap that applies to one request, and the 413 that names it
 * (ADR-0068 section 4, ADR-0121).
 *
 * One place for both, so the socket server (which checks from the request
 * head) and Request (which checks what a host SAPI already received) refuse
 * the same request with the same bytes.
 */
final class BodyLimit
{
    /** The name a 413 over the global cap gives. */
    public const GLOBAL_SOURCE = 'TINA4_MAX_UPLOAD_SIZE';

    /** The name a 413 over a route's own cap gives, spelled as the contract spells it. */
    public const ROUTE_SOURCE = "the route's max_body_size";

    /**
     * The cap for a request, and the name to report it under: the matched
     * route's maxBodySize when it sets one, else $globalLimit.
     *
     * @param string $method      The request method
     * @param string $rawPath     The path as sent, without the query string
     * @param int    $globalLimit TINA4_MAX_UPLOAD_SIZE, already resolved
     * @return array{0: int, 1: string} [limit in bytes, source name]
     */
    public static function forRequest(string $method, string $rawPath, int $globalLimit): array
    {
        $routeLimit = Router::bodyLimitFor($method, $rawPath);
        return $routeLimit === null
            ? [$globalLimit, self::GLOBAL_SOURCE]
            : [$routeLimit, self::ROUTE_SOURCE];
    }

    /**
     * The one 413 wording: it names the setting that refused the body.
     *
     * @param string|int $bytes  The declared or received body size
     * @param string     $source The setting's name (a constant above, or TINA4_MAX_REQUEST_BODY)
     * @param int        $limit  That setting's value in bytes
     * @return string The error message
     */
    public static function message(string|int $bytes, string $source, int $limit): string
    {
        return "Request body ({$bytes} bytes) exceeds {$source} ({$limit} bytes)";
    }
}
