<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * Token handling, driven through the real dispatch (TestClient) wherever a
 * route is involved. The same rules hold in all four frameworks:
 *
 *   - TINA4_API_KEY sent as Bearer opens a secured route with no user attached;
 *     a role guard still refuses it.
 *   - A Bearer token that is presented and fails verification is a 401, even
 *     next to a valid session or a live SSO session. The body slot is the one
 *     carve-out (ADR-0079 s1.3): a body token that fails (an expired or invalid
 *     form token) is skipped, as if no body token had been sent.
 *   - Every token the framework mints carries exp; a lifetime of 0 means the
 *     configured default, and a negative one falls back to it.
 *   - One lifetime rule for every helper: the argument (minutes), else
 *     TINA4_TOKEN_EXPIRES_IN, else TINA4_TOKEN_LIMIT, else 60. A setting that is
 *     not a positive whole number falls back to 60.
 *   - Only a JSON object is a token payload.
 *   - The FreshToken the gate returns for a body token never outlives the
 *     token that was presented.
 *   - The Bearer scheme is matched without regard to case or extra blanks.
 *   - RS256 with one configured private key verifies the tokens it signs.
 *   - A payload that cannot be JSON-encoded throws when minting.
 *   - A malformed stored password hash is refused, never thrown.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Auth;
use Tina4\Frond;
use Tina4\Router;
use Tina4\TestClient;

class TokenHandlingTest extends TestCase
{
    private const SECRET = 'token-handling-secret-0123456789abcdef';
    private const API_KEY = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
    private const ENV_NAMES = ['TINA4_SECRET', 'TINA4_API_KEY', 'TINA4_TOKEN_LIMIT', 'TINA4_TOKEN_EXPIRES_IN', 'TINA4_JWT_ALGORITHM'];

