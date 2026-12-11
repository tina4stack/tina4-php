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
use Tina4\Auth;

/**
 * Tier 4 - the customer feedback widget (ported from tina4_python.dev_admin).
 *
 * Every case runs against real processes, no transport double:
 *
 *   - the app is a real Tina4\Server (`php index.php` -> App::run) on loopback,
 *     configured by its environment: the master switch, the allow-list, the
 *     dev-user override and the agent URL;
 *   - the agent server the relay forwards to is a real `php -S` script on its
 *     own loopback port, recording every request it is sent;
 *   - identity is a real HS256 JWT signed with the app's secret, sent as
 *     `Authorization: Bearer`;
 *   - "agent unreachable" is a loopback port with nothing listening.
 *
 * The server keeps the rate-limit map in process memory, so the app runs with
 * TINA4_SERVE_FORK=false: a forked request child would drop it (see the note
 * on {@see appServer()}).
 */
class FeedbackTest extends TestCase
{
    private const SECRET = 'feedback-test-secret-0123456789abcdef0123';
    private const PAGE = '<!doctype html><html><body><p>hi</p></body></html>';
    private const FRAGMENT = '<div>partial</div>';
    private const SNIPPET = '<script src="/__feedback/widget.js" data-tina4-feedback></script>';
    /** The agent's reply, spaced so that a decode and re-encode would show. */
    private const AGENT_REPLY = '{"ask":  "which page were you on?" }';

    /**
     * The allow-list of the main app, written the way a person would: mixed
     * case, stray spaces, empty entries. Each test that POSTs a turn uses its
     * own user, so the shared server's rate-limit map never couples tests.
     */
    private const WHITELIST = 'Alice@Example.com, Bob@Example.com ,, , carol@example.com, dave@example.com, erin@example.com';

    /** The app's routes: the feedback routes plus pages the widget can land on. */
    private const ROUTES = <<<'PHP'
<?php
use Tina4\Request;
use Tina4\Response;
use Tina4\Router;

\Tina4\Feedback::register();

$page = '<!doctype html><html><body><p>hi</p></body></html>';
$html = static fn (string $body) => static fn (Request $request, Response $response) => $response->html($body);

Router::get('/dashboard', $html($page));
Router::get('/fragment', $html('<div>partial</div>'));
Router::get('/already', $html('<!doctype html><html><body><p>hi</p><script src="/__feedback/widget.js" data-tina4-feedback></script></body></html>'));
// Developer pages: the customer widget never lands on these.
Router::get('/__dev', $html($page));
Router::get('/__dev/whatever', $html($page));
Router::get('/__feedback/page', $html($page));
PHP;

    private static ?\TestServer $agent = null;
    private static string $agentDir = '';

    /** @var array<string, \SocketServerApp> booted apps, by configuration name */
    private static array $apps = [];

