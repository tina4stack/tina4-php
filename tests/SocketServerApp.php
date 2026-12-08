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
// Required from tests/bootstrap.php.

/**
 * A real Tina4 app served by the framework's OWN socket server (Tina4\Server,
 * what `tina4 serve` runs), for tests that must see what one long-lived server
 * process does across several requests.
 *
 * TestServer boots `php -S`, a different SAPI that re-creates the superglobals
 * for every request, so it cannot show a value leaking from one request into
 * the next. This boots `php index.php` -> App::run(), the process that keeps
 * $_SERVER, $_COOKIE and friends alive between requests.
 *
 * The command is an argv ARRAY (no shell), so it starts the same way on Linux,
 * macOS and Windows, and proc_terminate() signals php itself.
 */
final class SocketServerApp
{
    /** @var list<self> every server started this process, for the shutdown net */
    private static array $started = [];

    private bool $stopped = false;

    /**
     * @param resource $proc
     */
    private function __construct(
        private $proc,
        public readonly int $port,
        public readonly string $dir,
    ) {
    }

    /**
     * Write an app whose only route file holds $routes, and serve it.
     *
     * @param string                $routes PHP source for src/routes/app.php
     * @param array<string, string> $env    extra environment for the server
     * @param string                $bind   address the server listens on; "0.0.0.0"
     *                                      lets a test reach it over a non-loopback IP
     * @param array<string, string> $phpIni php.ini settings for the server process,
     *                                      passed as `php -d name=value`
     * @throws \RuntimeException when the server never accepts
     */
    public static function boot(string $routes, array $env = [], string $bind = '127.0.0.1', array $phpIni = []): self
    {
        if (self::$started === []) {
            register_shutdown_function(static fn () => self::stopAll());
        }
        $dir = \TempPath::dir('tina4_socket_app_');
        // A debug server also opens its AI test port at port + 1000: reserve a
        // port whose companion is free too, or that port is (rightly) skipped.
        $port = ($env['TINA4_DEBUG'] ?? '') === 'true' ? \FreePort::getWithCompanion(1000) : \FreePort::get();
        mkdir($dir . '/src/routes', 0755, true);
        file_put_contents($dir . '/src/routes/app.php', $routes);
        $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
        file_put_contents($dir . '/index.php', <<<PHP
<?php
require {$autoload};
\$app = new \\Tina4\\App(__DIR__);
\$app->run('{$bind}', {$port});
PHP);
        file_put_contents($dir . '/.env', "TINA4_OVERRIDE_CLIENT=true\nTINA4_NO_BROWSER=true\n");

        $childEnv = getenv();
        foreach (['TINA4_SERVE_WORKERS', 'TINA4_SESSION_NAME', 'TINA4_TRUSTED_PROXIES', 'TINA4_WS_ALLOWED_ORIGINS'] as $unset) {
            unset($childEnv[$unset]);
        }
        $childEnv = array_merge($childEnv, [
            'TINA4_DEBUG' => 'false',
            'TINA4_NO_BROWSER' => 'true',
            'TINA4_SECRET' => 'tina4-php-test-suite-secret-0123456789abcdef',
        ], $env);

        $log = $dir . '/server.log';
        $command = [PHP_BINARY];
        foreach ($phpIni as $name => $value) {
            $command[] = '-d';
            $command[] = "{$name}={$value}";
        }
        $command[] = 'index.php';
        $proc = proc_open(
            $command,
            [1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']],
            $pipes,
            $dir,
            $childEnv
        );
        if (!is_resource($proc)) {
            throw new \RuntimeException('could not start the socket server');
        }
        $server = new self($proc, $port, $dir);
        self::$started[] = $server;

        // Ready means "answers a real HTTP request", not "the port accepts": a
        // connection made while the server is still starting can be accepted by
        // the kernel and then dropped without an answer.
        $deadline = microtime(true) + 20;
        while (microtime(true) < $deadline) {
            try {
                if ($server->get('/__socket_server_app_ready')['status'] !== null) {
                    return $server;
                }
            } catch (\RuntimeException) {
                // not listening yet
            }
            usleep(100000);
        }
        $why = $server->log();
        $server->stop();
        throw new \RuntimeException("the socket server never accepted on port {$port}: {$why}");
    }

    /**
     * Send one raw HTTP request on a fresh connection and parse the answer.
     *
     * @param string $raw     The full request bytes
     * @param string $address The address to connect to (a non-loopback one
     *                        makes the server see a non-loopback peer)
     * @return array{status: ?int, headers: array<string, list<string>>, body: string, raw: string}
     */
    public function exchange(string $raw, string $address = '127.0.0.1'): array
    {
        $sock = @stream_socket_client("tcp://{$address}:" . $this->port, $errno, $errstr, 5);
        if ($sock === false) {
            throw new \RuntimeException("could not connect: {$errstr}");
        }
        stream_set_timeout($sock, 10);
        fwrite($sock, $raw);
        $received = '';
        while (!feof($sock)) {
            $chunk = @fread($sock, 65536);
            if ($chunk === false || ($chunk === '' && (stream_get_meta_data($sock)['timed_out'] ?? false))) {
                break;
            }
            $received .= $chunk;
        }
        fclose($sock);
        return self::parse($received);
    }

    /**
     * GET a path (sent on the wire exactly as given) with extra header lines.
     *
     * @param string             $target  Request target, e.g. "/a?b=1"
     * @param array<int, string> $headers Extra "Name: value" lines
     * @return array{status: ?int, headers: array<string, list<string>>, body: string, raw: string}
     */
    public function get(string $target, array $headers = []): array
    {
        return $this->exchange($this->head('GET', $target, $headers) . "\r\n");
    }

    /**
     * POST a body (sent byte for byte) to a path.
     *
     * @param string             $target      Request target
     * @param string             $body        Raw body bytes
     * @param string             $contentType Content-Type header value
     * @param array<int, string> $headers     Extra "Name: value" lines
     * @return array{status: ?int, headers: array<string, list<string>>, body: string, raw: string}
     */
    public function post(string $target, string $body, string $contentType, array $headers = []): array
    {
        $headers[] = 'Content-Type: ' . $contentType;
        $headers[] = 'Content-Length: ' . strlen($body);
        return $this->exchange($this->head('POST', $target, $headers) . "\r\n" . $body);
    }

    /**
     * Open a real WebSocket on a path and return the first text message the
     * server sends after the 101 handshake.
     *
     * @param string             $target  Request target
     * @param array<int, string> $headers Extra "Name: value" lines
     * @return array{handshake: string, message: ?string}
     */
    public function webSocketFirstMessage(string $target, array $headers = []): array
    {
        $ws = $this->webSocketOpen($target, $headers);
        fclose($ws['socket']);
        return ['handshake' => $ws['handshake'], 'message' => $ws['message']];
    }

    /**
     * Open a real WebSocket and keep it open: returns the socket, the 101
     * handshake and the first text message the server sent (null if none).
     *
     * @param string             $target  Request target
     * @param array<int, string> $headers Extra "Name: value" lines
     * @return array{socket: resource, handshake: string, message: ?string}
     */
    public function webSocketOpen(string $target, array $headers = []): array
    {
        $sock = @stream_socket_client('tcp://127.0.0.1:' . $this->port, $errno, $errstr, 5);
        if ($sock === false) {
            throw new \RuntimeException("could not connect: {$errstr}");
        }
        $headers[] = 'Upgrade: websocket';
        $headers[] = 'Connection: Upgrade';
        $headers[] = 'Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==';
        $headers[] = 'Sec-WebSocket-Version: 13';
        fwrite($sock, $this->head('GET', $target, $headers) . "\r\n");
        stream_set_blocking($sock, false);

        $buffer = '';
        $handshake = '';
        $deadline = microtime(true) + 10;
        while ($handshake === '' && microtime(true) < $deadline) {
            $chunk = @fread($sock, 8192);
            if ($chunk !== false && $chunk !== '') {
                $buffer .= $chunk;
            }
            if (($end = strpos($buffer, "\r\n\r\n")) !== false) {
                $handshake = substr($buffer, 0, $end);
                $buffer = substr($buffer, $end + 4);
                break;
            }
            usleep(5000);
        }
        $message = str_contains($handshake, ' 101 ') ? $this->webSocketRead($sock, $buffer) : null;
        return ['socket' => $sock, 'handshake' => $handshake, 'message' => $message];
    }

    /**
     * Send one masked text frame (as a browser does) and return the next text
     * message the server sends back.
     *
     * @param resource $sock An open WebSocket from webSocketOpen()
     * @param string   $text The message to send
     * @return string|null The reply, or null when none arrives in time
     */
    public function webSocketSend($sock, string $text): ?string
    {
        $mask = random_bytes(4);
        $masked = '';
        for ($i = 0, $n = strlen($text); $i < $n; $i++) {
            $masked .= chr(ord($text[$i]) ^ ord($mask[$i % 4]));
        }
        // Text frame, FIN set; short payloads only (< 126 bytes) in these tests.
        fwrite($sock, chr(0x81) . chr(0x80 | strlen($text)) . $mask . $masked);
        return $this->webSocketRead($sock, '');
    }

    /**
     * Read until one whole server frame has arrived and return its payload.
     *
     * @param resource $sock   The socket
     * @param string   $buffer Bytes already read past the handshake
     */
    private function webSocketRead($sock, string $buffer): ?string
    {
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            if ($buffer !== '') {
                $frame = \Tina4\WebSocket::decodeFrame($buffer);
                if ($frame !== null) {
                    return $frame['payload'];
                }
            }
            $chunk = @fread($sock, 8192);
            if ($chunk !== false && $chunk !== '') {
                $buffer .= $chunk;
                continue;
            }
            usleep(5000);
        }
        return null;
    }

