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

namespace Tina4\Middleware;

use Tina4\Auth;
use Tina4\CsrfCookie;
use Tina4\DotEnv;
use Tina4\Middleware;
use Tina4\Request;
use Tina4\Response;
use Tina4\Session;

/**
 * CSRF middleware — validates form tokens on state-changing requests.
 *
 * NOT attached by default: with TINA4_CSRF unset the middleware is NOT attached
 * at boot (see attachFromEnv()), so a default app has no CSRF gate. Set
 * TINA4_CSRF=true (or 1/yes/on) and the framework auto-attaches it at boot so
 * every write is gated; or register it explicitly via
 * Router::use(CsrfMiddleware::class). Once attached it enforces unless the kill
 * switch TINA4_CSRF=false (or 0/no) is set — so with it attached but TINA4_CSRF
 * unset, enforcement is ON (the attach is the opt-in).
 *
 * Behaviour:
 *   - Skips GET, HEAD, OPTIONS requests.
 *   - Skips routes that opt out with ->noCsrf() / @no_csrf() (webhooks).
 *     ->noAuth() does NOT skip CSRF (#265): a public form can be open to
 *     anonymous visitors AND still protected against cross-site posts.
 *   - Fails CLOSED: with TINA4_SECRET unset the signing secret resolves to
 *     blank (there is NO built-in default), and a blank HMAC key is publicly
 *     reproducible — so no token can be trusted and every write is rejected
 *     (403). This is the SEC-01 no-default-secret guarantee.
 *   - Skips requests whose Authorization: Bearer value is a valid identity
 *     token or the TINA4_API_KEY (API clients).
 *   - TINA4_CSRF is read through DotEnv::getEnv ($_ENV, then getenv), like
 *     every other setting.
 *   - Checks request->body["formToken"] then request->headers["X-Form-Token"].
 *   - Rejects if token found in request->query["formToken"] (log warning, 403).
 *   - Validates token with Auth::validToken using the resolved SECRET, and
 *     enforces that the token's `type` claim is `form` — a non-form JWT
 *     presented in the formToken slot is rejected.
 *   - Session binding fails closed: a token carrying session_id passes only
 *     on that session (read via Session::getSessionId()); an unbound token
 *     passes only when the request carries no session at all.
 *   - Returns 403 with response->error("CSRF_INVALID", ...) on failure.
 */
class CsrfMiddleware
{
    /**
     * Standardized middleware hook — validates CSRF token before the route handler.
     *
     * @param Request $request
     * @param Response $response
     * @return array{0: Request, 1: Response}
     */
    public static function beforeCsrf(Request $request, Response $response): array
    {
        // Check if CSRF is explicitly disabled via env. Read through
        // DotEnv::getEnv like every other setting ($_ENV first, then getenv),
        // so a value a loader left only in $_ENV is honoured too.
        $csrfEnv = DotEnv::getEnv('TINA4_CSRF');
        if ($csrfEnv !== null && in_array(strtolower(trim($csrfEnv)), ['false', '0', 'no'], true)) {
            return [$request, $response];
        }

        // Skip safe HTTP methods
        $method = strtoupper($request->method ?? 'GET');
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return [$request, $response];
        }

        // Skip routes that explicitly opt OUT of CSRF with ->noCsrf() / @no_csrf() —
        // the escape hatch for server-to-server endpoints (webhooks, callbacks) that
        // carry no browser session and so have no cross-site-forgery surface.
        // ->noAuth() no longer skips CSRF (#265): a PUBLIC form must be able to be
        // both open to anonymous visitors AND protected against cross-site posts, so
        // a form token is still validated on an anonymous write route. noAuth controls
        // IDENTITY (who), CSRF controls ORIGIN (did our own form send it) — they are
        // orthogonal, and a webhook opts out of CSRF explicitly.
        $handler = $request->handler ?? null;
        if ($handler !== null) {
            $noCsrf = false;
            if (is_array($handler) && isset($handler['noCsrf'])) {
                $noCsrf = (bool)$handler['noCsrf'];
            } elseif (is_object($handler) && property_exists($handler, 'noCsrf')) {
                $noCsrf = (bool)$handler->noCsrf;
            }
            if ($noCsrf) {
                return [$request, $response];
            }
        }