    public static function setUpBeforeClass(): void
    {
        self::$agentDir = \TempPath::dir('tina4_feedback_agent_');
        $reply = var_export(self::AGENT_REPLY, true);
        file_put_contents(self::$agentDir . '/agent.php', <<<PHP
<?php
// The stand-in agent server: records every request, answers one intake turn.
\$seen = [
    'method' => \$_SERVER['REQUEST_METHOD'],
    'uri' => \$_SERVER['REQUEST_URI'],
    'content_type' => \$_SERVER['CONTENT_TYPE'] ?? (\$_SERVER['HTTP_CONTENT_TYPE'] ?? ''),
    'body' => file_get_contents('php://input'),
];
file_put_contents(__DIR__ . '/requests.jsonl', json_encode(\$seen) . "\\n", FILE_APPEND | LOCK_EX);
http_response_code(200);
header('Content-Type: application/json');
echo {$reply};
PHP);
        self::$agent = \TestServer::start(self::$agentDir . '/agent.php');
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$apps as $app) {
            $app->stop();
        }
        self::$apps = [];
        self::$agent?->stop();
        self::$agent = null;
    }

    protected function setUp(): void
    {
        @unlink(self::$agentDir . '/requests.jsonl');
    }

    // ── Real processes ─────────────────────────────────────────────

    /**
     * A real Tina4\Server running the feedback routes with the given feedback
     * configuration. Every feedback key is set explicitly ('' = unset) so the
     * runner's own environment cannot leak into the app.
     *
     * TINA4_SERVE_FORK=false: on Linux and macOS the server forks a child per
     * request by default, and the rate-limit map lives in process memory, so
     * a child's count dies with it. The serial server is the mode in which
     * the limit holds across requests, which is what these tests pin.
     *
     * @param array<string, string> $feedback
     */
    private static function bootApp(array $feedback): \SocketServerApp
    {
        return \SocketServerApp::boot(self::ROUTES, array_merge([
            'TINA4_ENABLE_FEEDBACK' => '',
            'TINA4_FEEDBACK_WHITELIST' => '',
            'TINA4_FEEDBACK_DEV_USER' => '',
            'TINA4_SUPERVISOR_URL' => self::$agent->base(),
            'TINA4_SECRET' => self::SECRET,
            'TINA4_LOG_LEVEL' => 'NONE',
            'TINA4_SERVE_FORK' => 'false',
        ], $feedback));
    }

    /**
     * One shared app per configuration, stopped after the class.
     *
     * @param array<string, string> $feedback
     */
    private static function appServer(string $name, array $feedback): \SocketServerApp
    {
        return self::$apps[$name] ??= self::bootApp($feedback);
    }

    /** Feature on, the messy allow-list above, and a dev-user override that is NOT on it. */
    private static function mainApp(): \SocketServerApp
    {
        return self::appServer('main', [
            'TINA4_ENABLE_FEEDBACK' => 'true',
            'TINA4_FEEDBACK_WHITELIST' => self::WHITELIST,
            'TINA4_FEEDBACK_DEV_USER' => 'mallory@example.com',
        ]);
    }

    /** A real signed JWT carrying $email, as the app's auth would issue it. */
    private static function bearer(string $email): string
    {
        return 'Authorization: Bearer ' . Auth::getToken(['email' => $email], self::SECRET);
    }

    /**
     * POST one conversational turn over the wire.
     *
     * @param array<string, mixed> $turn
     * @return array{status: ?int, headers: array<string, list<string>>, body: string, raw: string}
     */
    private static function turn(\SocketServerApp $app, array $turn, ?string $email = null): array
    {
        return $app->post('/__feedback/api/turn', json_encode($turn), 'application/json',
            $email === null ? [] : [self::bearer($email)]);
    }

    /** @return array{status: ?int, headers: array<string, list<string>>, body: string, raw: string} */
    private static function page(\SocketServerApp $app, string $target, ?string $email = null): array
    {
        return $app->get($target, $email === null ? [] : [self::bearer($email)]);
    }

    /** @return list<array{method: string, uri: string, content_type: string, body: string}> */
    private static function agentRequests(): array
    {
        $file = self::$agentDir . '/requests.jsonl';
        if (!is_file($file)) {
            return [];
        }
        $lines = array_filter(explode("\n", (string) file_get_contents($file)));
        return array_values(array_map(static fn (string $l) => json_decode($l, true), $lines));
    }

    /** @param array{status: ?int, body: string} $answer */
    private function assertPageServed(array $answer, string $what): void
    {
        $this->assertSame(200, $answer['status'], "{$what}: the route served the page; " . $answer['raw']);
        $this->assertStringContainsString('<p>hi</p>', $answer['body'], "{$what}: the page body");
    }

    // ── The master switch: TINA4_ENABLE_FEEDBACK ───────────────────

    /** @return array<string, array{0: string, 1: bool}> */
    public static function switchValues(): array
    {
        $cases = [];
        foreach (['1', 'true', 'YES', 'On'] as $on) {
            $cases["on: '{$on}'"] = [$on, true];
        }
        foreach (['0', 'false', 'no', 'off', ''] as $off) {
            $cases["off: '{$off}'"] = [$off, false];
        }
        return $cases;
    }

    /**
     * The switch accepts 1/true/yes/on in any case and nothing else. Off, the
     * allow-list counts for nothing: a listed user gets no widget and every
     * turn is refused with 403 before the agent is contacted.
     */
    #[DataProvider('switchValues')]
    public function testTheMasterSwitchGatesTheWidgetAndTheRelay(string $value, bool $on): void
    {
        $app = self::bootApp([
            'TINA4_ENABLE_FEEDBACK' => $value,
            'TINA4_FEEDBACK_WHITELIST' => 'alice@example.com',
        ]);
        try {
            $page = self::page($app, '/dashboard', 'alice@example.com');
            $this->assertPageServed($page, 'dashboard');
            $this->assertSame($on, str_contains($page['body'], self::SNIPPET), "widget with the switch at '{$value}'");

            $turn = self::turn($app, ['message' => 'hi'], 'alice@example.com');
            if ($on) {
                $this->assertSame(200, $turn['status'], "turn with the switch at '{$value}': " . $turn['raw']);
                $this->assertCount(1, self::agentRequests(), 'the turn reached the agent');
            } else {
                $this->assertSame(403, $turn['status'], "turn with the switch at '{$value}': " . $turn['raw']);
                $this->assertSame('not authorised for feedback', json_decode($turn['body'], true)['error'] ?? null);
                $this->assertSame([], self::agentRequests(), 'a refused turn never reaches the agent');
            }
        } finally {
            $app->stop();
        }
    }

    // ── The allow-list and identity ────────────────────────────────

    /** Entries are trimmed and lower-cased, empty ones dropped; a token's email is lower-cased too. */
    public function testTheAllowListIsSplitTrimmedAndLowerCased(): void
    {
        $app = self::mainApp();
        foreach (['alice@example.com', 'bob@example.com', 'ALICE@EXAMPLE.COM', 'Bob@Example.com'] as $email) {
            $page = self::page($app, '/dashboard', $email);
            $this->assertPageServed($page, $email);
            $this->assertStringContainsString(self::SNIPPET, $page['body'], "{$email} is on the list");
        }
    }

    /** With no token, TINA4_FEEDBACK_DEV_USER is the identity, lower-cased, and stamped as the sender. */
    public function testTheDevUserOverrideIdentifiesAnAnonymousCaller(): void
    {
        $app = self::appServer('dev-user', [
            'TINA4_ENABLE_FEEDBACK' => 'true',
            'TINA4_FEEDBACK_WHITELIST' => 'dev@tina4.com',
            'TINA4_FEEDBACK_DEV_USER' => 'Dev@Tina4.Com',
        ]);

        $page = self::page($app, '/dashboard');
        $this->assertPageServed($page, 'dashboard');
        $this->assertStringContainsString(self::SNIPPET, $page['body'], 'the dev user gets the widget');

        $turn = self::turn($app, ['message' => 'hi']);
        $this->assertSame(200, $turn['status'], $turn['raw']);
        $seen = self::agentRequests();
        $this->assertCount(1, $seen);
        $this->assertSame('dev@tina4.com', json_decode($seen[0]['body'], true)['sender'] ?? null);
    }

    /**
     * An identity that resolves but is not on the list is refused: here the
     * dev-user override (mallory) with no token. A real token for a listed
     * user wins over the override.
     */
    public function testAResolvedIdentityOffTheListIsRefused(): void
    {
        $app = self::mainApp();

        $page = self::page($app, '/dashboard');
        $this->assertPageServed($page, 'dashboard');
        $this->assertStringNotContainsString('data-tina4-feedback', $page['body'], 'mallory gets no widget');

        $turn = self::turn($app, ['message' => 'hi']);
        $this->assertSame(403, $turn['status'], $turn['raw']);
        $this->assertSame('not authorised for feedback', json_decode($turn['body'], true)['error'] ?? null);

        $turn = self::turn($app, ['message' => 'hi'], 'mallory@example.com');
        $this->assertSame(403, $turn['status'], 'a valid token for an unlisted user: ' . $turn['raw']);
        $this->assertSame([], self::agentRequests(), 'neither refusal reached the agent');

        $page = self::page($app, '/dashboard', 'carol@example.com');
        $this->assertStringContainsString(self::SNIPPET, $page['body'], "carol's token wins over the dev override");
    }

    /** No token and no dev override: no identity, so no widget and no turn. */
    public function testAnAnonymousCallerWithNoOverrideIsRefused(): void
    {
        $app = self::appServer('unreachable', [
            'TINA4_ENABLE_FEEDBACK' => 'true',
            'TINA4_FEEDBACK_WHITELIST' => 'alice@example.com',
            'TINA4_SUPERVISOR_URL' => 'http://127.0.0.1:' . \FreePort::get(),
        ]);

        $page = self::page($app, '/dashboard');
        $this->assertPageServed($page, 'dashboard');
        $this->assertStringNotContainsString('data-tina4-feedback', $page['body']);

        $turn = self::turn($app, ['message' => 'hi']);
        $this->assertSame(403, $turn['status'], 'anonymous is refused before the agent is tried: ' . $turn['raw']);
        $this->assertSame('not authorised for feedback', json_decode($turn['body'], true)['error'] ?? null);
    }

    // ── POST /__feedback/api/turn ──────────────────────────────────

    /** Five turns an hour per user; the sixth is 429 and never reaches the agent; users do not share a count. */
    public function testTheRelayAllowsFiveTurnsAnHourPerUser(): void
    {
        $app = self::mainApp();

        for ($i = 0; $i < 5; $i++) {
            $turn = self::turn($app, ['message' => "turn {$i}"], 'dave@example.com');
            $this->assertSame(200, $turn['status'], "turn {$i} should pass: " . $turn['raw']);
        }

        $turn = self::turn($app, ['message' => 'turn 6'], 'dave@example.com');
        $this->assertSame(429, $turn['status'], 'the sixth turn is blocked: ' . $turn['raw']);
        $json = json_decode($turn['body'], true);
        $this->assertSame('rate limit exceeded', $json['error'] ?? null);
        $this->assertStringContainsString('5', $json['hint'] ?? '');
        $this->assertCount(5, self::agentRequests(), 'the blocked turn never reached the agent');

        $turn = self::turn($app, ['message' => 'my first'], 'erin@example.com');
        $this->assertSame(200, $turn['status'], 'another user shares no count: ' . $turn['raw']);
    }

    /**
     * The turn reaches the agent's /feedback/intake as JSON with the client's
     * fields, the sender stamped from the verified identity (a spoofed sender
     * is overwritten), and the agent's reply comes back untouched.
     */
    public function testTheRelayForwardsTheTurnToTheAgent(): void
    {
        $app = self::mainApp();

        $turn = self::turn($app, [
            'message' => 'the save button is hard to find',
            'conversation_id' => 'c-1',
            'sender' => 'mallory@evil.com',
        ], 'alice@example.com');

        $this->assertSame(200, $turn['status'], $turn['raw']);
        $this->assertSame(self::AGENT_REPLY, $turn['body'], "the agent's reply, byte for byte");
        $this->assertStringStartsWith('application/json', $turn['headers']['content-type'][0] ?? '');

        $seen = self::agentRequests();
        $this->assertCount(1, $seen, 'exactly one call to the agent');
        $this->assertSame('POST', $seen[0]['method']);
        $this->assertSame('/feedback/intake', $seen[0]['uri']);
        $this->assertStringStartsWith('application/json', $seen[0]['content_type']);

        $forwarded = json_decode($seen[0]['body'], true);
        $this->assertIsArray($forwarded);
        $this->assertSame('the save button is hard to find', $forwarded['message']);
        $this->assertSame('c-1', $forwarded['conversation_id']);
        $this->assertSame('alice@example.com', $forwarded['sender'], 'the spoofed sender was overwritten');
    }

    /** Nothing listening at the agent URL: 502 "agent unreachable". */
    public function testTheRelayAnswers502WhenTheAgentIsUnreachable(): void
    {
        $app = self::appServer('unreachable', [
            'TINA4_ENABLE_FEEDBACK' => 'true',
            'TINA4_FEEDBACK_WHITELIST' => 'alice@example.com',
            'TINA4_SUPERVISOR_URL' => 'http://127.0.0.1:' . \FreePort::get(),
        ]);

        $turn = self::turn($app, ['message' => 'hi'], 'alice@example.com');

        $this->assertSame(502, $turn['status'], $turn['raw']);
        $json = json_decode($turn['body'], true);
        $this->assertSame('agent unreachable', $json['error'] ?? null);
        $this->assertNotSame('', $json['detail'] ?? '', 'the transport error is reported');
    }

    // ── The widget injector ────────────────────────────────────────

    /** A listed user's HTML page gets the script once, right before the last </body>. */
    public function testTheWidgetIsInjectedForAListedUser(): void
    {
        $page = self::page(self::mainApp(), '/dashboard', 'alice@example.com');

        $this->assertPageServed($page, 'dashboard');
        $this->assertSame(str_replace('</body>', self::SNIPPET . '</body>', self::PAGE), $page['body']);
    }

    /** A page that already carries the widget is left alone: one script tag, never two. */
    public function testTheWidgetIsNeverInjectedTwice(): void
    {
        $page = self::page(self::mainApp(), '/already', 'alice@example.com');

        $this->assertPageServed($page, 'already');
        $this->assertSame(1, substr_count($page['body'], 'data-tina4-feedback'));
    }

    /** A response with no </body> (a fragment) is left untouched. */
    public function testTheWidgetSkipsAResponseWithoutABodyTag(): void
    {
        $page = self::page(self::mainApp(), '/fragment', 'alice@example.com');

        $this->assertSame(200, $page['status'], $page['raw']);
        $this->assertSame(self::FRAGMENT, $page['body']);
    }

    /**
     * Developer pages never get the customer widget, however the path is
     * spelt: the router matches the escaped forms to the same routes.
     */
    public function testTheWidgetIsNeverInjectedOnDeveloperPaths(): void
    {
        $app = self::mainApp();
        foreach (['/__dev/whatever', '/__d%65v/whatever', '/%5F%5Fdev', '/__feedback/page', '/%5f%5ffeedback/page'] as $target) {
            $page = self::page($app, $target, 'alice@example.com');
            $this->assertPageServed($page, $target);
            $this->assertSame(self::PAGE, $page['body'], "{$target} is a developer page");
        }
    }

    // ── GET /__feedback/widget.js ──────────────────────────────────

    public function testTheWidgetBundleIsServedWithNoCacheHeaders(): void
    {
        $answer = self::mainApp()->get('/__feedback/widget.js');

        $this->assertSame(200, $answer['status'], $answer['raw']);
        $this->assertStringStartsWith('application/javascript', $answer['headers']['content-type'][0] ?? '');
        $cache = implode(', ', $answer['headers']['cache-control'] ?? []);
        $this->assertStringContainsString('no-cache', $cache);
        $this->assertStringContainsString('must-revalidate', $cache);
        $this->assertSame(['no-cache'], $answer['headers']['pragma'] ?? null);
        $this->assertNotSame('', $answer['body'], 'the bundle, or the stub when it is not built');
    }
}
