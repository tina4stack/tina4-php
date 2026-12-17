<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * A real TCP proxy that turns into a blackhole on demand, for
 * HealthContractTest (ADR-0046 readiness deadline).
 *
 * It forwards every byte between its clients and a real server until the
 * freeze file exists. From then on it keeps every socket open and moves no
 * byte either way, and it still ACCEPTS new connections without answering
 * them: exactly what a database behind a network partition looks like to a
 * client that already holds a connection, and to one that opens a new one.
 *
 * usage: php tcp_freeze_proxy.php <listenPort> <targetHost> <targetPort> <freezeFile>
 */

[$script, $listenPort, $targetHost, $targetPort, $freezeFile] = $argv + [null, null, null, null, null];
if ($freezeFile === null) {
    fwrite(STDERR, "usage: tcp_freeze_proxy.php <listenPort> <targetHost> <targetPort> <freezeFile>\n");
    exit(2);
}

$server = stream_socket_server("tcp://127.0.0.1:{$listenPort}", $errorNumber, $errorString);
if ($server === false) {
    fwrite(STDERR, "listen failed: {$errorString}\n");
    exit(1);
}
fwrite(STDOUT, "listening\n");

/** @var array<int, array{0: resource, 1: resource}> $pairs id => [client, upstream] */
$pairs = [];
/** @var array<int, resource> $held sockets kept open after the freeze, never read */
$held = [];

while (true) {
    $frozen = is_file($freezeFile);
    $read = [$server];
    if (!$frozen) {
        foreach ($pairs as [$client, $upstream]) {
            $read[] = $client;
            $read[] = $upstream;
        }
    }
    $write = $except = [];
    if (@stream_select($read, $write, $except, 0, 200000) === false) {
        continue;
    }
    foreach ($read as $socket) {
        if ($socket === $server) {
            $client = @stream_socket_accept($server, 0);
            if ($client === false) {
                continue;
            }
            if ($frozen) {
                $held[] = $client;
                continue;
            }
            $upstream = @stream_socket_client("tcp://{$targetHost}:{$targetPort}", $errorNumber, $errorString, 5);
            if ($upstream === false) {
                fclose($client);
                continue;
            }
            $pairs[(int)$client] = [$client, $upstream];
            continue;
        }
        foreach ($pairs as $id => [$client, $upstream]) {
            if ($socket !== $client && $socket !== $upstream) {
                continue;
            }
            $peer = $socket === $client ? $upstream : $client;
            $bytes = @fread($socket, 65536);
            if ($bytes === false || ($bytes === '' && feof($socket))) {
                fclose($client);
                fclose($upstream);
                unset($pairs[$id]);
                break;
            }
            @fwrite($peer, $bytes);
            break;
        }
    }
}