        // Resolve the signing secret ONCE, fail-closed (blank when TINA4_SECRET
        // is unset — there is NO built-in default). A blank HMAC key is publicly
        // reproducible, so a token signed with it (or with the retired public
        // 'tina4-default-secret') is a forgery: reject every write rather than
        // validate against a guessable key. SEC-01, fail closed hard.
        $secret = Auth::resolveSecret();
        if ($secret === '') {
            return [$request, $response->error(
                'CSRF_INVALID',
                'CSRF token cannot be validated: TINA4_SECRET is not set',
                403
            )];
        }

        // Skip requests with a valid Bearer token (API clients). The secret is
        // non-blank here, so a valid bearer is genuinely trusted.
        $authHeader = $request->headers['Authorization']
            ?? $request->headers['authorization']
            ?? '';
        // The scheme is read with the shared helper, so "bearer" and "BEARER"
        // count like "Bearer" (RFC 9110 s11.1). A value with whitespace around
        // it still does not excuse the request from the form-token check: only
        // "<scheme> <token>" with exactly one space and no padding skips it.
        $bearerToken = Auth::bearerFromHeader($authHeader) ?? '';
        if ($bearerToken !== '' && $authHeader !== substr($authHeader, 0, 6) . ' ' . $bearerToken) {
            $bearerToken = '';
        }
        if ($bearerToken !== '') {
            // Only an IDENTITY token marks an API client; a form token in the
            // Bearer slot is not one and does not skip the check (ADR-0079 s1).
            if ($bearerToken !== '' && Auth::isIdentityPayload(Auth::validToken($bearerToken, $secret))) {
                return [$request, $response];
            }
            // The TINA4_API_KEY authenticates a client, not a browser: no form
            // token is asked of it either.
            if ($bearerToken !== '' && Auth::validateApiKey($bearerToken)) {
                return [$request, $response];
            }
        }

        // Reject if token is in query string (security risk)
        $query = $request->query ?? $request->params ?? [];
        if (is_array($query) && !empty($query['formToken'])) {
            error_log('[Tina4 CSRF] Token found in query string — rejected for security');
            return [$request, $response->error(
                'CSRF_INVALID',
                'Form token must not be sent in the URL query string',
                403
            )];
        }

        // Extract token: body first, then header
        $token = null;
        $body = $request->body ?? [];
        if (is_array($body) && !empty($body['formToken'])) {
            $token = $body['formToken'];
        } elseif (is_object($body) && !empty($body->formToken)) {
            $token = $body->formToken;
        }

        if (empty($token)) {
            $token = $request->headers['X-Form-Token']
                ?? $request->headers['x-form-token']
                ?? '';
        }

        if (empty($token)) {
            return [$request, $response->error(
                'CSRF_INVALID',
                'Invalid or missing form token',
                403
            )];
        }

        // Validate the token signature / expiry against the resolved secret.
        if (!Auth::validToken($token, $secret)) {
            return [$request, $response->error(
                'CSRF_INVALID',
                'Invalid or missing form token',
                403
            )];
        }

        $payload = Auth::getPayload($token) ?? [];

        // Enforce the form-token TYPE — a valid signature is not enough: a
        // non-form JWT (e.g. an auth/session token) must never be accepted in
        // the formToken slot.
        if (($payload['type'] ?? null) !== 'form') {
            return [$request, $response->error(
                'CSRF_INVALID',
                'Invalid or missing form token',
                403
            )];
        }

