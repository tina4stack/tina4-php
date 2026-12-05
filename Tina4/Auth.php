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
 */

namespace Tina4;

/**
 * JWT authentication, password hashing, and auth middleware — zero dependencies.
 * Uses only PHP core functions: hash_hmac, hash_pbkdf2, random_bytes. No
 * extension beyond PHP core is needed to sign or verify a Tina4 JWT.
 *
 * RS256 is the one opt-in extra: it calls openssl_* and therefore needs
 * ext-openssl, which composer SUGGESTS rather than requires. When it is absent
 * RS256 fails loudly at the point of use — never a silent downgrade.
 *
 * Mirrors the Python implementation in tina4_python.auth.
 */
class Auth
{
    /**
     * Actionable blank-secret warning. Emitted from the lazy per-call resolver
     * (getToken/validToken) AND from the CI/prod path of ensureDevSecret() —
     * identical text everywhere. It names exactly what to set and how, so an
     * operator who hits it in CI/prod knows the next step.
     */
    public const BLANK_SECRET_WARNING = 'Auth: TINA4_SECRET is not set - JWT signing is insecure. '
        . 'Set TINA4_SECRET to a random value (e.g. `openssl rand -hex 32`) in your '
        . 'environment or .env before serving traffic. '
        . 'For LOCAL DEV, set TINA4_DEBUG=true and a per-machine secret is generated '
        . 'automatically into .env.local (gitignored). Seeing this warning means the '
        . 'run was NOT detected as dev - typically a container or CI without '
        . 'TINA4_DEBUG set, or TINA4_ENV=production.';

    /**
     * Token purposes that are never an identity (ADR-0079 s1).
     *
     * Frond's formToken() signs a JWT with the same TINA4_SECRET as an auth
     * token, marked "type": "form". A form token proves where a write came
     * from, never who the caller is, so every identity gate refuses these
     * purposes. validToken() itself stays purpose-neutral: CsrfMiddleware
     * needs it to validate form tokens.
     */
    public const NON_IDENTITY_TOKEN_TYPES = ['form'];

    /**
     * Minimum HMAC key length in bytes (ADR-0079 s2): the HS256 output size,
     * RFC 7518 s3.2. A blank key is the shortest case - anyone can reproduce
     * an HMAC made with it.
     */
    public const MIN_SECRET_BYTES = 32;

    /**
     * Token lifetime in MINUTES when a caller passes none and no setting is
     * usable. See tokenLifetimeMinutes().
     */
    public const DEFAULT_TOKEN_LIFETIME_MINUTES = 60;

    /** @var array<string, true> Bad lifetime settings already reported once. */
    private static array $reportedBadLifetimes = [];

    /**
     * Supported HMAC algorithms mapped to the hash_hmac digest that signs them.
     *
     * The digest is looked up here rather than hardcoded, so the "alg" the header
     * advertises is always the one that actually produced the signature — an
     * HS512 header over an HMAC-SHA256 signature is rejected by every
     * RFC-conformant verifier.
     */
    private const HMAC_DIGESTS = [
        'HS256' => 'sha256',
        'HS384' => 'sha384',
        'HS512' => 'sha512',
    ];

    /**
     * Optional RSA algorithms. HMAC is the standard; RS256 is opt-in.
     *
     * HS256/HS384/HS512 is the algorithm family for Tina4 JWT and is
     * zero-dependency in all four frameworks (PHP hash_hmac, Python
     * hmac+hashlib, Ruby OpenSSL::HMAC, Node crypto.createHmac). RS256 is
     * offered only where the runtime provides asymmetric crypto NATIVELY — in
     * PHP that is ext-openssl, which is SUGGESTED, not required. Ruby ships it
     * natively too (OpenSSL::PKey::RSA); Python's stdlib has no asymmetric
     * crypto at all, so Python does not offer RS256 rather than take a
     * third-party dependency.
     *
     * SECURITY TRADE-OFF, stated rather than buried: HMAC is symmetric, so
     * every service that VERIFIES a token holds the same secret that SIGNS it
     * and can therefore mint tokens of its own. That is fine for one app or a
     * trusted fleet, and wrong for handing tokens to a third party you do not
     * control — that case wants RS256, where a verifier holds only the public
     * key.
     */
    private const RSA_ALGORITHMS = ['RS256'];

    /**
     * The ext-openssl functions RS256 actually calls.
     *
     * Presence is probed with function_exists rather than extension_loaded
     * because a function removed by the php.ini `disable_functions` directive
     * is exactly as absent at the call site as a missing extension, and both
     * produce the same "Call to undefined function" fatal.
     */
    private const RSA_FUNCTIONS = [
        'openssl_sign',
        'openssl_verify',
        'openssl_pkey_get_private',
        'openssl_pkey_get_public',
    ];

    /**
     * Seconds of clock skew tolerated on the "nbf" (not-before) claim.
     *
     * Without this, a token minted on one host and validated on another a second
     * behind is rejected for no real reason; RFC 7519 §4.1.5 explicitly allows
     * "a small leeway". Same value as the Python master's _JWT_LEEWAY_SECONDS.
     */
    public const JWT_LEEWAY_SECONDS = 60;

