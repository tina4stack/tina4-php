<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Auth;
use Tina4\Router;
use Tina4\Sso;
use Tina4\SsoError;
use Tina4\TestClient;
use Tina4\TestResponse;

/**
 * SSO sign-in, identity choice and sign-out, through the mounted /auth routes.
 *
 * NO DOUBLES: a real OpenID provider (tests/fixtures/sso_signin_provider.php,
 * served by `php -S`) answers discovery, JWKS, token, introspection, UserInfo and
 * end-session on a loopback socket; its RSA keys are generated here, every ID
 * token carries a real signature, and every request goes through TestClient into
 * the real router, auth gate and file Session.
 */
final class SsoSigninChecksTest extends TestCase
{
    private const CLIENT_ID = 'client-1';
    private const SUBJECT = 'subject-1';
    private static ?TestServer $server = null;
    private static string $stateDir;
    /** @var array<string, array{private: OpenSSLAsymmetricKey, jwk: array}> */
    private static array $keys = [];
    private array $state = [];
    private string $sessions;
    private TestClient $client;

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function setUpBeforeClass(): void
    {
        foreach (['k1', 'k2'] as $kid) {
            $private = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            $details = openssl_pkey_get_details($private);
            self::$keys[$kid] = ['private' => $private, 'jwk' => ['kty' => 'RSA', 'kid' => $kid, 'use' => 'sig',
                'alg' => 'RS256', 'n' => self::b64($details['rsa']['n']), 'e' => self::b64($details['rsa']['e'])]];
        }
        self::$server = TestServer::start(__DIR__ . '/fixtures/sso_signin_provider.php');
        self::$stateDir = sys_get_temp_dir() . '/tina4-sso-signin-provider-' . parse_url(self::$server->base(), PHP_URL_PORT);
        if (!is_dir(self::$stateDir)) {
            mkdir(self::$stateDir);
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
        @unlink(self::$stateDir . '/state.json');
        @unlink(self::$stateDir . '/fetches');
        @rmdir(self::$stateDir);
    }

    private static function env(string $name, ?string $value): void
    {
        if ($value === null) {
            putenv($name);
            unset($_ENV[$name]);
            return;
        }
        putenv("{$name}={$value}");
        $_ENV[$name] = $value;
    }

    protected function setUp(): void
    {
        @unlink(self::$stateDir . '/fetches');
        $this->state = ['issuer' => self::$server->base(), 'keys' => [self::$keys['k1']['jwk']],
            'id_token' => null, 'expires_in' => 3600];
        $this->saveState();
        $this->sessions = sys_get_temp_dir() . '/tina4-sso-signin-sessions-' . bin2hex(random_bytes(6));
        foreach (['TINA4_SSO_VERIFY', 'TINA4_SSO_POST_LOGOUT_REDIRECT_URI', 'TINA4_SSO_CLOCK_SKEW',
            'TINA4_SSO_SCOPES', 'TINA4_SSO_CLAIM_MAP', 'TINA4_API_KEY'] as $name) {
            self::env($name, null);
        }
        self::env('TINA4_SECRET', str_repeat('k', 48));
        self::env('TINA4_SESSION_PATH', $this->sessions);
        self::env('TINA4_SSO_ISSUER', self::$server->base());
        self::env('TINA4_SSO_CLIENT_ID', self::CLIENT_ID);
        self::env('TINA4_SSO_CLIENT_SECRET', 's3cret');
        self::env('TINA4_SSO_REDIRECT_URI', 'http://127.0.0.1:7145/auth/callback');
        Router::clear();
        self::setMounted(false);
        Router::get('/me', fn ($request, $response) => $response->json(['user' => $request->user]))->secure();
        $this->assertTrue(Sso::mountConfigured());
        $this->client = new TestClient();
    }

    protected function tearDown(): void
    {
        Router::clear();
        self::setMounted(false);
        foreach (['TINA4_SESSION_PATH', 'TINA4_SSO_ISSUER', 'TINA4_SSO_CLIENT_ID', 'TINA4_SSO_CLIENT_SECRET',
            'TINA4_SSO_REDIRECT_URI'] as $name) {
            self::env($name, null);
        }
        array_map('unlink', glob($this->sessions . '/*') ?: []);
        @rmdir($this->sessions);
    }

    private static function setMounted(bool $value): void
    {
        $property = new ReflectionProperty(Sso::class, 'mounted');
        $property->setValue(null, $value);
    }

    private function saveState(): void
    {
        file_put_contents(self::$stateDir . '/state.json', json_encode($this->state, JSON_UNESCAPED_SLASHES));
    }

    private function jwksFetches(): int
    {
        return is_file(self::$stateDir . '/fetches') ? (int)file_get_contents(self::$stateDir . '/fetches') : 0;
    }

    private function claims(string $nonce, array $overrides = []): array
    {
        $claims = array_replace(['iss' => self::$server->base(), 'aud' => self::CLIENT_ID, 'sub' => self::SUBJECT,
            'exp' => time() + 300, 'iat' => time(), 'nonce' => $nonce], $overrides);
        return array_filter($claims, static fn ($value) => $value !== null);
    }

    private static function sign(array $claims, string $key = 'k1', string $kid = 'k1', string $alg = 'RS256'): string
    {
        $input = self::b64(json_encode(['alg' => $alg, 'typ' => 'JWT', 'kid' => $kid], JSON_UNESCAPED_SLASHES))
            . '.' . self::b64(json_encode($claims, JSON_UNESCAPED_SLASHES));
        $signature = '';
        if ($alg === 'RS256') {
            openssl_sign($input, $signature, self::$keys[$key]['private'], OPENSSL_ALGO_SHA256);
        }
        return $input . '.' . self::b64($signature);
    }

    private static function cookieOf(TestResponse $response, ?array $old = null): ?array
    {
        foreach ($response->getList('set-cookie') as $line) {
            if (str_starts_with($line, 'tina4_session=')) {
                return ['Cookie' => explode(';', $line)[0]];
            }
        }
        return $old;
    }

    /** @return array{0: ?array, 1: string, 2: string} cookie, state, nonce */
    private function start(): array
    {
        $response = $this->client->get('/auth/login');
        parse_str((string)parse_url((string)$response->header('location'), PHP_URL_QUERY), $query);
        return [self::cookieOf($response), $query['state'], $query['nonce']];
    }

    /** @return array{0: TestResponse, 1: ?array} */
    private function signIn(?callable $token = null): array
    {
        [$cookie, $state, $nonce] = $this->start();
        $this->state['id_token'] = $token !== null ? $token($nonce) : self::sign($this->claims($nonce));
        $this->saveState();
        $response = $this->client->get("/auth/callback?code=abc&state={$state}", $cookie);
        return [$response, self::cookieOf($response, $cookie)];
    }

    private function storedRecords(): int
    {
        return count(array_filter(glob($this->sessions . '/*') ?: [],
            static fn (string $file): bool => is_file($file) && str_contains((string)file_get_contents($file), 'RT-SECRET-1')));
    }

    // ── the ID token is verified in the default (introspection) mode ─────────

    public function testIntrospectionModeAcceptsAProperlySignedIdToken(): void
    {
        [$response, $cookie] = $this->signIn();
        $this->assertSame(302, $response->status, $response->body);
        $this->assertSame(self::SUBJECT, $this->client->get('/me', $cookie)->json()['user']['subject']);
    }

    public static function refusedIdTokens(): array
    {
        return [
            'unsigned' => [fn (self $t) => fn ($n) => self::sign($t->claims($n), alg: 'none'), 'algorithm is not allowed'],
            'signed by an unpublished key' => [fn (self $t) => fn ($n) => self::sign($t->claims($n), 'k2'), 'signature is invalid'],
            'from another issuer' => [fn (self $t) => fn ($n) => self::sign($t->claims($n, ['iss' => 'https://issuer.invalid'])), 'issuer mismatch'],
            'for another audience' => [fn (self $t) => fn ($n) => self::sign($t->claims($n, ['aud' => 'another-app'])), 'audience mismatch'],
            'for another authorized party' => [fn (self $t) => fn ($n) => self::sign($t->claims($n, ['azp' => 'another-app'])), 'authorized party'],
            'long expired' => [fn (self $t) => fn ($n) => self::sign($t->claims($n, ['exp' => 1])), 'has expired'],
            'issued in the future' => [fn (self $t) => fn ($n) => self::sign($t->claims($n, ['iat' => time() + 600])), 'issued in the future'],
            'without iat' => [fn (self $t) => fn ($n) => self::sign($t->claims($n, ['iat' => null])), 'iat is missing or invalid'],
            'without a subject' => [fn (self $t) => fn ($n) => self::sign($t->claims($n, ['sub' => null])), 'no subject'],
            'for another subject' => [fn (self $t) => fn ($n) => self::sign($t->claims($n, ['sub' => 'someone-else'])), 'subject does not match'],
        ];
    }

    #[DataProvider('refusedIdTokens')]
    public function testIntrospectionModeRefusesAnIdToken(callable $make, string $error): void
    {
        [$response, $cookie] = $this->signIn($make($this));
        $this->assertSame(400, $response->status, $response->body);
        $this->assertStringContainsString($error, $response->json()['message'] ?? '');
        $this->assertSame(401, $this->client->get('/me', $cookie)->status);
    }

    public function testIntrospectionModeRefetchesTheKeySetForAnUnknownKid(): void
    {
        [$response] = $this->signIn();
        $this->assertSame(302, $response->status, $response->body);
        $this->assertSame(1, $this->jwksFetches());
        $this->state['keys'] = [self::$keys['k2']['jwk']];
        $this->saveState();
        [$response] = $this->signIn(fn ($n) => self::sign($this->claims($n), 'k2', 'k2'));
        $this->assertSame(302, $response->status, $response->body);
        $this->assertSame(2, $this->jwksFetches());
        [$response] = $this->signIn(fn ($n) => self::sign($this->claims($n), 'k2', 'k2'));
        $this->assertSame(302, $response->status, $response->body);
        $this->assertSame(2, $this->jwksFetches(), 'a known kid is served from the cache');
    }

    // ── the callback state ───────────────────────────────────────────────────

    public function testAWrongStateLeavesThePendingSignInInPlace(): void
    {
        [$cookie, $state, $nonce] = $this->start();
        $this->state['id_token'] = self::sign($this->claims($nonce));
        $this->saveState();
        $this->assertSame(400, $this->client->get('/auth/callback?code=abc&state=wrong-state', $cookie)->status);
        $right = $this->client->get("/auth/callback?code=abc&state={$state}", $cookie);
        $this->assertSame(302, $right->status, $right->body);
        $again = $this->client->get("/auth/callback?code=abc&state={$state}", self::cookieOf($right, $cookie));
        $this->assertSame(400, $again->status, 'a matching state is still single-use');
    }

    public static function unusualStates(): array
    {
        return ['non-ascii' => ['caf%C3%A9'], 'nul' => ['%00'], 'very long' => [str_repeat('a', 5000)]];
    }

    #[DataProvider('unusualStates')]
    public function testAnUnusualStateIsRefusedWith400(string $state): void
    {
        [$cookie] = $this->start();
        $response = $this->client->get("/auth/callback?code=abc&state={$state}", $cookie);
        $this->assertSame(400, $response->status, $response->body);
        $this->assertSame('SSO_CALLBACK_FAILED', $response->json()['error'] ?? null);
    }

    // ── a token and a live SSO session on one request: the token decides ────

    public function testAValidTokenDecidesTheIdentityOverALiveSsoSession(): void
    {
        [$response, $cookie] = $this->signIn();
        $this->assertSame(302, $response->status, $response->body);
        $other = Auth::getToken(['sub' => 'someone-else']);
        $me = $this->client->get('/me', $cookie + ['Authorization' => "Bearer {$other}"]);
        $this->assertSame(200, $me->status, $me->body);
        $this->assertSame('someone-else', $me->json()['user']['sub'] ?? null);
        $this->assertArrayNotHasKey('subject', $me->json()['user']);
        $this->assertSame(self::SUBJECT, $this->client->get('/me', $cookie)->json()['user']['subject']);
    }

    public function testAnInvalidTokenIsRefusedEvenWithALiveSsoSession(): void
    {
        [, $cookie] = $this->signIn();
        $me = $this->client->get('/me', $cookie + ['Authorization' => 'Bearer not-a-token']);
        $this->assertSame(401, $me->status, $me->body);
    }

    // ── sign-out ─────────────────────────────────────────────────────────────

    public function testSignOutSendsTheProviderAnAbsoluteReturnAddress(): void
    {
        [, $cookie] = $this->signIn();
        $response = $this->client->post('/auth/logout', [], null, $cookie);
        $this->assertSame(302, $response->status, $response->body);
        parse_str((string)parse_url((string)$response->header('location'), PHP_URL_QUERY), $query);
        $this->assertSame('http://127.0.0.1:7145/', $query['post_logout_redirect_uri'] ?? null);
    }

    public function testSignOutReturnAddressKeepsTheLocalPath(): void
    {
        [, $cookie] = $this->signIn();
        $response = $this->client->post('/auth/logout?return_to=/bye', [], null, $cookie);
        parse_str((string)parse_url((string)$response->header('location'), PHP_URL_QUERY), $query);
        $this->assertSame('http://127.0.0.1:7145/bye', $query['post_logout_redirect_uri'] ?? null);
    }

    public function testSignOutWorksAfterTheProviderTokenLifetime(): void
    {
        $this->state['expires_in'] = 2;
        $this->saveState();
        [$response, $cookie] = $this->signIn();
        $this->assertSame(302, $response->status, $response->body);
        $this->assertSame(200, $this->client->get('/me', $cookie)->status);
        $this->assertSame(1, $this->storedRecords());
        usleep(2_500_000);
        $this->assertSame(401, $this->client->get('/me', $cookie)->status);
        $response = $this->client->post('/auth/logout', [], null, $cookie);
        $this->assertSame(302, $response->status, $response->body);
        $this->assertSame(0, $this->storedRecords(), "the provider's tokens must leave the session store");
    }

    public function testSignOutWithoutASessionStillAnswers(): void
    {
        $response = $this->client->post('/auth/logout', []);
        $this->assertSame(302, $response->status, $response->body);
    }
}
