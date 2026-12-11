<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Tina4;

/**
 * The signed CSRF cookie for visitors without a session (ADR-0119).
 *
 * When form_token() renders for a visitor with no session, the token is bound to
 * a random value the browser keeps in the tina4_csrf cookie instead of to a
 * stored session, so an anonymous form page writes nothing to the session store.
 *
 *  - The cookie is "<value>.<signature>": the value is 32 random bytes, the
 *    signature an HMAC-SHA256 of it under TINA4_SECRET. A cookie the server did
 *    not sign is ignored, so a sibling subdomain cannot plant a value.
 *  - The token carries a keyed hash of the value (the csrf_cookie claim), never
 *    the value itself.
 *  - A response that sets the cookie or carries a cookie-bound token is sent with
 *    Cache-Control: no-store and the response cache never stores it.
 *
 * The format is pinned by csrf_contract.json (csrf_cookie), identical in the four
 * frameworks.
 */
final class CsrfCookie
{
    public const COOKIE_NAME = 'tina4_csrf';

    public const BINDING_CLAIM = 'csrf_cookie';

    private const SIGNATURE_LABEL = 'tina4-csrf-cookie|';

    private const BINDING_LABEL = 'tina4-csrf-binding|';

    /**
     * The state of the request being dispatched: the incoming cookie, the value
     * a token bound to, whether the response must set it, whether a token used it.
     *
     * @var array{incoming: ?string, value: ?string, issue: bool, used: bool}|null
     */
    private static ?array $state = null;

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function mac(string $secret, string $label, string $value): string
    {
        return self::b64(hash_hmac('sha256', $label . $value, $secret, true));
    }

    /**
     * A fresh cookie value: 32 bytes from the secure random source.
     *
     * @return string 43 characters of base64url without padding
     */
    public static function newValue(): string
    {
        return self::b64(random_bytes(32));
    }

    /**
     * The cookie for a value: "<value>.<signature>".
     *
     * @param string $value  The cookie value
     * @param string $secret The signing secret (TINA4_SECRET)
     * @return string The signed cookie
     */
    public static function sign(string $value, string $secret): string
    {
        return $value . '.' . self::mac($secret, self::SIGNATURE_LABEL, $value);
    }

    /**
     * The keyed hash of a value that a form token carries in its csrf_cookie claim.
     *
     * @param string $value  The cookie value
     * @param string $secret The signing secret (TINA4_SECRET)
     * @return string The binding
     */
    public static function binding(string $value, string $secret): string
    {
        return self::mac($secret, self::BINDING_LABEL, $value);
    }

    /**
     * The value inside a cookie whose signature verifies.
     *
     * @param mixed  $cookie The cookie as the request carried it
     * @param string $secret The signing secret (TINA4_SECRET)
     * @return string|null The value, or null when the cookie is missing, malformed or not signed by this secret
     */
    public static function verifiedValue(mixed $cookie, string $secret): ?string
    {
        if ($secret === '' || !is_string($cookie)) {
            return null;
        }
        $parts = explode('.', $cookie, 2);
        if (count($parts) !== 2 || preg_match('/^[A-Za-z0-9_-]{43}$/', $parts[0]) !== 1) {
            return null;
        }
        if (!hash_equals(self::mac($secret, self::SIGNATURE_LABEL, $parts[0]), $parts[1])) {
            return null;
        }
        return $parts[0];
    }

    /**
     * Whether a token's csrf_cookie claim matches a cookie the server signed.
     *
     * @param mixed  $claim  The token's csrf_cookie claim
     * @param mixed  $cookie The tina4_csrf cookie the request carried
     * @param string $secret The signing secret (TINA4_SECRET)
     * @return bool True when the cookie verifies and its value matches the claim
     */
    public static function bindingHolds(mixed $claim, mixed $cookie, string $secret): bool
    {
        $value = self::verifiedValue($cookie, $secret);
        if ($value === null || !is_string($claim)) {
            return false;
        }
        return hash_equals(self::binding($value, $secret), $claim);
    }

    /**
     * Open the cookie state for one dispatched request.
     *
     * @param Request $request The request being dispatched
     * @return array<string, mixed>|null The outer state, to hand back to endRequest()
     */
    public static function beginRequest(Request $request): ?array
    {
        $outer = self::$state;
        $incoming = $request->cookies[self::COOKIE_NAME] ?? null;
        self::$state = [
            'incoming' => is_string($incoming) ? $incoming : null,
            'value' => null,
            'issue' => false,
            'used' => false,
        ];
        return $outer;
    }

    /**
     * Close the cookie state of a request, restoring the outer one (a nested dispatch).
     *
     * @param array<string, mixed>|null $outer What beginRequest() returned
     */
    public static function endRequest(?array $outer): void
    {
        self::$state = $outer;
    }

    /**
     * The cookie value this request's anonymous form token binds to.
     *
     * A valid incoming cookie keeps its value, so a second tab does not break the
     * first one's form; otherwise a new value is minted and the response sets it.
     *
     * @param string $secret The signing secret (TINA4_SECRET)
     * @return string|null The value, or null outside a request
     */
    public static function bindValue(string $secret): ?string
    {
        if (self::$state === null) {
            return null;
        }
        if (self::$state['value'] === null) {
            self::$state['value'] = self::verifiedValue(self::$state['incoming'], $secret);
            if (self::$state['value'] === null) {
                self::$state['value'] = self::newValue();
                self::$state['issue'] = true;
            }
        }
        self::$state['used'] = true;
        return self::$state['value'];
    }

    /**
     * Whether the request being dispatched rendered a cookie-bound form token.
     *
     * @return bool True when it did
     */
    public static function inUse(): bool
    {
        return self::$state !== null && self::$state['used'];
    }

    /**
     * Mark a response that carries a cookie-bound token as never cacheable, and
     * set the cookie when this request minted it.
     *
     * @param Request  $request  The request, for the Secure flag
     * @param Response $response The response to mark
     * @param string   $secret   The signing secret (TINA4_SECRET)
     */
    public static function apply(Request $request, Response $response, string $secret): void
    {
        if (self::$state === null || !self::$state['used']) {
            return;
        }
        $response->header('Cache-Control', 'no-store');
        if (self::$state['issue']) {
            $attributes = [self::COOKIE_NAME . '=' . self::sign((string)self::$state['value'], $secret), 'Path=/', 'HttpOnly', 'SameSite=Lax'];
            if ($request->isSecure()) {
                $attributes[] = 'Secure';
            }
            $response->add_header('Set-Cookie', implode('; ', $attributes));
        }
    }
}
