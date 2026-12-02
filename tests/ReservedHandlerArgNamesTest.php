<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A path parameter named like the handler's own request/response argument must
 * not replace that argument (parity with the fix for tina4-nodejs#233).
 *
 * Router::bindHandlerArgs() let a path parameter of the same name win over the
 * `request`/`response` names and the Request/Response type hints, so a route
 * `/items/{request}` handed the URL segment to `$request`: an untyped handler
 * then failed on its first `$request->params`, and a typed one died with a
 * TypeError before it ran.
 *
 * `request`/`req` (or a Request type hint) always get the request and
 * `response`/`res` (or a Response type hint) the response; the segment is still
 * in `$request->params`. Other path parameters keep binding by name.
 *
 * Every case is a real request to a real `php -S` serving a scaffolded app.
 * No mocks.
 */
class ReservedHandlerArgNamesTest extends TestCase
{
    private static ?TestServer $server = null;
    private static string $appDir = '';

    public static function setUpBeforeClass(): void
    {
        self::$appDir = sys_get_temp_dir() . '/tina4_reserved_args_' . bin2hex(random_bytes(6));
        @mkdir(self::$appDir . '/src/routes', 0777, true);

        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        file_put_contents(self::$appDir . '/index.php', "<?php\nrequire_once " . var_export($autoload, true)
            . ";\n\$app = new \\Tina4\\App(basePath: __DIR__);\n\$app->handle();\n");

        file_put_contents(self::$appDir . '/src/routes/reserved.php', <<<'PHP'
        <?php
        use Tina4\Request;
        use Tina4\Response;
        use Tina4\Router;

        function reservedDescribe(mixed $value): string
        {
            if (is_string($value)) {
                return 'string:' . $value;
            }
            if ($value instanceof Request) {
                return 'request';
            }
            if ($value instanceof Response) {
                return 'response';
            }
            return get_debug_type($value);
        }

        function reservedReply(array $args, string $param): mixed
        {
            [$first, $second] = $args;
            $out = $second instanceof Response ? $second : $first;
            $params = $first instanceof Request ? $first->params : [];
            return $out->json([
                'first' => reservedDescribe($first),
                'second' => reservedDescribe($second),
                'param' => $params[$param] ?? null,
            ]);
        }

        Router::get('/rn/items/{request}', function ($request, $response) {
            return reservedReply([$request, $response], 'request');
        });
        Router::get('/rn/outs/{response}', function ($request, $response) {
            return reservedReply([$request, $response], 'response');
        });
        Router::get('/rn/short/{req}', function ($req, $res) {
            return reservedReply([$req, $res], 'req');
        });
        Router::get('/rn/shortres/{res}', function ($req, $res) {
            return reservedReply([$req, $res], 'res');
        });
        Router::get('/rn/typed/{request}', function (Request $request, Response $response) {
            return reservedReply([$request, $response], 'request');
        });
        Router::get('/rn/things/{id}', function ($request, $id, $response) {
            return $response->json([
                'first' => reservedDescribe($request),
                'id' => $id,
                'third' => reservedDescribe($response),
            ]);
        });
        Router::get('/ping', fn (Request $request, Response $response) => $response->json(['ok' => true]));
        PHP);

        file_put_contents(
            self::$appDir . '/.env',
            "TINA4_DEBUG=false\nTINA4_OVERRIDE_CLIENT=true\nTINA4_NO_BROWSER=true\nTINA4_AUTO_MIGRATE=false\n"
        );

        self::$server = TestServer::start(self::$appDir . '/index.php', [
            'TINA4_SECRET' => 'tina4-php-test-suite-secret-0123456789abcdef',
            'TINA4_DEBUG' => 'false',
            'TINA4_NO_BROWSER' => 'true',
        ], self::$appDir);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
        if (self::$appDir !== '' && is_dir(self::$appDir)) {
            $items = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(self::$appDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir(self::$appDir);
        }
    }

    /** @return array{0: int, 1: mixed} */
    private static function getJson(string $path): array
    {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]);
        $body = (string)@file_get_contents(self::$server->base() . $path, false, $context);
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $match)) {
                $status = (int)$match[1];
            }
        }
        $decoded = json_decode($body, true);
        return [$status, is_array($decoded) ? $decoded : substr($body, 0, 300)];
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function reservedRoutes(): array
    {
        return [
            'untyped $request' => ['/rn/items/abc', 'abc'],
            'untyped $response' => ['/rn/outs/xyz', 'xyz'],
            'untyped $req' => ['/rn/short/s1', 's1'],
            'untyped $res' => ['/rn/shortres/r1', 'r1'],
            'typed Request $request' => ['/rn/typed/t1', 't1'],
        ];
    }

    #[DataProvider('reservedRoutes')]
    public function testReservedNamePathParamDoesNotReplaceHandlerArgs(string $path, string $param): void
    {
        [$status, $body] = self::getJson($path);

        $this->assertSame(200, $status, 'body: ' . json_encode($body) . "\nlog: " . substr(self::$server->log(), -600));
        $this->assertSame(['first' => 'request', 'second' => 'response', 'param' => $param], $body);
    }

    public function testOrdinaryPathParamStillBindsByNameInTheMiddle(): void
    {
        [$status, $body] = self::getJson('/rn/things/42');

        $this->assertSame(200, $status, 'body: ' . json_encode($body));
        $this->assertSame(['first' => 'request', 'id' => '42', 'third' => 'response'], $body);
    }
}
