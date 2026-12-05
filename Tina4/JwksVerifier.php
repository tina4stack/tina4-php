<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

namespace Tina4;

/**
 * ID-token verification against the provider's JWKS (ADR-0114), in both SSO modes.
 *
 * ext-openssl does the signature maths. This class only parses and checks, and
 * DER-encodes: a JWK's public numbers into a SubjectPublicKeyInfo, and a JWS
 * ES256 r||s signature into the DER form openssl_verify expects.
 */
class JwksVerifier
{
    /**
     * Only these algorithms are accepted, each pinned to the key type (and curve)
     * that may verify it. none, HS* and everything else are refused before a key is used.
     */
    private const ALGORITHMS = ['RS256' => ['RSA', null], 'ES256' => ['EC', 'P-256']];

    /** At most one unknown-kid refetch per window (seconds): invented kids never become a fetch per request. */
    private const REFETCH_COOLDOWN = 60;

    private const NO_KEY_ID = 'OIDC ID token has no key id';

    private const RSA_ALGORITHM_ID = "\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
    private const P256_ALGORITHM_ID = "\x06\x07\x2a\x86\x48\xce\x3d\x02\x01\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07";

    /** @var array<string, array>|null published JWKs by kid, replaced on every fetch */
    private ?array $keys = null;
    /** @var list<array> every published JWK, with or without a kid */
    private array $published = [];
    private float $loadedAt = 0.0;
    private ?float $refetchedAt = null;

    /** @param \Closure(): array $fetchJwks returns the provider's JWKS document */
    public function __construct(
        private readonly string $issuer,
        private readonly string $clientId,
        private readonly int $clockSkew,
        private readonly \Closure $fetchJwks,
        private readonly int $maxAge = 3600,
    ) {
    }

    /**
     * The verified claims of an ID token, or SsoError. A null nonce skips the nonce check.
     * $signature = false checks the claims only and leaves the signature to TLS, for a
     * token received straight from the token endpoint (OIDC Core 3.1.3.7).
     */
    public function verify(mixed $token, ?string $nonce = null, bool $signature = true): array
    {
        [$parts, $header, $claims, $rawSignature] = self::parse($token);
        if ($signature) {
            [$alg, $kid] = self::algorithm($header);
            $key = self::publicKey($this->signingKey($kid, $alg), $alg);
            self::checkSignature($alg, $key, $parts[0] . '.' . $parts[1], $rawSignature);
        }
        $this->checkClaims($claims, $nonce);
        return $claims;
    }

    private static function base64Url(string $part): string|false
    {
        $padded = str_pad(strtr($part, '-_', '+/'), (int)(ceil(strlen($part) / 4) * 4), '=');
        return base64_decode($padded, true);
    }

    private static function parse(mixed $token): array
    {
        $parts = is_string($token) ? explode('.', $token) : [];
        if (count($parts) !== 3) {
            throw new SsoError('OIDC ID token is malformed');
        }
        $header = json_decode((string)self::base64Url($parts[0]), true);
        $claims = json_decode((string)self::base64Url($parts[1]), true);
        $signature = self::base64Url($parts[2]);
        if (!is_array($header) || !is_array($claims) || $signature === false) {
            throw new SsoError('OIDC ID token is malformed');
        }
        return [$parts, $header, $claims, $signature];
    }

    private static function algorithm(array $header): array
    {
        $alg = $header['alg'] ?? null;
        $kid = $header['kid'] ?? null;
        if (!is_string($alg) || !isset(self::ALGORITHMS[$alg])) {
            throw new SsoError('OIDC ID token algorithm is not allowed');
        }
        if ($kid !== null && (!is_string($kid) || $kid === '')) {
            throw new SsoError(self::NO_KEY_ID);
        }
        return [$alg, $kid];
    }

    /** Fetch the key set and REPLACE the cache, so a key the provider removed stops verifying. */
    private function load(): void
    {
        $keys = ($this->fetchJwks)()['keys'] ?? null;
        if (!is_array($keys) || !array_is_list($keys)) {
            throw new SsoError('OIDC JWKS is malformed');
        }
        $this->published = array_values(array_filter($keys, 'is_array'));
        $this->keys = [];
        foreach ($this->published as $key) {
            if (is_string($key['kid'] ?? null)) {
                $this->keys[$key['kid']] = $key;
            }
        }
        $this->loadedAt = hrtime(true) / 1e9;
    }

    /**
     * The JWK for kid, or the one key that fits alg when the token names none. The set
     * is fetched on first use and again once older than the max age; an unknown kid
     * refetches once, unless this verification already fetched, at most once per cooldown.
     */
    private function signingKey(?string $kid, string $alg): array
    {
        $now = hrtime(true) / 1e9;
        $fresh = $this->keys === null || $now - $this->loadedAt >= $this->maxAge;
        if ($fresh) {
            $this->load();
        }
        if ($kid === null) {
            return $this->onlyFittingKey($alg);
        }
        if (!isset($this->keys[$kid]) && !$fresh && ($this->refetchedAt === null || $now - $this->refetchedAt >= self::REFETCH_COOLDOWN)) {
            $this->refetchedAt = $now;
            $this->load();
        }
        if (!isset($this->keys[$kid])) {
            throw new SsoError('OIDC ID token signing key is unknown');
        }
        return $this->keys[$kid];
    }

