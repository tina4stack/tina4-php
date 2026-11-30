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
 * A REAL HTTPS listener used by ApiRedirectPolicyTest to drive a TLS-to-plain
 * redirect over real sockets. `php -S` cannot speak TLS, so this owns its own
 * `tls://` listener with a throwaway self-signed certificate the test writes.
 *
 * Usage:  php api_tls_redirect_server.php <port> <cert-and-key.pem>
 *
 * Routes:
 *   /redirect?code=<3xx>&to=<urlencoded absolute url>  -> that redirect
 *   anything else                                      -> 200 {"tls":true,"method":...}
 */

$port = (int)($argv[1] ?? 0);
$pem = (string)($argv[2] ?? '');
if ($port <= 0 || !is_file($pem)) {
    fwrite(STDERR, "usage: api_tls_redirect_server.php <port> <cert-and-key.pem>\n");
    exit(1);
}

$context = stream_context_create(['ssl' => ['local_cert' => $pem, 'verify_peer' => false]]);
$listener = @stream_socket_server(
    "tls://127.0.0.1:{$port}",
    $errno,
    $errstr,
    STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    $context
);
if ($listener === false) {
    fwrite(STDERR, "could not bind 127.0.0.1:{$port}: {$errstr} ({$errno})\n");
    exit(1);
}

while (true) {
    // The readiness probe is a plain TCP connect, so its handshake fails: skip it.
    $conn = @stream_socket_accept($listener, -1);
    if ($conn === false) {
        continue;
    }
    stream_set_timeout($conn, 5);
    $head = '';
    while (!str_contains($head, "\r\n\r\n")) {
        $line = fgets($conn);
        if ($line === false) {
            break;
        }
        $head .= $line;
    }
    if (!preg_match('#^([A-Z]+) (\S+) HTTP/#', $head, $request)) {
        @fclose($conn);
        continue;
    }
    $query = [];
    parse_str((string)parse_url($request[2], PHP_URL_QUERY), $query);
    if (parse_url($request[2], PHP_URL_PATH) === '/redirect') {
        $code = (int)($query['code'] ?? 302);
        $response = "HTTP/1.1 {$code} Redirect\r\nLocation: " . str_replace(["\r", "\n"], '', (string)($query['to'] ?? '/'))
            . "\r\nContent-Length: 0\r\nConnection: close\r\n\r\n";
    } else {
        $body = (string)json_encode(['tls' => true, 'method' => $request[1]]);
        $response = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body)
            . "\r\nConnection: close\r\n\r\n" . $body;
    }
    @fwrite($conn, $response);
    @fclose($conn);
}
