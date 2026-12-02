<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


use PHPUnit\Framework\TestCase;
use Tina4\WebSocket;

/**
 * The standalone WebSocket server reads each upgrade request as it arrives,
 * within a time limit (WebSocket::HANDSHAKE_TIMEOUT, 10 seconds, as in
 * tina4-python and tina4-ruby), in its select loop alongside every other
 * socket. A request that arrives in pieces or a little after the connection
 * is served; other clients are answered while one is still sending; a client
 * that sends no request within the limit is closed; a request head past
 * WebSocket::MAX_REQUEST_HEAD is answered 400. A real server in a child
 * process, on real sockets.
 */
class WebSocketHandshakeTimeLimitTest extends TestCase
{
    /** @var resource|null */
    private $server = null;

    private string $dir = '';

    private int $port = 0;

    /** @var array<int, resource> */
    private array $sockets = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/tina4-ws-hs-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->port = \FreePort::get();
        $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
        file_put_contents($this->dir . '/server.php', "<?php\nrequire {$autoload};\n"
            . "\$ws = new \\Tina4\\WebSocket({$this->port}, ['host' => '127.0.0.1']);\n"
            . "\$ws->on('message', function (\$id, \$data) use (\$ws) { \$ws->sendTo(\$id, 'echo:' . \$data); });\n"
            . "\$ws->start();\n");
        $env = getenv();
        foreach (array_keys($env) as $name) {
            if (str_starts_with($name, 'TINA4_WS_')) {
                unset($env[$name]);
            }
        }
        $env['TINA4_NO_BROWSER'] = 'true';
        $this->server = proc_open([PHP_BINARY, $this->dir . '/server.php'],
            [1 => ['file', $this->dir . '/out.log', 'w'], 2 => ['file', $this->dir . '/out.log', 'a']],
            $pipes, $this->dir, $env);
        $this->assertIsResource($this->server);
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $probe = @stream_socket_client('tcp://127.0.0.1:' . $this->port, $errno, $errstr, 1);
            if ($probe !== false) {
                fclose($probe);
                return;
            }
            usleep(50000);
        }
        $this->fail('the standalone server never accepted: ' . @file_get_contents($this->dir . '/out.log'));
    }

    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            if (is_resource($socket)) {
                @fclose($socket);
            }
        }
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        @unlink($this->dir . '/server.php');
        @unlink($this->dir . '/out.log');
        @rmdir($this->dir);
    }

    private function connect()
    {
        $sock = @stream_socket_client('tcp://127.0.0.1:' . $this->port, $errno, $errstr, 5);
        $this->assertNotFalse($sock, "could not connect: {$errstr}");
        stream_set_blocking($sock, false);
        $this->sockets[] = $sock;
        return $sock;
    }

    private static function request(): string
    {
        return "GET / HTTP/1.1\r\nHost: 127.0.0.1\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\n\r\n";
    }

    /** Everything the server sends within $seconds, stopping at EOF or once $until appears. */
    private static function readFor($sock, float $seconds, string $until = ''): array
    {
        $buffer = '';
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            $chunk = @fread($sock, 8192);
            if ($chunk !== false && $chunk !== '') {
                $buffer .= $chunk;
                if ($until !== '' && str_contains($buffer, $until)) {
                    break;
                }
                continue;
            }
            if (feof($sock)) {
                return [$buffer, true];
            }
            usleep(10000);
        }
        return [$buffer, feof($sock)];
    }

    private static function frame(string $text): string
    {
        $mask = random_bytes(4);
        $masked = '';
        for ($i = 0, $n = strlen($text); $i < $n; $i++) {
            $masked .= chr(ord($text[$i]) ^ ord($mask[$i % 4]));
        }
        return chr(0x81) . chr(0x80 | strlen($text)) . $mask . $masked;
    }

    public function testOtherClientsAreAnsweredWhileOneHasNotSentItsRequest(): void
    {
        $open = $this->connect();
        fwrite($open, self::request());
        [$head] = self::readFor($open, 5, "\r\n\r\n");
        $this->assertStringStartsWith('HTTP/1.1 101 ', $head);

        $this->connect(); // connects and sends nothing yet
        usleep(300000);

        $start = microtime(true);
        fwrite($open, self::frame('hi'));
        [$reply] = self::readFor($open, 5, 'echo:hi');
        $this->assertStringContainsString('echo:hi', $reply, 'an upgraded client was not answered');
        $this->assertLessThan(2.0, microtime(true) - $start, 'an upgraded client waited on the other connection');

        $start = microtime(true);
        $next = $this->connect();
        fwrite($next, self::request());
        [$head] = self::readFor($next, 5, "\r\n\r\n");
        $this->assertStringStartsWith('HTTP/1.1 101 ', $head, 'a new upgrade was not answered');
        $this->assertLessThan(2.0, microtime(true) - $start, 'a new upgrade waited on the other connection');
    }

    public function testARequestThatArrivesInPiecesIsServed(): void
    {
        $sock = $this->connect();
        usleep(300000); // nothing yet when the server accepts
        $request = self::request();
        fwrite($sock, substr($request, 0, 40));
        usleep(300000);
        fwrite($sock, substr($request, 40));
        [$head] = self::readFor($sock, 5, "\r\n\r\n");
        $this->assertStringStartsWith('HTTP/1.1 101 ', $head);

        fwrite($sock, self::frame('ok'));
        [$reply] = self::readFor($sock, 5, 'echo:ok');
        $this->assertStringContainsString('echo:ok', $reply);
    }

    public function testAClientThatSendsNoRequestIsClosedAfterTheTimeLimit(): void
    {
        $start = microtime(true);
        $sock = $this->connect();
        [$data, $closed] = self::readFor($sock, WebSocket::HANDSHAKE_TIMEOUT + 3);
        $elapsed = microtime(true) - $start;
        $this->assertTrue($closed, 'the connection was kept open past the time limit');
        $this->assertSame('', $data);
        $this->assertGreaterThanOrEqual(WebSocket::HANDSHAKE_TIMEOUT - 1, $elapsed, 'closed before the time limit');
    }

    public function testARequestHeadPastTheLimitIsRefused(): void
    {
        $sock = $this->connect();
        fwrite($sock, "GET / HTTP/1.1\r\nX-Filler: " . str_repeat('a', WebSocket::MAX_REQUEST_HEAD + 100));
        [$data, $closed] = self::readFor($sock, 5);
        $this->assertStringStartsWith('HTTP/1.1 400 ', $data);
        $this->assertTrue($closed);
    }
}
