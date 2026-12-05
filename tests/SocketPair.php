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
 * A connected pair of REAL local stream sockets, on every OS.
 *
 * On Linux and macOS this is an AF_UNIX socketpair(2). PHP on Windows has no
 * socketpair(2): it emulates one (win32/sockets.c) by listening on a loopback
 * port and connecting to it, and that emulation only speaks AF_INET - asking it
 * for STREAM_PF_UNIX fails with WSAENOPROTOOPT (10042). So on Windows the pair
 * is two connected 127.0.0.1 TCP sockets, which is what the emulation builds.
 * Either way both ends are kernel sockets carrying real bytes.
 *
 * It never skips: a host that cannot make a socket pair cannot run the server
 * at all, so the failure is thrown and fails the test loudly.
 */
final class SocketPair
{
    /**
     * @return array{0: resource, 1: resource}
     *
     * @throws \RuntimeException when the OS refuses the pair
     */
    public static function create(): array
    {
        $domain = PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX;
        $pair = @stream_socket_pair($domain, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            $why = error_get_last()['message'] ?? 'unknown error';
            throw new \RuntimeException("stream_socket_pair() failed: {$why}");
        }

        return $pair;
    }
}
