<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


declare(strict_types=1);

/**
 * A REAL TCP listener that records the exact bytes every client wrote, used by
 * ApiHeaderInjectionTest.
 *
 * It owns its own listener (`stream_socket_server`) rather than running under
 * `php -S` because `php -S` parses the request: a smuggled header becomes an
 * ordinary $_SERVER entry and a smuggled second request is a separate log line,
 * so the test could not tell "sent" from "parsed". Here the raw request bytes,
 * including anything after the first blank line, are appended verbatim to the
 * capture file, so the test asserts on what actually crossed the wire.
 *
 * Each connection: read the head, read Content-Length body bytes, then keep
 * reading until the client has been quiet for a short window (that is where a
 * smuggled second request would land), append everything to the capture file,
 * answer 200 {"ok":true} and close.
 *
 * Usage:  php api_raw_capture_server.php <port> <capture-file>
 */

$port = (int)($argv[1] ?? 0);
$capture = (string)($argv[2] ?? '');
if ($port <= 0 || $capture === '') {
    fwrite(STDERR, "usage: api_raw_capture_server.php <port> <capture-file>\n");
    exit(1);
}

$listener = @stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $errstr);
if ($listener === false) {
    fwrite(STDERR, "could not bind 127.0.0.1:{$port}: {$errstr} ({$errno})\n");
    exit(1);
}

/**
 * Read everything the client sends until it goes quiet for $idle seconds.
 *
 * @param resource $conn
 */
$readAll = static function ($conn, float $idle): string {
    $raw = '';
    stream_set_blocking($conn, false);
    $quietSince = microtime(true);
    while (microtime(true) - $quietSince < $idle) {
        $read = [$conn];
        $write = null;
        $except = null;
        if (@stream_select($read, $write, $except, 0, 20000) > 0) {
            $chunk = fread($conn, 65536);
            if ($chunk === false || ($chunk === '' && feof($conn))) {
                break;
            }
            if ($chunk !== '') {
                $raw .= $chunk;
                $quietSince = microtime(true);
            }
        }
    }
    return $raw;
};

while (true) {
    $conn = @stream_socket_accept($listener, -1);
    if ($conn === false) {
        continue;
    }
    // The readiness probe connects and closes with zero bytes; record nothing.
    $raw = $readAll($conn, 0.25);
    if ($raw !== '') {
        file_put_contents($capture, $raw . "\n--END-OF-CONNECTION--\n", FILE_APPEND);
        $body = '{"ok":true}';
        // GET /set-cookie also sets a cookie, so a client's cookie jar can be exercised.
        $setCookie = str_starts_with($raw, 'GET /set-cookie ') ? "Set-Cookie: jar=1\r\n" : '';
        @fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n{$setCookie}Content-Length: "
            . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
    }
    @fclose($conn);
}
