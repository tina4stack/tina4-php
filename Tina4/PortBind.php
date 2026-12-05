<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


declare(strict_types=1);

namespace Tina4;

/**
 * Bind a TCP listening port so that a port someone else holds is REFUSED, on
 * every OS.
 *
 * PHP's stream_socket_server() always sets SO_REUSEADDR (main/network.c; there
 * is no context option to turn it off). On Linux and macOS that still refuses an
 * address another socket is listening on. On Windows SO_REUSEADDR means "let me
 * bind on top of a listener": a second server bound the same port without an
 * error and the two silently split the traffic, and every "is this port free?"
 * probe answered yes for a busy port. MEASURED on Windows 11 / PHP 8.4.8: a
 * default stream_socket_server() bound a port another stream_socket_server() was
 * LISTENING on, with and without STREAM_SERVER_LISTEN.
 *
 * Windows' answer is SO_EXCLUSIVEADDRUSE, which only ext-sockets can set. With
 * it a bind on an address in active use fails, and an exclusive listener cannot
 * be bound on top of either. The socket is then handed to the stream layer with
 * socket_export_stream(), so the server's stream_select() loop is unchanged.
 * Without ext-sockets on Windows, isFree() falls back to asking the port
 * directly (does anything accept a connection?).
 *
 * Off Windows every path is exactly the stream_socket_server() call it was.
 */
final class PortBind
{
    /** winsock2.h: #define SO_EXCLUSIVEADDRUSE ((int)(~SO_REUSEADDR)), SO_REUSEADDR = 4. */
    private const SO_EXCLUSIVEADDRUSE = ~4;

    /** @var array<int, \Socket> exported sockets, kept alive as long as their streams */
    private static array $exported = [];

    private static function exclusiveAvailable(): bool
    {
        return PHP_OS_FAMILY === 'Windows' && function_exists('socket_create') && function_exists('socket_export_stream');
    }

    /** '[::1]' -> '::1'; null when $host is not a literal IP (e.g. 'localhost'). */
    private static function ipLiteral(string $host): ?string
    {
        $ip = trim($host, " \t[]");

        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
    }

    /**
     * An ext-sockets listener bound with SO_EXCLUSIVEADDRUSE, or the bind error.
     *
     * @return \Socket|string
     */
    private static function exclusiveSocket(string $ip, int $port, int $backlog, bool $listen): \Socket|string
    {
        $isV6 = str_contains($ip, ':');
        $socket = @socket_create($isV6 ? AF_INET6 : AF_INET, SOCK_STREAM, SOL_TCP);
        if ($socket === false) {
            return socket_strerror(socket_last_error());
        }
        @socket_set_option($socket, SOL_SOCKET, self::SO_EXCLUSIVEADDRUSE, 1);
        if (!@socket_bind($socket, $ip, $port) || ($listen && !@socket_listen($socket, $backlog))) {
            $error = socket_strerror(socket_last_error($socket));
            socket_close($socket);

            return $error;
        }

        return $socket;
    }

    /**
     * Could a server bind $host:$port right now? Nothing stays bound afterwards.
     */
    public static function isFree(string $host, int $port): bool
    {
        $ip = self::ipLiteral($host);
        if (self::exclusiveAvailable() && $ip !== null) {
            return self::exclusivelyBindable($ip, $port);
        }
        if (!self::plainlyBindable($host, $port)) {
            return false;
        }

        // Windows without ext-sockets: the plain bind cannot see a listener, so
        // ask the port itself whether something accepts connections.
        return PHP_OS_FAMILY !== 'Windows' || !self::answers($ip, $port);
    }

    /**
     * An exclusive bind on the address itself AND on the wildcard of its
     * family: Windows lets a specific address bind beside a wildcard listener
     * (and vice versa), so either one being held means busy.
     */
    private static function exclusivelyBindable(string $ip, int $port): bool
    {
        $wildcard = str_contains($ip, ':') ? '::' : '0.0.0.0';
        foreach (array_unique([$ip, $wildcard]) as $address) {
            $socket = self::exclusiveSocket($address, $port, 0, false);
            if (is_string($socket)) {
                return false;
            }
            socket_close($socket);
        }

        return true;
    }

    /**
     * Bind WITHOUT listening: a listening probe would accept (and then drop)
     * any client that connected during the check.
     */
    private static function plainlyBindable(string $host, int $port): bool
    {
        $probe = @stream_socket_server("tcp://{$host}:{$port}", $errno, $errstr, STREAM_SERVER_BIND);
        if ($probe === false) {
            return false;
        }
        fclose($probe);

        return true;
    }

    /** Does something accept a TCP connection on the address (loopback for a wildcard)? */
    private static function answers(?string $ip, int $port): bool
    {
        $target = match ($ip) {
            null, '0.0.0.0' => '127.0.0.1',
            '::', '::1' => '[::1]',
            default => str_contains($ip, ':') ? "[{$ip}]" : $ip,
        };
        $client = @stream_socket_client("tcp://{$target}:{$port}", $errno, $errstr, 0.25);
        if ($client === false) {
            return false;
        }
        fclose($client);

        return true;
    }

    /**
     * An exclusive listener handed to the stream layer, kept alive alongside
     * its stream, or false with $error set.
     *
     * @return resource|false
     */
    private static function exclusiveStream(string $ip, int $port, int $backlog, ?string &$error): mixed
    {
        $socket = self::exclusiveSocket($ip, $port, $backlog, true);
        if (is_string($socket)) {
            $error = $socket;

            return false;
        }
        $stream = socket_export_stream($socket);
        if ($stream === false) {
            $error = 'socket_export_stream() failed';
            socket_close($socket);

            return false;
        }
        self::$exported[(int) $stream] = $socket;

        return $stream;
    }

    /**
     * A non-blocking-ready listening stream on $host:$port, or false.
     *
     * $context carries the stream_socket_server() context options (backlog,
     * so_reuseport, tcp_nodelay); on the exclusive Windows path the backlog is
     * applied with socket_listen() and the rest do not apply to a listener.
     *
     * @param array<string, mixed> $socketOptions stream context 'socket' options
     * @return resource|false
     */
    public static function listen(string $host, int $port, array $socketOptions, ?string &$error = null): mixed
    {
        $ip = self::ipLiteral($host);
        if (self::exclusiveAvailable() && $ip !== null) {
            return self::exclusiveStream($ip, $port, (int) ($socketOptions['backlog'] ?? 128), $error);
        }

        $stream = @stream_socket_server(
            "tcp://{$host}:{$port}",
            $errno,
            $errstr,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create(['socket' => $socketOptions])
        );
        if ($stream === false) {
            $error = "{$errstr} ({$errno})";
        }

        return $stream;
    }
}
