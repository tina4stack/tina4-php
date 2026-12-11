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

use Tina4\DotEnv;
use Tina4\Request;
use Tina4\Response;

/**
 * Security headers middleware — auto-injects security headers on every response.
 *
 * Secure-by-default (SECHDR-DEC-01): the framework registers this in the default
 * middleware chain at boot via SecurityHeadersMiddleware::attach() (called
 * unconditionally from App::start), so a default Tina4 app ships the security
 * headers with no opt-in. HSTS is HTTPS-only.
 *
 * Configuration via environment variables:
 *   TINA4_FRAME_OPTIONS       — X-Frame-Options (default: "SAMEORIGIN")
 *   TINA4_HSTS                — Strict-Transport-Security max-age value
 *                                (default: "" = off; set to "31536000" to enable — HTTPS only)
 *   TINA4_CSP                 — Content-Security-Policy (default: "default-src 'self'")
 *   TINA4_REFERRER_POLICY     — Referrer-Policy (default: "strict-origin-when-cross-origin")
 *   TINA4_PERMISSIONS_POLICY  — Permissions-Policy (default: "camera=(), microphone=(), geolocation=()")
 *   TINA4_COOP                — Cross-Origin-Opener-Policy (default: "same-origin-allow-popups")
 *   TINA4_COEP                — Cross-Origin-Embedder-Policy (default: unset = no header;
 *                                require-corp | credentialless | unsafe-none)
 */
class SecurityHeadersMiddleware
{
    /**
     * Register this middleware in the default chain (secure-by-default).
     *
     * Unlike CSRF (opt-in via TINA4_CSRF) this is UNCONDITIONAL: a default app
     * ships the security headers with no opt-in — the SECHDR-DEC-01 posture that
     * closes the SECHDR-OFF-BY-DEFAULT gap. Idempotent (Middleware::use de-dupes).
     * Called once from App::start at boot.
     *
     * @return void
     */
    public static function attach(): void
    {
        \Tina4\Middleware::use(self::class);
        // Validate TINA4_COEP once, here at boot. The built-in server forks a
        // child per request (pcntl), and a child's warn-once memo dies with it,
        // so a bad value checked only per request would log on every request.
        // Checked in the parent, the memo is inherited by every child.
        self::resolveCoep();
    }

    /**
     * Standardized middleware hook — sets security headers before the route handler.
     *
     * @param Request $request
     * @param Response $response
     * @return array{0: Request, 1: Response}
     */
    public static function beforeSecurity(Request $request, Response $response): array
    {
        $canonical = self::canonicalHeaders();
        $response->header('X-Frame-Options', $canonical['X-Frame-Options']);
        $response->header('X-Content-Type-Options', $canonical['X-Content-Type-Options']);

        // HSTS is HTTPS-only (SECHDR-DEC-02): a downgrade-protection header on a
        // plain-HTTP response is inert at best and ships a bad max-age on an
        // unencrypted scheme at worst. Emit it ONLY when TINA4_HSTS is set AND the
        // request is HTTPS — Request::isSecureScheme honours x-forwarded-proto
        // (first hop) then $_SERVER['HTTPS'], the same source of truth the session
        // cookie's Secure flag uses.
        $hsts = DotEnv::getEnv('TINA4_HSTS', '');
        // Request::isSecure(): the connection's own scheme, or x-forwarded-proto
        // only from a proxy listed in TINA4_TRUSTED_PROXIES. The header from any
        // other sender is ignored.
        $isHttps = $request->isSecure();
        if ($hsts !== '' && $isHttps) {
            $response->header(
                'Strict-Transport-Security',
                "max-age={$hsts}; includeSubDomains"
            );
        }

        if (DotEnv::getEnv('TINA4_CSP', null) === null) {
            self::warnCspDefaultOnce();
        }
        // Always name a per-response nonce in style-src AND script-src (ADR-0088)
        // so the framework's own inline <style>/<script> (and user templates
        // using the Frond csp_nonce() global) run under the strict policy without
        // ever adding 'unsafe-inline'. The value comes from the request-scoped
        // Csp holder so it matches the nonce the HTML body stamps on its inline
        // elements. Works for the default policy and for a user-set TINA4_CSP.
        $canonical['Content-Security-Policy'] = \Tina4\Csp::resolveCspHeader(\Tina4\Csp::currentCspNonce());
        foreach (['Content-Security-Policy', 'Referrer-Policy', 'X-XSS-Protection', 'Permissions-Policy', 'Cross-Origin-Opener-Policy'] as $name) {
            $response->header($name, $canonical[$name]);
        }
        // Cross-Origin-Embedder-Policy is opt-in (ADR-0097): canonicalHeaders()
        // carries it only when TINA4_COEP names a value the browser recognises.
        if (isset($canonical['Cross-Origin-Embedder-Policy'])) {
            $response->header('Cross-Origin-Embedder-Policy', $canonical['Cross-Origin-Embedder-Policy']);
        }

        return [$request, $response];
    }