    /** @var array<string, string|false> Values to put back, so later test files see the env they expect. */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        foreach (self::ENV_NAMES as $name) {
            $this->savedEnv[$name] = getenv($name);
        }
        Router::clear();
        putenv('TINA4_SECRET=' . self::SECRET);
        putenv('TINA4_API_KEY=' . self::API_KEY);
        putenv('TINA4_TOKEN_LIMIT');
        putenv('TINA4_TOKEN_EXPIRES_IN');
        putenv('TINA4_JWT_ALGORITHM');
        $echo = fn($request, $response) => $response->json(['user' => $request->user ?? null]);
        Router::get('/tok/secure', $echo)->secure();
        Router::post('/tok/write', $echo);
        Router::get('/tok/admin', $echo)->secure()->role('admin');
        Router::get('/tok/login', function ($request, $response) {
            $request->session->set('token', Auth::getToken(['sub' => 'u1']));
            return $response->json(['ok' => true]);
        });
        Router::get('/tok/sso-login', function ($request, $response) {
            // A live provider-verified identity, as the SSO callback stores it.
            $request->session->set('_tina4_sso', ['identity' => ['issuer' => 'https://id.test', 'subject' => 's1'], 'expires_at' => 0]);
            return $response->json(['ok' => true]);
        });
    }

    private static function sessionCookie(TestClient $client, string $path = '/tok/login'): string
    {
        return explode(';', $client->get($path)->getList('set-cookie')[0])[0];
    }

    private static function expiredFormToken(): string
    {
        $b64 = static fn(string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $input = $b64('{"alg":"HS256","typ":"JWT"}') . '.'
            . $b64(json_encode(['type' => 'form', 'nonce' => 'n', 'iat' => time() - 3600, 'exp' => time() - 3540]));
        return $input . '.' . $b64(hash_hmac('sha256', $input, self::SECRET, true));
    }

    protected function tearDown(): void
    {
        Router::clear();
        foreach ($this->savedEnv as $name => $value) {
            putenv($value === false ? $name : "$name=$value");
        }
    }

    private static function claims(string $token): mixed
    {
        return json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);
    }

    private static function lifetime(string $token): ?int
    {
        $c = self::claims($token);
        return isset($c['exp']) ? $c['exp'] - $c['iat'] : null;
    }

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private static function sign(string $payloadJson): string
    {
        $input = self::b64('{"alg":"HS256","typ":"JWT"}') . '.' . self::b64($payloadJson);
        return $input . '.' . self::b64(hash_hmac('sha256', $input, self::SECRET, true));
    }

    private static function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer ' . $token];
    }

    private static function formTokenFromTemplate(): string
    {
        return (new Frond())->renderString('{{ form_token_value() }}', []);
    }

    // ── API key as Bearer ──────────────────────────────────────────

    public function testApiKeyAsBearerOpensASecuredRouteWithNoUser(): void
    {
        $client = new TestClient();
        $r = $client->get('/tok/secure', headers: self::bearer(self::API_KEY));
        $this->assertSame(200, $r->status);
        $this->assertSame(['user' => null], json_decode($r->body, true));
        $this->assertSame(200, $client->post('/tok/write', json: [], headers: self::bearer(self::API_KEY))->status);
    }

    public function testApiKeyAsBearerIsForbiddenOnARoleGuardedRoute(): void
    {
        $this->assertSame(403, (new TestClient())->get('/tok/admin', headers: self::bearer(self::API_KEY))->status);
    }

    public function testAWrongApiKeyIsStill401(): void
    {
        $this->assertSame(401, (new TestClient())->get('/tok/secure', headers: self::bearer(str_repeat('B', 40)))->status);
    }

    public function testApiKeyIsNotAcceptedFromTheBodyField(): void
    {
        $this->assertSame(401, (new TestClient())->post('/tok/write', json: ['formToken' => self::API_KEY])->status);
    }

    // ── A failed Bearer is a 401; a failed body token is skipped ───

    public function testInvalidBearerIs401EvenWithAValidSession(): void
    {
        $client = new TestClient();
        $cookie = self::sessionCookie($client);
        $this->assertSame(200, $client->post('/tok/write', json: [], headers: ['Cookie' => $cookie])->status);
        $this->assertSame(401, $client->post('/tok/write', json: [], headers: self::bearer('not-a-token') + ['Cookie' => $cookie])->status);
    }

    public function testInvalidBearerIs401EvenWithALiveSsoSession(): void
    {
        $client = new TestClient();
        $cookie = self::sessionCookie($client, '/tok/sso-login');
        $this->assertSame(200, $client->post('/tok/write', json: [], headers: ['Cookie' => $cookie])->status);
        $this->assertSame(401, $client->post('/tok/write', json: [], headers: self::bearer('not-a-token') + ['Cookie' => $cookie])->status);
    }

    public function testExpiredFormTokenInTheBodyFallsThroughToTheSession(): void
    {
        $client = new TestClient();
        $cookie = self::sessionCookie($client);
        $token = self::expiredFormToken();
        $this->assertNull(Auth::validToken($token));
        $this->assertSame(200, $client->post('/tok/write', json: ['formToken' => $token], headers: ['Cookie' => $cookie])->status);
    }

    public function testInvalidBodyTokenFallsThroughToTheSession(): void
    {
        $client = new TestClient();
        $cookie = self::sessionCookie($client);
        $this->assertSame(200, $client->post('/tok/write', json: ['formToken' => 'not-a-token'], headers: ['Cookie' => $cookie])->status);
    }

    public function testInvalidBodyTokenAloneIsStill401(): void
    {
        $this->assertSame(401, (new TestClient())->post('/tok/write', json: ['formToken' => 'not-a-token'])->status);
    }

    // ── Every minted token expires ─────────────────────────────────

    public static function nonPositiveLifetimes(): array
    {
        return [[0], [-1]];
    }

    #[DataProvider('nonPositiveLifetimes')]
    public function testLifetimeOfZeroOrLessMeansTheConfiguredDefault(int $lifetime): void
    {
        $token = Auth::getToken(['sub' => 'u1'], null, $lifetime);
        $this->assertSame(3600, self::lifetime($token));
        $this->assertSame(200, (new TestClient())->get('/tok/secure', headers: self::bearer($token))->status);
        putenv('TINA4_TOKEN_EXPIRES_IN=5');
        $this->assertSame(300, self::lifetime(Auth::getToken(['sub' => 'u1'], null, $lifetime)));
        $this->assertSame(300, self::lifetime(Auth::getToken(['sub' => 'u1'], $lifetime)));
        $this->assertSame(300, self::lifetime(Auth::refreshToken(Auth::getToken(['sub' => 'u1']), $lifetime)));
    }

    public static function badLifetimeSettings(): array
    {
        return [['0'], ['-5'], ['abc'], ['1.5'], ['5x']];
    }

    #[DataProvider('badLifetimeSettings')]
    public function testALifetimeSettingThatIsNotAPositiveNumberFallsBackTo60(string $value): void
    {
        putenv("TINA4_TOKEN_LIMIT=$value");
        $this->assertSame(3600, self::lifetime(Auth::getToken(['sub' => 'u1'])));
        $this->assertSame(3600, self::lifetime(self::formTokenFromTemplate()));
    }

    // ── One lifetime rule for every helper ─────────────────────────

    public static function lifetimeSettingNames(): array
    {
        return [['TINA4_TOKEN_EXPIRES_IN'], ['TINA4_TOKEN_LIMIT']];
    }

    #[DataProvider('lifetimeSettingNames')]
    public function testEveryMintHelperHonoursTheLifetimeSetting(string $name): void
    {
        putenv("$name=5");
        $p = ['sub' => 'u1'];
        $this->assertSame(300, self::lifetime(Auth::getToken($p)));
        $this->assertSame(300, self::lifetime(Auth::getToken($p, self::SECRET)));
        $this->assertSame(300, self::lifetime(Auth::refreshToken(Auth::getToken($p))));
        $this->assertSame(300, self::lifetime(self::formTokenFromTemplate()));
    }

    public function testExpiresInWinsOverTokenLimit(): void
    {
        putenv('TINA4_TOKEN_EXPIRES_IN=5');
        putenv('TINA4_TOKEN_LIMIT=7');
        $this->assertSame(300, self::lifetime(Auth::getToken(['sub' => 'u1'])));
    }

    public function testAnExplicitLifetimeStillWins(): void
    {
        putenv('TINA4_TOKEN_EXPIRES_IN=5');
        $this->assertSame(120, self::lifetime(Auth::getToken(['sub' => 'u1'], null, 2)));
        $this->assertSame(120, self::lifetime(Auth::getToken(['sub' => 'u1'], 2)));
        $this->assertSame(120, self::lifetime(Auth::refreshToken(Auth::getToken(['sub' => 'u1']), 2)));
    }

    // ── Only a JSON object is a payload ────────────────────────────

    public static function nonObjectPayloads(): array
    {
        return [['[1,2]'], ['[]'], ['"x"'], ['5'], ['null'], ['true']];
    }

    #[DataProvider('nonObjectPayloads')]
    public function testAPayloadThatIsNotAnObjectIsRefused(string $payloadJson): void
    {
        $token = self::sign($payloadJson);
        $this->assertNull(Auth::validToken($token));
        $this->assertNull(Auth::refreshToken($token));
        $this->assertSame(401, (new TestClient())->get('/tok/secure', headers: self::bearer($token))->status);
    }

    public function testAnObjectPayloadStillVerifies(): void
    {
        $this->assertSame(['sub' => 'u1'], Auth::validToken(self::sign('{"sub":"u1"}')));
    }

    // ── FreshToken never outlives the presented token ──────────────

    public function testFreshTokenKeepsTheExpiryOfTheTokenItReplaces(): void
    {
        $token = Auth::getToken(['sub' => 'u1', 'role' => 'admin'], null, 1);
        $originalExp = self::claims($token)['exp'];
        $client = new TestClient();
        for ($i = 0; $i < 3; $i++) {
            $r = $client->post('/tok/write', json: ['formToken' => $token]);
            $this->assertSame(200, $r->status);
            $token = $r->header('FreshToken');
            $this->assertNotEmpty($token);
            $this->assertLessThanOrEqual($originalExp, self::claims($token)['exp']);
        }
    }

    // ── Bearer scheme ──────────────────────────────────────────────

    public static function schemes(): array
    {
        return [['Bearer '], ['bearer '], ['BEARER '], ['Bearer  '], ["bearer\t"]];
    }

    #[DataProvider('schemes')]
    public function testBearerSchemeIsMatchedWithoutRegardToCaseOrBlanks(string $scheme): void
    {
        $token = Auth::getToken(['sub' => 'u1']);
        $this->assertSame(200, (new TestClient())->get('/tok/secure', headers: ['Authorization' => $scheme . $token . ' '])->status);
        $this->assertNotNull(Auth::authenticateRequest(['Authorization' => $scheme . $token]));
        $request = \Tina4\Request::create(method: 'GET', path: '/x', headers: ['authorization' => $scheme . $token]);
        $this->assertSame($token, $request->bearerToken());
        $this->assertNotNull((Auth::middleware())($request));
    }

    // ── RS256 with one key ─────────────────────────────────────────

    public function testRs256WithOnePrivateKeyVerifiesItsOwnTokens(): void
    {
        if (!function_exists('openssl_pkey_new')) {
            $this->markTestSkipped('ext-openssl is not available');
        }
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key === false) {
            $this->markTestSkipped('this machine cannot generate an RSA key: ' . openssl_error_string());
        }
        openssl_pkey_export($key, $privatePem);
        $publicPem = openssl_pkey_get_details($key)['key'];
        putenv('TINA4_JWT_ALGORITHM=RS256');
        putenv('TINA4_SECRET=' . $privatePem);

        $token = Auth::getToken(['sub' => 'u1']);
        $this->assertSame('u1', Auth::validToken($token)['sub'] ?? null);
        $this->assertSame('u1', Auth::validToken($token, $publicPem)['sub'] ?? null);
        $this->assertSame(200, (new TestClient())->get('/tok/secure', headers: self::bearer($token))->status);

        // A different key pair still refuses it.
        $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($other, $otherPem);
        $this->assertNull(Auth::validToken($token, $otherPem));
    }

    // ── Minting an unencodable payload ─────────────────────────────

    public function testAPayloadThatCannotBeEncodedThrowsWhenMinting(): void
    {
        $this->expectException(\JsonException::class);
        Auth::getToken(['sub' => 'u1', 'name' => "Caf\xE9 owner"]);
    }

    // ── Malformed stored password hash ─────────────────────────────

    public static function malformedIterations(): array
    {
        return [['0'], ['-5'], ['abc'], [''], ['1000x'], [' 1000'], ['+1000'], ['1e3']];
    }

    #[DataProvider('malformedIterations')]
    public function testAMalformedStoredHashIsRefusedWithoutThrowing(string $iterations): void
    {
        $salt = 'aabbccddeeff00112233445566778899';
        $good = Auth::hashPassword('secret123', $salt, 1000);
        $tail = explode('$', $good)[3];
        $this->assertTrue(Auth::checkPassword('secret123', $good));
        $this->assertFalse(Auth::checkPassword('secret123', "pbkdf2_sha256\${$iterations}\${$salt}\${$tail}"));
    }

    public function testEmptySaltOrHashIsRefused(): void
    {
        $this->assertFalse(Auth::checkPassword('secret123', 'pbkdf2_sha256$1000$$abc'));
        $this->assertFalse(Auth::checkPassword('secret123', 'pbkdf2_sha256$1000$salt$'));
    }
}