    /**
     * The largest PBKDF2 iteration count a stored password hash may carry, and
     * that hashPassword will write. 260000 is the default; the ceiling leaves
     * room for a stronger setting while keeping one check to a few seconds, so
     * a stored value can never make a sign-in run for minutes.
     */
    public const MAX_PASSWORD_ITERATIONS = 5000000;

    // ── Dev secret bootstrap ───────────────────────────────────────

    /**
     * Bootstrap a per-machine DEV signing secret.
     *
     * Run ONCE at server boot, after env load and before auth is used. Behaviour:
     *   - TINA4_SECRET already set → no-op (return null).
     *   - NOT dev, OR in CI, OR production → emit the actionable warning
     *     (warnBlankSecret) and return null. NEVER generates or persists a
     *     secret in CI/prod/non-dev.
     *   - dev (TINA4_DEBUG truthy) AND not CI AND not production AND blank
     *     secret → generate 32 random bytes (64 hex chars), set it in the
     *     process env IMMEDIATELY (available this run), then try to APPEND
     *     `TINA4_SECRET=<secret>` to <cwd>/.env.local (create if missing,
     *     gitignored). On success log an INFO line. On ANY write failure keep
     *     the in-memory secret and warn — NEVER throw (boot must not crash).
     *
     * SECURITY: only the dev-and-not-CI path generates; we only ever write to
     * .env.local, never .env; the default signing secret stays BLANK (never a
     * guessable built-in). Mirrors tina4_python.auth.ensure_dev_secret().
     *
     * @param string|null $cwd Directory to write .env.local into. Tests pass a
     *   tmp dir; production callers pass null (defaults to getcwd()).
     * @return string|null The generated secret, or null when nothing was generated.
     */
    public static function ensureDevSecret(?string $cwd = null): ?string
    {
        // Already configured — nothing to do.
        $current = self::resolveSecret();
        if ($current !== '') {
            return null;
        }

        // Never generate or persist in CI, production, or non-dev. Emit the
        // actionable warning so operators know exactly what to set.
        if (!self::isDev() || self::isCi() || self::isProduction()) {
            self::warnBlankSecret();
            return null;
        }

        // Dev, not CI, not production, blank secret → mint one.
        $newSecret = bin2hex(random_bytes(32)); // 64 hex chars / 32 bytes

        // Make it available for THIS run immediately (every layer the resolver reads).
        $_ENV['TINA4_SECRET'] = $newSecret;
        $_SERVER['TINA4_SECRET'] = $newSecret;
        putenv("TINA4_SECRET={$newSecret}");

        // Persist to .env.local (gitignored). Guarded — a write failure must
        // never crash boot; we keep the in-memory secret and warn.
        $dir = $cwd ?? getcwd();
        $path = rtrim((string) $dir, '/\\') . DIRECTORY_SEPARATOR . '.env.local';
        try {
            SecretFile::update($path, static function (string $existing) use ($newSecret): string {
                $prefix = $existing !== '' && !str_ends_with($existing, "\n") ? "\n" : '';
                return $existing . $prefix . "TINA4_SECRET={$newSecret}\n";
            });
            self::logInfo('Auth: generated a development secret, saved to .env.local (gitignored)');
        } catch (\Throwable $e) {
            // Keep the in-memory secret for this run; just warn.
            self::logWarning(
                'Auth: generated a development secret but could not persist it to .env.local ('
                . $e->getMessage() . ') — using an in-memory secret for this run.'
            );
        }

        return $newSecret;
    }

    /**
     * Resolve TINA4_SECRET from env (putenv first, then $_ENV), '' if blank.
     *
     * The single fail-closed secret resolver: it never substitutes a built-in
     * default, so an unset TINA4_SECRET resolves to '' (blank). Mirrors the
     * lookup used by getToken()/validToken(). Public so CsrfMiddleware resolves
     * the same secret and can reject every write when it is blank (a blank HMAC
     * key is publicly reproducible — SEC-01, fail closed).
     *
     * @return string The signing secret, or '' when TINA4_SECRET is unset/blank.
     */
    public static function resolveSecret(): string
    {
        return (getenv('TINA4_SECRET') ?: ($_ENV['TINA4_SECRET'] ?? '')) ?: '';
    }

