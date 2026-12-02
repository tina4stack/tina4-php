<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


namespace Tina4;

/** Provider-neutral, configuration-first OpenID Connect SSO. */
class Sso
{
    public const PENDING_KEY = '_tina4_sso_pending';
    public const SESSION_KEY = '_tina4_sso';
    private array $metadata = [];
    public readonly string $issuer;
    public readonly string $clientId;
    public readonly ?string $clientSecret;
    public readonly string $redirectUri;
    public readonly array $scopes;
    public readonly string $verify;
    public readonly ?string $postLogoutRedirectUri;
    public readonly array $claimMap;
    /** Seconds of leeway on ID-token exp/nbf in jwks mode (TINA4_SSO_CLOCK_SKEW, default 60). */
    public readonly int $clockSkew;
    private static bool $mounted = false;

    /**
     * ADR-0114: jwks mode verifies the ID token locally. Only these algorithms are
     * accepted, each pinned to the key type (and curve) that may verify it. none,
     * HS* and everything else are refused before any key is touched.
     */
    private const JWKS_ALGORITHMS = ['RS256' => ['RSA', null], 'ES256' => ['EC', 'P-256']];

    /** At most one unknown-kid JWKS refetch per window (seconds): invented kids never become a fetch per request. */
    private const JWKS_REFETCH_COOLDOWN = 60;

    /** @var array<string, array>|null published JWKs by kid, replaced on every fetch */
    private ?array $jwks = null;
    private ?float $jwksRefetchedAt = null;

    public function __construct(array $options = [])
    {
        $this->issuer = rtrim((string)($options['issuer'] ?? DotEnv::getEnv('TINA4_SSO_ISSUER', '')), '/');
        $this->clientId = (string)($options['client_id'] ?? DotEnv::getEnv('TINA4_SSO_CLIENT_ID', ''));
        $this->clientSecret = $options['client_secret'] ?? DotEnv::getEnv('TINA4_SSO_CLIENT_SECRET');
        $this->redirectUri = (string)($options['redirect_uri'] ?? DotEnv::getEnv('TINA4_SSO_REDIRECT_URI', ''));
        $this->scopes = $options['scopes'] ?? $this->jsonEnv('TINA4_SSO_SCOPES', ['openid', 'profile', 'email']);
        $this->verify = strtolower((string)($options['verify'] ?? DotEnv::getEnv('TINA4_SSO_VERIFY', 'introspection')));
        $this->postLogoutRedirectUri = $options['post_logout_redirect_uri'] ?? DotEnv::getEnv('TINA4_SSO_POST_LOGOUT_REDIRECT_URI');
        $this->claimMap = $options['claim_map'] ?? $this->jsonEnv('TINA4_SSO_CLAIM_MAP', []);
        $this->clockSkew = self::clockSkew($options['clock_skew'] ?? DotEnv::getEnv('TINA4_SSO_CLOCK_SKEW', 60));
        $this->validateConfig();
    }

    /** TINA4_SSO_CLOCK_SKEW: a non-negative integer number of seconds. */
    private static function clockSkew(mixed $raw): int
    {
        if (is_string($raw) && preg_match('/^\s*\d+\s*$/', $raw)) {
            $raw = (int)trim($raw);
        }
        if (!is_int($raw) || $raw < 0) {
            throw new SsoError('TINA4_SSO_CLOCK_SKEW must be a non-negative integer');
        }
        return $raw;
    }

    public static function fromIssuer(array $options = []): self
    {
        $value = new self($options);
        $value->discover();
        return $value;
    }

    public static function configured(): bool
    {
        foreach (['TINA4_SSO_ISSUER', 'TINA4_SSO_CLIENT_ID', 'TINA4_SSO_REDIRECT_URI'] as $key) {
            if (!DotEnv::getEnv($key)) {
                return false;
            }
        }
        return true;
    }

