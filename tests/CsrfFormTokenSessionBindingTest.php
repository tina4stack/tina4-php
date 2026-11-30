<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


/**
 * A form token is bound to the session of the request that rendered it, and
 * the CSRF check fails closed on that binding.
 *
 * The check used to run only when BOTH sides had an id: a token with no
 * session_id claim skipped it, and so did a write whose session id could not
 * be resolved. Frond bound tokens to PHP's native session only, which does not
 * start once headers are sent (Tina4\Server, TestClient), so a rendered token
 * was usually unbound and accepted on any other visitor's write.
 *
 * Every request here goes through the real Router::dispatch with a real
 * Tina4\Session and a real cookie jar: the token is rendered in one browser and
 * posted in another. No session id is ever set by hand.
 */

use PHPUnit\Framework\TestCase;
use Tina4\Auth;
use Tina4\Frond;
use Tina4\Middleware\CsrfMiddleware;
use Tina4\Middleware\ResponseCache;
use Tina4\Request;
use Tina4\Response;
use Tina4\Router;
use Tina4\TestClient;
use Tina4\TestResponse;

class CsrfFormTokenSessionBindingTest extends TestCase
{
    private const SECRET = 'test-csrf-binding-secret-0123456789abcdef';

    private const ENV_KEYS = [
        'TINA4_SECRET', 'TINA4_CSRF', 'TINA4_SESSION_BACKEND', 'TINA4_SESSION_PATH', 'TINA4_PHP_SESSION_PATH',
    ];

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    private string $sessionPath;

    private string|false $savedNativeSavePath = false;

    private ?string $unwritable = null;

    protected function setUp(): void
    {
        foreach (self::ENV_KEYS as $key) {
            $this->savedEnv[$key] = getenv($key);
        }
        // A native session left open by another test would be a second session
        // for every request here; these cases are about the Tina4 session.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        Router::clear();
        ResponseCache::clearCache();
        Frond::$formTokenSessionId = '';
        $this->sessionPath = sys_get_temp_dir() . '/tina4_csrf_binding_' . uniqid();
        mkdir($this->sessionPath, 0755, true);
        $this->setEnv('TINA4_SECRET', self::SECRET);
        $this->setEnv('TINA4_CSRF', null);
        $this->setEnv('TINA4_SESSION_BACKEND', 'file');
        $this->setEnv('TINA4_SESSION_PATH', $this->sessionPath);

        Router::get('/bind/login', function (Request $request, Response $response) {
            $request->session->set('user', 'victim');
            return $response('logged in');
        })->noAuth();
        Router::get('/bind/form', function (Request $request, Response $response) {
            $request->session->set('seen', true);
            return $response((new Frond())->renderString('{{ form_token_value() }}'));
        })->noAuth();
        // Stores nothing in the session itself: only the rendered token can keep it.
        Router::get('/bind/fresh', fn (Request $request, Response $response)
            => $response((new Frond())->renderString('{{ form_token_value() }}')))->noAuth();
        Router::get('/bind/cached', fn (Request $request, Response $response)
            => $response((new Frond())->renderString('{{ form_token_value() }}')))->noAuth()->middleware(['ResponseCache']);
        // A public form: CSRF alone decides whether the write goes through.
        Router::post('/bind/save', fn (Request $request, Response $response)
            => $response(['saved' => true]))->noAuth()->middleware([CsrfMiddleware::class]);
    }

    protected function tearDown(): void
    {
        Router::clear();
        ResponseCache::clearCache();
        Frond::$formTokenSessionId = '';
        foreach ($this->savedEnv as $key => $value) {
            $this->setEnv($key, $value === false ? null : $value);
        }
        if ($this->savedNativeSavePath !== false) {
            ini_set('session.save_path', $this->savedNativeSavePath);
        }
        if ($this->unwritable !== null) {
            @unlink($this->unwritable);
        }
        foreach (glob($this->sessionPath . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->sessionPath);
    }

    private function setEnv(string $key, ?string $value): void
    {
        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
            return;
        }
        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
    }

    /** One cookie jar, sent with every request through the real dispatcher. */
    private function browser(): object
    {
        return new class {
            /** @var array<string, string> */
            public array $cookies = [];
            private TestClient $client;

            public function __construct()
            {
                $this->client = new TestClient();
            }

            private function headers(): array
            {
                if ($this->cookies === []) {
                    return [];
                }
                $pairs = [];
                foreach ($this->cookies as $name => $value) {
                    $pairs[] = "{$name}={$value}";
                }
                return ['Cookie' => implode('; ', $pairs)];
            }

            private function keep(TestResponse $response): TestResponse
            {
                foreach ($response->getList('set-cookie') as $line) {
                    [$name, $rest] = explode('=', $line, 2);
                    $this->cookies[$name] = explode(';', $rest, 2)[0];
                }
                return $response;
            }

            public function get(string $path): TestResponse
            {
                return $this->keep($this->client->get($path, $this->headers()));
            }

            public function post(string $path, string $token): TestResponse
            {
                return $this->keep($this->client->post($path, json: ['formToken' => $token], headers: $this->headers()));
            }
        };
    }

    private function renderedToken(object $browser, string $path = '/bind/form'): string
    {
        $token = trim($browser->get($path)->body);
        $this->assertMatchesRegularExpression('/^[\w-]+\.[\w-]+\.[\w-]+$/', $token);
        return $token;
    }

