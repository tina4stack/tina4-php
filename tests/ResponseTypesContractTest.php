<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


use PHPUnit\Framework\TestCase;
use Tina4\Bytes;
use Tina4\Database\Database;
use Tina4\Response;
use Tina4\ResponseData;
use Tina4\ResponseFile;
use Tina4\ResponseJson;
use Tina4\ResponseSerializationError;

/**
 * Feature 30 / ADR-0050: one buffered response, strict JSON, explicit
 * representation types. Every case of
 * tina4-documentation/plan/v3/fixtures/response_types_contract.json (version 1)
 * is one test below, named after the fixture's id and `name`.
 *
 * Evidence, per the fixture's own rule ("no fake Response object satisfies a
 * case"):
 *   - wire cases boot the real app on BOTH servers PHP ships - Tina4\Server
 *     (what `tina4 serve` runs, App::run) and `php -S` (App::handle under the
 *     cli-server SAPI) - and read raw bytes off a loopback TCP socket;
 *   - ORM cases use a real SQLite file;
 *   - file cases use a real temporary filesystem;
 *   - RT-F07 streams a real 64 MiB file to a slow reader and measures the
 *     server's real peak memory (OS peak working set on Linux/Windows, and the
 *     PHP allocator's own peak on every OS).
 *
 * PHP-specific spellings (recorded in the PR and CHANGELOG):
 *   - a byte string is Tina4\Bytes: PHP has one string type, so a plain string
 *     is text and the explicit value object is how binary data is told apart;
 *   - PHP has no naive datetime, no date type, no UUID type, no set type and
 *     no non-string map key that survives (numeric-string keys become ints).
 *     Those cases assert what PHP really does and say so in their docblock.
 */
final class ResponseTypesContractTest extends TestCase
{
    /** @var array<string, array{port:int, log:callable, pid:int, kind:string}> */
    private static array $servers = [];

    private static ?\SocketServerApp $socketApp = null;

    private static ?\TestServer $cliServer = null;

    private static string $root = '';

    private static string $bigFile = '';

    private static string $bigHash = '';

    private static string $peakFile = '';

    private const BIG_BYTES = 67108864;

    /** The payload BLOB of the first ORM row: not UTF-8, so it goes out as Bytes. */
    private const BLOB = "\x00\xff\x10blob";

    // ── server lifecycle ───────────────────────────────────────────────

    public static function setUpBeforeClass(): void
    {
        self::$root = \TempPath::dir('tina4_resptypes_');
        self::$bigFile = self::$root . '/big.bin';
        self::$peakFile = self::$root . '/peak.txt';
        self::writeBigFile(self::$bigFile);
        file_put_contents(self::$root . '/ten.txt', '0123456789');

        $routes = self::routesSource();
        $env = ['TINA4_DEBUG' => 'false', 'TINA4_SERVE_FORK' => 'false', 'TINA4_LOG_LEVEL' => 'DEBUG'];

        self::$socketApp = \SocketServerApp::boot($routes, $env);
        $socket = self::$socketApp;
        self::$servers['tina4-server'] = [
            'port' => $socket->port,
            'log' => static fn (): string => $socket->log(),
            'pid' => $socket->pid(),
            'kind' => 'socket',
        ];

        $cliDir = self::$root . '/cli-app';
        mkdir($cliDir . '/src/routes', 0755, true);
        file_put_contents($cliDir . '/src/routes/app.php', $routes);
        $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
        file_put_contents(
            $cliDir . '/index.php',
            "<?php\nrequire {$autoload};\n\$app = new \\Tina4\\App(__DIR__);\n\$app->handle();\n"
        );
        file_put_contents($cliDir . '/.env', "TINA4_NO_BROWSER=true\n");
        self::$cliServer = \TestServer::start($cliDir . '/index.php', array_merge($env, [
            'TINA4_NO_BROWSER' => 'true',
            'TINA4_SECRET' => 'tina4-php-test-suite-secret-0123456789abcdef',
        ]), $cliDir);
        $cli = self::$cliServer;
        self::$servers['php -S'] = [
            'port' => $cli->port,
            'log' => static fn (): string => $cli->log(),
            'pid' => $cli->pid,
            'kind' => 'cli-server',
        ];
    }

    public static function tearDownAfterClass(): void
    {
        self::$socketApp?->stop();
        self::$cliServer?->stop();
        self::$servers = [];
    }

    /** The routes both servers serve: one per wire case. */
    private static function routesSource(): string
    {
        $big = var_export(self::$bigFile, true);
        $ten = var_export(self::$root . '/ten.txt', true);
        $peak = var_export(self::$peakFile, true);
        return <<<PHP
<?php
use Tina4\\Router;
use Tina4\\Request;
use Tina4\\Response;

/** An application object with no response-data protocol, holding a value that must never leak. */
class RtOpaqueValue
{
    public string \$secret = 'rt-secret-7731';
}

/** Route middleware whose after hook changes a response a helper already built (RT-B01). */
class RtAfterStamp
{
    public static function afterStamp(Request \$request, Response \$response): array
    {
        \$response->header('X-After', '1');
        \$response->status(202);
        return [\$request, \$response];
    }
}

Router::get('/rt/a01', function (Request \$request, Response \$response) {
    \$response->status(202)->text('ok');
    return \$response;
});
Router::get('/rt/a02', function () {
});
Router::get('/rt/a03', function (Request \$request, Response \$response) {
    \$response->json(['a' => 1]);
});
Router::get('/rt/a04', fn () => ['b' => 2, 'a' => 1]);
Router::get('/rt/a05', fn () => '<h1>name</h1>');
Router::get('/rt/a06', fn () => 'hello');
Router::get('/rt/a07', fn () => new \\Tina4\\Bytes("\\x00\\xff"));
Router::get('/rt/a08/bool', fn () => true);
Router::get('/rt/a08/int', fn () => 42);
Router::get('/rt/a08/float', fn () => 1.5);
Router::get('/rt/a09', fn () => 404);
Router::get('/rt/a10', fn () => new RtOpaqueValue());
Router::get('/rt/j02/nan', fn () => ['x' => NAN]);
Router::get('/rt/j02/inf', fn () => ['x' => INF]);
Router::get('/rt/j03', fn () => ['n' => 9007199254740992]);
Router::get('/rt/j08', function (Request \$request, Response \$response) {
    \$response->header('X-Before', '1');
    return ['x' => new RtOpaqueValue()];
});
Router::get('/rt/b01', fn (Request \$request, Response \$response) => \$response->json(['a' => 1]))
    ->middleware([RtAfterStamp::class]);
Router::get('/rt/b02', function (Request \$request, Response \$response) {
    \$response->header('content-type', 'text/plain');
    \$response->header('Content-Type', 'text/csv');
    return \$response->text('x');
});
Router::get('/rt/b03', function (Request \$request, Response \$response) {
    \$response->cookie('a', '1');
    \$response->cookie('b', '2');
    return 'x';
});
Router::get('/rt/n01', fn () => ['a' => 1]);
Router::get('/rt/n02/204', fn (Request \$request, Response \$response) => \$response->status(204)->json(['a' => 1]));
Router::get('/rt/n02/205', fn (Request \$request, Response \$response) => \$response->status(205)->json(['a' => 1]));
Router::get('/rt/n03', function (Request \$request, Response \$response) {
    \$response->status(304);
    \$response->header('ETag', '"v1"');
    return \$response->json(['a' => 1]);
});
Router::get('/rt/d05', function (Request \$request, Response \$response) {
    \$response->cookie('s', '1');
    return \$response->redirect('/x');
});
Router::get('/rt/f07', function (Request \$request, Response \$response) {
    // php -S runs one request per PHP request lifecycle, so its peak is read
    // at the end of THIS request, after the body has been written.
    register_shutdown_function(static fn () => file_put_contents({$peak}, (string)memory_get_peak_usage(true)));
    return \$response->file({$big});
});
Router::get('/rt/f13', fn (Request \$request, Response \$response) => \$response->file({$ten}));
Router::get('/rt/peak', fn () => ['peak' => memory_get_peak_usage(true)]);
PHP;
    }