    /**
     * Resolve the JWT algorithm: explicit argument, else TINA4_JWT_ALGORITHM, else HS256.
     *
     * Reads the env var with the same getenv-then-$_ENV precedence as
     * resolveSecret(), so a runtime putenv() override is never shadowed by a
     * stale superglobal (signing and verification must agree on the algorithm).
     *
     * @param string|null $algorithm Explicit algorithm; null/'' falls through to env then HS256
     * @return string One of HMAC_DIGESTS or RSA_ALGORITHMS
     * @throws \InvalidArgumentException When the algorithm is not one we can sign with —
     *   a silent downgrade to HS256 would hand back a weaker token than asked for
     * @throws \RuntimeException When an RSA algorithm is asked for on a build without
     *   ext-openssl — RS256 is opt-in and must fail loudly, never silently
     */
    private static function resolveAlgorithm(?string $algorithm = null): string
    {
        $chosen = trim($algorithm ?? '');
        if ($chosen === '') {
            $chosen = trim((getenv('TINA4_JWT_ALGORITHM') ?: ($_ENV['TINA4_JWT_ALGORITHM'] ?? '')) ?: 'HS256');
        }
        if ($chosen === '') {
            $chosen = 'HS256';
        }

        $supported = array_merge(array_keys(self::HMAC_DIGESTS), self::RSA_ALGORITHMS);
        if (!in_array($chosen, $supported, true)) {
            throw new \InvalidArgumentException(
                "Unsupported JWT algorithm '{$chosen}'. Tina4 PHP signs with "
                . implode(', ', array_keys(self::HMAC_DIGESTS)) . ' (HMAC, zero-dependency) and '
                . implode(', ', self::RSA_ALGORITHMS) . ' (RSA, opt-in — needs ext-openssl). '
                . 'Set TINA4_JWT_ALGORITHM to one of those.'
            );
        }

        // RS256 is opt-in and only exists where the runtime provides it. This is
        // the SINGLE gate for it: getToken() and validToken() both resolve the
        // algorithm here before signing or verifying, so neither can reach an
        // openssl_* call on a build that has none. Refusing here turns what
        // would be a bare "Call to undefined function openssl_sign()" fatal
        // into an error that names the missing piece and the way out.
        if (in_array($chosen, self::RSA_ALGORITHMS, true) && !self::rs256Available()) {
            throw new \RuntimeException(self::rs256UnavailableMessage($chosen));
        }

        return $chosen;
    }

