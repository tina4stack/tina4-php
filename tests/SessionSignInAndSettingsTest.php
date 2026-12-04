<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * Session id at sign-in, the cookie name setting and the session id rule.
 *
 * The same cases, with the same names, exist in all four frameworks:
 *
 * - the documented sign-in calls regenerate(): the id the browser had before
 *   signing in no longer opens the signed-in session, and the new one does;
 * - a TINA4_SESSION_NAME that is not an HTTP token (ADR-0068) is ignored: the
 *   error is logged once and the cookie is named tina4_session, so the session
 *   still resumes;
 * - a session id that ends in a line break is not a well-formed id (ADR-0021).
 *
 * No test doubles: requests go through TestClient (the real Router::dispatch),
 * the store is real files, the log is the real file sink, and settings are real
 * environment variables, set here and restored afterwards.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Log;
use Tina4\Router;
use Tina4\Session;
use Tina4\TestClient;
use Tina4\TestResponse;

class SessionSignInAndSettingsTest extends TestCase
{
    private const SETTINGS = ['TINA4_SESSION_PATH', 'TINA4_SESSION_NAME', 'TINA4_SESSION_BACKEND',
        'TINA4_SESSION_HANDLER', 'TINA4_SESSION_TTL', 'TINA4_LOG_FORMAT', 'TINA4_DEBUG'];

    private static bool $routes = false;
    private array $saved = [];
    private string $logDir = '';

    protected function setUp(): void
    {
        foreach (self::SETTINGS as $name) {
            $this->saved[$name] = getenv($name);
            putenv($name);
            unset($_ENV[$name]);
        }
        putenv('TINA4_SESSION_PATH=' . \TempPath::dir('tina4-sign-in-settings-'));
        $this->logDir = \TempPath::dir('tina4-sign-in-settings-log-');
        // The log FILE is written in dev mode only; the count below reads it.
        putenv('TINA4_DEBUG=true');
        $_ENV['TINA4_DEBUG'] = 'true';
        putenv('TINA4_LOG_FORMAT=json');
        $_ENV['TINA4_LOG_FORMAT'] = 'json';
        Log::reset();
        Log::configure(logDir: $this->logDir);
        Log::error('log-sink-check');
        $this->assertSame(1, $this->loggedCount('log-sink-check'), 'the real log file sink wrote nothing');

        if (!self::$routes) {
            self::$routes = true;
            Router::get('/sign-in-settings/touch', function ($request, $response) {
                $request->session->set('seen', ($request->session->get('seen') ?? 0) + 1);
                return $response->json(['seen' => $request->session->get('seen')]);
            });
            Router::post('/sign-in-settings/sign-in', function ($request, $response) {
                // The documented sign-in: after the credentials check, a new id
                // first, then the identity.
                $request->session->regenerate();
                $request->session->set('user_id', 42);
                $request->session->set('logged_in', true);
                return $response->json(['ok' => true]);
            })->noAuth();
            Router::get('/sign-in-settings/profile', function ($request, $response) {
                return $response->json(['user_id' => $request->session->get('user_id')]);
            });
        }
    }

    protected function tearDown(): void
    {
        Log::reset();
        foreach ($this->saved as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
            unset($_ENV[$name]);
        }
    }

    private static function sessionId(TestResponse $response, string $name = 'tina4_session'): ?string
    {
        foreach ($response->getList('set-cookie') as $line) {
            if (str_starts_with($line, $name . '=')) {
                return substr(explode(';', $line)[0], strlen($name) + 1);
            }
        }
        return null;
    }

    private function loggedCount(string $needle): int
    {
        $file = $this->logDir . '/tina4.log';
        clearstatcache(true, $file);
        return is_file($file) ? substr_count((string) file_get_contents($file), $needle) : 0;
    }

    // ── Sign-in ─────────────────────────────────────────────────────────────

    public function testSignInReplacesTheSessionIdTheBrowserHadBefore(): void
    {
        $client = new TestClient();
        $before = self::sessionId($client->get('/sign-in-settings/touch'));
        $this->assertNotEmpty($before);

        $signedIn = $client->post('/sign-in-settings/sign-in', [], null, ['Cookie' => "tina4_session={$before}"]);
        $after = self::sessionId($signedIn);
        $this->assertNotEmpty($after, implode(' | ', $signedIn->getList('set-cookie')));
        $this->assertNotSame($before, $after);

        $old = $client->get('/sign-in-settings/profile', ['Cookie' => "tina4_session={$before}"]);
        $new = $client->get('/sign-in-settings/profile', ['Cookie' => "tina4_session={$after}"]);
        $this->assertSame(['user_id' => null], $old->json());
        $this->assertSame(['user_id' => 42], $new->json());
    }

    // ── Cookie name ─────────────────────────────────────────────────────────

    public static function notATokenProvider(): array
    {
        return [
            'equals sign' => ['bad=name'],
            'semicolon' => ['a;b'],
            'space' => ['a b'],
            'line break' => ["a\nb"],
            'non-ascii' => ['naïve'],
        ];
    }

    #[DataProvider('notATokenProvider')]
    public function testACookieNameThatIsNotATokenFallsBackToTheDefault(string $name): void
    {
        putenv("TINA4_SESSION_NAME={$name}");
        $client = new TestClient();
        $first = $client->get('/sign-in-settings/touch');
        $sessionId = self::sessionId($first);
        $this->assertNotEmpty($sessionId, implode(' | ', $first->getList('set-cookie')));
        $again = $client->get('/sign-in-settings/touch', ['Cookie' => "tina4_session={$sessionId}"]);
        $this->assertSame(['seen' => 2], $again->json());
        $this->assertSame('tina4_session', Session::cookieName());
        $this->assertSame(1, $this->loggedCount('Cookie name must be a valid HTTP token'));
    }

    public function testACookieNameThatIsATokenIsUsed(): void
    {
        putenv('TINA4_SESSION_NAME=app_sid');
        $client = new TestClient();
        $sessionId = self::sessionId($client->get('/sign-in-settings/touch'), 'app_sid');
        $this->assertNotEmpty($sessionId);
        $again = $client->get('/sign-in-settings/touch', ['Cookie' => "app_sid={$sessionId}"]);
        $this->assertSame(['seen' => 2], $again->json());
    }

    public function testABlankCookieNameMeansTheDefault(): void
    {
        putenv('TINA4_SESSION_NAME=');
        $this->assertSame('tina4_session', Session::cookieName());
    }

    // ── Session id rule ─────────────────────────────────────────────────────

    public function testASessionIdEndingInALineBreakIsNotWellFormed(): void
    {
        $this->assertTrue(Session::isValidSessionId('abcdefgh'));
        $this->assertFalse(Session::isValidSessionId("abcdefgh\n"));
        $this->assertFalse(Session::isValidSessionId("abcdefgh\r\n"));
    }

    public function testAStoredSessionIsNotResumedByItsIdWithALineBreakAdded(): void
    {
        $stored = new Session();
        $sessionId = $stored->start();
        $stored->set('user', 'alice');
        $stored->save();

        $other = new Session();
        $this->assertNotSame($sessionId . "\n", $other->start($sessionId . "\n"));
        $this->assertNull($other->get('user'));
    }
}