    /** @return array<string, mixed> */
    private function claims(string $token): array
    {
        return Auth::getPayload($token) ?? [];
    }

    /** A real form token rendered outside any request: it carries no session_id. */
    private function unboundToken(): string
    {
        $token = trim((string)(new Frond())->renderString('{{ form_token_value() }}'));
        $this->assertArrayNotHasKey('session_id', $this->claims($token));
        return $token;
    }

    /**
     * No session of either kind for the next request. An unknown backend makes
     * the router's Session construction throw; it logs and serves the request
     * with $request->session = null (ADR-0021 degrade). PHP's native session is
     * the router's second session, so its storage is made unusable too (a save
     * path under a regular file): session_start() fails and no id resolves.
     */
    private function sessionLayerDown(): void
    {
        $this->setEnv('TINA4_SESSION_BACKEND', 'no-such-backend');
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $this->unwritable = (string)tempnam(sys_get_temp_dir(), 'tina4-no-session-');
        $this->savedNativeSavePath = ini_get('session.save_path');
        $this->setEnv('TINA4_PHP_SESSION_PATH', $this->unwritable . '/sessions');
        ini_set('session.save_path', $this->unwritable . '/sessions');
    }

    public function testATokenRenderedForOneSessionIsRefusedOnAnother(): void
    {
        $attacker = $this->browser();
        $victim = $this->browser();
        $stolen = $this->renderedToken($attacker);
        $victim->get('/bind/login');
        $this->renderedToken($victim);

        $this->assertSame(403, $victim->post('/bind/save', $stolen)->status);
    }

    public function testATokenRenderedForASessionPassesOnThatSession(): void
    {
        $victim = $this->browser();
        $victim->get('/bind/login');
        $own = $this->renderedToken($victim);

        $this->assertSame($victim->cookies['tina4_session'] ?? null, $this->claims($own)['session_id'] ?? null);
        $this->assertSame(200, $victim->post('/bind/save', $own)->status);
    }

    public function testAPageThatWritesNoSessionStillBindsAndKeepsTheSession(): void
    {
        // Nothing else stores the session on /bind/fresh, so without a marker it
        // would send no cookie, and the visitor's own POST would arrive under a
        // new id and be refused.
        $visitor = $this->browser();
        $other = $this->browser();
        $token = $this->renderedToken($visitor, '/bind/fresh');
        $this->assertArrayHasKey('tina4_session', $visitor->cookies, 'rendering a bound token must leave a session cookie');
        $this->assertSame($visitor->cookies['tina4_session'], $this->claims($token)['session_id'] ?? null);
        $other->get('/bind/login');

        $this->assertSame(200, $visitor->post('/bind/save', $token)->status);
        $this->assertSame(403, $other->post('/bind/save', $token)->status);
    }

    public function testABoundTokenIsRefusedWhenTheWriteHasNoSession(): void
    {
        $victim = $this->browser();
        $victim->get('/bind/login');
        $own = $this->renderedToken($victim);
        $this->sessionLayerDown();

        $this->assertSame(403, $victim->post('/bind/save', $own)->status);
    }

    public function testAnUnboundTokenIsRefusedOnAWriteThatHasASession(): void
    {
        $victim = $this->browser();
        $victim->get('/bind/login');

        $this->assertSame(403, $victim->post('/bind/save', $this->unboundToken())->status);
    }

    public function testAnUnboundTokenPassesWhenTheWriteHasNoSession(): void
    {
        // Frond renders an unbound token while the session layer is down, so the
        // form keeps working through the outage; there is no session to forge with.
        $token = $this->unboundToken();
        $this->sessionLayerDown();

        $this->assertSame(200, $this->browser()->post('/bind/save', $token)->status);
    }

    public function testTheNormalFormRoundTripPassesFromAFirstVisit(): void
    {
        $visitor = $this->browser();
        $token = $this->renderedToken($visitor, '/bind/fresh');

        $this->assertSame(200, $visitor->post('/bind/save', $token)->status);
    }

    public function testCsrfDisabledStillLetsAnyTokenThrough(): void
    {
        $attacker = $this->browser();
        $victim = $this->browser();
        $stolen = $this->renderedToken($attacker);
        $victim->get('/bind/login');
        $this->setEnv('TINA4_CSRF', 'false');

        $this->assertSame(200, $victim->post('/bind/save', $stolen)->status);
        $this->assertSame(200, $victim->post('/bind/save', $this->unboundToken())->status);
    }

    public function testACachedPageDoesNotReplayOneVisitorsTokenToTheNext(): void
    {
        // The session cookie is set after the response cache decides to store
        // the page, so a page whose token is bound to a NEW session must not be
        // stored: every later visitor would be served the first visitor's token.
        $first = $this->browser();
        $second = $this->browser();
        $firstToken = $this->renderedToken($first, '/bind/cached');
        $secondToken = $this->renderedToken($second, '/bind/cached');

        $this->assertNotSame($firstToken, $secondToken);
        $this->assertSame(200, $first->post('/bind/save', $firstToken)->status);
        $this->assertSame(200, $second->post('/bind/save', $secondToken)->status);
    }

    public function testADispatchDoesNotLeaveItsSessionBoundAfterwards(): void
    {
        // A token rendered after the request is finished belongs to no request
        // and must not carry that request's session.
        $this->browser()->get('/bind/form');

        $this->unboundToken();
    }
}
