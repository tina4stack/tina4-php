<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


/**
 * Tina4 PHP — v3.13.12 large-response write loop (no truncation).
 *
 * Regression test for the non-blocking socket truncation bug: a response
 * larger than the OS send buffer (~200KB-1MB) was silently cut off because
 * the write loop treated `fwrite() === 0` (EAGAIN, "buffer full, try again")
 * as a closed socket and `break`ed mid-body. A ~4MB attachment download
 * returned 200 + correct Content-Length but only ~1-2MB of body; nginx
 * logged "upstream prematurely closed connection while reading upstream".
 *
 * The fix (Server::writeFully) waits for socket writability and retries on
 * a 0 return, only giving up on a real error (`false`) or a stalled client.
 *
 * Reproduction needs a SLOW reader to force the send buffer to fill, which
 * needs a second process: tests/fixtures/slow_reader_client.php, a real php
 * child connected over loopback TCP. (It was pcntl_fork, which skipped the one
 * case that proves the fix everywhere pcntl is absent, Windows included.)
 */

use PHPUnit\Framework\TestCase;
use Tina4\Server;

class ServerLargeResponseTest extends TestCase
{
    /** Invoke the private Server::writeFully via reflection. */
    private function writeFully(Server $server, $socket, string $data): int
    {
        $ref = new ReflectionMethod(Server::class, 'writeFully');
        return $ref->invoke($server, $socket, $data);
    }

    /**
     * Small payload (fits in the buffer in one shot) is delivered intact.
     * Always runs — proves the loop delivers in full and returns the byte
     * count, with no regression on the simple path.
     */
    public function testSmallPayloadDeliveredInFull(): void
    {
        $pair = \SocketPair::create();
        [$writeEnd, $readEnd] = $pair;
        stream_set_blocking($writeEnd, false);

        $server = new Server();
        $payload = str_repeat('A', 4096);
        $written = $this->writeFully($server, $writeEnd, $payload);

        $this->assertSame(strlen($payload), $written, 'writeFully must report full byte count');

        fclose($writeEnd);
        $received = stream_get_contents($readEnd);
        fclose($readEnd);

        $this->assertSame($payload, $received, 'small payload must arrive intact');
    }

    /**
     * The actual bug: a 4MB payload through a deliberately slow reader.
     * Pre-v3.13.12 this truncated at the send-buffer boundary. The reader is a
     * separate php process that connects and then stalls for 250ms, so the
     * writer's send buffer fills and writeFully must wait-and-retry rather
     * than bail. The child reports how many bytes reached it.
     */
    public function testLargePayloadSurvivesFullSendBuffer(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($listener, "could not listen: {$errstr}");
        $port = (int)substr((string)strrchr((string)stream_socket_get_name($listener, false), ':'), 1);

        $size = 4 * 1024 * 1024; // 4MB — matches the field report
        $payload = str_repeat('x', $size);

        $child = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/slow_reader_client.php', (string)$port, '250'],
            [0 => ['file', \Tina4\Shell::nullDevice(), 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($child, 'the slow reader process must start');

        try {
            $writeEnd = stream_socket_accept($listener, 10);
            $this->assertNotFalse($writeEnd, 'the slow reader never connected');
            stream_set_blocking($writeEnd, false);

            $server = new Server();
            $written = $this->writeFully($server, $writeEnd, $payload);

            // Closing signals EOF so the child stops reading and reports.
            fclose($writeEnd);

            $received = trim((string)stream_get_contents($pipes[1]));
            $stderr = (string)stream_get_contents($pipes[2]);
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($child);
            fclose($listener);
        }

        $this->assertSame($size, $written, 'writeFully must write all 4MB, not stop at the buffer boundary');
        $this->assertSame(0, $exit, "the reader failed: {$stderr}");
        $this->assertSame((string)$size, $received, 'reader must receive all 4MB intact (no truncation)');
    }
}
