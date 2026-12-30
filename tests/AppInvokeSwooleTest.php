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
 * Tina4 — The Intelligent Native Application 4ramework
 * Copyright (c) 2026 Code Infinity
 * License: MPL-2.0 https://mozilla.org/MPL/2.0/
 *
 * App::__invoke() MUST RECOGNISE A SWOOLE REQUEST AS A SWOOLE REQUEST.
 *
 * The docblock on App::__invoke() has documented a Swoole integration since v3,
 * and it could not work. The branch order was:
 *
 *     } elseif (is_object($request) && method_exists($request, 'getMethod')) {
 *         // PSR-7
 *         path: $request->getUri()->getPath(),        <- fatal on Swoole
 *     } elseif (is_object($request) && property_exists($request, 'server')) {
 *         // Swoole                                    <- unreachable
 *
 * Measured against the real extension (openswoole 26.2.0, PHP 8.3):
 * Swoole\Http\Request HAS getMethod() (added in Swoole 4.6) and has NO getUri().
 * So every real Swoole request matched the PSR-7 probe and died with "Call to
 * undefined method Swoole\Http\Request::getUri()", and the Swoole branch below
 * it was dead code.
 *
 * NO MOCKS. These build a genuine Swoole\Http\Request via the extension's own
 * create() + parse(), which is how Swoole itself materialises one from bytes.
 * A hand-rolled stand-in would be worse than useless here: the whole defect was
 * a wrong assumption about the real class's method list, so a double written
 * from the same assumption would have passed against the bug.
 */

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tina4\App;

/**
 * Group swoole: CI runs these in the swoole job, the one that loads openswoole;
 * every other job excludes the group.
 */
#[Group('swoole')]
class AppInvokeSwooleTest extends TestCase
{
    private string $appDir = '';

    /** Set once this test booted an App, which installs the handlers. */
    private ?App $bootedApp = null;

    protected function setUp(): void
    {
        if (!extension_loaded('swoole') && !extension_loaded('openswoole')) {
            $this->markTestSkipped(
                '[needs:swoole] swoole/openswoole is not installed, so a real Swoole\Http\Request cannot be built'
            );
        }
        if (!class_exists('Swoole\Http\Request')) {
            $this->markTestSkipped('[needs:swoole] the swoole extension is loaded but exposes no Swoole\Http\Request');
        }

        $this->appDir = \TempPath::dir('tina4_swoole_');
        mkdir($this->appDir . '/src/routes', 0755, true);
        file_put_contents($this->appDir . '/src/routes/swoole.php', <<<'PHP'
<?php
\Tina4\Router::get("/hello", function ($request, $response) {
    return $response("hello " . ($request->query["who"] ?? "nobody"), 200);
});
// noAuth() because write routes are SECURED by default: without it the auth
// gate answers 401 and this test measures the gate rather than whether
// rawContent() reached the handler, which is the thing under test.
\Tina4\Router::post("/echo", function ($request, $response) {
    return $response($request->body, 200);
})->noAuth();
PHP);
        // A 32+ byte secret: outside dev App::start() refuses a blank or short
        // one (ADR-0079 s2).
        file_put_contents(
            $this->appDir . '/.env',
            "TINA4_DEBUG=false\nTINA4_OVERRIDE_CLIENT=true\nTINA4_SECRET=swoole-transport-test-secret-0123456789abcdef\n"
        );
    }

    /**
     * App::start() installs an error handler and an exception handler and never
     * removes them, so a test that boots an App leaves the process dirtier than
     * it found it - PHPUnit reports that as risky, correctly. Unwind them here
     * rather than leaving three risky tests in the suite.
     *
     * Uses AppTestSupport::releaseHandlers($app) rather than a blind
     * restore_error_handler()/restore_exception_handler() pair. The blind pair
     * only pops whatever happens to be on TOP of the stack, which is correct
     * for a single isolated test but desyncs once two or more of this file's
     * App-booting tests run in the same PHPUnit process (measured on the lab:
     * any two of testASwooleGetRequestIsRoutedAndAnswered /
     * testASwoolePostBodyReachesTheHandler /
     * testASwooleRequestNeverTakesThePsr7Branch run together, then a LATER,
     * unrelated test such as DocsTest::testSearchFindsFrameworkRender gets
     * flagged "removed error handlers other than its own"). AppTestSupport
     * releases exactly what THIS App instance's own errorHandlerSet/
     * exceptionHandlerSet flags say it installed (plus the separate
     * ErrorTracker layer DevAdmin::register() may have pushed), so repeated
     * boots across methods never drift.
     */
    protected function tearDown(): void
    {
        if ($this->bootedApp !== null) {
            AppTestSupport::releaseHandlers($this->bootedApp);
            $this->bootedApp = null;
        }
    }

    /** Boot an App and remember it, so tearDown releases its handlers exactly once. */
    private function makeApp(): App
    {
        $app = new App($this->appDir);
        $this->bootedApp = $app;
        return $app;
    }

    /** Build a real Swoole request from real bytes. */
    private function swooleRequest(string $raw): object
    {
        $class = 'Swoole\Http\Request';
        $request = $class::create();
        $request->parse($raw);
        return $request;
    }

    // ── THE INSTRUMENT ──────────────────────────────────────────────────────

    /**
     * If this ever fails, every other test in this file is measuring nothing.
     *
     * It asserts the exact shape that made the bug possible: the real class has
     * the method the old PSR-7 probe keyed on, and lacks the one that probe
     * then called. Should a future Swoole add getUri(), this fails loudly and
     * tells the next maintainer the discriminator needs rethinking, rather than
     * quietly passing for a new reason.
     */
    public function testTheRealSwooleRequestLooksLikePsr7ButIsNot(): void
    {
        $request = $this->swooleRequest("GET /hello HTTP/1.1\r\nHost: x\r\n\r\n");

        $this->assertTrue(
            method_exists($request, 'getMethod'),
            'Swoole\Http\Request no longer has getMethod() - the collision this file guards is gone'
        );
        $this->assertFalse(
            method_exists($request, 'getUri'),
            'Swoole\Http\Request now HAS getUri(); the PSR-7 discriminator in App::__invoke() '
            . 'must be re-derived, because getUri() no longer distinguishes the two shapes'
        );
        $this->assertTrue(property_exists($request, 'server'), 'the Swoole branch keys on $server');
        $this->assertTrue(method_exists($request, 'rawContent'), 'the Swoole branch keys on rawContent()');
    }

    // ── POSITIVE ────────────────────────────────────────────────────────────

    public function testASwooleGetRequestIsRoutedAndAnswered(): void
    {
        $app = $this->makeApp();
        $request = $this->swooleRequest("GET /hello?who=swoole HTTP/1.1\r\nHost: x\r\n\r\n");

        $response = $app($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            'hello swoole',
            $response->getBody(),
            'the route did not receive the path and query from the Swoole request'
        );
    }

    public function testASwoolePostBodyReachesTheHandler(): void
    {
        $app = $this->makeApp();
        $body = 'the-posted-body';
        $raw = "POST /echo HTTP/1.1\r\nHost: x\r\nContent-Type: text/plain\r\n"
             . 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body;

        $response = $app($this->swooleRequest($raw));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($body, $response->getBody(), 'rawContent() did not reach the handler');
    }

    // ── NEGATIVE ────────────────────────────────────────────────────────────

    /**
     * The regression, stated as the thing that must not happen.
     *
     * With the old branch order this threw
     * Error: Call to undefined method Swoole\Http\Request::getUri().
     * Asserting on the ERROR CLASS AND MESSAGE rather than "no exception" is
     * deliberate: a test that only asserted 200 would also pass if the request
     * fell through to Request::fromGlobals() and matched by accident, which is
     * a different bug wearing the same green.
     */
    public function testASwooleRequestNeverTakesThePsr7Branch(): void
    {
        $app = $this->makeApp();
        $request = $this->swooleRequest("GET /hello?who=swoole HTTP/1.1\r\nHost: x\r\n\r\n");

        try {
            $response = $app($request);
        } catch (\Throwable $e) {
            $this->fail(
                'App::__invoke() sent a Swoole request down the wrong branch: '
                . get_class($e) . ': ' . $e->getMessage()
            );
        }

        // Proof it was the SWOOLE branch, not a fromGlobals() coincidence: the
        // globals of a PHPUnit process carry no /hello and no ?who=swoole.
        $this->assertSame('hello swoole', $response->getBody());
        $this->assertArrayNotHasKey(
            'REQUEST_URI',
            array_flip(array_keys(array_filter($_SERVER, static fn($v) => $v === '/hello?who=swoole'))),
            'the request was resolved from globals rather than from the Swoole object'
        );
    }

    // ── A REAL SWOOLE WORKER: request state must not outlive the request ───

    /**
     * Two users on ONE real openswoole worker (ADR-0079 s4, s5).
     *
     * A Swoole worker is one PHP process serving request after request, and
     * $_SESSION is a process global. The router used to start the native
     * session once and never close it, so the second user read the first
     * user's $_SESSION. And the worker ran under the CLI SAPI, where
     * $_SERVER['REMOTE_ADDR'] is never set, so App::__invoke() handed the
     * router an empty peer that the loopback gates counted as local.
     *
     * No mocks: a real openswoole HTTP server in a child process, real sockets,
     * real PHP session files, a real cookie round trip.
     */
    public function testTwoUsersOnARealSwooleWorkerNeverShareANativeSession(): void
    {
        [$port, $stop] = $this->startSwooleWorker();
        try {
            [$loginHeaders] = $this->httpGet($port, '/login?name=alice');

            // The leak itself, checked first: a second user with no cookie at all.
            [, $stranger] = $this->httpGet($port, '/whoami');
            $this->assertNull($stranger['who'], 'a second user read the first user\'s $_SESSION');

            $cookie = $this->nativeSessionCookie($loginHeaders);
            $this->assertNotSame('', $cookie, 'the worker never sent the native session cookie: ' . implode(' | ', $loginHeaders));
            $this->assertMatchesRegularExpression('/^Set-Cookie:\s*tina4_session=/mi', implode("\n", $loginHeaders),
                'the Tina4 session cookie never reached the client');

            [, $alice] = $this->httpGet($port, '/whoami', $cookie);
            $this->assertSame('alice', $alice['who'], 'the first user lost her own session');

            [, $strangerAgain] = $this->httpGet($port, '/whoami');
            $this->assertNull($strangerAgain['who'], 'the session leaked after the owner returned');
        } finally {
            $stop();
        }
    }

    public function testASwooleWorkerRequestCarriesItsRealPeer(): void
    {
        [$port, $stop] = $this->startSwooleWorker();
        try {
            [, $body] = $this->httpGet($port, '/whoami');
            $this->assertSame('127.0.0.1', $body['peer'], 'the Swoole branch dropped the socket peer');
        } finally {
            $stop();
        }
    }

    /** @return array{0: int, 1: \Closure} [port, stop] */
    private function startSwooleWorker(): array
    {
        file_put_contents($this->appDir . '/src/routes/native_session.php', <<<'PHP'
<?php
\Tina4\Router::get("/login", function ($request, $response) {
    $_SESSION["who"] = $request->query["name"] ?? "";
    $request->session->set("who", $request->query["name"] ?? "");
    return $response(["ok" => true]);
});
\Tina4\Router::get("/whoami", function ($request, $response) {
    return $response(["who" => $_SESSION["who"] ?? null, "peer" => $request->remoteIp]);
});
PHP);
        mkdir($this->appDir . '/php-sessions', 0700, true);
        $port = \FreePort::get();
        $autoload = realpath(__DIR__ . '/../vendor/autoload.php');
        $worker = $this->appDir . '/worker.php';
        file_put_contents($worker, <<<PHP
<?php
require '{$autoload}';
putenv('TINA4_PHP_SESSION_PATH={$this->appDir}/php-sessions');
\$app = new \\Tina4\\App('{$this->appDir}');
\$server = new \\Swoole\\Http\\Server('127.0.0.1', {$port});
\$server->set(['worker_num' => 1, 'log_level' => 5]);
\$server->on('request', function (\$request, \$response) use (\$app) {
    \$result = \$app(\$request);
    \$response->status(\$result->getStatusCode());
    foreach (\$result->getHeaders() as \$name => \$value) {
        \$response->header(\$name, (string)\$value);
    }
    foreach (\$result->getCookies() as \$name => \$cookie) {
        \$response->cookie(\$name, \$cookie['value'], (int)\$cookie['expires'], \$cookie['path'], \$cookie['domain'],
            (bool)\$cookie['secure'], (bool)\$cookie['httponly'], (string)\$cookie['samesite']);
    }
    \$response->end((string)\$result->getBody());
});
\$server->start();
PHP);
        $env = array_filter(getenv(), fn($key) => !str_starts_with($key, 'TINA4_'), ARRAY_FILTER_USE_KEY);
        $env['TINA4_NO_BROWSER'] = 'true';
        $process = proc_open([PHP_BINARY, $worker], [1 => ['file', $this->appDir . '/worker.log', 'a'], 2 => ['file', $this->appDir . '/worker.log', 'a']], $pipes, $this->appDir, $env);
        $this->assertIsResource($process, 'could not start the Swoole worker');
        $deadline = microtime(true) + 20;
        while (microtime(true) < $deadline) {
            $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($probe !== false) {
                fclose($probe);
                break;
            }
            usleep(100000);
        }
        $stop = function () use ($process): void {
            $status = proc_get_status($process);
            if ($status['running']) {
                // The master forks a manager and a worker: signal the whole group.
                @exec('pkill -TERM -P ' . (int)$status['pid']);
                proc_terminate($process, 15);
                $wait = microtime(true) + 5;
                while (proc_get_status($process)['running'] && microtime(true) < $wait) {
                    usleep(50000);
                }
                @exec('pkill -KILL -P ' . (int)$status['pid']);
                proc_terminate($process, 9);
            }
            proc_close($process);
        };
        return [$port, $stop];
    }

    /** @return array{0: string[], 1: array<string, mixed>|null} [response header lines, JSON body] */
    private function httpGet(int $port, string $path, string $cookie = ''): array
    {
        $context = stream_context_create(['http' => [
            'method' => 'GET', 'ignore_errors' => true, 'timeout' => 10,
            'header' => $cookie !== '' ? "Cookie: {$cookie}\r\n" : '',
        ]]);
        $body = @file_get_contents("http://127.0.0.1:{$port}{$path}", false, $context);
        $this->assertNotFalse($body, "GET {$path} failed; worker log: " . @file_get_contents($this->appDir . '/worker.log'));
        return [$http_response_header ?? [], json_decode((string)$body, true)];
    }

    /** The native (PHPSESSID) cookie pair from a response's Set-Cookie lines, or ''. */
    private function nativeSessionCookie(array $headers): string
    {
        foreach ($headers as $line) {
            if (preg_match('/^Set-Cookie:\s*(PHPSESSID=[^;]+)/i', $line, $match) === 1) {
                return $match[1];
            }
        }
        return '';
    }
}
