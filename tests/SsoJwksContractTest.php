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
use Tina4\Session;
use Tina4\Sso;
use Tina4\SsoError;

/**
 * ADR-0114: SSO verifies the ID token against the provider's JWKS (tina4-nodejs#230).
 *
 * Runs tests/fixtures/sso_jwks_contract.json, the same executable fixture the other
 * three frameworks run. NO DOUBLES: real RSA and EC keys are generated with
 * ext-openssl, the discovery document, JWKS, token and UserInfo endpoints are
 * served by a real `php -S` process (tests/fixtures/sso_jwks_provider.php) on a
 * loopback socket, every token carries a real signature, and the Tina4 Session is
 * a real file Session.
 *
 * Sso delegates the verification to Tina4\JwksVerifier, so this suite is that
 * class's test: every case below runs through JwksVerifier::verify().
 */
final class SsoJwksContractTest extends TestCase
{
    /**
     * Every fixture case this suite runs, by name. Pinned here so the contract
     * audit finds each name in this file, and so a case added to (or dropped from)
     * the fixture fails this suite instead of silently going unrun.
     */
    private const CASE_NAMES = [
        'jwks mode needs no client secret or introspection endpoint',
        'discovery without jwks uri fails',
        'negative clock skew fails configuration',
        'negative jwks max age fails configuration',
        'rs256 token from a published key is accepted',
        'es256 token from a published key is accepted',
        'token naming an unpublished kid is rejected',
        'token without a kid is accepted when exactly one published key fits',
        'token without a kid is rejected when several published keys fit',
        'published key without a kid verifies a token without a kid',
        'tampered payload is rejected',
        'token signed by an unpublished key under a published kid is rejected',
        'encryption key cannot verify a token',
        'key published for another algorithm cannot verify a token',
        'alg none is rejected',
        'hs256 signed with the public key is rejected',
        'token without a subject is rejected',
        'wrong issuer is rejected',
        'wrong audience is rejected',
        'audience list containing the client is accepted',
        'authorized party mismatch is rejected',
        'token expired beyond the clock skew is rejected',
        'token expired within the clock skew is accepted',
        'token not yet valid is rejected',
        'token without exp is rejected',
        'token with a non numeric exp is rejected',
        'nonce mismatch is rejected',
        'userinfo for another subject is rejected',
        'key rotation refetches once and then serves from the cache',
        'unknown kid refetches at most once',
        'a removed key stops verifying once the cache is older than the max age',
        'refresh with a new id token updates the identity',
        'refresh id token for another subject clears sso',
        'refresh with a forged id token clears sso',
        'refresh without an id token keeps the identity',
        'introspection userinfo for the same subject is merged',
        'introspection userinfo for another subject is rejected',
        'introspection without a subject takes the userinfo subject',
        'introspection refresh with userinfo for another subject clears sso',
    ];
    private const PYTHON_ONLY = ['jwks without cryptography fails configuration'];

    private static ?array $contract = null;
    /** @var array<string, array{private: OpenSSLAsymmetricKey, pem: string, jwk: array}> */
    private static array $keys = [];
    private static ?TestServer $server = null;
    private static string $stateDir = '';
    private array $state = [];

    private static function contract(): array
    {
        return self::$contract ??= json_decode(
            (string)file_get_contents(__DIR__ . '/fixtures/sso_jwks_contract.json'), true, 512, JSON_THROW_ON_ERROR
        );
    }

