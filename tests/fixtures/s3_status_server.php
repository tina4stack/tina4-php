<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


/**
 * A real HTTP listener answering a scripted sequence of statuses
 * (S3ClientRetriesTest). Each request's "METHOD /path" is appended to <log>.
 * A status of "drop" closes the connection without an answer. Its own process
 * (started through TestServer::startScript), so it runs on every OS.
 * Usage: php s3_status_server.php <port> <log> <statusesJson>
 */

[, $port, $log, $statusesJson] = $argv;
$statuses = json_decode($statusesJson, true) ?: [];

$srv = @stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $errstr);
if ($srv === false) {
    fwrite(STDERR, "bind failed: {$errstr}\n");
    exit(1);
}
$i = 0;
while (true) {
    $conn = @stream_socket_accept($srv, 30);
    if ($conn === false) {
        continue;
    }
    $reqLine = fgets($conn);
    if ($reqLine === false || trim($reqLine) === '') {
        fclose($conn); // a readiness probe, not a request - don't record
        continue;
    }
    $bits = explode(' ', trim($reqLine));
    $len = 0;
    while (($h = fgets($conn)) !== false && trim($h) !== '') {
        if (stripos($h, 'content-length:') === 0) {
            $len = (int)trim(explode(':', $h, 2)[1]);
        }
    }
    if ($len > 0) {
        fread($conn, $len);
    }
    file_put_contents($log, ($bits[0] ?? '') . ' ' . ($bits[1] ?? '') . "\n", FILE_APPEND);
    $next = $statuses[$i] ?? 200;
    $i++;
    if ($next === 'drop') {
        fclose($conn); // dropped connection: no answer
        continue;
    }
    $body = ($next >= 200 && $next < 300) ? 'ok' : 'err';
    $resp = "HTTP/1.1 {$next} X\r\nContent-Length: " . strlen($body) . "\r\n";
    if ($next === 429 || $next === 503) {
        $resp .= "Retry-After: 0\r\n";
    }
    $resp .= "Connection: close\r\n\r\n{$body}";
    fwrite($conn, $resp);
    fclose($conn);
}