    /**
     * The canonical security header set (SECHDR-DEC-01) with its environment
     * overrides, WITHOUT Strict-Transport-Security, which depends on the
     * request's scheme. Also used by Tina4\Server for a transport rejection,
     * which is written before the scheme is known (ADR-0068 section 4).
     *
     * @return array<string, string>
     */
    public static function canonicalHeaders(): array
    {
        $headers = [
            'X-Frame-Options' => (string)DotEnv::getEnv('TINA4_FRAME_OPTIONS', 'SAMEORIGIN'),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => (string)DotEnv::getEnv('TINA4_CSP', "default-src 'self'"),
            'Referrer-Policy' => (string)DotEnv::getEnv('TINA4_REFERRER_POLICY', 'strict-origin-when-cross-origin'),
            'X-XSS-Protection' => '0',
            'Permissions-Policy' => (string)DotEnv::getEnv('TINA4_PERMISSIONS_POLICY', 'camera=(), microphone=(), geolocation=()'),
            'Cross-Origin-Opener-Policy' => (string)DotEnv::getEnv('TINA4_COOP', 'same-origin-allow-popups'),
        ];
        $coep = self::resolveCoep();
        if ($coep !== null) {
            $headers['Cross-Origin-Embedder-Policy'] = $coep;
        }
        return $headers;
    }

    /** The values a browser recognises in Cross-Origin-Embedder-Policy, matched exactly. */
    public const COEP_VALUES = ['require-corp', 'credentialless', 'unsafe-none'];

    /**
     * The Cross-Origin-Embedder-Policy value to send, or null to send none (ADR-0097).
     *
     * TINA4_COEP is an opt-in with no default: unset or blank sends no header, so a
     * default app embeds cross-origin images, scripts and frames exactly as before.
     * Set it to require-corp or credentialless (with TINA4_COOP=same-origin) and the
     * page becomes crossOriginIsolated, which SharedArrayBuffer and WASM threads
     * need; unsafe-none is sent as written.
     *
     * Any other value sends NO header and logs one warning per distinct value. A
     * browser reads an unrecognised COEP as unsafe-none anyway, so sending it would
     * only make the response look isolated when it is not; refusing a boot or a
     * request over a header would be worse.
     *
     * @return string|null
     */
    public static function resolveCoep(): ?string
    {
        $value = trim((string)DotEnv::getEnv('TINA4_COEP', ''));
        if ($value === '') {
            return null;
        }
        if (in_array($value, self::COEP_VALUES, true)) {
            return $value;
        }
        if (!isset(self::$coepInvalidWarned[$value])) {
            self::$coepInvalidWarned[$value] = true;
            $message = "TINA4_COEP=\"{$value}\" is not a Cross-Origin-Embedder-Policy value, so no "
                . "Cross-Origin-Embedder-Policy header is sent. Use require-corp, credentialless or unsafe-none.";
            try {
                \Tina4\Log::warning($message);
            } catch (\Throwable $e) {
                // Logging must never break a request.
                error_log($message);
            }
        }
        return null;
    }

    /** @var array<string, true> Invalid TINA4_COEP values already warned about (per process). */
    private static array $coepInvalidWarned = [];

    /**
     * Warn once per process that the default CSP is in force (TINA4_CSP unset).
     *
     * Secure-by-default keeps `default-src 'self'` (SECHDR-DEC-01), but that
     * default is invisible: it blocks runtime-injected inline styles, cross-origin
     * fonts/scripts/CDNs, `data:` URIs, and cross-origin WebSocket/XHR (a separate
     * API or LiveKit host) — and the failure surfaces only in the browser at
     * runtime, long after a deploy has gone green. So the framework says so once,
     * naming the escape hatch. It NEVER fails the boot or a request — logging a
     * heads-up must not be the reason the server or a request dies. Fires only when
     * TINA4_CSP is ABSENT; setting it (even to empty) is an explicit opt-in.
     *
     * @return void
     */
    private static function warnCspDefaultOnce(): void
    {
        if (self::$cspDefaultWarned) {
            return;
        }
        self::$cspDefaultWarned = true;
        $message = "TINA4_CSP is not set, so Tina4 is serving the default Content-Security-Policy "
            . "\"default-src 'self'\" on every response. The framework injects a per-response "
            . "nonce into style-src and script-src, so its own inline <style>/<script> (and your "
            . "templates using the csp_nonce() Frond global) work under this policy. The default "
            . "still blocks cross-origin fonts/scripts/CDNs, data: URIs, and cross-origin "
            . "WebSocket/XHR (e.g. a separate API or LiveKit host). If your app uses any of "
            . "these, set TINA4_CSP to a policy that allows them (see https://tina4.com); to "
            . "silence this notice without changing behaviour, set TINA4_CSP=\"default-src 'self'\".";
        try {
            \Tina4\Log::warning($message);
        } catch (\Throwable $e) {
            // Logging must never break a request.
            error_log($message);
        }
    }

    /** @var bool Warn-once ledger for the default-CSP heads-up (per process). */
    private static bool $cspDefaultWarned = false;
}
