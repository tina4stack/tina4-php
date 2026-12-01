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
 * The response header lines of the last http:// or https:// stream request
 * (file_get_contents() and friends).
 *
 * PHP 8.4 added http_get_last_response_headers(); PHP 8.5 deprecates the
 * predefined local $http_response_header that older versions populate. A
 * caller passes `$http_response_header ?? null`, which PHP reads (without a
 * deprecation) only on 8.2 and 8.3, where the function does not exist.
 */
final class HttpResponseHeaders
{
    /**
     * @param array<int, string>|null $legacy The caller's `$http_response_header ?? null`
     * @return array<int, string> Header lines, status line(s) included; [] when no response arrived
     */
    public static function last(?array $legacy): array
    {
        if (function_exists('http_get_last_response_headers')) {
            return http_get_last_response_headers() ?? [];
        }
        return $legacy ?? [];
    }
}
