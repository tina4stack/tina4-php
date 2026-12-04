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
    /**
     * Ceilings for the two time settings: a larger leeway would switch the ID
     * token's expiry check off, and keys trusted longer than a day would keep a
     * key the provider removed working long after it was withdrawn.
     */
    public const MAX_CLOCK_SKEW = 300;
    public const MAX_JWKS_MAX_AGE = 86400;
    /** After a failed discovery fetch the next one waits this long. */
    public const DISCOVERY_RETRY_SECONDS = 60;
    /** How long a discovery document fetched under a web server is reused from the file cache. */
    public const DISCOVERY_CACHE_SECONDS = 3600;
    private array $metadata = [];
    /** @var array{at: int, unavailable: bool, message: string}|null The last failed discovery in this process. */
    private ?array $discoveryFailure = null;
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
    /** Seconds fetched signing keys are trusted before the key set is refetched (TINA4_SSO_JWKS_MAX_AGE, default 3600). */
    public readonly int $jwksMaxAge;
    private static bool $mounted = false;
    private ?JwksVerifier $jwksVerifier = null;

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
        $this->clockSkew = self::seconds($options['clock_skew'] ?? DotEnv::getEnv('TINA4_SSO_CLOCK_SKEW', 60), 'TINA4_SSO_CLOCK_SKEW', self::MAX_CLOCK_SKEW);
        $this->jwksMaxAge = self::seconds($options['jwks_max_age'] ?? DotEnv::getEnv('TINA4_SSO_JWKS_MAX_AGE', 3600), 'TINA4_SSO_JWKS_MAX_AGE', self::MAX_JWKS_MAX_AGE);
        $this->validateConfig();
    }

    /**
     * TINA4_SSO_CLOCK_SKEW (default 60, at most 300) / TINA4_SSO_JWKS_MAX_AGE
     * (default 3600, at most 86400): a whole number of seconds from 0 to the
     * ceiling. Text must be plain ASCII digits; a longer digit string saturates
     * when cast, so it still compares above the ceiling.
     */
    private static function seconds(mixed $raw, string $name, int $ceiling): int
    {
        if (is_string($raw)) {
            $raw = preg_match('/^\s*[0-9]+\s*$/D', $raw) ? (int)trim($raw) : null;
        }
        if (!is_int($raw) || $raw < 0 || $raw > $ceiling) {
            throw new SsoError("{$name} must be a whole number of seconds from 0 to {$ceiling}");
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

    /**
     * The provider's validated discovery document, fetched on first use and cached.
     *
     * A fetch that fails throws SsoProviderUnavailable; a document that is wrong
     * (another issuer, a missing or insecure endpoint) throws SsoError. Either way
     * the next fetch waits DISCOVERY_RETRY_SECONDS ($force skips the wait). Under
     * a web server every request is a new process, so the document and the last
     * failure are kept in a file (TINA4_CACHE_DIR, default data/cache) for
     * DISCOVERY_CACHE_SECONDS; when a refetch fails, the expired document is
     * served instead.
     */
    public function discover(bool $force = false): array
    {
        if ($this->metadata !== [] && !$force) {
            return $this->metadata;
        }
        $now = time();
        $shared = PHP_SAPI !== 'cli';
        $entry = $shared ? $this->readDiscoveryCache() : null;
        $stale = is_array($entry['metadata'] ?? null) ? $entry['metadata'] : null;
        if (!$force && $stale !== null && $now - (int)($entry['fetched_at'] ?? 0) < self::DISCOVERY_CACHE_SECONDS) {
            return $this->metadata = $stale;
        }
        $failure = $shared && isset($entry['failure']) ? $entry['failure'] : $this->discoveryFailure;
        if (!$force && is_array($failure) && $now - (int)$failure['at'] < self::DISCOVERY_RETRY_SECONDS) {
            if ($stale !== null && $failure['unavailable']) {
                return $this->metadata = $stale;
            }
            throw $failure['unavailable'] ? new SsoProviderUnavailable($failure['message']) : new SsoError($failure['message']);
        }
        try {
            $result = $this->discoverDocument();
        } catch (SsoError $e) {
            $this->discoveryFailure = ['at' => $now, 'unavailable' => $e instanceof SsoProviderUnavailable, 'message' => $e->getMessage()];
            if ($shared) {
                $this->writeDiscoveryCache(['fetched_at' => $entry['fetched_at'] ?? null, 'metadata' => $stale, 'failure' => $this->discoveryFailure]);
            }
            if ($stale !== null && $e instanceof SsoProviderUnavailable) {
                return $this->metadata = $stale;
            }
            throw $e;
        }
        $this->discoveryFailure = null;
        if ($shared) {
            $this->writeDiscoveryCache(['fetched_at' => $now, 'metadata' => $result, 'failure' => null]);
        }
        return $this->metadata = $result;
    }

    /** Forget a failed discovery, so the next use fetches at once (start-up tries once and moves on). */
    private function clearDiscoveryFailure(): void
    {
        $this->discoveryFailure = null;
    }

    private function discoveryCachePath(): string
    {
        $dir = DotEnv::getEnv('TINA4_CACHE_DIR') ?: 'data/cache';
        return rtrim((string)$dir, '/\\') . DIRECTORY_SEPARATOR . 'sso-discovery-'
            . hash('sha256', $this->issuer . '|' . $this->verify) . '.json';
    }

    private function readDiscoveryCache(): ?array
    {
        $raw = @file_get_contents($this->discoveryCachePath());
        $entry = $raw === false ? null : json_decode($raw, true);
        return is_array($entry) ? $entry : null;
    }

    private function writeDiscoveryCache(array $entry): void
    {
        $path = $this->discoveryCachePath();
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }
        $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, json_encode($entry, JSON_UNESCAPED_SLASHES)) === false || !@rename($tmp, $path)) {
            @unlink($tmp);
        }
    }

    private function discoverDocument(): array
    {
        try {
            $result = $this->requestJson($this->issuer . '/.well-known/openid-configuration');
        } catch (SsoError $e) {
            throw new SsoProviderUnavailable('OIDC provider is unavailable', 0, $e);
        }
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
        return $result;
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

    /** jwks mode: the ID token's verified claims (ADR-0114, JwksVerifier). */
    private function verifyIdToken(mixed $token, ?string $nonce = null): array
    {
        $this->jwksVerifier ??= new JwksVerifier(
            $this->issuer, $this->clientId, $this->clockSkew,
            fn (): array => $this->requestJson($this->discover()['jwks_uri']), $this->jwksMaxAge
        );
        return $this->jwksVerifier->verify($token, $nonce);
    }

    /**
     * Merge UserInfo over verified claims, only for the same subject (OIDC Core 5.3.2).
     * Both modes: the subject is the ID token's (jwks) or the introspected one; an
     * introspection response without a sub (RFC 7662 makes it optional) takes UserInfo's.
     */
    private function withUserinfo(array $claims, string $accessToken, array $metadata): array
    {
        if (empty($metadata['userinfo_endpoint'])) {
            return $claims;
        }
        $info = $this->requestJson($metadata['userinfo_endpoint'], null, $accessToken);
        if (isset($claims['sub']) && ($info['sub'] ?? null) !== $claims['sub']) {
            throw new SsoError('OIDC UserInfo subject does not match the verified token');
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
            $claims = $this->withUserinfo($claims, $tokens['access_token'], $metadata);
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
                $identity = $this->normalize($this->withUserinfo($this->introspect($tokens['access_token']), $tokens['access_token'], $metadata));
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
        // Configuration errors fail here. Under the CLI (the built-in server,
        // Swoole, PSR-7 workers) discovery is tried once: a wrong document stops
        // the start-up, but a provider that cannot be reached only logs a warning
        // and the application serves. Under a web server this runs on every
        // request, so nothing is fetched here: ordinary routes never contact the
        // provider, and the SSO routes fetch discovery when they are used.
        $sso = new self();
        if (PHP_SAPI === 'cli') {
            try {
                $sso->discover();
            } catch (SsoProviderUnavailable) {
                $sso->clearDiscoveryFailure();
                Log::warning('SSO: the identity provider could not be reached at start-up; serving anyway, '
                    . 'and the SSO routes will fetch its discovery document when first used');
            }
        }
        $unavailable = static fn ($response) => $response->error(
            'SSO_PROVIDER_UNAVAILABLE', 'The identity provider could not be reached', 503);
        Router::get('/auth/login', static function ($request, $response) use ($sso, $unavailable) {
            try {
                return $response->redirect($sso->login($request, $request->query['return_to'] ?? '/'));
            } catch (SsoProviderUnavailable) {
                return $unavailable($response);
            }
        });
        Router::get('/auth/callback', static function ($request, $response) use ($sso, $unavailable) {
            try {
                return $response->redirect($sso->callback($request)['return_to']);
            } catch (SsoProviderUnavailable) {
                return $unavailable($response);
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