    private function jsonEnv(string $name, mixed $fallback): mixed
    {
        $raw = DotEnv::getEnv($name);
        if ($raw === null || $raw === '') {
            return $fallback;
        }
        try {
            return json_decode((string)$raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new SsoError("{$name} must be valid JSON", 0, $e);
        }
    }

    private static function secureUrl(string $value, string $name): void
    {
        $parts = parse_url($value);
        $scheme = $parts['scheme'] ?? '';
        $host = $parts['host'] ?? '';
        if ($scheme === '' || $host === '') {
            throw new SsoError("{$name} must be an absolute URL");
        }
        $loopback = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if ($scheme !== 'https' && !($scheme === 'http' && $loopback)) {
            throw new SsoError("{$name} must use HTTPS except on loopback");
        }
    }

    private function validateConfig(): void
    {
        if ($this->issuer === '' || $this->clientId === '' || $this->redirectUri === '') {
            throw new SsoError('TINA4_SSO_ISSUER, TINA4_SSO_CLIENT_ID and TINA4_SSO_REDIRECT_URI are required');
        }
        self::secureUrl($this->issuer, 'issuer');
        self::secureUrl($this->redirectUri, 'redirect URI');
        if (!in_array($this->verify, ['introspection', 'jwks'], true)) {
            throw new SsoError('TINA4_SSO_VERIFY must be introspection or jwks');
        }
        if ($this->verify === 'jwks' && !function_exists('openssl_verify')) {
            throw new SsoError('jwks verification needs the openssl extension (ext-openssl). '
                . 'Enable it, or keep TINA4_SSO_VERIFY=introspection, which needs no extension.');
        }
        if ($this->verify === 'introspection' && empty($this->clientSecret)) {
            throw new SsoError('introspection verification requires TINA4_SSO_CLIENT_SECRET');
        }
        if (!in_array('openid', $this->scopes, true)) {
            throw new SsoError('TINA4_SSO_SCOPES must be a list containing openid');
        }
    }

    private function requestJson(string $url, ?array $form = null, ?string $bearer = null, bool $basic = false): array
    {
        $headers = ['Accept: application/json'];
        $method = $form === null ? 'GET' : 'POST';
        $content = $form === null ? '' : http_build_query($form, '', '&', PHP_QUERY_RFC3986);
        if ($form !== null) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        if ($bearer !== null) {
            $headers[] = "Authorization: Bearer {$bearer}";
        }
        if ($basic) {
            $headers[] = 'Authorization: Basic ' . base64_encode($this->clientId . ':' . $this->clientSecret);
        }
        $context = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $headers),
            'content' => $content, 'timeout' => 10, 'ignore_errors' => true,
        ]]);
        $raw = @file_get_contents($url, false, $context);
        $status = HttpResponseHeaders::last($http_response_header ?? null)[0] ?? '';
        if ($raw === false || !preg_match('/\s2\d\d\s/', $status)) {
            throw new SsoError('OIDC provider request failed');
        }
        try {
            $result = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new SsoError('OIDC provider returned invalid JSON', 0, $e);
        }
        if (!is_array($result)) {
            throw new SsoError('OIDC provider returned a non-object response');
        }
        return $result;
    }

    public function discover(bool $force = false): array
    {
        if ($this->metadata !== [] && !$force) {
            return $this->metadata;
        }
        $result = $this->requestJson($this->issuer . '/.well-known/openid-configuration');
        if (($result['issuer'] ?? null) !== $this->issuer) {
            throw new SsoError('OIDC discovery issuer does not exactly match configuration');
        }
        $required = ['authorization_endpoint', 'token_endpoint'];
        $required[] = $this->verify === 'introspection' ? 'introspection_endpoint' : 'jwks_uri';
        foreach ($required as $key) {
            if (empty($result[$key])) {
                throw new SsoError("OIDC discovery is missing {$key}");
            }
            self::secureUrl($result[$key], $key);
        }
        return $this->metadata = $result;
    }

    public static function safeReturn(?string $value): string
    {
        if (!$value || !str_starts_with($value, '/') || str_starts_with($value, '//') || str_contains($value, '\\')) {
            return '/';
        }
        return preg_match('/[\x00-\x1F]/', $value) ? '/' : $value;
    }

    private function session(mixed $value): ?Session
    {
        if ($value instanceof Session) {
            return $value;
        }
        return $value->session ?? null;
    }

    private static function randomToken(int $bytes = 32): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    public function login(mixed $requestOrSession, string $returnTo = '/'): string
    {
        $session = $this->session($requestOrSession);
        if ($session === null) {
            throw new SsoError('SSO login requires a Tina4 Session');
        }
        $state = self::randomToken();
        $nonce = self::randomToken();
        $verifier = self::randomToken(64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $session->set(self::PENDING_KEY, [
            'state' => $state, 'nonce' => $nonce, 'verifier' => $verifier,
            'return_to' => self::safeReturn($returnTo), 'created_at' => time(),
        ]);
        $query = http_build_query([
            'client_id' => $this->clientId, 'redirect_uri' => $this->redirectUri,
            'response_type' => 'code', 'scope' => implode(' ', $this->scopes),
            'state' => $state, 'nonce' => $nonce, 'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
        return $this->discover()['authorization_endpoint'] . '?' . $query;
    }

    private static function jwtPayload(string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) < 2) {
            throw new SsoError('provider returned an invalid ID token');
        }
        $raw = base64_decode(strtr($parts[1], '-_', '+/'), true);
        $value = $raw === false ? null : json_decode($raw, true);
        if (!is_array($value)) {
            throw new SsoError('provider returned an invalid ID token');
        }
        return $value;
    }

    private function introspect(string $accessToken): array
    {
        $result = $this->requestJson($this->discover()['introspection_endpoint'], [
            'token' => $accessToken, 'token_type_hint' => 'access_token',
        ], null, true);
        if (($result['active'] ?? false) !== true || ($result['iss'] ?? null) !== $this->issuer) {
            throw new SsoError('OIDC access token is inactive or has the wrong issuer');
        }
        $audience = $result['aud'] ?? ($result['client_id'] ?? null);
        $valid = is_array($audience) ? in_array($this->clientId, $audience, true) : $audience === $this->clientId;
        if (!$valid && ($result['client_id'] ?? null) !== $this->clientId) {
            throw new SsoError('OIDC token audience mismatch');
        }
        return $result;
    }

    private static function base64UrlDecode(string $part): string|false
    {
        $padded = str_pad(strtr($part, '-_', '+/'), (int)(ceil(strlen($part) / 4) * 4), '=');
        return base64_decode($padded, true);
    }

    /** Fetch the provider's key set and REPLACE the cache, so a removed key stops verifying. */
    private function loadJwks(): void
    {
        $result = $this->requestJson($this->discover()['jwks_uri']);
        if (!isset($result['keys']) || !is_array($result['keys']) || !array_is_list($result['keys'])) {
            throw new SsoError('OIDC JWKS is malformed');
        }
        $this->jwks = [];
        foreach ($result['keys'] as $key) {
            if (is_array($key) && isset($key['kid']) && is_string($key['kid'])) {
                $this->jwks[$key['kid']] = $key;
            }
        }
    }

    /** The published JWK for kid: cached, with one refetch per cooldown for an unknown kid. */
    private function signingKey(string $kid): array
    {
        if ($this->jwks === null) {
            $this->loadJwks();
        }
        if (!isset($this->jwks[$kid])) {
            $now = hrtime(true) / 1e9;
            if ($this->jwksRefetchedAt === null || $now - $this->jwksRefetchedAt >= self::JWKS_REFETCH_COOLDOWN) {
                $this->jwksRefetchedAt = $now;
                $this->loadJwks();
            }
        }
        if (!isset($this->jwks[$kid])) {
            throw new SsoError('OIDC ID token signing key is unknown');
        }
        return $this->jwks[$kid];
    }

    /** DER tag-length-value; only an encoding, the crypto stays in OpenSSL. */
    private static function der(int $tag, string $content): string
    {
        $length = strlen($content);
        if ($length < 0x80) {
            return chr($tag) . chr($length) . $content;
        }
        $bytes = ltrim(pack('N', $length), "\0");
        return chr($tag) . chr(0x80 | strlen($bytes)) . $bytes . $content;
    }

    /** A DER INTEGER from unsigned big-endian bytes. */
    private static function derInteger(string $bytes): string
    {
        $value = ltrim($bytes, "\0");
        if ($value === '' || ord($value[0]) > 0x7f) {
            $value = "\0" . $value;
        }
        return self::der(0x02, $value);
    }

    /** Import a JWK the algorithm may use, as an OpenSSL public key; its own use/alg must agree. */
    private static function publicKey(array $jwk, string $alg): \OpenSSLAsymmetricKey
    {
        [$kty, $crv] = self::JWKS_ALGORITHMS[$alg];
        if (($jwk['kty'] ?? null) !== $kty || ($crv !== null && ($jwk['crv'] ?? null) !== $crv)
            || ($jwk['use'] ?? 'sig') !== 'sig' || ($jwk['alg'] ?? $alg) !== $alg) {
            throw new SsoError('OIDC ID token signing key does not match its algorithm');
        }
        if ($kty === 'RSA') {
            $n = self::base64UrlDecode((string)($jwk['n'] ?? ''));
            $e = self::base64UrlDecode((string)($jwk['e'] ?? ''));
            $spki = ($n === false || $e === false || $n === '' || $e === '') ? null : self::der(0x30,
                self::der(0x30, "\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00")
                . self::der(0x03, "\0" . self::der(0x30, self::derInteger($n) . self::derInteger($e))));
        } else {
            $x = self::base64UrlDecode((string)($jwk['x'] ?? ''));
            $y = self::base64UrlDecode((string)($jwk['y'] ?? ''));
            $spki = ($x === false || $y === false || strlen($x) !== 32 || strlen($y) !== 32) ? null : self::der(0x30,
                self::der(0x30, "\x06\x07\x2a\x86\x48\xce\x3d\x02\x01\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07")
                . self::der(0x03, "\0\x04" . $x . $y));
        }
        $key = $spki === null ? false : openssl_pkey_get_public(
            "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n"
        );
        if ($key === false) {
            throw new SsoError('OIDC ID token signing key is malformed');
        }
        return $key;
    }

    /** Verify an ID token's signature against the JWKS, then its claims (ADR-0114). */
    private function verifyIdToken(mixed $token, ?string $nonce = null): array
    {
        $parts = is_string($token) ? explode('.', $token) : [];
        if (count($parts) !== 3) {
            throw new SsoError('OIDC ID token is malformed');
        }
        $rawHeader = self::base64UrlDecode($parts[0]);
        $rawClaims = self::base64UrlDecode($parts[1]);
        $signature = self::base64UrlDecode($parts[2]);
        $header = $rawHeader === false ? null : json_decode($rawHeader, true);
        $claims = $rawClaims === false ? null : json_decode($rawClaims, true);
        if (!is_array($header) || !is_array($claims) || $signature === false) {
            throw new SsoError('OIDC ID token is malformed');
        }
        $alg = $header['alg'] ?? null;
        if (!is_string($alg) || !isset(self::JWKS_ALGORITHMS[$alg])) {
            throw new SsoError('OIDC ID token algorithm is not allowed');
        }
        $kid = $header['kid'] ?? null;
        if (!is_string($kid) || $kid === '') {
            throw new SsoError('OIDC ID token has no key id');
        }
        $key = self::publicKey($this->signingKey($kid), $alg);
        if ($alg === 'ES256') {
            $signature = strlen($signature) === 64
                ? self::der(0x30, self::derInteger(substr($signature, 0, 32)) . self::derInteger(substr($signature, 32)))
                : '';
        }
        if ($signature === '' || openssl_verify($parts[0] . '.' . $parts[1], $signature, $key, OPENSSL_ALGO_SHA256) !== 1) {
            while (openssl_error_string() !== false) {
                // drain OpenSSL's error queue so a failed verify cannot leak into a later call
            }
            throw new SsoError('OIDC ID token signature is invalid');
        }
        $this->checkIdTokenClaims($claims, $nonce);
        return $claims;
    }

    private function checkIdTokenClaims(array $claims, ?string $nonce): void
    {
        if (($claims['iss'] ?? null) !== $this->issuer) {
            throw new SsoError('OIDC ID token issuer mismatch');
        }
        $audience = $claims['aud'] ?? null;
        $valid = is_string($audience) ? $audience === $this->clientId
            : (is_array($audience) && array_is_list($audience) && in_array($this->clientId, $audience, true));
        if (!$valid) {
            throw new SsoError('OIDC ID token audience mismatch');
        }
        if (array_key_exists('azp', $claims) && $claims['azp'] !== $this->clientId) {
            throw new SsoError('OIDC ID token authorized party mismatch');
        }
        $now = microtime(true);
        $expires = $claims['exp'] ?? null;
        if (!is_int($expires) && !is_float($expires)) {
            throw new SsoError('OIDC ID token exp is missing or invalid');
        }
        if ($now >= $expires + $this->clockSkew) {
            throw new SsoError('OIDC ID token has expired');
        }
        if (array_key_exists('nbf', $claims)) {
            if (!is_int($claims['nbf']) && !is_float($claims['nbf'])) {
                throw new SsoError('OIDC ID token nbf is invalid');
            }
            if ($now < $claims['nbf'] - $this->clockSkew) {
                throw new SsoError('OIDC ID token is not yet valid');
            }
        }
        if ($nonce !== null && !hash_equals($nonce, (string)(is_scalar($claims['nonce'] ?? null) ? $claims['nonce'] : ''))) {
            throw new SsoError('OIDC ID token nonce mismatch');
        }
    }

    /** Merge UserInfo over verified ID-token claims, only for the same subject (OIDC Core 5.3.2). */
    private function withUserinfo(array $claims, string $accessToken, array $metadata): array
    {
        if (empty($metadata['userinfo_endpoint'])) {
            return $claims;
        }
        $info = $this->requestJson($metadata['userinfo_endpoint'], null, $accessToken);
        if (($info['sub'] ?? null) !== ($claims['sub'] ?? null)) {
            throw new SsoError('OIDC UserInfo subject does not match the ID token');
        }
        return array_replace($claims, $info);
    }

    /** jwks mode: verify a returned ID token (no nonce) for the same subject, else keep the identity. */
    private function refreshedIdentity(array $stored, array $tokens, array $metadata): array
    {
        if (empty($tokens['id_token'])) {
            return $stored['identity'];
        }
        $claims = $this->verifyIdToken($tokens['id_token']);
        if ($this->normalize($claims)['subject'] !== ($stored['identity']['subject'] ?? null)) {
            throw new SsoError('OIDC refreshed ID token subject changed');
        }
        return $this->normalize($this->withUserinfo($claims, $tokens['access_token'], $metadata));
    }

    private function claim(array $claims, ?string $configured, string $fallback): mixed
    {
        $value = $claims;
        foreach (explode('.', $configured ?: $fallback) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return null;
            }
            $value = $value[$part];
        }
        return $value;
    }

    private function normalize(array $claims): array
    {
        $subject = $this->claim($claims, $this->claimMap['subject'] ?? null, 'sub');
        $issuer = $this->claim($claims, $this->claimMap['issuer'] ?? null, 'iss') ?: $this->issuer;
        if (!$subject || $issuer !== $this->issuer) {
            throw new SsoError('OIDC identity is missing a valid issuer or subject');
        }
        $roles = $this->claim($claims, $this->claimMap['roles'] ?? null, 'realm_access.roles') ?: [];
        $roles = array_merge($roles, $claims['resource_access'][$this->clientId]['roles'] ?? []);
        $groups = $this->claim($claims, $this->claimMap['groups'] ?? null, 'groups') ?: [];
        $roles = array_values(array_unique(array_map('strval', $roles)));
        $groups = array_values(array_unique(array_map('strval', $groups)));
        sort($roles); sort($groups);
        return [
            'issuer' => $issuer, 'subject' => $subject,
            'username' => $this->claim($claims, $this->claimMap['username'] ?? null, 'preferred_username'),
            'email' => $this->claim($claims, $this->claimMap['email'] ?? null, 'email'),
            'name' => $this->claim($claims, $this->claimMap['name'] ?? null, 'name'),
            'roles' => $roles, 'groups' => $groups,
        ];
    }

    public function callback(mixed $requestOrSession, ?array $query = null): array
    {
        $session = $this->session($requestOrSession);
        $query ??= $requestOrSession->query ?? [];
        $pending = $session?->get(self::PENDING_KEY);
        $session?->delete(self::PENDING_KEY);
        if (!is_array($pending) || empty($query['code']) || !hash_equals((string)$pending['state'], (string)($query['state'] ?? ''))) {
            throw new SsoError('OIDC callback state is invalid or already consumed');
        }
        if (time() - (int)($pending['created_at'] ?? 0) > 600) {
            throw new SsoError('OIDC callback state has expired');
        }
        $metadata = $this->discover();
        $tokens = $this->requestJson($metadata['token_endpoint'], [
            'grant_type' => 'authorization_code', 'code' => $query['code'],
            'redirect_uri' => $this->redirectUri, 'client_id' => $this->clientId,
            'code_verifier' => $pending['verifier'],
        ], null, !empty($this->clientSecret));
        if (empty($tokens['access_token']) || empty($tokens['id_token'])) {
            throw new SsoError('OIDC token response is incomplete');
        }
        if ($this->verify === 'jwks') {
            $claims = $this->withUserinfo(
                $this->verifyIdToken($tokens['id_token'], (string)($pending['nonce'] ?? '')),
                $tokens['access_token'], $metadata
            );
        } else {
            $claims = $this->introspect($tokens['access_token']);
            if (!hash_equals((string)$pending['nonce'], (string)(self::jwtPayload($tokens['id_token'])['nonce'] ?? ''))) {
                throw new SsoError('OIDC ID token nonce mismatch');
            }
            if (!empty($metadata['userinfo_endpoint'])) {
                $claims = array_replace($claims, $this->requestJson($metadata['userinfo_endpoint'], null, $tokens['access_token']));
            }
        }
        $identity = $this->normalize($claims);
        $session->regenerate();
        $session->set(self::SESSION_KEY, [
            'version' => 1, 'identity' => $identity, 'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'] ?? null, 'id_token' => $tokens['id_token'],
            'expires_at' => self::expiresAt($tokens),
        ]);
        return ['identity' => $identity, 'return_to' => self::safeReturn($pending['return_to'] ?? '/')];
    }

    public function identity(mixed $requestOrSession): ?array
    {
        $identity = self::liveSessionIdentity($this->session($requestOrSession)?->get(self::SESSION_KEY));
        if ($identity !== null && !($requestOrSession instanceof Session)) {
            $requestOrSession->user = $identity;
        }
        return $identity;
    }

    /**
     * The stored SSO identity, only while it is live (ADR-0079 s5).
     *
     * $stored is the reserved _tina4_sso session value. The identity needs an
     * issuer and a subject, and a numeric expires_at that is 0 (the provider
     * gave no lifetime) or still in the future.
     */
    public static function liveSessionIdentity(mixed $stored): ?array
    {
        if (!is_array($stored)) {
            return null;
        }
        $identity = $stored['identity'] ?? null;
        if (!is_array($identity) || empty($identity['issuer']) || empty($identity['subject'])) {
            return null;
        }
        $expiresAt = $stored['expires_at'] ?? 0;
        if (!is_int($expiresAt) && !is_float($expiresAt)) {
            return null;
        }
        if ($expiresAt > 0 && time() >= $expiresAt) {
            return null;
        }
        return $identity;
    }

    /**
     * When the provider's access token lapses; 0 when it gave no lifetime.
     * Never "now", which is already in the past by the next request.
     */
    private static function expiresAt(array $tokens): int
    {
        $lifetime = (int)($tokens['expires_in'] ?? 0);
        return $lifetime > 0 ? time() + $lifetime : 0;
    }

    public function refresh(mixed $requestOrSession): array
    {
        $session = $this->session($requestOrSession);
        $stored = $session?->get(self::SESSION_KEY);
        if (!is_array($stored) || empty($stored['refresh_token'])) {
            $session?->delete(self::SESSION_KEY);
            throw new SsoError('OIDC session cannot be refreshed');
        }
        try {
            $metadata = $this->discover();
            $tokens = $this->requestJson($metadata['token_endpoint'], [
                'grant_type' => 'refresh_token', 'refresh_token' => $stored['refresh_token'],
                'client_id' => $this->clientId,
            ], null, !empty($this->clientSecret));
            if (empty($tokens['access_token'])) {
                throw new SsoError('OIDC refresh response is incomplete');
            }
            if ($this->verify === 'jwks') {
                $identity = $this->refreshedIdentity($stored, $tokens, $metadata);
            } else {
                $claims = $this->introspect($tokens['access_token']);
                if (!empty($metadata['userinfo_endpoint'])) {
                    $claims = array_replace($claims, $this->requestJson($metadata['userinfo_endpoint'], null, $tokens['access_token']));
                }
                $identity = $this->normalize($claims);
            }
            $session->set(self::SESSION_KEY, array_replace($stored, [
                'identity' => $identity, 'access_token' => $tokens['access_token'],
                'refresh_token' => $tokens['refresh_token'] ?? $stored['refresh_token'],
                'id_token' => $tokens['id_token'] ?? ($stored['id_token'] ?? null),
                'expires_at' => self::expiresAt($tokens),
            ]));
            return $identity;
        } catch (\Throwable $e) {
            $session?->delete(self::SESSION_KEY);
            throw $e;
        }
    }

    public function logout(mixed $requestOrSession, string $returnTo = '/'): string
    {
        $session = $this->session($requestOrSession);
        $stored = $session?->get(self::SESSION_KEY);
        $session?->destroy();
        $endpoint = $this->discover()['end_session_endpoint'] ?? null;
        $target = $this->postLogoutRedirectUri ?: self::safeReturn($returnTo);
        if (!$endpoint) {
            return $target;
        }
        $params = ['post_logout_redirect_uri' => $target, 'client_id' => $this->clientId];
        if (!empty($stored['id_token'])) {
            $params['id_token_hint'] = $stored['id_token'];
        }
        return $endpoint . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    public static function mountConfigured(): bool
    {
        if (self::$mounted || !self::configured()) {
            return false;
        }
        $owned = ['GET /auth/login', 'GET /auth/callback', 'POST /auth/logout'];
        $collisions = [];
        foreach (Router::getRoutes() as $route) {
            $key = $route['method'] . ' ' . $route['path'];
            if (in_array($key, $owned, true)) {
                $collisions[] = $key;
            }
        }
        if ($collisions !== []) {
            throw new SsoError('SSO route collision: ' . implode(', ', $collisions));
        }
        $sso = self::fromIssuer();
        Router::get('/auth/login', static function ($request, $response) use ($sso) {
            return $response->redirect($sso->login($request, $request->query['return_to'] ?? '/'));
        });
        Router::get('/auth/callback', static function ($request, $response) use ($sso) {
            try {
                return $response->redirect($sso->callback($request)['return_to']);
            } catch (SsoError $e) {
                return $response->json(['error' => 'SSO_CALLBACK_FAILED', 'message' => $e->getMessage()], 400);
            }
        });
        Router::post('/auth/logout', static function ($request, $response) use ($sso) {
            return $response->redirect($sso->logout($request, $request->query['return_to'] ?? '/'));
        });
        self::$mounted = true;
        return true;
    }
}
