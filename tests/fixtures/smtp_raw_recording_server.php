<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * A real SMTP listener that records every byte it is sent.
 *
 * usage: php smtp_raw_recording_server.php <port> <log file>
 */

[, $port, $log] = $argv;
$server = stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $errstr) ?: exit(1);
while (true) {
    $client = @stream_socket_accept($server, 60);
    if ($client === false) {
        continue;
    }
    $inData = false;
    fwrite($client, "220 ready\r\n");
    while (($line = fgets($client)) !== false) {
        file_put_contents($log, $line, FILE_APPEND);
        if ($inData) {
            if ($line === ".\r\n") {
                $inData = false;
                fwrite($client, "250 queued\r\n");
            }
        } elseif (stripos($line, 'DATA') === 0) {
            $inData = true;
            fwrite($client, "354 go\r\n");
        } elseif (stripos($line, 'QUIT') === 0) {
            fwrite($client, "221 bye\r\n");
            break;
        } else {
            fwrite($client, "250 ok\r\n");
        }
    }
    fclose($client);
}
