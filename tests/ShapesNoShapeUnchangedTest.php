<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

use PHPUnit\Framework\TestCase;

/**
 * AC-1 of shapes (feature 143, ADR-0124, case SHP-01): an app that declares no
 * shape answers byte for byte as it did before shapes existed.
 *
 * tests/fixtures/shapes_no_shape_recording.json was recorded by THIS file on
 * the release before shapes (v3 at 355a3f05, 3.13.173), by running it there
 * with TINA4_SHAPES_RECORD set to the recording's path. Here it replays the
 * same requests from shapes_contract.json against the same app on the
 * framework's own socket server, and compares the status, every header in
 * order and the body bytes. Only the values that change per request are
 * blanked: the Date header and the Content-Security-Policy nonce. Each request
 * sends a fixed X-Request-ID, which the framework honours, so the request id in
 * a header or a 404 body is compared too.
 *
 * This file names no shapes class on purpose, so the same file runs on the
 * release before shapes. A real server process and a real socket; nothing
 * mocked.
 */
class ShapesNoShapeUnchangedTest extends TestCase
{
    private const REQUEST_ID = 'shapes-ac1';

    private const ROUTES = <<<'PHP'
<?php
\Tina4\Router::get('/plain/hello', function ($request, $response) {
    return $response(['hello' => 'world']);
});
\Tina4\Router::post('/plain/echo', function ($request, $response) {
    return $response(['body' => $request->body]);
})->noAuth();
PHP;

    private static ?SocketServerApp $server = null;

    public static function setUpBeforeClass(): void
    {
        self::$server = SocketServerApp::boot(self::ROUTES, [
            'TINA4_SWAGGER_ENABLED' => 'true',
            'TINA4_SWAGGER_SERVERS' => 'http://127.0.0.1',
        ]);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
    }

    /** @return array<int, array<string, mixed>> SHP-01's requests, from the shared fixture */
    private static function recordedRequests(): array
    {
        $fixture = json_decode((string)file_get_contents(__DIR__ . '/fixtures/shapes_contract.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($fixture['invariants'] as $invariant) {
            foreach ($invariant['cases'] as $case) {
                if ($case['id'] === 'SHP-01') {
                    return $case['then']['recorded_requests'];
                }
            }
        }
        throw new \RuntimeException('SHP-01 is missing from the fixture');
    }

    /**
     * Send one fixture request and keep what a client sees, minus what changes per request.
     *
     * @param array<string, mixed> $spec One entry of SHP-01's recorded_requests
     * @return array<string, mixed> {request, status, headers, body}
     */
    private static function send(array $spec): array
    {
        $path = str_starts_with($spec['path'], "the app's OpenAPI") ? '/swagger/openapi.json' : $spec['path'];
        $lines = [
            "{$spec['method']} {$path} HTTP/1.1",
            'Host: 127.0.0.1:' . self::$server->port,
            'Connection: close',
            'Accept: application/json',
            'X-Request-ID: ' . self::REQUEST_ID,
        ];
        $body = null;
        if (array_key_exists('json', $spec)) {
            $body = json_encode($spec['json'], JSON_THROW_ON_ERROR);
            $lines[] = 'Content-Type: application/json';
        } elseif (array_key_exists('raw', $spec)) {
            $body = $spec['raw'];
            $lines[] = 'Content-Type: ' . $spec['content_type'];
        } elseif (array_key_exists('nested_list_depth', $spec)) {
            $body = str_repeat('[', $spec['nested_list_depth']) . str_repeat(']', $spec['nested_list_depth']);
            $lines[] = 'Content-Type: application/json';
        }
        if ($body !== null) {
            $lines[] = 'Content-Length: ' . strlen($body);
        }
        $answer = self::$server->exchange(implode("\r\n", $lines) . "\r\n\r\n" . ($body ?? ''));
        $raw = $answer['raw'];
        $headEnd = strpos($raw, "\r\n\r\n");
        if ($headEnd === false) {
            throw new \RuntimeException("no answer to {$spec['method']} {$path}: {$raw}");
        }
        $head = explode("\r\n", substr($raw, 0, $headEnd));
        $statusLine = (string)array_shift($head);
        $headers = [];
        foreach ($head as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $name = strtolower(trim($name));
            if ($name === 'date') {
                continue;
            }
            $headers[] = [$name, (string)preg_replace("/'nonce-[^']+'/", "'nonce-*'", trim($value))];
        }
        return [
            'request' => $spec,
            'status' => $statusLine,
            'headers' => $headers,
            'body' => substr($raw, $headEnd + 4),
        ];
    }

    public function testAnAppThatDeclaresNoShapeAnswersByteForByteAsBefore(): void
    {
        $answers = array_map(self::send(...), self::recordedRequests());

        $target = getenv('TINA4_SHAPES_RECORD');
        if ($target !== false && $target !== '') {
            // Run on the release before shapes to make the recording, never in CI.
            file_put_contents($target, json_encode($answers, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        }

        $recorded = json_decode((string)file_get_contents(__DIR__ . '/fixtures/shapes_no_shape_recording.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(count($recorded), $answers);
        foreach ($answers as $i => $now) {
            $this->assertSame($recorded[$i], $now, 'differs from the recording: ' . json_encode($now['request']));
        }
    }
}
