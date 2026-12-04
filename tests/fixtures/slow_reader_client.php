<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


/**
 * A deliberately SLOW reader, as its own process (ServerLargeResponseTest).
 *
 * Connects to 127.0.0.1:$argv[1], then does NOT read for $argv[2] ms, so the
 * writer's send buffer fills completely and stays full. Then it drains to EOF
 * and prints the number of bytes it received, which the test compares with
 * what it wrote. A separate process (not pcntl_fork) so the case runs on every
 * OS, Windows included.
 */

$port = (int)($argv[1] ?? 0);
$stallMs = (int)($argv[2] ?? 250);

$socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 5);
if ($socket === false) {
    fwrite(STDERR, "connect failed: {$errstr}\n");
    exit(2);
}
usleep($stallMs * 1000);

stream_set_blocking($socket, true);
$received = 0;
while (!feof($socket)) {
    $chunk = fread($socket, 65536);
    if ($chunk === false) {
        break;
    }
    $received += strlen($chunk);
}
fclose($socket);

echo $received, "\n";
exit(0);
