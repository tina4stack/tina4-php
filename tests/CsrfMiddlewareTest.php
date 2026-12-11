<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


/**
 * Tina4 — The Intelligent Native Application 4ramework
 * Copyright (c) 2026 Code Infinity
 * License: MPL-2.0 https://mozilla.org/MPL/2.0/
 *
 * Behavioural tests for CsrfMiddleware — CSRF token enforcement on
 * state-changing requests.
 *
 * Every case sends a REAL request through Router::dispatch (CookieBrowser):
 * CsrfMiddleware is attached globally, as TINA4_CSRF=true attaches it; the
 * routes are real, with real ->noAuth() / ->noCsrf() flags; the session is the
 * real file session the dispatcher starts from the visitor's cookie; and a
 * session-bound form token is the one Frond renders into a page during that
 * visitor's request. Nothing sets a request's handler or session by hand.
 *
 * "passed" means the handler ran: 200 with its body. "rejected" means the
 * 403 CSRF_INVALID envelope.
 *
 * Tina4 CSRF convention:
 *   - GET/HEAD/OPTIONS are skipped (safe methods)
 *   - POST/PUT/PATCH/DELETE require a valid formToken
 *   - Token accepted in request->body["formToken"] or X-Form-Token header
 *   - Token rejected if sent in query params (security risk)
 *   - Routes marked ->noCsrf() / @no_csrf skip CSRF (webhook opt-out)
 *   - ->noAuth() does NOT skip CSRF (#265 / CSRF-DEC-03): a public form stays gated
 *   - Requests with a valid Authorization: Bearer skip CSRF
 *   - Session binding: token session_id must match the request session
 *   - TINA4_CSRF=false (or 0/no) disables all checks
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Auth;
use Tina4\Frond;
use Tina4\Middleware;
use Tina4\Middleware\CsrfMiddleware;
use Tina4\Request;
use Tina4\Response;
use Tina4\Router;
use Tina4\TestResponse;

class CsrfMiddlewareTest extends TestCase
{
    private string $secret = 'test-csrf-secret-key-0123456789a';

    private const ENV_KEYS = [
        'TINA4_SECRET', 'TINA4_CSRF', 'TINA4_API_KEY', 'TINA4_SESSION_BACKEND', 'TINA4_SESSION_PATH',
        'TINA4_PHP_SESSION_PATH',
    ];

    /** The public form route: open to anonymous visitors, still CSRF-gated. */
    private const ITEMS = '/csrf/items';

    /** @var array<string, array{0: string|false, 1: bool, 2: mixed}> */
    private array $savedEnv = [];

    /** @var string[] */
    private array $savedGlobalMiddleware = [];

    private string $sessionPath;

    private string|false $savedNativeSavePath = false;

    private ?string $unwritable = null;

    protected function setUp(): void
    {
        foreach (self::ENV_KEYS as $key) {
            $this->savedEnv[$key] = [getenv($key), array_key_exists($key, $_ENV), $_ENV[$key] ?? null];
        }
        // A native session left open by another test would be a second session
        // for every request here; these cases are about the Tina4 session.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        Router::clear();
        Frond::$formTokenSessionId = '';
        $this->sessionPath = sys_get_temp_dir() . '/tina4_csrf_mw_' . bin2hex(random_bytes(6));
        mkdir($this->sessionPath, 0755, true);
        $this->setEnv('TINA4_SECRET', $this->secret);
        // CSRF enabled for every test (kill-switch tests flip it).
        $this->setEnv('TINA4_CSRF', 'true');
        $this->setEnv('TINA4_API_KEY', null);
        $this->setEnv('TINA4_SESSION_BACKEND', 'file');
        $this->setEnv('TINA4_SESSION_PATH', $this->sessionPath);

        // Attached globally, exactly as CsrfMiddleware::attachFromEnv() does
        // for TINA4_CSRF=true, so it runs after the route is matched and before
        // the auth gate.
        $this->savedGlobalMiddleware = Middleware::getGlobal();
        Middleware::use(CsrfMiddleware::class);

        $ok = fn(Request $request, Response $response) => $response(['ok' => true]);

        // A page with a form: Frond renders a token bound to this request's session.
        Router::get('/csrf/form', fn(Request $request, Response $response)
            => $response((new Frond())->renderString('{{ form_token_value() }}')))->noAuth();
        // Gives the visitor a session of its own. A visitor without one gets a
        // token bound to the signed CSRF cookie instead (ADR-0119).
        Router::get('/csrf/start-session', function (Request $request, Response $response) {
            $request->session->set('visited', true);
            return $response(['started' => true]);
        })->noAuth();
        // Stores a 'session_id' DATA key, which is not the session's id.
        Router::get('/csrf/set-session-id-key', function (Request $request, Response $response) {
            $request->session->set('session_id', 'chosen-by-the-app');
            return $response(['set' => true]);
        })->noAuth();
        Router::get(self::ITEMS, $ok);
        // An explicit OPTIONS handler, so an OPTIONS request reaches the
        // middleware instead of the router's own 204 Allow answer.
        Router::options(self::ITEMS, $ok);
        Router::post(self::ITEMS, $ok)->noAuth();
        Router::put(self::ITEMS, $ok)->noAuth();
        Router::patch(self::ITEMS, $ok)->noAuth();
        Router::delete(self::ITEMS, $ok)->noAuth();
        // A write that needs an identity (the default for a write route).
        Router::post('/csrf/secure', $ok);
        // The server-to-server opt-out.
        Router::post('/csrf/webhook', $ok)->noAuth()->noCsrf();
    }

    protected function tearDown(): void
    {
        Router::clear();
        Frond::$formTokenSessionId = '';
        Middleware::reset();
        foreach ($this->savedGlobalMiddleware as $class) {
            Middleware::use($class);
        }
        foreach ($this->savedEnv as $key => [$value, $hadEnv, $envValue]) {
            $value === false ? putenv($key) : putenv("{$key}={$value}");
            if ($hadEnv) {
                $_ENV[$key] = $envValue;
            } else {
                unset($_ENV[$key]);
            }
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

    // ── Helpers ──────────────────────────────────────────────────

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

    private function browser(): CookieBrowser
    {
        return new CookieBrowser();
    }

    /**
     * A form token Frond rendered into a page for $browser's session. The
     * browser is given a stored session first: a visitor without one would get
     * a token bound to the signed CSRF cookie instead (ADR-0119).
     */
    private function renderedToken(CookieBrowser $browser): string
    {
        if (!isset($browser->cookies['tina4_session'])) {
            $this->assertSame(200, $browser->get('/csrf/start-session')->status);
        }
        $page = $browser->get('/csrf/form');
        $this->assertSame(200, $page->status);
        $token = trim($page->body);
        $this->assertMatchesRegularExpression('/^[\w-]+\.[\w-]+\.[\w-]+$/', $token);
        $this->assertNotEmpty($browser->cookies['tina4_session'] ?? null, 'the browser carries a session cookie');
        $this->assertSame($browser->cookies['tina4_session'], Auth::getPayload($token)['session_id'] ?? null,
            'the rendered token must be bound to the session the browser carries');
        return $token;
    }

    /** A visitor who has a session (and so a session cookie) already. */
    private function visitor(): CookieBrowser
    {
        $browser = $this->browser();
        $this->renderedToken($browser);
        return $browser;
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

    /** The handler ran: the CSRF check let the request through. */
    private function assertPassed(TestResponse $response): void
    {
        $this->assertSame(200, $response->status,
            'Expected the request to pass CSRF and reach the handler; got ' . $response->body);
        $this->assertSame(['ok' => true], $response->json(), 'the handler must have run');
    }

    /** The real 403 CSRF_INVALID envelope, and the handler never ran. */
    private function assertRejected(TestResponse $response): void
    {
        $this->assertSame(403, $response->status, 'Expected a 403 CSRF rejection; got ' . $response->body);
        $body = $response->json();
        $this->assertIsArray($body, 'Rejection must carry a JSON error envelope');
        $this->assertTrue($body['error'] ?? false, 'envelope.error must be true');
        $this->assertSame('CSRF_INVALID', $body['code'] ?? null);
        $this->assertSame(403, $body['status'] ?? null);
        $this->assertArrayHasKey('message', $body);
        $this->assertArrayNotHasKey('ok', $body, 'the handler must not have run');
    }

    private function formToken(array $extraClaims = [], ?string $secret = null): string
    {
        return Auth::getToken(array_merge(['type' => 'form'], $extraClaims), $secret ?? $this->secret, 60);
    }

    private static function b64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * Forge a genuinely HS256-signed JWT with an ATTACKER-chosen secret.
     *
     * A real forger signs the JWT itself with `hash_hmac` and is not bound by
     * Auth::getToken()'s ADR-0079 refusal to mint with a weak/blank/short key —
     * so these negative tests must forge by hand to exercise the verifier's
     * rejection with a wrong, blank, or retired-default secret.
     */
    private function forgeToken(string $secret, array $claims = []): string
    {
        $now = time();
        $header = self::b64url(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_UNESCAPED_SLASHES));
        $payload = self::b64url(json_encode(
            array_merge(['iat' => $now, 'exp' => $now + 3600], $claims),
            JSON_UNESCAPED_SLASHES
        ));
        $sig = self::b64url(hash_hmac('sha256', "{$header}.{$payload}", $secret, true));
        return "{$header}.{$payload}.{$sig}";
    }

    /**
     * A genuinely-signed form token whose exp is in the past — the HMAC
     * verification passes but the expiry check rejects it. Auth::getToken
     * cannot emit a past exp, so it is signed by hand with the real secret.
     */
    private function forgeExpiredToken(array $claims = []): string
    {
        $now = time();
        return $this->forgeToken($this->secret, array_merge(
            ['type' => 'form', 'iat' => $now - 7200, 'exp' => $now - 3600],
            $claims
        ));
    }

    // ── Interface contract (rename guard) ─────────────────────────

    public function testMiddlewareExposesBeforeHook(): void
    {
        foreach (['beforeCsrf'] as $method) {
            $this->assertTrue(
                method_exists(CsrfMiddleware::class, $method),
                "CsrfMiddleware is missing {$method}()"
            );
            $this->assertTrue(is_callable([CsrfMiddleware::class, $method]));
        }
    }

    // ── Safe methods are skipped ──────────────────────────────────

    #[DataProvider('safeMethods')]
    public function testSafeMethodPassesWithoutToken(string $method): void
    {
        // No token, on a visitor who has a session: the handler still runs.
        $response = $this->visitor()->send($method, self::ITEMS);
        if ($method === 'HEAD') {
            // HEAD runs the GET handler and drops the body.
            $this->assertSame(200, $response->status, "{$method} must never be CSRF-refused");
            $this->assertSame('', $response->body);
        } else {
            $this->assertPassed($response);
        }
    }

    public static function safeMethods(): array
    {
        return [['GET'], ['HEAD'], ['OPTIONS']];
    }

    // ── State-changing methods without a token are blocked ────────

    #[DataProvider('writeMethods')]
    public function testWriteWithoutTokenIsRejected403(string $method): void
    {
        $this->assertRejected($this->visitor()->send($method, self::ITEMS, json: []));
    }

    public static function writeMethods(): array
    {
        return [['POST'], ['PUT'], ['PATCH'], ['DELETE']];
    }

    // ── Valid formToken in body passes (real token, real validation) ──

    #[DataProvider('writeMethods')]
    public function testValidBodyTokenPasses(string $method): void
    {
        $browser = $this->browser();
        $token = $this->renderedToken($browser);
        $this->assertPassed($browser->send($method, self::ITEMS, json: ['formToken' => $token]));
    }

    // ── Valid token in X-Form-Token header passes ─────────────────

    public function testValidHeaderTokenPasses(): void
    {
        $browser = $this->browser();
        $token = $this->renderedToken($browser);
        $this->assertPassed($browser->post(self::ITEMS, [], ['X-Form-Token' => $token]));
    }

    public function testHeaderTokenUsedWhenBodyHasNoToken(): void
    {
        // Body present but with no formToken key — the header is the fallback.
        $browser = $this->browser();
        $token = $this->renderedToken($browser);
        $this->assertPassed($browser->post(self::ITEMS, ['name' => 'Alice'], ['X-Form-Token' => $token]));
    }

    public function testBodyTokenTakesPrecedenceOverHeader(): void
    {
        // A valid body token wins even when the header carries garbage —
        // the middleware checks the body first.
        $browser = $this->browser();
        $token = $this->renderedToken($browser);
        $this->assertPassed($browser->post(self::ITEMS, ['formToken' => $token], ['X-Form-Token' => 'not.a.token']));
    }

    // ── Token rejected when sent in the query string ──────────────

    public function testQueryParamTokenIsRejected403(): void
    {
        // A real, otherwise-valid token in the URL is STILL rejected because
        // the URL leaks into logs/referrers/history.
        $browser = $this->browser();
        $token = $this->renderedToken($browser);
        $this->assertRejected($browser->post(self::ITEMS . '?formToken=' . $token, []));
    }

    public function testQueryParamRejectionExplainsWhy(): void
    {
        $browser = $this->browser();
        $token = $this->renderedToken($browser);
        $body = $browser->post(self::ITEMS . '?formToken=' . $token, [])->json();
        $this->assertSame('CSRF_INVALID', $body['code']);
        $this->assertStringContainsStringIgnoringCase('query string', $body['message']);
    }

    // ── Invalid / expired / forged tokens are rejected ────────────

    public function testMalformedTokenIsRejected403(): void
    {
        $this->assertRejected($this->visitor()->post(self::ITEMS, ['formToken' => 'not.a.valid.jwt']));
    }

    public function testExpiredTokenIsRejected403(): void
    {
        // A genuinely-signed token bound to this visitor's session, whose exp
        // is in the past, must fail real validation (signature OK, expiry
        // rejected).
        $browser = $this->visitor();
        $expired = $this->forgeExpiredToken(['session_id' => $browser->cookies['tina4_session']]);
        $this->assertNull(Auth::validToken($expired, $this->secret), 'forged token must be expired-invalid');

        $this->assertRejected($browser->post(self::ITEMS, ['formToken' => $expired]));
    }

    public function testTokenSignedWithWrongSecretIsRejected403(): void
    {
        // Genuine JWT shape, bound to the visitor's session, signed with a
        // different secret — the HMAC check (against TINA4_SECRET) must fail.
        $browser = $this->visitor();
        $forged = $this->forgeToken('a-different-secret',
            ['type' => 'form', 'session_id' => $browser->cookies['tina4_session']]);
        $this->assertRejected($browser->post(self::ITEMS, ['formToken' => $forged]));
    }

    public function testTamperedTokenPayloadIsRejected403(): void
    {
        // Take the visitor's own genuine token, mutate the payload
        // (privilege-escalation style), keep the original signature — the HMAC
        // check must fail.
        $browser = $this->browser();
        $good = $this->renderedToken($browser);
        [$header, , $sig] = explode('.', $good);
        $claims = Auth::getPayload($good);
        $claims['admin'] = true;
        $tampered = "{$header}." . self::b64url((string)json_encode($claims)) . ".{$sig}";

        $this->assertRejected($browser->post(self::ITEMS, ['formToken' => $tampered]));
    }

    // ── ->noAuth() stays CSRF-gated; ->noCsrf() is the opt-out (#265) ──
    // CSRF-DEC-03: noAuth controls IDENTITY (who), not ORIGIN (did our own form
    // send it). A PUBLIC form (->noAuth() + {{ form_token() }}) must be open to
    // anonymous visitors AND still protected against cross-site posts, so
    // ->noAuth() no longer skips CSRF. The explicit opt-out for server-to-server
    // endpoints is ->noCsrf().

    public function testNoAuthWriteRouteWithoutTokenIsRejected(): void
    {
        // The #265 regression: a noAuth POST with NO form token used to pass
        // (CSRF skipped); it must now be blocked 403 like any other write.
        $this->assertRejected($this->visitor()->post(self::ITEMS, []));
    }

    public function testNoAuthWriteRouteWithValidFormTokenPasses(): void
    {
        // The public-form happy path: noAuth + a real form token → 200. Open to
        // anonymous visitors (no identity) AND CSRF-protected.
        $browser = $this->browser();
        $token = $this->renderedToken($browser);
        $this->assertPassed($browser->post(self::ITEMS, ['formToken' => $token]));
    }

    public function testNoCsrfWriteRouteSkipsCsrf(): void
    {
        // The webhook opt-out: ->noCsrf() skips CSRF even with no token, so a
        // server-to-server POST does not regress to 403 when TINA4_CSRF=true.
        $this->assertPassed($this->visitor()->post('/csrf/webhook', []));
    }

    public function testNonNoCsrfWriteRouteStillRequiresCsrf(): void
    {
        // A route without ->noCsrf() and no token is blocked — proving the skip
        // is specific to noCsrf, not a blanket pass for any route.
        $browser = $this->visitor();
        $this->assertPassed($browser->post('/csrf/webhook', []));
        $this->assertRejected($browser->post(self::ITEMS, []));
    }

    // ── Valid Bearer auth skips CSRF (API clients) ────────────────

    public function testValidBearerSkipsCsrf(): void
    {
        // No form token at all: the bearer alone carries the write past CSRF
        // and through the auth gate of an identity-required route.
        $bearer = Auth::getToken(['sub' => 'api-client'], $this->secret, 60);
        $this->assertPassed($this->visitor()->post('/csrf/secure', [], ['Authorization' => "Bearer {$bearer}"]));
    }

    public function testInvalidBearerDoesNotSkipCsrf(): void
    {
        // A bogus bearer falls through to the form-token check, which then
        // fails for the missing token — 403, not a silent pass.
        $this->assertRejected(
            $this->visitor()->post(self::ITEMS, [], ['Authorization' => 'Bearer not-a-real-token'])
        );
    }

    public function testBearerSignedWithWrongSecretDoesNotSkipCsrf(): void
    {
        $forgedBearer = $this->forgeToken('wrong-secret', ['sub' => 'api-client']);
        $this->assertRejected(
            $this->visitor()->post(self::ITEMS, [], ['Authorization' => "Bearer {$forgedBearer}"])
        );
    }

    // ── Session binding (real Session, real session_id claim) ─────

    public function testTokenSessionIdMismatchIsRejected403(): void
    {
        $token = $this->renderedToken($this->browser());
        $this->assertRejected($this->visitor()->post(self::ITEMS, ['formToken' => $token]));
    }

    public function testTokenSessionIdMatchPasses(): void
    {
        $browser = $this->browser();
        $token = $this->renderedToken($browser);
        $this->assertPassed($browser->post(self::ITEMS, ['formToken' => $token]));
    }

    public function testTokenWithoutSessionIdIsRejectedWhenTheRequestHasASession(): void
    {
        // The normal form flow always binds (form_token() binds to the request
        // session), so an unbound token on a request that carries a session is
        // one rendered outside any request or minted by hand: refused.
        $this->assertRejected($this->visitor()->post(self::ITEMS, ['formToken' => $this->formToken()]));
    }

    public function testTokenWithoutSessionIdPassesWhenTheRequestHasNoSession(): void
    {
        // No session at all (the session layer is down and degraded):
        // form_token() renders unbound tokens then, so they keep working.
        $this->sessionLayerDown();
        $this->assertPassed($this->browser()->post(self::ITEMS, ['formToken' => $this->formToken()]));
    }

    public function testABoundTokenIsRejectedWhenNoSessionResolves(): void
    {
        $browser = $this->browser();
        $token = $this->renderedToken($browser);
        $this->sessionLayerDown();
        $this->assertRejected($browser->post(self::ITEMS, ['formToken' => $token]));
    }

    public function testASessionIdDataKeyIsNotTheSessionId(): void
    {
        // The id is read through Session::getSessionId(). A 'session_id' DATA
        // key (which nothing in the framework sets) must not stand in for it.
        $browser = $this->browser();
        $this->assertSame(200, $browser->get('/csrf/set-session-id-key')->status);
        $this->assertRejected($browser->post(self::ITEMS,
            ['formToken' => $this->formToken(['session_id' => 'chosen-by-the-app'])]));
    }

    // ── Token rotation / refresh ───────────────────────────────────

    public function testRefreshedTokenStillPassesCsrf(): void
    {
        $browser = $this->browser();
        $original = $this->renderedToken($browser);
        $rotated = Auth::refreshToken($original);
        $this->assertNotNull($rotated, 'refreshToken must re-issue a valid token');
        $this->assertNotNull(Auth::validToken($rotated, $this->secret));

        $this->assertPassed($browser->post(self::ITEMS, ['formToken' => $rotated]));
    }

    public function testRefreshedTokenPreservesSessionBinding(): void
    {
        $browser = $this->browser();
        $rotated = Auth::refreshToken($this->renderedToken($browser));
        $this->assertNotNull($rotated);

        // Same session still matches.
        $this->assertPassed($browser->post(self::ITEMS, ['formToken' => $rotated]));

        // ...and a different session is still rejected.
        $this->assertRejected($this->visitor()->post(self::ITEMS, ['formToken' => $rotated]));
    }

    // ── TINA4_CSRF kill switch (real middleware behaviour) ────────
    // TINA4_CSRF=false (or 0/no, case-insensitive) disables all CSRF
    // enforcement; any other value (or unset) keeps it on.

    #[DataProvider('disabledValues')]
    public function testDisabledValueLetsTokenlessWriteThrough(string $value): void
    {
        $this->setEnv('TINA4_CSRF', $value);
        $this->assertPassed($this->visitor()->post(self::ITEMS, [])); // no token at all
    }

    public static function disabledValues(): array
    {
        return [['false'], ['0'], ['no'], ['FALSE'], ['No']];
    }

    #[DataProvider('enabledValues')]
    public function testEnabledOrUnknownValueKeepsEnforcementOn(string $value): void
    {
        $this->setEnv('TINA4_CSRF', $value);
        $this->assertRejected($this->visitor()->post(self::ITEMS, [])); // no token
    }

    public static function enabledValues(): array
    {
        return [['true'], ['1'], ['yes'], ['anything-else']];
    }

    public function testUnsetDefaultsToEnforced(): void
    {
        // Attached explicitly (Middleware::use) with TINA4_CSRF unset: on.
        $this->setEnv('TINA4_CSRF', null);
        $this->assertRejected($this->visitor()->post(self::ITEMS, []));
    }

    // ── Error response structure ──────────────────────────────────

    public function test403ResponseHasFullErrorEnvelope(): void
    {
        $response = $this->visitor()->post(self::ITEMS, []);
        $body = $response->json();
        $this->assertTrue($body['error']);
        $this->assertSame('CSRF_INVALID', $body['code']);
        $this->assertSame(403, $body['status']);
        $this->assertArrayHasKey('message', $body);
        $this->assertSame(403, $response->status);
    }

    // ── End-to-end wiring guard ───────────────────────────────────
    // Router::dispatch must populate $request->handler with the matched
    // route's metadata (carrying noCsrf) BEFORE per-route middleware runs, so
    // CsrfMiddleware's noCsrf bypass is live — not dead code — when it is a
    // route's own middleware too, not only a global one.

    public function testDispatchPopulatesHandlerMetadataForMiddleware(): void
    {
        Middleware::reset();
        $captured = null;
        $handler = function (Request $request, Response $response) use (&$captured) {
            $captured = $request->handler;
            return $response(['ok' => true]);
        };
        Router::post('/__csrf_e2e_nocsrf', $handler, [CsrfMiddleware::class])->noAuth()->noCsrf();
        Router::post('/__csrf_e2e_gated', $handler, [CsrfMiddleware::class])->noAuth();

        // POST with NO token. The write-auth gate is opted out by noAuth, and
        // CsrfMiddleware must ALSO skip (via $request->handler carrying noCsrf),
        // so the handler runs and returns 200 — not a 403 from a dead bypass.
        $browser = $this->browser();
        $response = $browser->post('/__csrf_e2e_nocsrf', []);

        $this->assertSame(200, $response->status, 'noCsrf POST guarded by CsrfMiddleware must reach the handler');
        $this->assertIsArray($captured, '$request->handler must be populated before middleware runs');
        $this->assertTrue($captured['noCsrf'] ?? false, 'route metadata must carry the noCsrf flag');
        $this->assertSame('{"ok":true}', $response->body);
        // Control: the same route middleware without noCsrf refuses.
        $this->assertSame(403, $browser->post('/__csrf_e2e_gated', [])->status);
    }

    // ── Cross-framework conformance: the csrf_contract.json invariants ──────
    //
    // Each method name below normalises (strip "test", lowercase, drop
    // non-alphanumerics) to a `case` in
    // tina4-documentation/plan/v3/fixtures/csrf_contract.json, so the shared
    // auditor (scripts/audit-contract-fixtures.py) credits this suite. The SAME
    // case names appear in the Python (reference), Ruby and Node CSRF suites.
    // Real HS256, real dispatch, real Frond generation, real Session; no mocks.

    // csrf-no-default-secret (SEC-01)
    public function testForgedDefaultSecretTokenIsRejected(): void
    {
        // TINA4_SECRET unset: a formToken forged with the retired public
        // 'tina4-default-secret' must be rejected (fail closed — no default).
        $browser = $this->visitor();
        $this->setEnv('TINA4_SECRET', null);
        $forged = $this->forgeToken('tina4-default-secret',
            ['type' => 'form', 'session_id' => $browser->cookies['tina4_session']]);
        $this->assertRejected($browser->post(self::ITEMS, ['formToken' => $forged]));
    }

    public function testForgedBlankSecretTokenIsRejected(): void
    {
        // TINA4_SECRET unset: the resolved key is BLANK, and a blank HMAC key is
        // publicly reproducible — a token forged with '' must NOT validate. The
        // middleware fails closed: no secret means no trusted token.
        $browser = $this->visitor();
        $this->setEnv('TINA4_SECRET', null);
        $forged = $this->forgeToken('', ['type' => 'form', 'session_id' => $browser->cookies['tina4_session']]);
        $this->assertRejected($browser->post(self::ITEMS, ['formToken' => $forged]));
    }

    // csrf-frond-token-validates
    public function testAFrondEmittedFormTokenPassesCsrf(): void
    {
        // The token Frond renders into a page during the visitor's request is
        // accepted on that visitor's write: the generator and the middleware
        // resolve the SAME fail-closed secret and the SAME session.
        $browser = $this->browser();
        $token = $this->renderedToken($browser);
        $this->assertSame('form', Auth::getPayload($token)['type'] ?? null);
        $this->assertPassed($browser->post(self::ITEMS, ['formToken' => $token]));
    }

    // csrf-type-must-be-form
    public function testANonFormJwtInTheFormTokenSlotIsRejected(): void
    {
        // A validly-signed but non-form JWT (e.g. an auth token) bound to the
        // visitor's session must not be accepted in the formToken slot even
        // though its signature verifies.
        $browser = $this->visitor();
        $authJwt = Auth::getToken(['user_id' => 1, 'session_id' => $browser->cookies['tina4_session']], $this->secret, 60);
        $this->assertRejected($browser->post(self::ITEMS, ['formToken' => $authJwt]));
    }

    // csrf-session-binding
    public function testATokenBoundToAForeignSessionIsRejected(): void
    {
        // A token rendered for session A cannot be replayed against session B.
        $token = $this->renderedToken($this->browser());
        $this->assertRejected($this->visitor()->post(self::ITEMS, ['formToken' => $token]));
    }

    // csrf-safe-methods-skipped
    public function testASafeGetRequestSkipsCsrf(): void
    {
        $this->assertPassed($this->browser()->get(self::ITEMS));
    }

    // csrf-write-methods-gated
    public function testAPostWithoutATokenIsRejected(): void
    {
        $this->assertRejected($this->visitor()->post(self::ITEMS, []));
    }

    // csrf-noauth-still-gated (CSRF-DEC-03, supersedes csrf-noauth-exempt)
    public function testANoauthWriteRouteWithoutATokenIsRejected(): void
    {
        $this->assertRejected($this->visitor()->post(self::ITEMS, []));
    }

    public function testANoauthWriteRouteWithAValidFormTokenPasses(): void
    {
        $browser = $this->browser();
        $token = $this->renderedToken($browser);
        $this->assertPassed($browser->post(self::ITEMS, ['formToken' => $token]));
    }

    // csrf-no-csrf-exempt (CSRF-DEC-03)
    public function testANoCsrfWriteRouteSkipsCsrf(): void
    {
        $this->assertPassed($this->visitor()->post('/csrf/webhook', []));
    }

    // csrf-bearer-exempt
    public function testAValidBearerTokenSkipsCsrf(): void
    {
        $bearer = Auth::getToken(['user_id' => 1], $this->secret, 60);
        $this->assertPassed($this->visitor()->post('/csrf/secure', [], ['Authorization' => "Bearer {$bearer}"]));
    }

    // csrf-query-token-rejected
    public function testAFormTokenInTheQueryStringIsRejected(): void
    {
        $browser = $this->browser();
        $token = $this->renderedToken($browser);
        $this->assertRejected($browser->post(self::ITEMS . '?formToken=' . $token, []));
    }

    // csrf-env-attach
    public function testCsrfIsOffByDefault(): void
    {
        // TINA4_CSRF unset → the attach function returns false, CsrfMiddleware
        // is NOT in the global middleware list, and a tokenless write passes.
        $this->setEnv('TINA4_CSRF', null);
        Middleware::reset();
        $this->assertFalse(CsrfMiddleware::attachFromEnv(), 'unset TINA4_CSRF must not attach');
        $this->assertNotContains(CsrfMiddleware::class, Middleware::getGlobal());
        $this->assertPassed($this->visitor()->post(self::ITEMS, []));
    }

    public function testCsrfTrueAttachesTheMiddleware(): void
    {
        // TINA4_CSRF=true → the attach function returns true, CsrfMiddleware IS
        // in the global list, and a tokenless write is refused.
        $this->setEnv('TINA4_CSRF', 'true');
        Middleware::reset();
        $this->assertPassed($this->visitor()->post(self::ITEMS, []), 'CONTROL: nothing attached yet');
        $this->assertTrue(CsrfMiddleware::attachFromEnv(), 'TINA4_CSRF=true must attach');
        $this->assertContains(CsrfMiddleware::class, Middleware::getGlobal());
        // Idempotent — a second attach does not duplicate the registration.
        CsrfMiddleware::attachFromEnv();
        $this->assertSame(
            1,
            count(array_filter(Middleware::getGlobal(), static fn($c) => $c === CsrfMiddleware::class)),
            'attachFromEnv must be idempotent (Middleware::use de-dupes)'
        );
        $this->assertRejected($this->visitor()->post(self::ITEMS, []));
    }

    // csrf-403-envelope
    public function testTheRejectionBodyIsTheCsrfInvalidEnvelope(): void
    {
        $response = $this->visitor()->post(self::ITEMS, []);
        $this->assertSame(403, $response->status);
        $body = $response->json();
        $this->assertTrue($body['error']);
        $this->assertSame('CSRF_INVALID', $body['code']);
        $this->assertSame(403, $body['status']);
    }
}