    /** The server's own process id (the php process: the command is an argv array, no shell). */
    public function pid(): int
    {
        return is_resource($this->proc) ? (int)(proc_get_status($this->proc)['pid'] ?? 0) : 0;
    }

    /** Everything the server process and its log files wrote. */
    public function log(): string
    {
        $log = (string)@file_get_contents($this->dir . '/server.log');
        foreach (glob($this->dir . '/logs/*.log') ?: [] as $file) {
            $log .= (string)file_get_contents($file);
        }
        return $log;
    }

    /** Stop the server. Idempotent. */
    public function stop(): void
    {
        if ($this->stopped) {
            return;
        }
        $this->stopped = true;
        if (!is_resource($this->proc)) {
            return;
        }
        proc_terminate($this->proc, defined('SIGTERM') ? SIGTERM : 15);
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline && (proc_get_status($this->proc)['running'] ?? false)) {
            usleep(50000);
        }
        if (proc_get_status($this->proc)['running'] ?? false) {
            proc_terminate($this->proc, 9);
        }
        @proc_close($this->proc);
    }

    /** Stop every server started in this process. */
    public static function stopAll(): void
    {
        foreach (self::$started as $server) {
            $server->stop();
        }
        self::$started = [];
    }

    /**
     * Build a request head (no terminating blank line).
     *
     * @param array<int, string> $headers
     */
    private function head(string $method, string $target, array $headers): string
    {
        $lines = ["{$method} {$target} HTTP/1.1", 'Host: 127.0.0.1:' . $this->port];
        if (!array_filter($headers, static fn ($h) => stripos($h, 'connection:') === 0)) {
            $lines[] = 'Connection: close';
        }
        return implode("\r\n", array_merge($lines, $headers)) . "\r\n";
    }

    /** @return array{status: ?int, headers: array<string, list<string>>, body: string, raw: string} */
    private static function parse(string $raw): array
    {
        $answer = ['status' => null, 'headers' => [], 'body' => '', 'raw' => $raw];
        $headEnd = strpos($raw, "\r\n\r\n");
        if ($headEnd === false) {
            return $answer;
        }
        $lines = explode("\r\n", substr($raw, 0, $headEnd));
        $answer['status'] = (int)(explode(' ', (string)array_shift($lines))[1] ?? 0);
        foreach ($lines as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $answer['headers'][strtolower(trim($name))][] = trim($value);
        }
        $answer['body'] = substr($raw, $headEnd + 4);
        return $answer;
    }
}