    /**
     * Report whether this PHP build can actually sign and verify RS256.
     *
     * @return bool True when every ext-openssl function RS256 needs is callable
     */
    public static function rs256Available(): bool
    {
        foreach (self::RSA_FUNCTIONS as $function) {
            if (!function_exists($function)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Build the actionable error for an RSA algorithm on a build without ext-openssl.
     *
     * Names the algorithm asked for, the extension that is missing, the
     * zero-dependency alternative, and how to install the extension — the three
     * things an operator needs to get moving again.
     *
     * @param string $algorithm The RSA algorithm that was requested
     * @return string The full error message
     */
    private static function rs256UnavailableMessage(string $algorithm): string
    {
        return "JWT algorithm '{$algorithm}' requires ext-openssl, which is NOT available in this PHP build"
            . ' (Tina4 suggests that extension rather than requiring it).'
            . ' Tina4 needs no extension to sign a JWT: '
            . implode('/', array_keys(self::HMAC_DIGESTS))
            . ' use the built-in hash_hmac and are the cross-framework standard —'
            . ' set TINA4_JWT_ALGORITHM=HS256 (or pass $algorithm) to use them.'
            . " To keep {$algorithm}, install ext-openssl (Debian/Ubuntu: `apt install php-openssl`;"
            . ' Alpine: `apk add php-openssl`; Docker: `docker-php-ext-install openssl`) and make sure'
            . ' none of ' . implode(', ', self::RSA_FUNCTIONS) . ' is listed in the php.ini'
            . ' `disable_functions` directive.';
    }

    /**
     * The default token lifetime in MINUTES: TINA4_TOKEN_EXPIRES_IN, else the
     * older name TINA4_TOKEN_LIMIT, else 60. One rule for every helper that
     * mints a token (getToken, refreshToken and Frond's form tokens). A setting
     * that is not a positive whole number is reported once and the default is
     * used, so a typo can never make tokens immortal.
     */
    public static function tokenLifetimeMinutes(): int
    {
        foreach (['TINA4_TOKEN_EXPIRES_IN', 'TINA4_TOKEN_LIMIT'] as $name) {
            $raw = DotEnv::getEnv($name);
            if ($raw === null || trim($raw) === '') {
                continue;
            }
            $value = trim($raw);
            if (ctype_digit($value) && (int)$value > 0) {
                return (int)$value;
            }
            if (!isset(self::$reportedBadLifetimes["$name=$raw"])) {
                self::$reportedBadLifetimes["$name=$raw"] = true;
                self::logWarning("Auth: {$name}='{$raw}' is not a positive whole number of minutes; tokens use the default lifetime of "
                    . self::DEFAULT_TOKEN_LIFETIME_MINUTES . ' minutes.');
            }
            return self::DEFAULT_TOKEN_LIFETIME_MINUTES;
        }
        return self::DEFAULT_TOKEN_LIFETIME_MINUTES;
    }

    /**
     * A requested lifetime in minutes, or the configured default: null or 0
     * means tokenLifetimeMinutes(), and a negative lifetime falls back to it
     * too (reported once). A token is never minted without exp, and never
     * minted already expired by accident.
     */
    private static function effectiveLifetime(?int $minutes): int
    {
        if ($minutes !== null && $minutes > 0) {
            return $minutes;
        }
        if ($minutes !== null && $minutes < 0 && !isset(self::$reportedBadLifetimes["expiresIn=$minutes"])) {
            self::$reportedBadLifetimes["expiresIn=$minutes"] = true;
            self::logWarning("Auth: a token lifetime of {$minutes} minutes is not positive; the configured default lifetime is used instead.");
        }
        return self::tokenLifetimeMinutes();
    }

    /**
     * The token from an "Authorization: Bearer <token>" value, or null.
     *
     * The scheme name is matched without regard to case (RFC 9110 s11.1) and
     * blanks around the scheme and the token are ignored, so "bearer x",
     * "BEARER x" and "Bearer  x" all yield "x".
     */
    public static function bearerFromHeader(?string $value): ?string
    {
        if ($value === null || !preg_match('/^\s*bearer\s+(\S(?:.*\S)?)\s*$/is', $value, $m)) {
            return null;
        }
        return $m[1];
    }

    /**
     * True when a VERIFIED payload may stand for a caller's identity.
     *
     * A payload whose "type" claim is a reserved non-identity purpose (a Frond
     * form token) is refused. Application payloads are otherwise untouched: an
     * app that puts "type" => "admin" in its own auth token is unaffected.
     *
     * @param array<string, mixed>|null $payload A payload returned by validToken()
     */
    public static function isIdentityPayload(?array $payload): bool
    {
        return $payload !== null
            && !in_array($payload['type'] ?? null, self::NON_IDENTITY_TOKEN_TYPES, true);
    }

    /**
     * The actionable error for a weak HMAC key, or null when the key is usable.
     */
    public static function insecureSecretMessage(string $secret): ?string
    {
        $length = strlen($secret);
        if ($length >= self::MIN_SECRET_BYTES) {
            return null;
        }
        $what = $length === 0 ? 'is not set' : "is {$length} bytes";
        return "Auth: TINA4_SECRET {$what}; an HMAC JWT secret must be at least "
            . self::MIN_SECRET_BYTES . ' bytes. Generate one with `openssl rand -hex 32` and set '
            . 'TINA4_SECRET in your environment or .env.';
    }

    /**
     * Refuse to boot with a secret that makes tokens forgeable (ADR-0079 s2).
     *
     * Outside dev a blank TINA4_SECRET is refused; in any mode a set-but-short
     * one is refused. Dev with a blank secret has already had one minted into
     * .env.local by ensureDevSecret(). RS256 keys are PEMs and are not measured.
     *
     * @throws \RuntimeException with the actionable message
     */
    public static function requireBootSecret(): void
    {
        $algorithm = trim((string)(getenv('TINA4_JWT_ALGORITHM') ?: ($_ENV['TINA4_JWT_ALGORITHM'] ?? 'HS256')));
        if (in_array($algorithm, self::RSA_ALGORITHMS, true)) {
            return;
        }
        $secret = self::resolveSecret();
        if ($secret === '' && self::isDev()) {
            return;
        }
        $message = self::insecureSecretMessage($secret);
        if ($message !== null) {
            throw new \RuntimeException($message);
        }
    }

    /** True when running in dev (TINA4_DEBUG truthy). */
    private static function isDev(): bool
    {
        return DotEnv::isTruthy((getenv('TINA4_DEBUG') ?: ($_ENV['TINA4_DEBUG'] ?? '')) ?: '');
    }

    /** True when a CI env var is truthy (de-facto CI indicator). */
    private static function isCi(): bool
    {
        return DotEnv::isTruthy((getenv('CI') ?: ($_ENV['CI'] ?? '')) ?: '');
    }

    /** True when TINA4_ENV is "production". */
    private static function isProduction(): bool
    {
        $env = (getenv('TINA4_ENV') ?: ($_ENV['TINA4_ENV'] ?? '')) ?: 'development';
        return $env === 'production';
    }

    /** Emit the actionable blank-secret warning (Log if available, else trigger_error). */
    private static function warnBlankSecret(): void
    {
        self::logWarning(self::BLANK_SECRET_WARNING);
    }

    /** Log at INFO via Tina4 Log if present, else print to stderr. */
    private static function logInfo(string $message): void
    {
        if (class_exists(Log::class)) {
            Log::info($message);
            return;
        }
        fwrite(STDERR, $message . PHP_EOL);
    }

    /** Log at WARNING via Tina4 Log if present, else trigger a user warning. */
    private static function logWarning(string $message): void
    {
        if (class_exists(Log::class)) {
            Log::warning($message);
            return;
        }
        trigger_error($message, E_USER_WARNING);
    }

    // ── JWT ────────────────────────────────────────────────────────

    /**
     * Create a signed JWT token.
     *
     * No "nbf" (not-before) claim is stamped — a token is usable the moment it is
     * issued. Parity with the Python and Node masters; a caller that wants a
     * post-dated token passes its own nbf in $payload.
     *
     * @param array           $payload   Claims to include in the token
     * @param string|int|null $secret    Signing secret, or expiresIn int for back-compat (null = read from SECRET env var)
     * @param int|null        $expiresIn Token lifetime in MINUTES; null or 0 = TINA4_TOKEN_EXPIRES_IN, then
     *                                   TINA4_TOKEN_LIMIT, then 60. A negative lifetime falls back to that
     *                                   default too, with one warning. Every token carries exp.
     * @param string|null     $algorithm Signing algorithm; null = TINA4_JWT_ALGORITHM, then HS256
     * @return string Encoded JWT (header.payload.signature)
     * @throws \InvalidArgumentException When $algorithm / TINA4_JWT_ALGORITHM names an unsupported algorithm
     * @throws \RuntimeException When RS256 is asked for on a build without ext-openssl
     * @throws \JsonException When the payload cannot be JSON-encoded (for example a string that is
     *   not valid UTF-8): a token with an empty payload would otherwise be signed and handed out
     *
     * @deprecated since 3.11.22 — $expiresIn was previously seconds; it is now MINUTES
     *             to match Python (tina4_python.auth.get_token) and Ruby. Existing callers
     *             passing seconds will produce tokens that live ~60x longer than intended.
     */
    public static function getToken(array $payload, #[\SensitiveParameter] string|int|null $secret = null, ?int $expiresIn = null, ?string $algorithm = null): string
    {
        // Back-compat: if secret is an int it was passed as expiresIn (old 2-arg form)
        if (is_int($secret)) {
            $expiresIn = $secret;
            $secret = null;
        }
        $secret = $secret ?? (getenv('TINA4_SECRET') ?: ($_ENV['TINA4_SECRET'] ?? '')) ?: '';
        if ($secret === '') {
            self::warnBlankSecret();
        }

        $algorithm = self::resolveAlgorithm($algorithm);
        $header = ['alg' => $algorithm, 'typ' => 'JWT'];

        $expiresIn = self::effectiveLifetime($expiresIn);
        $now = time();
        $payload['iat'] = $now;
        // expiresIn is MINUTES (parity with Python/Ruby) — convert to seconds for
        // the exp claim. Always stamped: a token without exp would never expire.
        $payload['exp'] = $now + ($expiresIn * 60);

        $segments = [];
        $segments[] = self::base64urlEncode(json_encode($header, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $segments[] = self::base64urlEncode(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $signingInput = implode('.', $segments);
        $signature = self::sign($signingInput, $secret, $algorithm);

        $segments[] = $signature;

        return implode('.', $segments);
    }

    /**
     * Validate a JWT token's signature and expiry.
     *
     * @param string      $token     The JWT string
     * @param string|null $secret    Verification secret / PEM public key (null = read from TINA4_SECRET env var)
     * @param string|null $algorithm Expected algorithm; null = TINA4_JWT_ALGORITHM, then HS256
     * @return array<string,mixed>|null Decoded payload on success, null if invalid/expired/not-yet-valid/malformed
     * @throws \InvalidArgumentException When $algorithm / TINA4_JWT_ALGORITHM names an unsupported algorithm
     * @throws \RuntimeException When RS256 is the CONFIGURED algorithm on a build without ext-openssl.
     *   Note this fires on our own configuration, never on the token's header claim: a token whose
     *   header advertises RS256 while we are configured for HMAC is REJECTED (null), not an error.
     *
     * 3.13.0 — return type changed from `bool` to `array|null`. The decoded
     * payload is returned on success, matching the convention used by
     * firebase/php-jwt and python-jose. Legacy `if (Auth::validToken($t))`
     * patterns keep working because a non-empty array is truthy and null is
     * falsy. Callers that want the payload no longer need a separate
     * `getPayload($t)` call.
     */
    public static function validToken(string $token, #[\SensitiveParameter] ?string $secret = null, ?string $algorithm = null): ?array
    {
        $secret = $secret ?? (getenv('TINA4_SECRET') ?: ($_ENV['TINA4_SECRET'] ?? '')) ?: '';
        if ($secret === '') {
            self::warnBlankSecret();
        }
        $algorithm = self::resolveAlgorithm($algorithm);
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }

        [$headerB64, $payloadB64, $signatureB64] = $parts;

        $signingInput = "$headerB64.$payloadB64";

        // Pin the algorithm to OUR configured one instead of trusting the token's
        // header. A token asking to be verified as anything else — "none", a
        // weaker HMAC, or an RSA alg when we are configured for HMAC — is refused
        // before any signature work, which is what blocks alg substitution.
        $headerJson = self::base64urlDecode($headerB64);
        if ($headerJson === false) {
            return null;
        }
        $header = json_decode($headerJson, true);
        if (!is_array($header) || ($header['alg'] ?? null) !== $algorithm) {
            return null;
        }

        // Verify signature
        if (in_array($algorithm, self::RSA_ALGORITHMS, true)) {
            $sigBytes = self::base64urlDecode($signatureB64);
            $publicKey = self::rsaVerificationKey($secret);
            if ($sigBytes === false || $publicKey === false) {
                return null;
            }
            $result = openssl_verify($signingInput, $sigBytes, $publicKey, OPENSSL_ALGO_SHA256);
            if ($result !== 1) {
                return null;
            }
        } else {
            // A blank or short HMAC key verifies tokens anyone can mint, so the
            // token is REJECTED (fail closed with a 401, never a 500) and the
            // operator is told why. ADR-0079 s2.
            $weak = self::insecureSecretMessage($secret);
            if ($weak !== null) {
                self::logWarning($weak);
                return null;
            }
            $expected = self::sign($signingInput, $secret, $algorithm);
            if (!hash_equals($expected, $signatureB64)) {
                return null;
            }
        }

        // Decode payload
        $payloadJson = self::base64urlDecode($payloadB64);
        return $payloadJson === false ? null : self::verifiedClaims($payloadJson);
    }

    /**
     * Decode a VERIFIED payload and apply the claim rules: only a JSON object,
     * exp and nbf honoured. Returns the claims, or null.
     *
     * @return array<string, mixed>|null
     */
    private static function verifiedClaims(string $payloadJson): ?array
    {
        // Only a JSON object is a token payload. A list has no claims to check,
        // and a non-empty one would read as a valid login to `if (validToken())`.
        if (!(json_decode($payloadJson) instanceof \stdClass)) {
            return null;
        }
        $payload = json_decode($payloadJson, true);
        if (!is_array($payload)) {
            return null;
        }

        $now = time();

        // RFC 7519 §4.1.4: "The processing of the 'exp' claim requires that the
        // current date/time MUST be before the expiration date/time". now == exp
        // is therefore ALREADY expired, so the test is >=, not >. With an integer
        // clock, > accepted an expired token for a full extra second.
        //
        // array_key_exists, not isset: isset() is false for null, so an
        // `exp: null` claim read as "no exp at all" and the token never expired.
        if (array_key_exists('exp', $payload)) {
            $exp = self::numericDate($payload['exp']);
            if ($exp === null || $now >= $exp) {
                return null;
            }
        }

        // "nbf" (not-before): a post-dated token is not valid yet, tolerating
        // JWT_LEEWAY_SECONDS of clock skew (RFC 7519 §4.1.5 permits it). A token
        // with no nbf claim is unconstrained, which is what keeps this
        // non-breaking for every token already in circulation.
        if (array_key_exists('nbf', $payload)) {
            $nbf = self::numericDate($payload['nbf']);
            if ($nbf === null || $now + self::JWT_LEEWAY_SECONDS < $nbf) {
                return null;
            }
        }

        return $payload;
    }

    /**
     * The key that verifies an RSA signature: the PEM itself when it is a
     * public key, else the public half of a private-key PEM. One configured
     * key must round-trip in a single-service app, where TINA4_SECRET holds
     * the PRIVATE key that signs (the Python and Node behaviour).
     */
    private static function rsaVerificationKey(#[\SensitiveParameter] string $pem): \OpenSSLAsymmetricKey|false
    {
        $publicKey = openssl_pkey_get_public($pem);
        if ($publicKey !== false) {
            return $publicKey;
        }
        $privateKey = openssl_pkey_get_private($pem);
        $details = $privateKey !== false ? openssl_pkey_get_details($privateKey) : false;
        return is_array($details) && isset($details['key']) ? openssl_pkey_get_public($details['key']) : false;
    }

    /**
     * Get the payload from a JWT WITHOUT verifying the signature or expiration.
     * Maps to Python: get_payload(token)
     *
     * @param string $token The JWT string
     * @return array<string, mixed>|null Decoded payload, or null if malformed
     */
    public static function getPayload(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }

        $payloadJson = self::base64urlDecode($parts[1]);
        if ($payloadJson === false) {
            return null;
        }

        $payload = json_decode($payloadJson, true);
        return is_array($payload) ? $payload : null;
    }

    // ── Password Hashing ──────────────────────────────────────────

    /**
     * Hash a password using PBKDF2-HMAC-SHA256.
     *
     * @param string      $password   The plaintext password
     * @param string|null $salt       Optional salt (hex-encoded); random if null
     * @param int         $iterations PBKDF2 iteration count, a whole number from 1 to MAX_PASSWORD_ITERATIONS
     * @return string Format: "pbkdf2_sha256$iterations$salt$hash"
     * @throws \ValueError When $iterations is outside 1..MAX_PASSWORD_ITERATIONS
     */
    public static function hashPassword(string $password, ?string $salt = null, int $iterations = 260000): string
    {
        if ($iterations < 1 || $iterations > self::MAX_PASSWORD_ITERATIONS) {
            throw new \ValueError('iterations must be a whole number from 1 to ' . self::MAX_PASSWORD_ITERATIONS);
        }
        if ($salt === null) {
            $salt = bin2hex(random_bytes(16));
        }

        $hash = hash_pbkdf2('sha256', $password, $salt, $iterations, 64, false);

        return "pbkdf2_sha256\${$iterations}\${$salt}\${$hash}";
    }

    /**
     * Check a password against a PBKDF2 hash string.
     * Maps to Python: check_password(hashed, password)
     *
     * @param string $password The plaintext password to verify
     * @param string $hash     The stored hash string (pbkdf2_sha256$iterations$salt$hash)
     * @return bool True if the password matches
     */
    public static function checkPassword(string $password, string $hash): bool
    {
        $parts = explode('$', $hash);
        if (count($parts) !== 4 || $parts[0] !== 'pbkdf2_sha256') {
            return false;
        }

        [, $iterations, $salt, $expectedHash] = $parts;
        // A stored value that is not a well-formed hash is refused, never thrown:
        // the iteration count must be plain digits and a whole number from 1 to
        // MAX_PASSWORD_ITERATIONS ("1000x" or "0" used to be read as 1000 or passed
        // to hash_pbkdf2, which throws; a 20-digit count was cast to the largest
        // integer and the check never finished). The cast saturates, never wraps,
        // so a longer digit string still compares above the ceiling.
        if (!ctype_digit($iterations) || (int)$iterations < 1 || (int)$iterations > self::MAX_PASSWORD_ITERATIONS
            || $salt === '' || $expectedHash === '') {
            return false;
        }

        try {
            $computed = hash_pbkdf2('sha256', $password, $salt, (int)$iterations, 64, false);
        } catch (\ValueError) {
            return false;
        }

        return hash_equals($expectedHash, $computed);
    }

    /**
     * True when a stored hash should be replaced at the next sign-in.
     * Maps to Python: needs_rehash(hashed, iterations)
     *
     * After checkPassword() accepts a password, store hashPassword($password) in
     * place of the old hash when this is true: the stored value is not in the
     * pbkdf2_sha256$iterations$salt$hash form, or it uses fewer iterations than
     * $iterations (the default 260000). A hash at or above the count is left alone.
     *
     * @param string $hash       The stored hash string
     * @param int    $iterations The iteration count new hashes use
     * @return bool True when the hash should be rewritten
     */
    public static function needsRehash(string $hash, int $iterations = 260000): bool
    {
        $parts = explode('$', $hash);
        if (count($parts) !== 4 || $parts[0] !== 'pbkdf2_sha256' || $parts[2] === '' || $parts[3] === '') {
            return true;
        }
        if (!ctype_digit($parts[1])) {
            return true;
        }
        $count = (int)$parts[1];
        return $count < $iterations || $count > self::MAX_PASSWORD_ITERATIONS;
    }

    // ── Middleware Helper ──────────────────────────────────────────

    /**
     * Create an auth middleware callable that verifies Bearer JWT tokens.
     *
     * The middleware extracts the Bearer token from the Authorization header,
     * verifies it, and attaches the decoded payload to the request attributes.
     * Returns a 401 response if the token is missing, invalid, or expired.
     * Secret and algorithm are read from env (TINA4_SECRET, TINA4_JWT_ALGORITHM).
     *
     * @return callable Middleware function (Request $request) => ?array
     */
    public static function middleware(): callable
    {
        return function (object $request): ?array {
            $token = self::bearerFromHeader($request->header('Authorization') ?? '');

            if ($token === null) {
                return null; // No token — signal 401
            }

            $payload = self::validToken($token);
            // Invalid, expired, or a form token (not an identity, ADR-0079 s1)
            return self::isIdentityPayload($payload) ? $payload : null;
        };
    }

    // ── Token Refresh ─────────────────────────────────────────────

    /**
     * Refresh a JWT token — validate then re-sign with fresh expiry.
     * Maps to Python: refresh_token(token, expires_in)
     *
     * @param string $token     The existing JWT
     * @param int|null $expiresIn New lifetime in MINUTES; null = the configured default (see getToken)
     * @return string|null New JWT on success, null if original token is invalid
     *
     * @deprecated since 3.11.22 — $expiresIn was previously seconds; it is now MINUTES
     *             to match Python (tina4_python.auth.refresh_token) and Ruby.
     */
    public static function refreshToken(string $token, ?int $expiresIn = null): ?string
    {
        $payload = self::validToken($token);
        if ($payload === null) {
            return null;
        }
        // Refresh preserves PURPOSE: a form token comes back as a form token
        // (CSRF rotation) and so can still never pass an identity gate. The
        // route gate issues a FreshToken only for an identity token. ADR-0079 s1.

        // Remove old timing claims — getToken sets fresh ones
        unset($payload['iat'], $payload['exp']);

        return self::getToken($payload, null, $expiresIn);
    }

    /**
     * Authenticate a request by extracting and validating the Bearer token.
     * Maps to Python: authenticate_request(headers)
     * Both overrides are optional and are forwarded to validToken(); when either is
     * null it resolves from env (TINA4_SECRET, TINA4_JWT_ALGORITHM).
     *
     * @param array<string, string> $headers   Request headers (key => value)
     * @param string|null           $secret    Verification secret (null = read from TINA4_SECRET env var)
     * @param string|null           $algorithm Expected algorithm (null = TINA4_JWT_ALGORITHM, then HS256)
     * @return array<string, mixed>|null Decoded payload on success, null on failure
     * @throws \InvalidArgumentException When $algorithm / TINA4_JWT_ALGORITHM names an unsupported algorithm
     */
    public static function authenticateRequest(array $headers, ?string $secret = null, ?string $algorithm = null): ?array
    {
        $token = self::bearerFromHeader($headers['Authorization'] ?? $headers['authorization'] ?? '');

        if ($token !== null) {

            // Try JWT first — both overrides are forwarded; $algorithm used to be
            // accepted and then dropped on the floor, so a caller asking for a
            // different algorithm silently got the env one.
            $payload = self::validToken($token, $secret, $algorithm);
            if ($payload !== null) {
                // A form token is not an identity (ADR-0079 s1).
                return self::isIdentityPayload($payload) ? $payload : null;
            }

            // Fallback: treat Bearer value as API key
            if (self::validateApiKey($token)) {
                return ['_auth' => 'api_key'];
            }
        }

        return null;
    }

    /**
     * Validate an API key by comparing against the configured key.
     * Maps to Python: validate_api_key(provided)
     *
     * @param string $provided The API key provided in the request
     * @param string|null $expected The expected API key (defaults to TINA4_API_KEY env var)
     * @return bool True if the API key is valid
     */
    public static function validateApiKey(string $provided, ?string $expected = null): bool
    {
        if ($expected === null) {
            $expected = DotEnv::getEnv('TINA4_API_KEY');
        }

        if ($expected === null || $expected === '') {
            return false;
        }

        return hash_equals($expected, $provided);
    }

    // ── Internal Helpers ──────────────────────────────────────────

    /**
     * Coerce an RFC 7519 NumericDate claim to seconds, else null.
     *
     * RFC 7519 §2 defines "exp"/"nbf"/"iat" as a NumericDate — a JSON numeric
     * value. A claim that is PRESENT but not a number is malformed, and a
     * malformed constraint must never read as "no constraint": treating a
     * non-numeric exp as absent turns a broken token into one that never
     * expires. Booleans are rejected explicitly so `exp: true` cannot compare as
     * the year 1970.
     *
     * A float outside the integer range is kept as a float: casting it to int
     * wrapped it into some other number, so a far-future nbf read as the past
     * and a far-future exp as already expired. A value that is not finite is
     * not a date at all.
     *
     * @param mixed $value The raw decoded claim value
     * @return int|float|null Seconds, or null when the claim is not a finite number
     */
    private static function numericDate(mixed $value): int|float|null
    {
        if (is_bool($value) || (!is_int($value) && !is_float($value))) {
            return null;
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                return null;
            }
            if ($value >= PHP_INT_MAX || $value < PHP_INT_MIN) {
                return $value;
            }
        }

        return (int)$value;
    }

    /**
     * Base64url-encode data (RFC 7515).
     */
    private static function base64urlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * Base64url-decode data (RFC 7515).
     */
    private static function base64urlDecode(string $data): string|false
    {
        $remainder = strlen($data) % 4;
        if ($remainder !== 0) {
            $data .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($data, '-_', '+/'), true);
        return $decoded;
    }

    /**
     * Sign a message using the specified algorithm.
     *
     * @param string $message   The message to sign
     * @param string $secret    Secret key (HMAC) or PEM private key (RS256)
     * @param string $algorithm A resolved algorithm — HS256, HS384, HS512 or RS256
     * @return string Base64url-encoded signature
     * @throws \InvalidArgumentException When $algorithm is not a supported algorithm, or when
     *   an RSA algorithm is given a secret that is not a usable PEM private key
     */
    private static function sign(string $message, #[\SensitiveParameter] string $secret, string $algorithm): string
    {
        if (in_array($algorithm, self::RSA_ALGORITHMS, true)) {
            // Availability is gated in resolveAlgorithm(), the single entry point
            // for both signing and verification — no openssl_* call is reachable
            // here on a build without the extension.
            $privateKey = openssl_pkey_get_private($secret);
            if ($privateKey === false) {
                // Without this, the false flows into openssl_sign(), $signature
                // stays null, and the caller gets a TypeError blaming
                // base64urlEncode() — an error naming the wrong function and
                // never mentioning the key.
                throw new \InvalidArgumentException(
                    "JWT algorithm '{$algorithm}' signs with a PEM-encoded RSA PRIVATE KEY, but the secret"
                    . ' supplied could not be parsed as one. Pass the private-key PEM (the'
                    . ' "-----BEGIN PRIVATE KEY-----" block) as $secret, or via TINA4_SECRET.'
                );
            }
            openssl_sign($message, $signature, $privateKey, OPENSSL_ALGO_SHA256);
            return self::base64urlEncode($signature);
        }

        // HMAC family — the digest comes from the algorithm, never hardcoded, so
        // the header's "alg" always names the digest that produced this signature.
        $digest = self::HMAC_DIGESTS[$algorithm] ?? throw new \InvalidArgumentException(
            "Unsupported JWT algorithm '{$algorithm}' reached the signer."
        );

        $weak = self::insecureSecretMessage($secret);
        if ($weak !== null) {
            throw new \InvalidArgumentException($weak);
        }
        return self::base64urlEncode(hash_hmac($digest, $message, $secret, true));
    }
}
