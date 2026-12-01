<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


use PHPUnit\Framework\TestCase;
use Tina4\Request;

/**
 * php.ini's max_input_vars governs how many fields a query string or form body
 * yields, and going past it is not an error.
 *
 * parse_str() keeps the first max_input_vars fields and raises "Input
 * variables exceeded N" as a warning. PHP-FPM logs that warning and runs the
 * request. Under `tina4 serve` the framework's error handler turned it into an
 * ErrorException, so the request failed. Request::parseQueryString() now
 * logs PHP's message through Tina4\Log as a warning and continues with the
 * fields parse_str() kept. Driven against a REAL socket server.
 */
class MaxInputVarsTest extends TestCase
{
    private const ROUTES = <<<'PHP'
<?php
\Tina4\Router::post('/form', function ($request, $response) {
    $keys = array_keys(is_array($request->body) ? $request->body : []);
    return $response->json(['count' => count($keys), 'first' => $keys[0] ?? null, 'last' => end($keys) ?: null]);
})->noAuth()->noCsrf();

\Tina4\Router::get('/query', function ($request, $response) {
    $keys = array_keys($request->query);
    return $response->json(['count' => count($keys), 'first' => $keys[0] ?? null, 'last' => end($keys) ?: null]);
});
PHP;

    /** A field value that must never reach the log. */
    private const VALUE = 'maxinputvarsvalue';

    private const WARNING = 'Input variables exceeded 1000. To increase the limit change max_input_vars in php.ini.';

    private static ?SocketServerApp $server = null;

    public static function setUpBeforeClass(): void
    {
        self::$server = SocketServerApp::boot(self::ROUTES, phpIni: ['max_input_vars' => '1000']);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
    }

    private static function fields(int $count): string
    {
        return implode('&', array_map(static fn (int $i): string => "k{$i}=" . self::VALUE, range(1, $count)));
    }

    /** @return array<string, mixed> */
    private static function json(array $answer): array
    {
        self::assertSame(200, $answer['status'], 'unexpected answer: ' . substr($answer['raw'], 0, 300));
        $decoded = json_decode($answer['body'], true);
        self::assertIsArray($decoded);
        return $decoded;
    }

    /** The server log lines written while $request ran. */
    private static function logDuring(SocketServerApp $server, callable $request): string
    {
        $before = strlen($server->log());
        $request();
        usleep(100000);
        return substr($server->log(), $before);
    }

    public function testAFormBodyPastTheLimitKeepsTheFirstFieldsAndLogsTheWarning(): void
    {
        $answer = null;
        $log = self::logDuring(self::$server, function () use (&$answer) {
            $answer = self::json(self::$server->post('/form', self::fields(1001), 'application/x-www-form-urlencoded'));
        });
        $this->assertSame(['count' => 1000, 'first' => 'k1', 'last' => 'k1000'], $answer);
        $this->assertStringContainsString(self::WARNING, $log);
        $this->assertStringNotContainsString(self::VALUE, $log, 'request data reached the log');
    }

    public function testAFormBodyAtTheLimitLogsNothing(): void
    {
        $answer = null;
        $log = self::logDuring(self::$server, function () use (&$answer) {
            $answer = self::json(self::$server->post('/form', self::fields(1000), 'application/x-www-form-urlencoded'));
        });
        $this->assertSame(['count' => 1000, 'first' => 'k1', 'last' => 'k1000'], $answer);
        $this->assertStringNotContainsString('Input variables exceeded', $log);
    }

    public function testAQueryStringPastTheLimitKeepsTheFirstFieldsAndLogsTheWarning(): void
    {
        $answer = null;
        $log = self::logDuring(self::$server, function () use (&$answer) {
            $answer = self::json(self::$server->get('/query?' . self::fields(1001)));
        });
        $this->assertSame(['count' => 1000, 'first' => 'k1', 'last' => 'k1000'], $answer);
        $this->assertStringContainsString(self::WARNING, $log);
        $this->assertStringNotContainsString(self::VALUE, $log, 'request data reached the log');
    }

    public function testAQueryStringAtTheLimitLogsNothing(): void
    {
        $answer = null;
        $log = self::logDuring(self::$server, function () use (&$answer) {
            $answer = self::json(self::$server->get('/query?' . self::fields(1000)));
        });
        $this->assertSame(['count' => 1000, 'first' => 'k1', 'last' => 'k1000'], $answer);
        $this->assertStringNotContainsString('Input variables exceeded', $log);
    }

    public function testARaisedMaxInputVarsLetsEveryFieldThrough(): void
    {
        $server = SocketServerApp::boot(self::ROUTES, phpIni: ['max_input_vars' => '2000']);
        try {
            $answer = null;
            $log = self::logDuring($server, function () use ($server, &$answer) {
                $answer = self::json($server->post('/form', self::fields(1001), 'application/x-www-form-urlencoded'));
            });
            $this->assertSame(['count' => 1001, 'first' => 'k1', 'last' => 'k1001'], $answer);
            $this->assertStringNotContainsString('Input variables exceeded', $log);
        } finally {
            $server->stop();
        }
    }

    /**
     * The handler is scoped to the parse: the one around it before is the one
     * around it after, it never saw the max_input_vars warning, and it still
     * receives everything else.
     */
    public function testTheCallersErrorHandlerIsRestoredAndStillReceivesOtherErrors(): void
    {
        $seen = [];
        $callers = static function (int $errno, string $message) use (&$seen): bool {
            $seen[] = $message;
            return true;
        };
        set_error_handler($callers);
        try {
            $limit = (int)ini_get('max_input_vars');
            $parsed = Request::parseQueryString(self::fields($limit + 1));
            $this->assertCount($limit, $parsed);
            $this->assertSame([], $seen, 'the max_input_vars warning reached the caller\'s handler');

            // set_error_handler() returns the handler that was active: it must be the caller's.
            $active = set_error_handler(static fn (): bool => true);
            restore_error_handler();
            $this->assertSame($callers, $active, 'the parse left its own error handler installed');

            trigger_error('after the parse', E_USER_WARNING);
            $this->assertSame(['after the parse'], $seen, 'the caller\'s handler was not restored');
        } finally {
            restore_error_handler();
        }
    }
}
