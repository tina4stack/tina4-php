<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


declare(strict_types=1);

/**
 * The built-in GraphQL route accepts a POST only when its media type is
 * application/json: the part of Content-Type before any ';', trimmed and
 * compared without regard to case. Anything else is answered 415 before a
 * resolver runs.
 *
 * Every case runs against a REAL Tina4 socket server over real HTTP. The
 * mutation appends a line to a file in the project directory, so "the mutation
 * did not run" is read from disk, not from the response: the server can fork a
 * child per request, so in-memory state would prove nothing. A second server
 * runs with TINA4_CSRF=true to show the CSRF middleware still answers 403 for a
 * request with no form token or a bad one. No mocks.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GraphQLStrictJsonContentTypeTest extends TestCase
{
    private const SECRET = 'gqlcsrf-php-strict-json-secret-0123456789abcdef';

    private const MUTATION = '{"query":"mutation { bump }"}';

    private static ?TestServer $open = null;

    private static ?TestServer $csrf = null;

    private static string $openDir = '';

    private static string $csrfDir = '';

    public static function setUpBeforeClass(): void
    {
        self::$openDir = self::project();
        self::$csrfDir = self::project();
        // TINA4_CSRF left unset on the first server: that is the default.
        self::$open = TestServer::startScript(self::$openDir . '/index.php', [], self::env(self::$openDir, []), self::$openDir);
        self::$csrf = TestServer::startScript(self::$csrfDir . '/index.php', [], self::env(self::$csrfDir, ['TINA4_CSRF' => 'true']), self::$csrfDir);
    }

    public static function tearDownAfterClass(): void
    {
        self::$open?->stop();
        self::$csrf?->stop();
        self::$open = null;
        self::$csrf = null;
        foreach ([self::$openDir, self::$csrfDir] as $dir) {
            if ($dir !== '' && is_dir($dir)) {
                self::removeTree($dir);
            }
        }
    }

    /** Make a throwaway project whose GraphQL mutation leaves a mark on disk. */
    private static function project(): string
    {
        $dir = sys_get_temp_dir() . '/gqlcsrf-php-' . bin2hex(random_bytes(6));
        mkdir($dir . '/src/routes', 0777, true);
        mkdir($dir . '/sessions', 0777, true);
        $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
        file_put_contents($dir . '/index.php', <<<PHP
<?php
require {$autoload};

\$gql = new \\Tina4\\GraphQL();
\$gql->addQuery('ping', [], 'String', fn (\$root, \$args, \$ctx) => 'pong');
\$gql->addMutation('bump', [], 'String', function (\$root, \$args, \$ctx) {
    file_put_contents(__DIR__ . '/bumps.log', "bump\\n", FILE_APPEND | LOCK_EX);
    return 'bumped';
});
\$gql->register('/graphql');

(new \\Tina4\\App(basePath: __DIR__))->run('127.0.0.1', (int) \$argv[1]);

PHP);
        return $dir;
    }

    /**
     * @param array<string, string> $extra
     * @return array<string, string>
     */
    private static function env(string $dir, array $extra): array
    {
        return [
            ...\ChildEnv::platform(), 'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'TMPDIR' => sys_get_temp_dir(),
            'TINA4_DEBUG' => 'false',
            'TINA4_SECRET' => self::SECRET,
            'TINA4_OVERRIDE_CLIENT' => 'true',
            'TINA4_SUPPRESS' => 'true',
            'TINA4_NO_BROWSER' => 'true',
            'TINA4_AUTO_MIGRATE' => 'false',
            'TINA4_RATE_LIMIT' => '100000',
            'TINA4_SESSION_BACKEND' => 'file',
            'TINA4_SESSION_PATH' => $dir . '/sessions',
            ...$extra,
        ];
    }

    private static function removeTree(string $dir): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    /** How many times the mutation has really run on that project's server. */
    private static function bumps(string $dir): int
    {
        clearstatcache();
        $log = $dir . '/bumps.log';
        return is_file($log) ? substr_count((string)file_get_contents($log), "bump\n") : 0;
    }

    /**
     * POST a body to /graphql over a raw socket and read the status and body.
     *
     * @param array<string, string> $headers
     * @return array{0: int, 1: string}
     */
    private static function post(TestServer $server, ?string $contentType, string $body, array $headers = []): array
    {
        $port = (int)parse_url($server->base(), PHP_URL_PORT);
        $socket = stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 10);
        self::assertNotFalse($socket, "could not connect: {$error}");
        stream_set_timeout($socket, 10);
        $head = "POST /graphql HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nConnection: close\r\n";
        if ($contentType !== null) {
            $head .= "Content-Type: {$contentType}\r\n";
        }
        foreach ($headers as $name => $value) {
            $head .= "{$name}: {$value}\r\n";
        }
        $head .= 'Content-Length: ' . strlen($body) . "\r\n\r\n";
        fwrite($socket, $head . $body);
        $raw = stream_get_contents($socket);
        fclose($socket);
        self::assertIsString($raw);
        [$responseHead, $responseBody] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        self::assertMatchesRegularExpression('#^HTTP/1\.[01] (\d{3})#', $responseHead, $server->log());
        preg_match('#^HTTP/1\.[01] (\d{3})#', $responseHead, $m);
        if (stripos($responseHead, "\r\ntransfer-encoding: chunked") !== false) {
            $responseBody = self::unchunk($responseBody);
        }
        return [(int)$m[1], $responseBody];
    }

    private static function unchunk(string $body): string
    {
        $out = '';
        while ($body !== '') {
            [$size, $rest] = array_pad(explode("\r\n", $body, 2), 2, '');
            $length = hexdec(trim(explode(';', $size)[0]));
            if ($length === 0) {
                break;
            }
            $out .= substr($rest, 0, (int)$length);
            $body = substr($rest, (int)$length + 2);
        }
        return $out;
    }

    /** @return array<string, array{0: string}> */
    public static function jsonMediaTypes(): array
    {
        return [
            'application/json' => ['application/json'],
            'application/json; charset=utf-8' => ['application/json; charset=utf-8'],
            'APPLICATION/JSON' => ['APPLICATION/JSON'],
            'padded application/json' => ['  application/json  ;charset=utf-8'],
        ];
    }

    #[DataProvider('jsonMediaTypes')]
    public function testJsonMediaTypeRunsTheMutation(string $contentType): void
    {
        $before = self::bumps(self::$openDir);
        [$status, $body] = self::post(self::$open, $contentType, self::MUTATION);

        $this->assertSame(200, $status, $body);
        $this->assertSame(['data' => ['bump' => 'bumped']], json_decode($body, true), $body);
        $this->assertSame($before + 1, self::bumps(self::$openDir), 'the mutation did not run');
    }

    public function testJsonQueryWithNoTokenAnswers(): void
    {
        [$status, $body] = self::post(self::$open, 'application/json', '{"query":"{ ping }"}');

        $this->assertSame(200, $status, $body);
        $this->assertSame(['data' => ['ping' => 'pong']], json_decode($body, true), $body);
    }

    /** @return array<string, array{0: string|null, 1: string}> */
    public static function otherMediaTypes(): array
    {
        return [
            // The media type is text/plain; application/json is only a stray parameter.
            'text/plain; application/json' => ['text/plain; application/json', self::MUTATION],
            'text/plain; x=application/json' => ['text/plain; x=application/json', self::MUTATION],
            'text/plain' => ['text/plain', self::MUTATION],
            'application/x-www-form-urlencoded' => ['application/x-www-form-urlencoded', 'query=mutation%20%7B%20bump%20%7D'],
            'multipart/form-data' => ['multipart/form-data; boundary=x', "--x\r\nContent-Disposition: form-data; name=\"query\"\r\n\r\nmutation { bump }\r\n--x--\r\n"],
            'application/jsonp' => ['application/jsonp', self::MUTATION],
            'no Content-Type' => [null, self::MUTATION],
        ];
    }

    #[DataProvider('otherMediaTypes')]
    public function testOtherMediaTypeIsRefusedBeforeTheMutation(?string $contentType, string $payload): void
    {
        $before = self::bumps(self::$openDir);
        [$status, $body] = self::post(self::$open, $contentType, $payload);

        $this->assertSame(415, $status, $body);
        $this->assertSame(
            ['data' => null, 'errors' => [['message' => 'GraphQL requires a Content-Type of application/json']]],
            json_decode($body, true),
            $body
        );
        $this->assertSame($before, self::bumps(self::$openDir), 'the mutation ran for a non-JSON media type');
    }

    /** @return array<string, array{0: array<string, string>}> */
    public static function missingOrBadFormToken(): array
    {
        return [
            'no form token' => [[]],
            'bad form token' => [['X-Form-Token' => 'not-a-real-token']],
        ];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('missingOrBadFormToken')]
    public function testCsrfMiddlewareStillRefusesWithoutAValidToken(array $headers): void
    {
        $before = self::bumps(self::$csrfDir);
        [$status, $body] = self::post(self::$csrf, 'application/json', self::MUTATION, $headers);

        $this->assertSame(403, $status, $body);
        $this->assertSame($before, self::bumps(self::$csrfDir), 'the mutation ran past the CSRF middleware');
    }
}
