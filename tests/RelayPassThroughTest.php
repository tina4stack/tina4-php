<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

use PHPUnit\Framework\TestCase;
use Tina4\Auth;
use Tina4\DevAdmin;
use Tina4\ErrorTracker;
use Tina4\Feedback;
use Tina4\Request;
use Tina4\Response;
use Tina4\Router;

/**
 * A relay forwards what upstream sent (ADR-0050): the bytes, the status and
 * the Content-Type, never a decoded and re-serialised copy. Re-serialising
 * changes a big integer, the spacing, the key order and the type, and under
 * strict JSON a value it cannot represent turns into a 500.
 *
 * The upstream is a real `php -S` on loopback standing in for the agent
 * server and the AI backends; the routes run through Router::dispatch with
 * the default cURL transport. No transport double.
 */
class RelayPassThroughTest extends TestCase
{
    /** 2^53 + 1, odd spacing, keys out of order: everything a re-encode would change. */
    private const BODY = "{\"n\":  9007199254740993 ,  \"z\" :1,\"a\":[ ]}";
    private const TYPE = 'application/json; charset=utf-8';
    private const STATUS = 202;
    private const SECRET = 'relay-pass-through-secret-0123456789abcdef';

    private const ENV_KEYS = [
        'TINA4_ENABLE_FEEDBACK', 'TINA4_FEEDBACK_WHITELIST', 'TINA4_FEEDBACK_DEV_USER',
        'TINA4_SUPERVISOR_URL', 'TINA4_AI_URL', 'TINA4_IMAGE_URL', 'TINA4_SECRET', 'TINA4_DEBUG',
    ];

    private static ?\TestServer $upstream = null;
    private static string $dir = '';

    /** @var array<string, string|false> */
    private array $envBackup = [];

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/tina4-relay-' . bin2hex(random_bytes(6));
        mkdir(self::$dir, 0777, true);
        $body = var_export(self::BODY, true);
        $type = var_export(self::TYPE, true);
        $status = self::STATUS;
        file_put_contents(self::$dir . '/upstream.php', <<<PHP
<?php
// The stand-in upstream: records what it was sent, answers the same reply on every path.
file_put_contents(__DIR__ . '/last-request.txt', \$_SERVER['REQUEST_URI'] . "\\n" . file_get_contents('php://input'));
http_response_code({$status});
header('Content-Type: ' . {$type});
echo {$body};
PHP);
        self::$upstream = \TestServer::start(self::$dir . '/upstream.php');
    }

    public static function tearDownAfterClass(): void
    {
        self::$upstream?->stop();
        self::$upstream = null;
        foreach (glob(self::$dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir(self::$dir);
    }

    protected function setUp(): void
    {
        foreach (self::ENV_KEYS as $key) {
            $this->envBackup[$key] = getenv($key);
            putenv($key);
        }
        Router::clear();
        Feedback::resetRateLimit();
        DevAdmin::resetSupervisorTransport();
        $base = self::$upstream->base();
        putenv('TINA4_SECRET=' . self::SECRET);
        putenv('TINA4_DEBUG=true');
        putenv('TINA4_SUPERVISOR_URL=' . $base);
        putenv('TINA4_AI_URL=' . $base . '/api/chat');
        putenv('TINA4_IMAGE_URL=' . $base . '/api/generate');
    }

    protected function tearDown(): void
    {
        Router::clear();
        ErrorTracker::reset(); // DevAdmin::register() installs the error tracker's handlers
        Feedback::resetRateLimit();
        foreach ($this->envBackup as $key => $value) {
            $value === false ? putenv($key) : putenv("{$key}={$value}");
        }
    }

    private function post(string $path, array $body, array $headers = []): Response
    {
        return Router::dispatch(
            Request::create(
                method: 'POST',
                path: $path,
                body: $body,
                headers: array_merge(['Host' => '127.0.0.1', 'Content-Type' => 'application/json'], $headers),
                remoteIp: '127.0.0.1'
            ),
            new Response(testing: true)
        );
    }

    private function assertForwardedUntouched(Response $response, string $what): void
    {
        $this->assertSame(self::STATUS, $response->getStatusCode(), "{$what}: status; body " . $response->getBody());
        $this->assertSame(self::TYPE, $response->getHeader('Content-Type'), "{$what}: Content-Type");
        $this->assertSame(self::BODY, $response->getBody(), "{$what}: bytes");
    }

    private function lastUpstreamRequest(): string
    {
        return (string) file_get_contents(self::$dir . '/last-request.txt');
    }

    public function testTheFeedbackRelayForwardsTheAgentReplyUntouched(): void
    {
        // The allow-list the route requires: feature on, the caller's verified
        // identity (a real JWT, not the dev override) on the list.
        putenv('TINA4_ENABLE_FEEDBACK=true');
        putenv('TINA4_FEEDBACK_WHITELIST=alice@example.com');
        Feedback::register();
        $token = Auth::getToken(['email' => 'alice@example.com'], self::SECRET);

        $response = $this->post('/__feedback/api/turn', ['message' => 'the save button is hidden'], [
            'Authorization' => "Bearer {$token}",
        ]);

        $this->assertForwardedUntouched($response, 'feedback relay');
        $seen = $this->lastUpstreamRequest();
        $this->assertStringStartsWith("/feedback/intake\n", $seen, 'the relay reached the agent');
        $this->assertStringContainsString('"sender":"alice@example.com"', $seen, 'the identity is stamped server-side');
    }

    /** Negative control: a caller off the allow-list never reaches the agent. */
    public function testTheFeedbackRelayRefusesACallerOffTheAllowList(): void
    {
        putenv('TINA4_ENABLE_FEEDBACK=true');
        putenv('TINA4_FEEDBACK_WHITELIST=alice@example.com');
        Feedback::register();
        $token = Auth::getToken(['email' => 'mallory@example.com'], self::SECRET);

        $response = $this->post('/__feedback/api/turn', ['message' => 'hi'], ['Authorization' => "Bearer {$token}"]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertNotSame(self::BODY, $response->getBody());
    }

    public function testTheAiChatProxyForwardsTheBackendReplyUntouched(): void
    {
        DevAdmin::register();

        $response = $this->post('/ai/api/chat', ['model' => 'qwen', 'messages' => [['role' => 'user', 'content' => 'hi']]]);

        $this->assertForwardedUntouched($response, '/ai/api/chat');
        $this->assertStringStartsWith("/api/chat\n", $this->lastUpstreamRequest());
    }

    public function testTheImageProxyForwardsTheBackendReplyUntouched(): void
    {
        DevAdmin::register();

        $response = $this->post('/image/v1/images/generations', ['prompt' => 'a lighthouse']);

        $this->assertForwardedUntouched($response, '/image/v1/images/generations');
        $this->assertStringStartsWith("/api/generate/v1/images/generations\n", $this->lastUpstreamRequest());
    }
}