        // Session binding, fail closed: see sessionBindingHolds().
        // A token rendered for a visitor with no session is bound to the signed
        // tina4_csrf cookie (ADR-0119): it passes only with a cookie the server
        // signed whose value matches the token's binding.
        if (array_key_exists(CsrfCookie::BINDING_CLAIM, $payload)) {
            $cookie = $request->cookies[CsrfCookie::COOKIE_NAME] ?? null;
            if (!CsrfCookie::bindingHolds($payload[CsrfCookie::BINDING_CLAIM], $cookie, $secret)) {
                return [$request, $response->error(
                    'CSRF_INVALID',
                    'Invalid or missing form token',
                    403
                )];
            }
            if (($payload['session_id'] ?? '') === '') {
                return [$request, $response];
            }
        }

        if (!self::sessionBindingHolds($payload['session_id'] ?? null, self::currentSessionId($request))) {
            return [$request, $response->error(
                'CSRF_INVALID',
                'Invalid or missing form token',
                403
            )];
        }

        return [$request, $response];
    }

    /**
     * The id of the session this request carries, or null when none resolves.
     *
     * Read through Session::getSessionId(), the id Frond's form_token() binds
     * to. Never $session->get('session_id'): that is a DATA key nothing sets,
     * so it could only ever stand in for the real id. PHP's native session is
     * the fallback only when the request has no Tina4 session id, which is
     * also Frond's own fallback order.
     */
    private static function currentSessionId(Request $request): ?string
    {
        $session = $request->session ?? null;
        $sessionId = $session instanceof Session ? $session->getSessionId() : '';
        if ($sessionId === '' && session_status() === PHP_SESSION_ACTIVE) {
            $sessionId = (string)session_id();
        }
        return $sessionId !== '' ? $sessionId : null;
    }

    /**
     * Whether a form token's session binding admits this request.
     *
     * A bound token (a non-empty session_id claim) passes only on the session
     * it was rendered for: a different session, or none that resolves, is
     * refused.
     *
     * An unbound token passes only when the request carries no session at all.
     * Every dispatched request has a session before a template renders, and
     * form_token() binds to it (keeping a fresh session alive), so the normal
     * form flow never produces an unbound token. One comes only from a render
     * outside any request or a hand-minted Auth::getToken(['type' => 'form']),
     * and accepting it on a request that has a session would let one visitor's
     * token be replayed against any other. With no session (the session layer
     * is down and degraded, ADR-0021) form_token() itself renders unbound
     * tokens, so forms keep working, and there is no session-borne credential
     * to forge.
     */
    private static function sessionBindingHolds(mixed $tokenSessionId, ?string $currentSessionId): bool
    {
        if ($tokenSessionId === null || $tokenSessionId === '') {
            return $currentSessionId === null;
        }
        return $currentSessionId !== null && $tokenSessionId === $currentSessionId;
    }

    /**
     * Auto-attach this middleware when TINA4_CSRF is enabled in the env.
     *
     * CSRF is OFF by default: with TINA4_CSRF unset the middleware is never
     * attached, so a default app has no CSRF gate. Setting TINA4_CSRF to a
     * truthy value (true/1/yes/on, case-insensitive, whitespace-trimmed)
     * attaches it globally so every state-changing route is gated — the env
     * flag is the switch, no code change needed. Idempotent (Middleware::use
     * de-dupes). Mirrors tina4_python's attach_csrf_from_env().
     *
     * The framework calls this once during App::start() (after routes are
     * discovered, before serving); a false/0/no value still lets an explicit
     * Router::use opt-in be disabled at runtime by the kill switch in
     * beforeCsrf().
     *
     * @return bool True when the middleware is now attached, false otherwise.
     */
    public static function attachFromEnv(): bool
    {
        $raw = DotEnv::getEnv('TINA4_CSRF');
        $value = $raw === null ? '' : strtolower(trim($raw));
        if (in_array($value, ['true', '1', 'yes', 'on'], true)) {
            Middleware::use(self::class);
            return true;
        }
        return false;
    }
}