    private static function writeBigFile(string $path): void
    {
        $block = random_bytes(1048576);
        $ctx = hash_init('sha256');
        $fh = fopen($path, 'wb');
        for ($i = 0; $i < 64; $i++) {
            fwrite($fh, $block);
            hash_update($ctx, $block);
        }
        fclose($fh);
        self::$bigHash = hash_final($ctx);
    }

    // ── raw HTTP over a real socket ────────────────────────────────────

    /**
     * Send one request on a fresh loopback connection and parse the reply.
     *
     * @param array<int, string> $headers extra "Name: value" lines
     * @return array{status:int, headers:array<string, list<string>>, body:string, raw:string}
     */
    private static function http(int $port, string $method, string $target, array $headers = []): array
    {
        $sock = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 5);
        if ($sock === false) {
            throw new \RuntimeException("could not connect to {$port}: {$errstr}");
        }
        stream_set_timeout($sock, 20);
        $lines = ["{$method} {$target} HTTP/1.1", "Host: 127.0.0.1:{$port}", 'Connection: close', ...$headers];
        fwrite($sock, implode("\r\n", $lines) . "\r\n\r\n");
        $raw = '';
        while (!feof($sock)) {
            $chunk = fread($sock, 65536);
            if ($chunk === false || ($chunk === '' && (stream_get_meta_data($sock)['timed_out'] ?? false))) {
                break;
            }
            $raw .= $chunk;
        }
        fclose($sock);
        return self::parseResponse($raw);
    }

    /** @return array{status:int, headers:array<string, list<string>>, body:string, raw:string} */
    private static function parseResponse(string $raw): array
    {
        [$head, $body] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        $lines = explode("\r\n", $head);
        preg_match('#^HTTP/1\.[01] (\d{3})#', (string)array_shift($lines), $m);
        $headers = [];
        foreach ($lines as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($name))][] = trim($value);
            }
        }
        if (in_array('chunked', array_map('strtolower', $headers['transfer-encoding'] ?? []), true)) {
            $body = self::dechunk($body);
        }
        return ['status' => (int)($m[1] ?? 0), 'headers' => $headers, 'body' => $body, 'raw' => $raw];
    }

    private static function dechunk(string $body): string
    {
        $out = '';
        while (($eol = strpos($body, "\r\n")) !== false) {
            $size = hexdec(trim(substr($body, 0, $eol)));
            if ($size === 0) {
                break;
            }
            $out .= substr($body, $eol + 2, (int)$size);
            $body = substr($body, $eol + 2 + (int)$size + 2);
        }
        return $out;
    }

    /** @param array{headers:array<string, list<string>>} $reply */
    private static function one(array $reply, string $name): ?string
    {
        return $reply['headers'][strtolower($name)][0] ?? null;
    }

    /**
     * Run $check against both servers.
     *
     * @param callable(int, string, array{port:int, log:callable, pid:int, kind:string}): void $check
     */
    private function onEveryServer(callable $check): void
    {
        $this->assertCount(2, self::$servers, 'both PHP servers must be up');
        foreach (self::$servers as $label => $server) {
            $check($server['port'], $label, $server);
        }
    }

    /** The production 500: the negotiated JSON envelope, the real error kept out of the body. */
    private function assertProduction500(array $reply, string $label, string $leak): void
    {
        $this->assertSame(500, $reply['status'], "{$label}: status");
        $this->assertSame('application/json', self::one($reply, 'Content-Type'), "{$label}: content type");
        $body = json_decode($reply['body'], true);
        $this->assertIsArray($body, "{$label}: the 500 body is the JSON envelope: {$reply['body']}");
        $this->assertSame(
            ['error', 'code', 'message', 'status', 'request_id'],
            array_keys($body),
            "{$label}: envelope keys and order"
        );
        $this->assertSame(500, $body['status']);
        $this->assertStringNotContainsString($leak, $reply['body'], "{$label}: the offending value leaked into the body");
        $this->assertStringNotContainsString('ResponseSerializationError', $reply['body'], "{$label}: the error class leaked");
    }

    /** The server log names the error class and never carries the offending value. */
    private function assertLoggedWithoutValue(callable $log, string $label, string $leak): void
    {
        $text = '';
        for ($i = 0; $i < 40 && !str_contains($text, 'ResponseSerializationError'); $i++) {
            usleep(25000);
            $text = $log();
        }
        $this->assertStringContainsString('ResponseSerializationError', $text, "{$label}: the log must name the error");
        $this->assertStringNotContainsString($leak, $text, "{$label}: the log must not carry the offending value");
    }

    // ── automatic-selection-is-explicit ────────────────────────────────

    /** RT-A01 "a returned response builder is used unchanged" */
    public function testRtA01AReturnedResponseBuilderIsUsedUnchanged(): void
    {
        $this->onEveryServer(function (int $port, string $label): void {
            $reply = self::http($port, 'GET', '/rt/a01');
            $this->assertSame(202, $reply['status'], $label);
            $this->assertSame('text/plain; charset=utf-8', self::one($reply, 'Content-Type'), $label);
            $this->assertSame('ok', $reply['body'], $label);
        });
    }

    /** RT-A02 "a handler that returns nothing and touched nothing answers 204" */
    public function testRtA02AHandlerThatReturnsNothingAndTouchedNothingAnswers204(): void
    {
        $this->onEveryServer(function (int $port, string $label): void {
            $reply = self::http($port, 'GET', '/rt/a02');
            $this->assertSame(204, $reply['status'], $label);
            $this->assertSame('', $reply['body'], $label);
            $this->assertArrayNotHasKey('content-type', $reply['headers'], "{$label}: {$reply['raw']}");
            $this->assertArrayNotHasKey('content-length', $reply['headers'], "{$label}: {$reply['raw']}");
        });
    }

    /** RT-A03 "a handler that returns nothing keeps the body it set" */
    public function testRtA03AHandlerThatReturnsNothingKeepsTheBodyItSet(): void
    {
        $this->onEveryServer(function (int $port, string $label): void {
            $reply = self::http($port, 'GET', '/rt/a03');
            $this->assertSame(200, $reply['status'], $label);
            $this->assertSame('application/json', self::one($reply, 'Content-Type'), $label);
            $this->assertSame('{"a":1}', $reply['body'], $label);
        });
    }

    /** RT-A04 "a returned map is strict json" */
    public function testRtA04AReturnedMapIsStrictJson(): void
    {
        $this->onEveryServer(function (int $port, string $label): void {
            $reply = self::http($port, 'GET', '/rt/a04');
            $this->assertSame(200, $reply['status'], $label);
            $this->assertSame('application/json', self::one($reply, 'Content-Type'), $label);
            $this->assertSame('{"b":2,"a":1}', $reply['body'], $label);
        });
    }

    /** RT-A05 "a returned string that looks like markup is text not html" */
    public function testRtA05AReturnedStringThatLooksLikeMarkupIsTextNotHtml(): void
    {
        $this->onEveryServer(function (int $port, string $label): void {
            $reply = self::http($port, 'GET', '/rt/a05');
            $this->assertSame(200, $reply['status'], $label);
            $this->assertSame('text/plain; charset=utf-8', self::one($reply, 'Content-Type'), $label);
            $this->assertSame('<h1>name</h1>', $reply['body'], $label);
        });
        // The callable takes the same path as a bare return.
        $response = (new Response())('<h1>name</h1>');
        $this->assertSame('text/plain; charset=utf-8', $response->getHeader('Content-Type'));
    }

    /** RT-A06 "a returned plain string is text" */
    public function testRtA06AReturnedPlainStringIsText(): void
    {
        $this->onEveryServer(function (int $port, string $label): void {
            $reply = self::http($port, 'GET', '/rt/a06');
            $this->assertSame(200, $reply['status'], $label);
            $this->assertSame('text/plain; charset=utf-8', self::one($reply, 'Content-Type'), $label);
            $this->assertSame('hello', $reply['body'], $label);
        });
    }

    /** RT-A07 "a returned byte string is octet stream" (PHP spells a byte string Tina4\Bytes) */
    public function testRtA07AReturnedByteStringIsOctetStream(): void
    {
        $this->onEveryServer(function (int $port, string $label): void {
            $reply = self::http($port, 'GET', '/rt/a07');
            $this->assertSame(200, $reply['status'], $label);
            $this->assertSame('application/octet-stream', self::one($reply, 'Content-Type'), $label);
            $this->assertSame('00ff', bin2hex($reply['body']), $label);
        });
    }

    /** RT-A08 "a returned boolean or number is a json scalar" */
    public function testRtA08AReturnedBooleanOrNumberIsAJsonScalar(): void
    {
        $this->onEveryServer(function (int $port, string $label): void {
            foreach (['bool' => 'true', 'int' => '42', 'float' => '1.5'] as $kind => $expected) {
                $reply = self::http($port, 'GET', '/rt/a08/' . $kind);
                $this->assertSame(200, $reply['status'], "{$label} {$kind}");
                $this->assertSame('application/json', self::one($reply, 'Content-Type'), "{$label} {$kind}");
                $this->assertSame($expected, $reply['body'], "{$label} {$kind}");
            }
        });
    }

    /** RT-A09 "a returned integer is never taken as a status" */
    public function testRtA09AReturnedIntegerIsNeverTakenAsAStatus(): void
    {
        $this->onEveryServer(function (int $port, string $label): void {
            $reply = self::http($port, 'GET', '/rt/a09');
            $this->assertSame(200, $reply['status'], $label);
            $this->assertSame('application/json', self::one($reply, 'Content-Type'), $label);
            $this->assertSame('404', $reply['body'], $label);
        });
    }

    /** RT-A10 "a returned value json cannot represent is a production 500" */
    public function testRtA10AReturnedValueJsonCannotRepresentIsAProduction500(): void
    {
        $this->onEveryServer(function (int $port, string $label, array $server): void {
            $reply = self::http($port, 'GET', '/rt/a10', ['Accept: application/json']);
            $this->assertProduction500($reply, $label, 'rt-secret-7731');
            $this->assertLoggedWithoutValue($server['log'], $label, 'rt-secret-7731');
        });
    }

    // ── explicit-helpers-and-status ────────────────────────────────────

    /** RT-H01 "json null is a 200 with body null" */
    public function testRtH01JsonNullIsA200WithBodyNull(): void
    {
        $response = (new Response())->json(null);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/json', $response->getHeader('Content-Type'));
        $this->assertSame('null', $response->getBody());
    }

    /** RT-H02 "a status set before a helper is kept" */
    public function testRtH02AStatusSetBeforeAHelperIsKept(): void
    {
        $response = (new Response())->status(201)->json(['id' => 7]);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('{"id":7}', $response->getBody());
    }

    /** RT-H03 "each helper sets exactly its media type" */
    public function testRtH03EachHelperSetsExactlyItsMediaType(): void
    {
        $this->assertSame('text/html; charset=utf-8', (new Response())->html('x')->getHeader('Content-Type'));
        $this->assertSame('text/plain; charset=utf-8', (new Response())->text('x')->getHeader('Content-Type'));
        $this->assertSame('application/xml; charset=utf-8', (new Response())->xml('<a/>')->getHeader('Content-Type'));
        $this->assertSame('application/octet-stream', (new Response())->binary('x')->getHeader('Content-Type'));
        $png = (new Response())->binary('x', contentType: 'image/png');
        $this->assertSame('image/png', $png->getHeader('Content-Type'));
        $this->assertSame('x', $png->getBody());
    }

    /** RT-H04 "the error helper emits the canonical object" */
    public function testRtH04TheErrorHelperEmitsTheCanonicalObject(): void
    {
        $response = (new Response())->error('VALIDATION_FAILED', 'Email is required');
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('application/json', $response->getHeader('Content-Type'));
        $this->assertSame(
            '{"error":true,"code":"VALIDATION_FAILED","message":"Email is required","status":400}',
            $response->getBody()
        );
    }

    /** RT-H05 "an object passed to html text or xml is a type error" */
    public function testRtH05AnObjectPassedToHtmlTextOrXmlIsATypeError(): void
    {
        $stringable = new class () {
            public function __toString(): string
            {
                return '<b>converted</b>';
            }
        };
        foreach (['html', 'text', 'xml'] as $helper) {
            $response = new Response();
            try {
                $response->{$helper}($stringable);
                $this->fail("{$helper}() accepted an object");
            } catch (\TypeError $e) {
                $this->assertStringContainsString($helper, $e->getMessage());
            }
            $this->assertSame('', $response->getBody(), "{$helper}() must not have converted the object");
        }
    }

    /** RT-H06 "a final status outside 200 to 599 is refused" */
    public function testRtH06AFinalStatusOutside200To599IsRefused(): void
    {
        foreach ([199, 600] as $code) {
            $response = new Response();
            try {
                $response->status($code);
                $this->fail("status({$code}) was accepted");
            } catch (\InvalidArgumentException) {
                $this->assertSame(200, $response->getStatusCode(), 'a refused status changes nothing');
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        (new Response())->json([], 99);
    }

    // ── strict-json-bytes ──────────────────────────────────────────────

    /** RT-J01 "json bytes are compact unicode and keep key order" */
    public function testRtJ01JsonBytesAreCompactUnicodeAndKeepKeyOrder(): void
    {
        $response = (new Response())->json(['z' => 'café', 'a' => 'a/b', 'n' => [1, 2]]);
        $this->assertSame('{"z":"café","a":"a/b","n":[1,2]}', $response->getBody());
    }

    /** RT-J02 "nan and infinity are refused" */
    public function testRtJ02NanAndInfinityAreRefused(): void
    {
        $this->onEveryServer(function (int $port, string $label, array $server): void {
            foreach (['nan' => 'NAN', 'inf' => 'INF'] as $path => $leak) {
                $reply = self::http($port, 'GET', '/rt/j02/' . $path, ['Accept: application/json']);
                $this->assertProduction500($reply, "{$label} {$path}", $leak);
            }
            $this->assertLoggedWithoutValue($server['log'], $label, 'NAN');
        });
        $this->assertSerializationError(static fn () => (new Response())->json(['x' => NAN]), '$.x');
        $this->assertSerializationError(static fn () => (new Response())->json(['x' => -INF]), '$.x');
    }

    /** RT-J03 "an unsafe integer is refused" */
    public function testRtJ03AnUnsafeIntegerIsRefused(): void
    {
        $this->onEveryServer(function (int $port, string $label, array $server): void {
            $reply = self::http($port, 'GET', '/rt/j03', ['Accept: application/json']);
            $this->assertProduction500($reply, $label, '9007199254740992');
            $this->assertLoggedWithoutValue($server['log'], $label, '9007199254740992');
        });
        $this->assertSame('{"n":9007199254740991}', (new Response())->json(['n' => 9007199254740991])->getBody());
        $this->assertSame('[-9007199254740991]', (new Response())->json([-9007199254740991])->getBody());
        $this->assertSerializationError(static fn () => (new Response())->json([-9007199254740992]), '$[0]');
    }

    /** RT-J04 "a cycle is refused with its path" */
    public function testRtJ04ACycleIsRefusedWithItsPath(): void
    {
        $a = ['name' => 'a'];
        $a['self'] = &$a;
        $this->assertSerializationError(static fn () => (new Response())->json($a), '$.self');

        $object = new \stdClass();
        $object->self = $object;
        $this->assertSerializationError(static fn () => (new Response())->json($object), '$.self');

        $indirect = ['b' => []];
        $indirect['b']['c'] = &$indirect;
        $this->assertSerializationError(static fn () => (new Response())->json($indirect), '$.b.c');

        // The same value twice, side by side, is not a cycle.
        $shared = ['k' => 1];
        $this->assertSame('{"x":{"k":1},"y":{"k":1}}', (new Response())->json(['x' => $shared, 'y' => $shared])->getBody());
    }

    /**
     * RT-J05 "a set is refused so the app turns it into a list"
     *
     * PHP has no set type. Its closest built-in, SplObjectStorage (a set of
     * objects), is an unsupported value and is refused at its path.
     */
    public function testRtJ05ASetIsRefusedSoTheAppTurnsItIntoAList(): void
    {
        $set = new \SplObjectStorage();
        $set->offsetSet(new \stdClass());
        $this->assertSerializationError(static fn () => (new Response())->json(['tags' => $set]), '$.tags');
    }

    /**
     * RT-J06 "a non string map key is refused"
     *
     * Not representable in PHP: an array key is an int or a string, and PHP
     * turns a numeric-string key into an int on insert, so {1:'a'} and {'1':'a'}
     * are the same array. The fixture's own condition ("where the language
     * keeps non-string keys") does not hold, so the map's key is its decimal
     * string - the one spelling PHP can produce.
     */
    public function testRtJ06ANonStringMapKeyIsRefused(): void
    {
        $this->assertSame('{"1":"a"}', (new Response())->json([1 => 'a'])->getBody());
        $this->assertSame([1 => 'a'], ['1' => 'a'], 'PHP keeps no difference between the two keys');
    }

    /** RT-J07 "the error path names the nested position" */
    public function testRtJ07TheErrorPathNamesTheNestedPosition(): void
    {
        $opaque = new class () {
            public string $secret = 'rt-secret-7731';
        };
        $error = $this->assertSerializationError(
            static fn () => (new Response())->json(['users' => [[], [], ['balance' => $opaque]]]),
            '$.users[2].balance'
        );
        $this->assertStringNotContainsString('rt-secret-7731', $error->getMessage());
    }

    /** RT-J08 "a serialization failure commits nothing" */
    public function testRtJ08ASerializationFailureCommitsNothing(): void
    {
        $this->onEveryServer(function (int $port, string $label): void {
            $reply = self::http($port, 'GET', '/rt/j08', ['Accept: application/json']);
            $this->assertProduction500($reply, $label, 'rt-secret-7731');
            $this->assertArrayNotHasKey('x-before', $reply['headers'], $label);
        });
        // And a helper that fails leaves the builder exactly as it was.
        $response = (new Response())->status(201)->text('kept');
        try {
            $response->json(['x' => NAN], 202);
            $this->fail('NaN was serialised');
        } catch (ResponseSerializationError) {
        }
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('kept', $response->getBody());
        $this->assertSame('text/plain; charset=utf-8', $response->getHeader('Content-Type'));
    }

    // ── json-types-match-orm-to-json ───────────────────────────────────

    /**
     * RT-T01 "a naive datetime is iso 8601 with a T"
     *
     * PHP has no naive datetime: a DateTime always carries a zone (the
     * fixture's JavaScript note applies). PHP's naive datetime is the
     * zone-less DATETIME column a driver returns as a string, so this reads
     * one back through a real SQLite ORM model.
     */
    public function testRtT01ANaiveDatetimeIsIso8601WithAT(): void
    {
        $model = $this->loadedItem();
        $body = json_decode((new Response())->json($model)->getBody(), true);
        $this->assertSame('2026-12-08T10:00:00', $body['created_at']);
        $this->assertSame('2026-12-08T10:00:00.25', $body['updated_at'], 'a stored fraction is trimmed, never dropped');
        // A zoned PHP DateTime keeps its offset.
        $zoned = new \DateTimeImmutable('2026-12-08 10:00:00', new \DateTimeZone('+02:00'));
        $this->assertSame('{"at":"2026-12-08T10:00:00+02:00"}', (new Response())->json(['at' => $zoned])->getBody());
    }

    /** RT-T02 "a utc datetime carries Z" */
    public function testRtT02AUtcDatetimeCarriesZ(): void
    {
        $at = new \DateTimeImmutable('2026-12-08 10:00:00', new \DateTimeZone('UTC'));
        $this->assertSame('{"at":"2026-12-08T10:00:00Z"}', (new Response())->json(['at' => $at])->getBody());
    }

    /** RT-T03 "a fractional second appears only when non zero" */
    public function testRtT03AFractionalSecondAppearsOnlyWhenNonZero(): void
    {
        $at = new \DateTime('2026-12-08 10:00:00.250', new \DateTimeZone('UTC'));
        $this->assertSame('{"at":"2026-12-08T10:00:00.25Z"}', (new Response())->json(['at' => $at])->getBody());
        $micro = new \DateTime('2026-12-08 10:00:00.000001', new \DateTimeZone('UTC'));
        $this->assertSame('{"at":"2026-12-08T10:00:00.000001Z"}', (new Response())->json(['at' => $micro])->getBody());
    }

    /**
     * RT-T04 "a date is iso 8601"
     *
     * PHP has no date type; its date is a DATE column read through the ORM,
     * which stays the ISO date it already is.
     */
    public function testRtT04ADateIsIso8601(): void
    {
        $body = json_decode((new Response())->json($this->loadedItem())->getBody(), true);
        $this->assertSame('2026-12-08', $body['due_date']);
    }

    /** RT-T05 "bytes inside a structure are base64" */
    public function testRtT05BytesInsideAStructureAreBase64(): void
    {
        $this->assertSame('{"b":"aGk="}', (new Response())->json(['b' => new Bytes('hi')])->getBody());
        // A plain PHP string is text, so one that is not UTF-8 is refused at
        // its path rather than guessed at: binary data is wrapped in Bytes.
        $this->assertSerializationError(static fn () => (new Response())->json(['b' => "\xff\xfe"]), '$.b');
    }

    /**
     * RT-T06 "a uuid is its canonical string"
     *
     * PHP has no UUID type, so there is no UUID value to canonicalise: a UUID
     * is a string, and a string is never rewritten (lower-casing it would be
     * the framework changing application data). A UUID library object that
     * implements JsonSerializable (ramsey/uuid, symfony/uid) gives its own
     * canonical string through that protocol.
     */
    public function testRtT06AUuidIsItsCanonicalString(): void
    {
        $canonical = 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11';
        $this->assertSame('{"id":"' . $canonical . '"}', (new Response())->json(['id' => $canonical])->getBody());
        $upper = 'A0EEBC99-9C0B-4EF8-BB6D-6BB9BD380A11';
        $this->assertSame('{"id":"' . $upper . '"}', (new Response())->json(['id' => $upper])->getBody());
    }

    /**
     * RT-T07 "a decimal is its exact string"
     *
     * PHP's decimal is a bcmath string, and from PHP 8.4 BcMath\Number. Both
     * are their exact string.
     */
    public function testRtT07ADecimalIsItsExactString(): void
    {
        $this->assertSame('{"price":"12.50"}', (new Response())->json(['price' => '12.50'])->getBody());
        if (class_exists(\BcMath\Number::class)) {
            $number = new \BcMath\Number('12.50');
            $this->assertSame('{"price":"12.50"}', (new Response())->json(['price' => $number])->getBody());
        }
    }

    /** RT-T08 "a model returned whole matches its own to_json" */
    public function testRtT08AModelReturnedWholeMatchesItsOwnToJson(): void
    {
        $model = $this->loadedItem();
        $returned = (new Response())($model)->getBody();
        $this->assertSame($model->toJson(), $returned);
        $this->assertSame(ResponseJson::encode($model), $returned, 'one conversion for every path');
        $decoded = json_decode($returned, true);
        $this->assertSame('2026-12-08T10:00:00', $decoded['created_at']);
        $this->assertSame(base64_encode(self::BLOB), $decoded['payload']);
        $this->assertStringNotContainsString("\n", $returned, 'compact, like every response');
    }

    // ── recursive-orm-and-results ──────────────────────────────────────

    /** RT-R01 "a list of models is a list of objects" */
    public function testRtR01AListOfModelsIsAListOfObjects(): void
    {
        $this->loadedItem();
        $body = json_decode((new Response())->json((new RtContractItem())->all())->getBody(), true);
        $this->assertCount(2, $body);
        foreach ($body as $row) {
            $this->assertSame(['id', 'name', 'created_at', 'updated_at', 'due_date', 'price', 'payload'], array_keys($row));
        }
        $this->assertSame(['first', 'second'], array_column($body, 'name'));
    }

    /** RT-R02 "a model nested in a map is normalised" */
    public function testRtR02AModelNestedInAMapIsNormalised(): void
    {
        $model = $this->loadedItem();
        $body = json_decode((new Response())->json(['user' => $model, 'meta' => ['owner' => $model]])->getBody(), true);
        $this->assertIsArray($body['user']);
        $this->assertIsArray($body['meta']['owner']);
        $this->assertSame('first', $body['meta']['owner']['name']);
        $this->assertSame('2026-12-08T10:00:00', $body['meta']['owner']['created_at']);
    }

    /** RT-R03 "a database result nested in a list is its records" */
    public function testRtR03ADatabaseResultNestedInAListIsItsRecords(): void
    {
        $this->loadedItem();
        $result = self::$db->fetch('select id, name from rt_items order by id');
        $this->assertSame(
            '[[{"id":1,"name":"first"},{"id":2,"name":"second"}]]',
            (new Response())->json([$result])->getBody()
        );
    }

    /**
     * RT-R04 "an application protocol value recurses"
     *
     * A PHP DateTime always carries a zone, so the recursed datetime is in its
     * RT-T02 form.
     */
    public function testRtR04AnApplicationProtocolValueRecurses(): void
    {
        $value = new class () implements ResponseData {
            public function toResponseData(): mixed
            {
                return ['when' => new \DateTimeImmutable('2026-12-08 10:00:00', new \DateTimeZone('UTC'))];
            }
        };
        $this->assertSame('{"x":{"when":"2026-12-08T10:00:00Z"}}', (new Response())->json(['x' => $value])->getBody());
    }

    // ── one-buffered-builder ───────────────────────────────────────────

    /** RT-B01 "an after hook can still change a response a helper built" */
    public function testRtB01AnAfterHookCanStillChangeAResponseAHelperBuilt(): void
    {
        $this->onEveryServer(function (int $port, string $label): void {
            $reply = self::http($port, 'GET', '/rt/b01');
            $this->assertSame(202, $reply['status'], $label);
            $this->assertSame('1', self::one($reply, 'X-After'), $label);
            $this->assertSame('{"a":1}', $reply['body'], $label);
        });
        // send() selects; it never writes to the transport.
        $response = (new Response())->send(['a' => 1]);
        $this->assertSame('{"a":1}', $response->getBody());
        $this->assertFalse($response->isSent());
        $response->send();
        $this->assertFalse($response->isSent(), 'send() with no data performs no I/O');
    }

    /** RT-B02 "a header set twice under different casing is one field" */
    public function testRtB02AHeaderSetTwiceUnderDifferentCasingIsOneField(): void
    {
        $this->onEveryServer(function (int $port, string $label): void {
            $reply = self::http($port, 'GET', '/rt/b02');
            $this->assertCount(1, $reply['headers']['content-type'] ?? [], "{$label}: {$reply['raw']}");
        });
        $response = (new Response())->header('x-thing', '1')->header('X-Thing', '2');
        $this->assertCount(1, array_filter(array_keys($response->getHeaders()), static fn ($n) => strcasecmp($n, 'x-thing') === 0));
        $this->assertSame('2', $response->getHeader('x-THING'));
    }

    /** RT-B03 "set cookie accumulates" */
    public function testRtB03SetCookieAccumulates(): void
    {
        $this->onEveryServer(function (int $port, string $label): void {
            $reply = self::http($port, 'GET', '/rt/b03');
            $mine = array_values(array_filter(
                $reply['headers']['set-cookie'] ?? [],
                static fn (string $line): bool => str_starts_with($line, 'a=') || str_starts_with($line, 'b=')
            ));
            $this->assertCount(2, $mine, "{$label}: {$reply['raw']}");
        });
        // The builder still shows them: one is a string, several a list.
        $one = (new Response())->header('Set-Cookie', 'a=1');
        $this->assertSame('a=1', $one->getHeaders()['Set-Cookie']);
        $two = (new Response())->add_header('Set-Cookie', 'a=1')->add_header('set-cookie', 'b=2');
        $this->assertSame(['a=1', 'b=2'], $two->getHeaders()['Set-Cookie']);
        $this->assertSame('b=2', $two->getHeader('SET-COOKIE'));
    }

    // ── bodyless-finalisation ──────────────────────────────────────────

    /** RT-N01 "head keeps the get headers and sends nothing" */
    public function testRtN01HeadKeepsTheGetHeadersAndSendsNothing(): void
    {
        $this->onEveryServer(function (int $port, string $label): void {
            $reply = self::http($port, 'HEAD', '/rt/n01');
            $this->assertSame(200, $reply['status'], $label);
            $this->assertSame('application/json', self::one($reply, 'Content-Type'), $label);
            $this->assertSame('7', self::one($reply, 'Content-Length'), "{$label}: {$reply['raw']}");
            $this->assertSame('', $reply['body'], $label);
        });
    }

    /** RT-N02 "204 and 205 carry no representation" */
    public function testRtN0220And205CarryNoRepresentation(): void
    {
        $this->onEveryServer(function (int $port, string $label): void {
            foreach (['204', '205'] as $code) {
                $reply = self::http($port, 'GET', '/rt/n02/' . $code);
                $this->assertSame((int)$code, $reply['status'], "{$label} {$code}");
                $this->assertSame('', $reply['body'], "{$label} {$code}");
                $this->assertArrayNotHasKey('content-type', $reply['headers'], "{$label} {$code}: {$reply['raw']}");
                $this->assertArrayNotHasKey('content-length', $reply['headers'], "{$label} {$code}: {$reply['raw']}");
            }
        });
    }

    /** RT-N03 "304 keeps validators only" */
    public function testRtN03304KeepsValidatorsOnly(): void
    {
        $this->onEveryServer(function (int $port, string $label): void {
            $reply = self::http($port, 'GET', '/rt/n03');
            $this->assertSame(304, $reply['status'], $label);
            $this->assertSame('', $reply['body'], $label);
            $this->assertSame('"v1"', self::one($reply, 'ETag'), $label);
            $this->assertArrayNotHasKey('content-type', $reply['headers'], "{$label}: {$reply['raw']}");
            $this->assertArrayNotHasKey('content-length', $reply['headers'], "{$label}: {$reply['raw']}");
        });
    }

    // ── redirect-contract ──────────────────────────────────────────────

    /** RT-D01 "the five redirect statuses are accepted" */
    public function testRtD01TheFiveRedirectStatusesAreAccepted(): void
    {
        foreach ([301, 302, 303, 307, 308] as $code) {
            $response = (new Response())->text('stale')->redirect('/x', $code);
            $this->assertSame($code, $response->getStatusCode());
            $this->assertSame('/x', $response->getHeader('Location'));
            $this->assertSame('', $response->getBody());
            $this->assertNull($response->getHeader('Content-Type'), "{$code} carries no Content-Type");
        }
        $this->assertSame(302, (new Response())->redirect('/x')->getStatusCode());
    }

    /** RT-D02 "any other redirect status is refused" */
    public function testRtD02AnyOtherRedirectStatusIsRefused(): void
    {
        foreach ([200, 304] as $code) {
            $response = new Response();
            try {
                $response->redirect('/x', $code);
                $this->fail("redirect status {$code} was accepted");
            } catch (\InvalidArgumentException) {
                $this->assertNull($response->getHeader('Location'));
                $this->assertSame(200, $response->getStatusCode());
            }
        }
    }

    /** RT-D03 "non ascii is percent encoded" */
    public function testRtD03NonAsciiIsPercentEncoded(): void
    {
        $this->assertSame('/caf%C3%A9?q=%C3%A9', (new Response())->redirect('/café?q=é')->getHeader('Location'));
    }

    /** RT-D04 "surrounding whitespace or an empty location is refused" */
    public function testRtD04SurroundingWhitespaceOrAnEmptyLocationIsRefused(): void
    {
        foreach ([' /x', '', '/x ', "/x\r\nSet-Cookie: a=1", "/x\0", "/a b"] as $location) {
            try {
                (new Response())->redirect($location);
                $this->fail('accepted ' . json_encode($location));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** RT-D05 "a redirect keeps cookies set before it" */
    public function testRtD05ARedirectKeepsCookiesSetBeforeIt(): void
    {
        $this->onEveryServer(function (int $port, string $label): void {
            $reply = self::http($port, 'GET', '/rt/d05');
            $this->assertSame(302, $reply['status'], $label);
            $mine = array_filter($reply['headers']['set-cookie'] ?? [], static fn (string $l): bool => str_starts_with($l, 's='));
            $this->assertCount(1, $mine, "{$label}: {$reply['raw']}");
            $this->assertSame('/x', self::one($reply, 'Location'), $label);
        });
    }

    // ── file-delivery ──────────────────────────────────────────────────

    /** RT-F01 "a directory is 404" */
    public function testRtF01ADirectoryIs404(): void
    {
        $dir = \TempPath::dir('tina4_rt_f01_');
        $response = (new Response())->file($dir);
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('File not found', $response->getBody());
        $this->assertFalse($response->isFile());
    }

    /** RT-F02 "a missing file is 404" */
    public function testRtF02AMissingFileIs404(): void
    {
        $dir = \TempPath::dir('tina4_rt_f02_');
        $response = (new Response())->file($dir . '/missing.txt');
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('File not found', $response->getBody());
    }

    /**
     * RT-F03 "a fifo is 404 and the call does not block"
     *
     * POSIX: a real named pipe. Windows has no FIFO in the filesystem, so (as
     * the fixture says) it runs RT-F01 a second time.
     */
    public function testRtF03AFifoIs404AndTheCallDoesNotBlock(): void
    {
        $dir = \TempPath::dir('tina4_rt_f03_');
        $target = $dir;
        if (function_exists('posix_mkfifo')) {
            $target = $dir . '/pipe';
            $this->assertTrue(posix_mkfifo($target, 0600), 'could not create a real FIFO');
        }
        $started = microtime(true);
        $response = (new Response())->file($target);
        $this->assertLessThan(1.0, microtime(true) - $started);
        $this->assertSame(404, $response->getStatusCode());
    }

    /** RT-F04 "a dot dot segment is 403 before opening" */
    public function testRtF04ADotDotSegmentIs403BeforeOpening(): void
    {
        $dir = \TempPath::dir('tina4_rt_f04_');
        mkdir($dir . '/downloads');
        file_put_contents($dir . '/secret.env', 'TOKEN=1');
        foreach (['downloads/../secret.env', $dir . '/downloads/../secret.env'] as $path) {
            $response = (new Response())->file($path, root: $dir);
            $this->assertSame(403, $response->getStatusCode(), $path);
            $this->assertStringNotContainsString('TOKEN', $response->getBody());
            $this->assertSame(403, (new Response())->file($path)->getStatusCode(), "{$path} without root");
        }
    }

    /**
     * RT-F05 "a symlink out of root is 403"
     *
     * A real file symlink where the OS allows one; Windows without the
     * symlink privilege gets a real directory junction instead, which is the
     * same reparse-point escape out of root.
     */
    public function testRtF05ASymlinkOutOfRootIs403(): void
    {
        $dir = \TempPath::dir('tina4_rt_f05_');
        mkdir($dir . '/public');
        mkdir($dir . '/outside');
        file_put_contents($dir . '/secret.txt', 'secret');
        file_put_contents($dir . '/outside/secret.txt', 'secret');
        if (@symlink($dir . '/secret.txt', $dir . '/public/link')) {
            $request = 'link';
        } else {
            $this->assertSame('Windows', PHP_OS_FAMILY, 'symlink() failed on a POSIX system');
            $junction = str_replace('/', '\\', $dir . '/public/linkdir');
            $outside = str_replace('/', '\\', $dir . '/outside');
            exec('cmd /c mklink /J ' . escapeshellarg($junction) . ' ' . escapeshellarg($outside), $out, $code);
            $this->assertSame(0, $code, 'could not create a directory junction');
            $request = 'linkdir/secret.txt';
        }
        $this->assertNotFalse(realpath($dir . '/public/' . $request), 'the link must resolve');
        $response = (new Response())->file($request, root: $dir . '/public');
        $this->assertSame(403, $response->getStatusCode());
        $this->assertFalse($response->isFile());
    }

    /** RT-F06 "an absolute path without root is served" */
    public function testRtF06AnAbsolutePathWithoutRootIsServed(): void
    {
        $path = \TempPath::file('tina4_rt_f06_', '.txt');
        file_put_contents($path, 'outside the project');
        $response = (new Response())->file($path);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->isFile());
        $this->assertSame('19', $response->getHeader('Content-Length'));
        $this->assertSame('', $response->getBody(), 'the file is not loaded into the builder');
        $this->assertSame('outside the project', implode('', iterator_to_array($response->fileChunks(), false)));
    }

    /** RT-F07 "a large file streams under a memory ceiling" */
    public function testRtF07ALargeFileStreamsUnderAMemoryCeiling(): void
    {
        $this->onEveryServer(function (int $port, string $label, array $server): void {
            $osBefore = self::peakRss($server['pid']);
            $heapBefore = $server['kind'] === 'socket' ? json_decode(self::http($port, 'GET', '/rt/peak')['body'], true)['peak'] : 0;
            @unlink(self::$peakFile);

            [$status, $length, $received, $hash] = self::slowDownload($port, '/rt/f07');
            $this->assertSame(200, $status, $label);
            $this->assertSame('67108864', $length, $label);
            $this->assertSame(self::BIG_BYTES, $received, $label);
            $this->assertSame(self::$bigHash, $hash, "{$label}: the streamed bytes are the file");

            $ceiling = 16 * 1048576;
            if ($server['kind'] === 'socket') {
                $heapAfter = json_decode(self::http($port, 'GET', '/rt/peak')['body'], true)['peak'];
                $growth = $heapAfter - $heapBefore;
            } else {
                for ($i = 0; $i < 40 && !is_file(self::$peakFile); $i++) {
                    usleep(25000);
                }
                $growth = (int)@file_get_contents(self::$peakFile);
            }
            $this->assertLessThan($ceiling, $growth, "{$label}: PHP heap peak grew {$growth} bytes");

            $osAfter = self::peakRss($server['pid']);
            if ($osBefore !== null && $osAfter !== null) {
                $this->assertLessThan($ceiling, $osAfter - $osBefore, "{$label}: OS peak RSS grew " . ($osAfter - $osBefore));
            }
        });
    }

    /** RT-F08 "content type comes from the shared table" */
    public function testRtF08ContentTypeComesFromTheSharedTable(): void
    {
        $dir = \TempPath::dir('tina4_rt_f08_');
        foreach (self::fixtureMimeTable() as $ext => $type) {
            $path = $dir . '/f' . $ext;
            file_put_contents($path, 'x');
            $this->assertSame($type, (new Response())->file($path)->getHeader('Content-Type'), $ext);
        }
        // Exactly the shared table: an extra entry would type a file the other ports send as octet-stream.
        $this->assertSame(
            array_map(static fn (string $ext): string => ltrim($ext, '.'), array_keys(self::fixtureMimeTable())),
            array_keys(ResponseFile::MIME_TABLE)
        );
    }

    /** RT-F09 "an unknown extension is octet stream" */
    public function testRtF09AnUnknownExtensionIsOctetStream(): void
    {
        $dir = \TempPath::dir('tina4_rt_f09_');
        file_put_contents($dir . '/data.qqq', 'x');
        $this->assertSame('application/octet-stream', (new Response())->file('data.qqq', root: $dir)->getHeader('Content-Type'));
        foreach (['doc', 'xlsx', 'gz'] as $notShared) {
            file_put_contents($dir . '/data.' . $notShared, 'x');
            $this->assertSame('application/octet-stream', (new Response())->file($dir . '/data.' . $notShared)->getHeader('Content-Type'));
        }
    }

    /** RT-F10 "download uses the basename" */
    public function testRtF10DownloadUsesTheBasename(): void
    {
        $dir = \TempPath::dir('tina4_rt_f10_');
        mkdir($dir . '/dir');
        file_put_contents($dir . '/dir/report.csv', 'a,b');
        $response = (new Response())->file('dir/report.csv', download: true, root: $dir);
        $this->assertSame('attachment; filename="report.csv"', $response->getHeader('Content-Disposition'));
        $this->assertNull((new Response())->file($dir . '/dir/report.csv')->getHeader('Content-Disposition'));
    }

    /** RT-F11 "a non ascii filename gets filename star" */
    public function testRtF11ANonAsciiFilenameGetsFilenameStar(): void
    {
        $path = \TempPath::file('tina4_rt_f11_', '.pdf');
        file_put_contents($path, '%PDF');
        $response = (new Response())->file($path, download: true, filename: 'résumé.pdf');
        $this->assertSame(
            "attachment; filename=\"r_sum_.pdf\"; filename*=UTF-8''r%C3%A9sum%C3%A9.pdf",
            $response->getHeader('Content-Disposition')
        );
    }

    /** RT-F12 "a filename with a separator or control is refused" */
    public function testRtF12AFilenameWithASeparatorOrControlIsRefused(): void
    {
        $path = \TempPath::file('tina4_rt_f12_', '.pdf');
        file_put_contents($path, '%PDF');
        foreach (['a/b.pdf', "a\r\nb.pdf", 'a\\b.pdf', "a\0b.pdf", '..'] as $name) {
            $response = new Response();
            try {
                $response->file($path, download: true, filename: $name);
                $this->fail('accepted ' . json_encode($name));
            } catch (\InvalidArgumentException) {
                $this->assertNull($response->getHeader('Content-Disposition'));
                $this->assertFalse($response->isFile());
            }
        }
    }

    /** RT-F13 "head on a file sends no bytes" */
    public function testRtF13HeadOnAFileSendsNoBytes(): void
    {
        $this->onEveryServer(function (int $port, string $label): void {
            $reply = self::http($port, 'HEAD', '/rt/f13');
            $this->assertSame(200, $reply['status'], $label);
            $this->assertSame('10', self::one($reply, 'Content-Length'), "{$label}: {$reply['raw']}");
            $this->assertSame('', $reply['body'], $label);
            $get = self::http($port, 'GET', '/rt/f13');
            $this->assertSame('0123456789', $get['body'], $label);
        });
    }

    // ── canonical-surface ──────────────────────────────────────────────

    /** RT-S01 "every neutral operation exists" */
    public function testRtS01EveryNeutralOperationExists(): void
    {
        $neutral = ['status', 'header', 'add_header', 'cookie', 'json', 'html', 'text', 'xml', 'binary',
            'error', 'redirect', 'file', 'send', 'render', 'stream', 'getStatusCode', 'getHeaders', 'getBody'];
        $class = new \ReflectionClass(Response::class);
        foreach ($neutral as $name) {
            $this->assertTrue($class->hasMethod($name) && $class->getMethod($name)->isPublic(), $name);
        }
    }

    /** RT-S02 "file takes the six canonical arguments" */
    public function testRtS02FileTakesTheSixCanonicalArguments(): void
    {
        $names = array_map(
            static fn (\ReflectionParameter $p): string => $p->getName(),
            (new \ReflectionMethod(Response::class, 'file'))->getParameters()
        );
        $this->assertSame(['path', 'status', 'contentType', 'download', 'filename', 'root'], $names);
    }

    /** RT-S03 "ruby drops csv and add cors headers" - in PHP the names never existed, and withHeaders folds into header() */
    public function testRtS03RubyDropsCsvAndAddCorsHeaders(): void
    {
        foreach (['csv', 'add_cors_headers', 'addCorsHeaders', 'withHeaders'] as $gone) {
            $this->assertFalse(method_exists(Response::class, $gone), $gone);
        }
        $response = (new Response())->header(['X-One' => '1', 'X-Two' => '2']);
        $this->assertSame('1', $response->getHeader('X-One'));
        $this->assertSame('2', $response->getHeader('X-Two'));
        $response->add_header('Vary', 'Accept')->add_header('Vary', 'Origin');
        $this->assertSame('Accept, Origin', $response->getHeader('Vary'));
    }

    // ── helpers ────────────────────────────────────────────────────────

    private static ?Database $db = null;

    /** A real SQLite model row: a datetime, a fractional datetime, a date, a decimal and a blob. */
    private function loadedItem(): RtContractItem
    {
        if (self::$db === null) {
            $file = \TempPath::file('tina4_rt_orm_', '.db');
            @unlink($file);
            self::$db = Database::create('sqlite:///' . str_replace('\\', '/', $file));
            self::$db->execute('create table rt_items (id integer primary key, name varchar(20), created_at datetime,'
                . ' updated_at datetime, due_date date, price varchar(20), payload blob)');
            // The BLOB goes in as a hex literal: the SQLite adapter binds a PHP
            // string as TEXT, which SQLite cuts at the first NUL byte.
            self::$db->execute(
                'insert into rt_items (id, name, created_at, updated_at, due_date, price, payload)'
                . " values (?, ?, ?, ?, ?, ?, X'" . bin2hex(self::BLOB) . "')",
                [1, 'first', '2026-12-08 10:00:00', '2026-12-08 10:00:00.250', '2026-12-08', '12.50']
            );
            self::$db->execute(
                'insert into rt_items (id, name, created_at, updated_at, due_date, price, payload) values (?, ?, ?, ?, ?, ?, ?)',
                [2, 'second', '2026-12-09 11:30:00', '2026-12-09 11:30:00', '2026-12-09', '7.25', 'plain']
            );
            \Tina4\ORM::bindDatabase(self::$db, name: 'rt_contract');
        }
        $model = (new RtContractItem())->findById(1);
        $this->assertSame('first', $model->name, 'the row must load from SQLite');
        return $model;
    }

    private function assertSerializationError(callable $call, string $path): ResponseSerializationError
    {
        try {
            $call();
        } catch (ResponseSerializationError $error) {
            $this->assertSame($path, $error->jsonPath, $error->getMessage());
            $this->assertStringContainsString($path, $error->getMessage());
            return $error;
        }
        $this->fail("no ResponseSerializationError for {$path}");
    }

    /** @return array<string, string> */
    private static function fixtureMimeTable(): array
    {
        return [
            '.html' => 'text/html; charset=utf-8', '.htm' => 'text/html; charset=utf-8',
            '.css' => 'text/css; charset=utf-8', '.js' => 'text/javascript; charset=utf-8',
            '.mjs' => 'text/javascript; charset=utf-8', '.json' => 'application/json',
            '.xml' => 'application/xml; charset=utf-8', '.txt' => 'text/plain; charset=utf-8',
            '.csv' => 'text/csv; charset=utf-8', '.md' => 'text/markdown; charset=utf-8',
            '.pdf' => 'application/pdf', '.zip' => 'application/zip', '.png' => 'image/png',
            '.jpg' => 'image/jpeg', '.jpeg' => 'image/jpeg', '.gif' => 'image/gif', '.webp' => 'image/webp',
            '.svg' => 'image/svg+xml', '.ico' => 'image/x-icon', '.avif' => 'image/avif',
            '.mp3' => 'audio/mpeg', '.wav' => 'audio/wav', '.ogg' => 'audio/ogg', '.mp4' => 'video/mp4',
            '.webm' => 'video/webm', '.woff' => 'font/woff', '.woff2' => 'font/woff2', '.ttf' => 'font/ttf',
            '.otf' => 'font/otf', '.wasm' => 'application/wasm',
        ];
    }

    /**
     * The OS's own peak resident set for a process: VmHWM on Linux, the peak
     * working set on Windows. Null where the OS exposes no peak for another
     * process (macOS), in which case the PHP allocator's peak still measures it.
     */
    private static function peakRss(int $pid): ?int
    {
        if ($pid <= 0) {
            return null;
        }
        if (PHP_OS_FAMILY === 'Linux') {
            $status = (string)@file_get_contents("/proc/{$pid}/status");
            return preg_match('/^VmHWM:\s+(\d+) kB/m', $status, $m) ? (int)$m[1] * 1024 : null;
        }
        if (PHP_OS_FAMILY === 'Windows') {
            $out = trim((string)shell_exec('powershell -NoProfile -NonInteractive -Command "(Get-Process -Id ' . $pid . ').PeakWorkingSet64"'));
            return ctype_digit($out) ? (int)$out : null;
        }
        return null;
    }

    /**
     * Download $target reading slowly, hashing as it goes.
     *
     * @return array{0:int, 1:?string, 2:int, 3:string} status, Content-Length, bytes received, sha256
     */
    private static function slowDownload(int $port, string $target): array
    {
        $sock = stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 5);
        stream_set_timeout($sock, 60);
        fwrite($sock, "GET {$target} HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nConnection: close\r\n\r\n");
        $head = '';
        while (!str_contains($head, "\r\n\r\n") && !feof($sock)) {
            $head .= fread($sock, 1);
        }
        $reply = self::parseResponse($head);
        $ctx = hash_init('sha256');
        $received = 0;
        $sincePause = 0;
        while (!feof($sock)) {
            $chunk = fread($sock, 262144);
            if ($chunk === false || $chunk === '') {
                if (stream_get_meta_data($sock)['timed_out'] ?? false) {
                    break;
                }
                continue;
            }
            $received += strlen($chunk);
            $sincePause += strlen($chunk);
            hash_update($ctx, $chunk);
            // Pause per 256 KiB taken, not per read: a socket read returns
            // about 8 KiB, and a Windows sleep lasts at least ~15 ms, so a
            // pause per read would stretch 64 MiB to minutes.
            if ($sincePause >= 262144) {
                $sincePause = 0;
                usleep(1500);
            }
        }
        fclose($sock);
        return [$reply['status'], self::one($reply, 'Content-Length'), $received, hash_final($ctx)];
    }
}

/** A real ORM model over the contract's SQLite table. */
class RtContractItem extends \Tina4\ORM
{
    public string $tableName = 'rt_items';
    public string $primaryKey = 'id';
    public \Tina4\Database\DatabaseAdapter|string|null $_db = 'rt_contract';
    public $id;
    public $name;
    public $created_at;
    public $updated_at;
    public $due_date;
    public $price;
    public $payload;
}
