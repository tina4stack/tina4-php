<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


declare(strict_types=1);

// Global namespace, like FreePort and TestServer: this repo maps PSR-4
// Tina4\ -> Tina4/, so a Tina4\Tests\... class here would never autoload.
// tests/bootstrap.php requires this file, so every test can just use it.

/**
 * A real TCP relay process in front of a real service (a lab Redis).
 *
 * A test points the code under test at the relay, then terminates the relay
 * process: its listener and every live socket close, which is a REAL outage of
 * the service as the client sees it - not a simulated one. Starting a new relay
 * on the same port brings the service back.
 */
final class TcpRelay
{
    /**
     * Start a relay on 127.0.0.1:$listenPort that forwards to $targetHost:$targetPort.
     *
     * @param string $targetHost The service host
     * @param int    $targetPort The service port
     * @param int    $listenPort The local port to listen on
     * @param string $errorLog   A file the relay writes its errors to
     * @return array{0: resource|false, 1: string} The process (false when proc_open failed) and its first line, "up\n" once listening
     */
    public static function start(string $targetHost, int $targetPort, int $listenPort, string $errorLog): array
    {
        $code = '$l = stream_socket_server("tcp://127.0.0.1:' . $listenPort . '", $e, $s); if (!$l) { fwrite(STDERR, $s); exit(2); }'
            . 'fwrite(STDOUT, "up\n"); fflush(STDOUT); $pairs = [];'
            . 'while (true) { $r = [$l]; foreach ($pairs as [$a, $b]) { $r[] = $a; $r[] = $b; } $w = null; $x = null;'
            . 'if (@stream_select($r, $w, $x, 1) === false) { continue; }'
            . 'foreach ($r as $sock) { if ($sock === $l) { $c = stream_socket_accept($l); $u = stream_socket_client("tcp://'
            . $targetHost . ':' . $targetPort . '", $e2, $s2, 5); if ($c && $u) { $pairs[(int)$c] = [$c, $u]; } continue; }'
            . 'foreach ($pairs as $k => [$a, $b]) { if ($sock === $a || $sock === $b) { $d = fread($sock, 65536);'
            . 'if ($d === "" || $d === false) { fclose($a); fclose($b); unset($pairs[$k]); } else { fwrite($sock === $a ? $b : $a, $d); } } } } }';
        $process = proc_open([PHP_BINARY, '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errorLog, 'a']], $pipes);
        if ($process === false) {
            return [false, ''];
        }
        return [$process, (string)fgets($pipes[1])];
    }
}
