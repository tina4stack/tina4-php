<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * A raw-socket upstream for ChunkSizeValidationTest: it answers each request
 * with a hand-written Transfer-Encoding: chunked body, so the chunk-size line
 * is exactly the bytes a misbehaving upstream would send (php -S cannot).
 *
 *   /oversized  chunk size of 20 hex digits (past PHP_INT_MAX)
 *   /nonhex     chunk size that is not hexadecimal
 *   /ok         a valid chunked JSON body (an OpenAI-shaped chat answer)
 */

$port = (int)($argv[1] ?? 0);
$server = stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $error);
if ($server === false) {
    fwrite(STDERR, "chunked upstream failed: {$error} ({$errno})\n");
    exit(1);
}

$okBody = json_encode([
    'model' => 'fixture-model',
    'choices' => [['message' => ['content' => 'hello world'], 'finish_reason' => 'stop']],
    'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 2, 'total_tokens' => 3],
]);

while (true) {
    $client = @stream_socket_accept($server, 1);
    if ($client === false) {
        continue;
    }
    stream_set_timeout($client, 5);
    $head = '';
    while (!str_contains($head, "\r\n\r\n") && ($line = fgets($client)) !== false) {
        $head .= $line;
    }
    if (preg_match('/content-length:\s*(\d+)/i', $head, $m) && (int)$m[1] > 0) {
        fread($client, (int)$m[1]);
    }
    $path = parse_url(explode(' ', $head)[1] ?? '/', PHP_URL_PATH);

    $chunked = match ($path) {
        '/oversized' => "ffffffffffffffffffff\r\nabc\r\n0\r\n\r\n",
        '/nonhex' => "zz\r\nabc\r\n0\r\n\r\n",
        default => dechex(strlen($okBody)) . "\r\n" . $okBody . "\r\n0\r\n\r\n",
    };
    fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n"
        . "Transfer-Encoding: chunked\r\nConnection: close\r\n\r\n" . $chunked);
    fclose($client);
}