    private static function cases(string $invariant): array
    {
        foreach (self::contract()['invariants'] as $inv) {
            if ($inv['id'] === $invariant) {
                return $inv['cases'];
            }
        }
        throw new LogicException("no invariant {$invariant}");
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function setUpBeforeClass(): void
    {
        foreach (self::contract()['keys'] as $name => $spec) {
            if ($spec['kty'] === 'RSA') {
                $private = openssl_pkey_new(['private_key_bits' => $spec['bits'], 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
                $details = openssl_pkey_get_details($private);
                $jwk = ['kty' => 'RSA', 'n' => self::b64($details['rsa']['n']), 'e' => self::b64($details['rsa']['e'])];
            } else {
                $private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
                $details = openssl_pkey_get_details($private);
                $jwk = ['kty' => 'EC', 'crv' => 'P-256',
                    'x' => self::b64(str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)),
                    'y' => self::b64(str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT))];
            }
            self::$keys[$name] = ['private' => $private, 'pem' => $details['key'], 'jwk' => array_replace($jwk, $spec['jwk'])];
        }
        self::$server = TestServer::start(__DIR__ . '/fixtures/sso_jwks_provider.php');
        // The router finds its state by its own port, so no environment is passed.
        self::$stateDir = sys_get_temp_dir() . '/tina4-sso-jwks-provider-' . parse_url(self::$server->base(), PHP_URL_PORT);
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

    protected function setUp(): void
    {
        putenv('TINA4_SSO_CLIENT_SECRET');
        putenv('TINA4_SSO_CLOCK_SKEW');
        putenv('TINA4_SSO_JWKS_MAX_AGE');
        unset($_ENV['TINA4_SSO_CLIENT_SECRET'], $_ENV['TINA4_SSO_CLOCK_SKEW'], $_ENV['TINA4_SSO_JWKS_MAX_AGE']);
        @unlink(self::$stateDir . '/fetches');
        $published = array_keys(array_filter(self::contract()['keys'], static fn(array $spec): bool => $spec['published']));
        $this->state = ['issuer' => self::$server->base(), 'with_jwks_uri' => true, 'keys' => [],
            'id_token' => null, 'userinfo' => self::contract()['userinfo'], 'introspection' => null];
        $this->publish($published);
    }

    private function publish(array $names): void
    {
        $this->state['keys'] = array_map(static fn(string $name): array => self::$keys[$name]['jwk'], $names);
        $this->saveState();
    }

    private function saveState(): void
    {
        file_put_contents(self::$stateDir . '/state.json', json_encode($this->state, JSON_UNESCAPED_SLASHES));
    }

    private function jwksFetches(): int
    {
        return is_file(self::$stateDir . '/fetches') ? (int)file_get_contents(self::$stateDir . '/fetches') : 0;
    }

    private function issuer(): string
    {
        return self::$server->base();
    }

    /** A fresh Sso for a case: jwks by default, introspection (with its secret) when the case says so. */
    private function makeSso(array $overrides = [], array $case = []): Sso
    {
        $config = self::contract()['configuration'];
        $options = ['verify' => $case['verify'] ?? $config['verify'], 'claim_map' => $config['claim_map']];
        if ($options['verify'] === 'introspection') {
            $options['client_secret'] = 'tina4-secret';
            $response = array_diff_key(self::contract()['introspection_response'], array_flip($case['remove_introspection'] ?? []));
            $this->state['introspection'] = array_map(fn (mixed $value): mixed => $this->resolve($value, null), $response);
            $this->saveState();
        }
        if (isset($case['options']['jwks_max_age'])) {
            $options['jwks_max_age'] = $case['options']['jwks_max_age'];
        }
        return new Sso(array_replace([
            'issuer' => $this->issuer(), 'client_id' => $config['client_id'], 'redirect_uri' => $config['redirect_uri'],
        ], $options, $overrides));
    }

    private function resolve(mixed $value, ?string $nonce): mixed
    {
        if (is_array($value)) {
            return array_map(fn(mixed $item): mixed => $this->resolve($item, $nonce), $value);
        }
        if (!is_string($value)) {
            return $value;
        }
        return match (true) {
            $value === '$issuer' => $this->issuer(),
            $value === '$client_id' => self::contract()['configuration']['client_id'],
            $value === '$nonce' => $nonce,
            str_starts_with($value, '$now') => time() + (int)substr($value, 4),
            default => $value,
        };
    }

    /** A JWS ES256 signature is raw r||s; OpenSSL produces DER. Decode it (test side). */
    private static function derToRaw(string $der): string
    {
        $offset = 2;
        $parts = [];
        for ($i = 0; $i < 2; $i++) {
            $length = ord($der[$offset + 1]);
            $parts[] = str_pad(ltrim(substr($der, $offset + 2, $length), "\0"), 32, "\0", STR_PAD_LEFT);
            $offset += 2 + $length;
        }
        return $parts[0] . $parts[1];
    }

    /** Build and REALLY sign an ID token from a fixture token spec. */
    private function makeToken(array $spec, ?string $nonce): string
    {
        $claims = array_replace(self::contract()['base_claims'], $spec['claims'] ?? []);
        foreach ($spec['remove'] ?? [] as $name) {
            unset($claims[$name]);
        }
        $claims = array_map(fn(mixed $value): mixed => $this->resolve($value, $nonce), $claims);
        $header = ['alg' => $spec['alg'], 'typ' => 'JWT'];
        if (($spec['kid'] ?? null) !== null) {
            $header['kid'] = $spec['kid'];
        }
        $input = self::b64(json_encode($header, JSON_UNESCAPED_SLASHES)) . '.' . self::b64(json_encode($claims, JSON_UNESCAPED_SLASHES));
        $signature = '';
        if ($spec['alg'] === 'RS256' || $spec['alg'] === 'ES256') {
            openssl_sign($input, $signature, self::$keys[$spec['key']]['private'], OPENSSL_ALGO_SHA256);
            if ($spec['alg'] === 'ES256') {
                $signature = self::derToRaw($signature);
            }
        } elseif ($spec['alg'] === 'HS256') {
            $signature = hash_hmac('sha256', $input, self::$keys[$spec['hmac_secret_from']]['pem'], true);
        }
        if (($spec['tamper'] ?? null) === 'payload') {
            $input = explode('.', $input)[0] . '.' . self::b64(json_encode(array_replace($claims, ['sub' => 'attacker']), JSON_UNESCAPED_SLASHES));
        }
        return $input . '.' . self::b64($signature);
    }

    private static function realSession(): Session
    {
        $session = new Session('file', ['path' => sys_get_temp_dir() . '/tina4-sso-jwks-session-' . bin2hex(random_bytes(6))]);
        $session->start();
        return $session;
    }

    /** login() then callback() through the real provider; returns [result|SsoError, session]. */
    private function signIn(Sso $sso, array $spec, ?array $userinfo = null): array
    {
        $session = self::realSession();
        parse_str((string)parse_url($sso->login($session, '/dashboard'), PHP_URL_QUERY), $query);
        $this->state['id_token'] = $this->makeToken($spec, $query['nonce']);
        $this->state['userinfo'] = array_replace(self::contract()['userinfo'], $userinfo ?? []);
        $this->saveState();
        try {
            return [$sso->callback($session, ['state' => $query['state'], 'code' => 'code-1']), $session];
        } catch (SsoError $error) {
            return [$error, $session];
        }
    }

    private function expectOutcome(Sso $sso, array $step, ?array $userinfo = null): Session
    {
        if (isset($step['publish'])) {
            $this->publish($step['publish']);
        }
        [$result, $session] = $this->signIn($sso, $step['token'], $userinfo);
        if ($step['expect'] === 'accept') {
            $this->assertIsArray($result, $result instanceof Throwable ? $result->getMessage() : '');
            $this->assertSame($this->issuer(), $result['identity']['issuer']);
            foreach (self::contract()['accepted_identity'] as $key => $value) {
                $this->assertSame($value, $result['identity'][$key], $key);
            }
            $this->assertSame($result['identity'], $session->get(Sso::SESSION_KEY)['identity']);
            return $session;
        }
        $this->assertInstanceOf(SsoError::class, $result, "expected SsoError ({$step['error']})");
        $this->assertStringContainsString($step['error'], $result->getMessage());
        $this->assertNull($session->get(Sso::SESSION_KEY), 'a rejected token must create no identity');
        return $session;
    }

    public function testFixtureCasesAreTheOnesThisSuiteRuns(): void
    {
        $this->assertSame('ADR-0114', self::contract()['adr']);
        $names = [];
        foreach (self::contract()['invariants'] as $inv) {
            foreach ($inv['cases'] as $case) {
                if (!in_array($case['name'], self::PYTHON_ONLY, true)) {
                    $names[] = $case['name'];
                }
            }
        }
        $this->assertSame(self::CASE_NAMES, $names);
    }

    public function testJwksModeNeedsNoClientSecretOrIntrospectionEndpoint(): void
    {
        $sso = $this->makeSso();
        $this->assertNull($sso->clientSecret);
        $metadata = $sso->discover();
        $this->assertArrayNotHasKey('introspection_endpoint', $metadata);
        $this->assertNotEmpty($metadata['jwks_uri']);
        $this->expectOutcome($sso, self::cases('id-token-signature-verifies-against-published-keys')[0]);
    }

    public function testDiscoveryWithoutJwksUriFails(): void
    {
        $this->state['with_jwks_uri'] = false;
        $this->saveState();
        $this->expectException(SsoError::class);
        $this->expectExceptionMessage('jwks_uri');
        $this->makeSso()->discover();
    }

    public function testNegativeClockSkewFailsConfiguration(): void
    {
        $this->assertSame(self::contract()['configuration']['clock_skew'], $this->makeSso()->clockSkew);
        $this->expectException(SsoError::class);
        $this->expectExceptionMessage('TINA4_SSO_CLOCK_SKEW');
        $this->makeSso(['clock_skew' => -1]);
    }

    public function testNegativeJwksMaxAgeFailsConfiguration(): void
    {
        $this->assertSame(self::contract()['configuration']['jwks_max_age'], $this->makeSso()->jwksMaxAge);
        $this->expectException(SsoError::class);
        $this->expectExceptionMessage('TINA4_SSO_JWKS_MAX_AGE');
        $this->makeSso(['jwks_max_age' => -1]);
    }

    public static function tokenCases(): array
    {
        $cases = [];
        foreach (['id-token-signature-verifies-against-published-keys', 'id-token-algorithm-is-pinned', 'id-token-claims-are-strict',
            'userinfo-subject-must-match-the-verified-token'] as $id) {
            foreach (self::cases($id) as $case) {
                if (!isset($case['refresh_userinfo'])) {
                    $cases[$case['name']] = [$case];
                }
            }
        }
        return $cases;
    }

    #[DataProvider('tokenCases')]
    public function testTokenCase(array $case): void
    {
        $this->expectOutcome($this->makeSso([], $case), $case, $case['userinfo'] ?? null);
    }

    public static function introspectionRefreshCases(): array
    {
        $cases = [];
        foreach (self::cases('userinfo-subject-must-match-the-verified-token') as $case) {
            if (isset($case['refresh_userinfo'])) {
                $cases[$case['name']] = [$case];
            }
        }
        return $cases;
    }

    #[DataProvider('introspectionRefreshCases')]
    public function testIntrospectionRefreshCase(array $case): void
    {
        $sso = $this->makeSso([], $case);
        $session = $this->expectOutcome($sso, array_replace($case, ['expect' => 'accept']));
        $this->state['userinfo'] = array_replace(self::contract()['userinfo'], $case['refresh_userinfo']);
        $this->saveState();
        try {
            $sso->refresh($session);
            $this->fail('refresh should have failed: ' . $case['error']);
        } catch (SsoError $error) {
            $this->assertStringContainsString($case['error'], $error->getMessage());
        }
        $this->assertNull($session->get(Sso::SESSION_KEY), 'a failed refresh must clear SSO');
    }

    public static function cacheCases(): array
    {
        $cases = [];
        foreach (self::cases('jwks-cache-refetches-sparingly-and-expires') as $case) {
            $cases[$case['name']] = [$case];
        }
        return $cases;
    }

    #[DataProvider('cacheCases')]
    public function testJwksCacheAndRefetch(array $case): void
    {
        $sso = $this->makeSso([], $case);
        foreach ($case['steps'] as $step) {
            if (isset($step['publish'])) {
                $this->publish($step['publish']);
                continue;
            }
            if (isset($step['sleep_seconds'])) {
                usleep((int)($step['sleep_seconds'] * 1_000_000)); // real wall-clock time: the max age is real time
                continue;
            }
            $this->expectOutcome($sso, $step);
            $this->assertSame($step['jwks_fetches'], $this->jwksFetches(), json_encode($step));
        }
    }

    public static function refreshCases(): array
    {
        $cases = [];
        foreach (self::cases('refresh-verifies-a-returned-id-token') as $case) {
            $cases[$case['name']] = [$case];
        }
        return $cases;
    }

    #[DataProvider('refreshCases')]
    public function testRefreshCase(array $case): void
    {
        $sso = $this->makeSso();
        $session = $this->expectOutcome($sso, self::cases('id-token-signature-verifies-against-published-keys')[0]);
        $this->state['id_token'] = $case['refresh_token'] === null ? null : $this->makeToken($case['refresh_token'], null);
        $this->saveState();
        if ($case['expect'] === 'accept') {
            $identity = $sso->refresh($session);
            $this->assertSame($case['expect_roles'], $identity['roles']);
            $this->assertSame($case['expect_roles'], $session->get(Sso::SESSION_KEY)['identity']['roles']);
            $this->assertSame('opaque-access-token', $session->get(Sso::SESSION_KEY)['access_token']);
            return;
        }
        try {
            $sso->refresh($session);
            $this->fail('refresh should have failed: ' . $case['error']);
        } catch (SsoError $error) {
            $this->assertStringContainsString($case['error'], $error->getMessage());
        }
        $this->assertNull($session->get(Sso::SESSION_KEY), 'a failed refresh must clear SSO');
    }
}