    /** A token without a kid is verified only when exactly one published key fits its algorithm. */
    private function onlyFittingKey(string $alg): array
    {
        $fitting = array_values(array_filter($this->published, static fn (array $key): bool => self::fits($key, $alg)));
        if (count($fitting) !== 1) {
            throw new SsoError(self::NO_KEY_ID);
        }
        return $fitting[0];
    }

    /** A key of the algorithm's type (and curve) whose own use and alg agree with it. */
    private static function fits(array $jwk, string $alg): bool
    {
        [$kty, $crv] = self::ALGORITHMS[$alg];
        if (($jwk['kty'] ?? null) !== $kty || ($crv !== null && ($jwk['crv'] ?? null) !== $crv)) {
            return false;
        }
        return ($jwk['use'] ?? 'sig') === 'sig' && ($jwk['alg'] ?? $alg) === $alg;
    }

    /** DER tag-length-value: an encoding only, the crypto stays in OpenSSL. */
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

    /** Import a JWK the algorithm may use. */
    private static function publicKey(array $jwk, string $alg): \OpenSSLAsymmetricKey
    {
        if (!self::fits($jwk, $alg)) {
            throw new SsoError('OIDC ID token signing key does not match its algorithm');
        }
        $spki = self::ALGORITHMS[$alg][0] === 'RSA' ? self::rsaSpki($jwk) : self::p256Spki($jwk);
        $key = $spki === null ? false : openssl_pkey_get_public(
            "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n"
        );
        if ($key === false) {
            throw new SsoError('OIDC ID token signing key is malformed');
        }
        return $key;
    }

    private static function rsaSpki(array $jwk): ?string
    {
        $n = self::base64Url((string)($jwk['n'] ?? ''));
        $e = self::base64Url((string)($jwk['e'] ?? ''));
        if ($n === false || $e === false || $n === '' || $e === '') {
            return null;
        }
        $numbers = self::der(0x30, self::derInteger($n) . self::derInteger($e));
        return self::der(0x30, self::der(0x30, self::RSA_ALGORITHM_ID) . self::der(0x03, "\0" . $numbers));
    }

    private static function p256Spki(array $jwk): ?string
    {
        $x = self::base64Url((string)($jwk['x'] ?? ''));
        $y = self::base64Url((string)($jwk['y'] ?? ''));
        if ($x === false || $y === false || strlen($x) !== 32 || strlen($y) !== 32) {
            return null;
        }
        return self::der(0x30, self::der(0x30, self::P256_ALGORITHM_ID) . self::der(0x03, "\0\x04" . $x . $y));
    }

    private static function checkSignature(string $alg, \OpenSSLAsymmetricKey $key, string $signingInput, string $signature): void
    {
        if ($alg === 'ES256') {
            $signature = strlen($signature) === 64
                ? self::der(0x30, self::derInteger(substr($signature, 0, 32)) . self::derInteger(substr($signature, 32)))
                : '';
        }
        if ($signature !== '' && openssl_verify($signingInput, $signature, $key, OPENSSL_ALGO_SHA256) === 1) {
            return;
        }
        while (openssl_error_string() !== false) {
            // drain OpenSSL's error queue so a failed verify cannot leak into a later call
        }
        throw new SsoError('OIDC ID token signature is invalid');
    }

    private function checkClaims(array $claims, ?string $nonce): void
    {
        if (!is_string($claims['sub'] ?? null) || $claims['sub'] === '') {
            throw new SsoError('OIDC ID token has no subject');
        }
        if (($claims['iss'] ?? null) !== $this->issuer) {
            throw new SsoError('OIDC ID token issuer mismatch');
        }
        $this->checkAudience($claims);
        $this->checkTimes($claims);
        $claimed = $claims['nonce'] ?? '';
        if ($nonce !== null && !hash_equals($nonce, is_scalar($claimed) ? (string)$claimed : '')) {
            throw new SsoError('OIDC ID token nonce mismatch');
        }
    }

    private function checkAudience(array $claims): void
    {
        $audience = $claims['aud'] ?? null;
        $valid = is_string($audience) ? $audience === $this->clientId
            : (is_array($audience) && array_is_list($audience) && in_array($this->clientId, $audience, true));
        if (!$valid) {
            throw new SsoError('OIDC ID token audience mismatch');
        }
        if (array_key_exists('azp', $claims) && $claims['azp'] !== $this->clientId) {
            throw new SsoError('OIDC ID token authorized party mismatch');
        }
    }

    private static function numeric(mixed $value): bool
    {
        return is_int($value) || is_float($value);
    }

    private function checkTimes(array $claims): void
    {
        $now = microtime(true);
        if (!self::numeric($claims['exp'] ?? null)) {
            throw new SsoError('OIDC ID token exp is missing or invalid');
        }
        if ($now >= $claims['exp'] + $this->clockSkew) {
            throw new SsoError('OIDC ID token has expired');
        }
        if (!self::numeric($claims['iat'] ?? null)) {
            throw new SsoError('OIDC ID token iat is missing or invalid');
        }
        if ($claims['iat'] > $now + $this->clockSkew) {
            throw new SsoError('OIDC ID token was issued in the future');
        }
        if (!array_key_exists('nbf', $claims)) {
            return;
        }
        if (!self::numeric($claims['nbf'])) {
            throw new SsoError('OIDC ID token nbf is invalid');
        }
        if ($now < $claims['nbf'] - $this->clockSkew) {
            throw new SsoError('OIDC ID token is not yet valid');
        }
    }
}
