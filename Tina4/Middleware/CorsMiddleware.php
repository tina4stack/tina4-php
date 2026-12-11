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
use Tina4\Log;
use Tina4\Request;
use Tina4\Response;

/**
 * CORS middleware — handles Cross-Origin Resource Sharing headers.
 *
 * Configuration via environment variables:
 *   TINA4_CORS_ORIGINS  — comma-separated allowed origins (default: EMPTY = deny)
 *   TINA4_CORS_METHODS  — comma-separated allowed methods (default: "GET,POST,PUT,PATCH,DELETE,OPTIONS")
 *   TINA4_CORS_HEADERS  — comma-separated allowed headers (default: "Content-Type,Authorization,X-Request-ID")
 *   TINA4_CORS_EXPOSE_HEADERS — response headers browser code may read (default: "X-Request-ID")
 *   TINA4_CORS_MAX_AGE  — preflight cache duration in seconds (default: "86400")
 *   TINA4_CORS_CREDENTIALS — allow credentials (default: "false"); never with a wildcard origin
 *
 * ONE POLICY, RESOLVED AT STARTUP (ADR-0048). App::start() calls attachFromEnv():
 * the six settings are validated once, after .env is loaded, and a value that
 * cannot work throws CorsConfigError naming it - '*' with credentials names
 * both settings. The middleware is registered then, as Python, Ruby and Node
 * always have, so a default app needs no Router::use(). Every request uses that
 * one policy; changing the environment afterwards changes nothing.
 *
 * DENY BY DEFAULT (ADR-0018). With TINA4_CORS_ORIGINS unset, NO
 * Access-Control-Allow-Origin is emitted and the browser's own CORS check
 * blocks the cross-origin request. List the specific origins to allow.
 * Breaking change from the old permissive default.
 *
 * SAME-ORIGIN IS NOT CROSS-ORIGIN. Browsers send Origin on every same-origin
 * POST/PUT/PATCH/DELETE, so a request whose Origin equals its own
 * scheme://host[:port] (http:80 and https:443 as default ports) is recognised
 * and never warned about. That only silences the warning - it adds no CORS
 * header - so a spoofed Host gains nothing. A disallowed cross-origin request
 * still warns, naming the specific origin to add to TINA4_CORS_ORIGINS.
 *
 * CREDENTIALS AND THE WILDCARD ARE MUTUALLY EXCLUSIVE. The Fetch Standard's
 * CORS check treats "*" as a literal (not a wildcard) once the request's
 * credentials mode is "include", so Access-Control-Allow-Origin: * together
 * with Access-Control-Allow-Credentials: true is rejected by every browser.
 * The resolved policy refuses the pair at startup; an instance built by hand
 * with it still never emits it - the wildcard wins and credentials are dropped
 * with an actionable warning.
 *
 * VARY: ORIGIN whenever the ACAO value is COMPUTED from the request's Origin,
 * i.e. whenever an allow-list is configured, on a MISS as well as a match.
 * RFC 9110 s12.5.5: a Vary field name list tells cache recipients they "MUST
 * NOT use this response to satisfy a later request unless the later request
 * has the same values for the listed header fields as the original request".
 * A constant "*" genuinely does not vary and is NOT given a Vary, which would
 * only fragment a CDN's cache per-origin for a response identical to all.
 * Access-Control-Allow-Methods / -Allow-Headers are static configured lists
 * here, never derived from the request's Access-Control-Request-* headers, so
 * those field names do NOT belong in Vary.
 */
class CorsMiddleware
{
    /**
     * CORS runs BEFORE route matching so its headers survive a short-circuited
     * 401/403. A browser shown a 401 without them reports a CORS error, and the
     * real status never reaches the developer debugging it.
     */
    public static bool $preMatch = true;

    /**
     * Warn-once ledger, keyed by REASON only (unconfigured, denied,
     * wildcard-credentials), so a scripted probe cannot flood the log or grow
     * the ledger (ADR-0048). The first message still names its origin.
     */
    private static array $warned = [];

    /**
     * The policy App::start() resolved (attachFromEnv), or null before any start.
     * beforeCors() uses it for every request (ADR-0048).
     */
    private static ?self $resolved = null;

    /**
     * Under the forking socket server, the directory the serving process and its
     * request children share the reason ledger through; null otherwise.
     */
    private static ?string $sharedLedger = null;
    private static int $sharedLedgerOwner = 0;

    private const TRUE_VALUES = ['true', '1', 'yes', 'on'];
    private const FALSE_VALUES = ['false', '0', 'no', 'off'];
    private const MAX_AGE_LIMIT = 9007199254740991; // the largest integer every runtime holds exactly
    private const TOKEN = '/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/';

    private readonly string $allowedOrigins;
    private readonly string $allowedMethods;
    private readonly string $allowedHeaders;
    private readonly string $exposeHeaders;
    private readonly int $maxAge;
    private readonly bool $credentials;

    public function __construct(
        ?string $origins = null,
        ?string $methods = null,
        ?string $headers = null,
        ?int $maxAge = null,
        ?bool $credentials = null,
        ?string $exposeHeaders = null,
    ) {
        // Built by hand, or from the environment as it stands, unvalidated:
        // the server's own policy comes from resolvePolicy() instead.
        // Default is EMPTY, not "*" — deny by default (ADR-0018).
        $this->allowedOrigins = $origins ?? DotEnv::getEnv('TINA4_CORS_ORIGINS', '');
        $this->allowedMethods = $methods ?? DotEnv::getEnv('TINA4_CORS_METHODS', 'GET,POST,PUT,PATCH,DELETE,OPTIONS');
        $this->allowedHeaders = $headers ?? DotEnv::getEnv('TINA4_CORS_HEADERS', 'Content-Type,Authorization,X-Request-ID');
        $this->exposeHeaders = $exposeHeaders ?? implode(', ', array_values(array_filter(
            array_map('trim', explode(',', (string) DotEnv::getEnv('TINA4_CORS_EXPOSE_HEADERS', 'X-Request-ID'))),
            static fn($h) => $h !== ''
        )));
        $this->maxAge = $maxAge ?? (int)DotEnv::getEnv('TINA4_CORS_MAX_AGE', '86400');
        $credentialsEnv = DotEnv::getEnv('TINA4_CORS_CREDENTIALS', 'false');
        $this->credentials = $credentials ?? in_array(strtolower((string)$credentialsEnv), ['true', '1', 'yes'], true);
    }

    /**
     * Read and validate the six TINA4_CORS_* settings into one policy (ADR-0048).
     *
     * An unset key, or one that is empty, takes its default. A list takes a
     * comma-separated string or a JSON array of strings; an empty entry is an
     * error, never dropped. Origins are stored as scheme://host[:port].
     *
     * @throws CorsConfigError naming the setting when a value cannot work
     */
    public static function resolvePolicy(): self
    {
        $raw = static function (string $key): ?string {
            $value = DotEnv::getEnv($key);
            return ($value === null || trim($value) === '') ? null : $value;
        };

        $origins = [];
        if (($value = $raw('TINA4_CORS_ORIGINS')) !== null) {
            foreach (self::settingList('TINA4_CORS_ORIGINS', $value) as $entry) {
                $origin = self::configuredOrigin($entry);
                if ($origin === null) {
                    throw new CorsConfigError(
                        "TINA4_CORS_ORIGINS entry '{$entry}' is not an origin: write it as scheme://host[:port] "
                        . "(http or https, no path, query or wildcard host), or null, or '*' on its own."
                    );
                }
                if (!in_array($origin, $origins, true)) {
                    $origins[] = $origin;
                }
            }
            if (in_array('*', $origins, true) && count($origins) > 1) {
                throw new CorsConfigError(
                    "TINA4_CORS_ORIGINS='{$value}' is not valid: '*' allows every origin and must be the only "
                    . "entry. List the origins, or use '*' alone."
                );
            }
        }

        $tokens = static function (string $key, string $default, string $what) use ($raw): string {
            $value = $raw($key);
            if ($value === null) {
                return $default;
            }
            $unique = [];
            foreach (self::settingList($key, $value) as $item) {
                if (!preg_match(self::TOKEN, $item) || ($key === 'TINA4_CORS_EXPOSE_HEADERS' && $item === '*')) {
                    throw new CorsConfigError("{$key} entry '{$item}' is not {$what}.");
                }
                foreach ($unique as $seen) {
                    if (strcasecmp($seen, $item) === 0) {
                        continue 2;
                    }
                }
                $unique[] = $item;
            }
            return implode($key === 'TINA4_CORS_EXPOSE_HEADERS' ? ', ' : ',', $unique);
        };

        $methods = $tokens('TINA4_CORS_METHODS', 'GET,POST,PUT,PATCH,DELETE,OPTIONS', 'an HTTP method name');
        $headers = $tokens('TINA4_CORS_HEADERS', 'Content-Type,Authorization,X-Request-ID', 'a header name');
        $expose = $tokens('TINA4_CORS_EXPOSE_HEADERS', 'X-Request-ID', "a header name ('*' is not accepted here)");

        $credentials = false;
        if (($value = $raw('TINA4_CORS_CREDENTIALS')) !== null) {
            $flag = strtolower(trim($value));
            if (!in_array($flag, [...self::TRUE_VALUES, ...self::FALSE_VALUES], true)) {
                throw new CorsConfigError("TINA4_CORS_CREDENTIALS='{$value}' is not valid: set it to true or false.");
            }
            $credentials = in_array($flag, self::TRUE_VALUES, true);
        }

        $maxAge = 86400;
        if (($value = $raw('TINA4_CORS_MAX_AGE')) !== null) {
            $digits = trim($value);
            if (!preg_match('/^[0-9]+$/', $digits) || strlen(ltrim($digits, '0')) > 16
                || (int) $digits > self::MAX_AGE_LIMIT) {
                throw new CorsConfigError(
                    "TINA4_CORS_MAX_AGE='{$value}' is not valid: set it to a whole number of seconds, 0 or more."
                );
            }
            $maxAge = (int) $digits;
        }

        if ($credentials && $origins === ['*']) {
            throw new CorsConfigError(
                "TINA4_CORS_ORIGINS='*' with TINA4_CORS_CREDENTIALS=true cannot work: the Fetch Standard refuses "
                . 'Access-Control-Allow-Origin: * on a credentialed request. List the exact origins instead, e.g. '
                . 'TINA4_CORS_ORIGINS=https://app.example.com, or set TINA4_CORS_CREDENTIALS=false.'
            );
        }

        return new self(implode(',', $origins), $methods, $headers, $maxAge, $credentials, $expose);
    }

    /**
     * Resolve the policy and register the middleware: called by App::start(), so
     * a default app applies CORS with no Router::use() (ADR-0048). Idempotent.
     *
     * @throws CorsConfigError naming the setting when a value cannot work
     */
    public static function attachFromEnv(): void
    {
        self::$resolved = self::resolvePolicy();
        \Tina4\Middleware::use(self::class);
    }

    /** Forget the resolved policy (Middleware::reset(), for tests). */
    public static function forgetPolicy(): void
    {
        self::$resolved = null;
    }

    /**
     * A list setting: a JSON array of strings, or a comma-separated string.
     *
     * @return list<string>
     */
    private static function settingList(string $key, string $value): array
    {
        $text = trim($value);
        if (str_starts_with($text, '[')) {
            $items = json_decode($text, true);
            if (!is_array($items) || !array_is_list($items) || array_filter($items, static fn($i) => !is_string($i)) !== []) {
                throw new CorsConfigError("{$key}='{$value}' is not valid: a list in [...] must be a JSON array of strings.");
            }
        } else {
            $items = explode(',', $text);
        }
        $items = array_map('trim', $items);
        if (in_array('', $items, true)) {
            throw new CorsConfigError("{$key}='{$value}' is not valid: it has an empty entry. Remove the extra comma.");
        }
        return $items;
    }

    /** scheme://host[:port] for a configured origin, '*' or 'null', or null when it is not one. */
    private static function configuredOrigin(string $entry): ?string
    {
        if ($entry === '*' || $entry === 'null') {
            return $entry;
        }
        if (str_contains($entry, '*') || str_contains($entry, '?') || str_contains($entry, '#')) {
            return null;
        }
        $parts = parse_url($entry);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass'])
            || !in_array($parts['path'] ?? '', ['', '/'], true) || $parts['host'] === ''
            || !str_starts_with(strtolower($entry), $scheme . '://')) {
            return null;
        }
        $host = strtolower($parts['host']);
        $port = $parts['port'] ?? null;
        if ($port === null || ($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
            return "{$scheme}://{$host}";
        }
        return "{$scheme}://{$host}:{$port}";
    }

    /**
     * Share the reason ledger with forked request children (ADR-0066 s5).
     *
     * Tina4's socket server forks a child per request, and a child's memory dies
     * with it, so an in-memory ledger warned once per REQUEST. The serving
     * process makes one private directory before it forks; a child records a
     * reason there by creating a file named after it, exclusively, so exactly
     * one child logs each reason. It holds at most one file per reason and never
     * an origin, and the serving process removes it when it stops.
     */
    public static function shareLedgerAcrossForks(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tina4-cors-ledger-' . getmypid() . '-' . bin2hex(random_bytes(6));
        if (!@mkdir($dir, 0700)) {
            return; // the in-memory ledger still bounds each child
        }
        foreach (array_keys(self::$warned) as $reason) {
            @touch($dir . DIRECTORY_SEPARATOR . $reason);
        }
        self::$sharedLedger = $dir;
        self::$sharedLedgerOwner = getmypid();
    }

    /** Remove the shared ledger; only the serving process that made it does. */
    public static function releaseSharedLedger(): void
    {
        $dir = self::$sharedLedger;
        if ($dir === null || getmypid() !== self::$sharedLedgerOwner) {
            return;
        }
        foreach (self::REASON_KEYS as $reason) {
            @unlink($dir . DIRECTORY_SEPARATOR . $reason);
        }
        @rmdir($dir);
        self::$sharedLedger = null;
    }

    /** The shared ledger directory, or null when this process does not fork. */
    public static function sharedLedgerPath(): ?string
    {
        return self::$sharedLedger;
    }

    private const REASON_KEYS = ['unconfigured', 'denied', 'wildcard-credentials'];

    /**
     * Reset the warn-once ledger. Test-only seam so one test's warning does not
     * suppress another's.
     *
     * @return void
     */
    public static function resetWarnings(): void
    {
        self::$warned = [];
        if (self::$sharedLedger !== null) {
            foreach (self::REASON_KEYS as $reason) {
                @unlink(self::$sharedLedger . DIRECTORY_SEPARATOR . $reason);
            }
        }
    }

    /**
     * The reasons warned about so far in this process - bounded by
     * construction, never an origin (ADR-0048). Node's corsWarningReasons().
     *
     * @return list<string>
     */
    public static function warnedReasons(): array
    {
        $reasons = array_keys(self::$warned);
        if (self::$sharedLedger !== null) {
            foreach (self::REASON_KEYS as $reason) {
                if (!in_array($reason, $reasons, true) && is_file(self::$sharedLedger . DIRECTORY_SEPARATOR . $reason)) {
                    $reasons[] = $reason;
                }
            }
        }
        return $reasons;
    }

    /**
     * Log an actionable CORS warning at most once per reason per process.
     *
     * A rejected cross-origin request is otherwise invisible: the browser
     * reports a generic CORS failure and the server log says nothing.
     *
     * @param string $key The reason: unconfigured, denied or wildcard-credentials.
     * @param string $message The actionable message to log.
     * @return void
     */
    private static function warnOnce(string $key, string $message): void
    {
        if (isset(self::$warned[$key])) {
            return;
        }
        self::$warned[$key] = true;
        // A forked request child asks the serving process's shared ledger: the
        // first child to create the reason's file logs it, every later one
        // finds it there (ADR-0066 s5).
        if (self::$sharedLedger !== null) {
            $marker = @fopen(self::$sharedLedger . DIRECTORY_SEPARATOR . $key, 'x');
            if ($marker === false) {
                return;
            }
            fclose($marker);
        }
        Log::warning($message);
    }

    /**
     * The configured origins, split and emptied of blanks.
     *
     * @return array<int, string>
     */
    public function getAllowedOriginList(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $this->allowedOrigins)), static fn($o) => $o !== ''));
    }

    /**
     * Whether an operator has actually declared a CORS policy.
     *
     * @return bool
     */
    public function isConfigured(): bool
    {
        return $this->getAllowedOriginList() !== [];
    }

    /**
     * Get the CORS headers to add to a response.
     *
     * This is the ONE place the policy is computed. beforeCors() applies what
     * this returns, so the static hook and the instance API can never drift
     * apart the way two parallel implementations do.
     *
     * @param string|null $requestOrigin The Origin header from the request
     * @param bool $sameOrigin Whether the request is same-origin: its warnings
     *   are suppressed, the headers themselves are unchanged
     * @param bool $preflight Whether this answers a preflight: Expose-Headers is
     *   for the actual response only
     * @return array<string, string> Headers to set on the response
     */
    public function getHeaders(?string $requestOrigin = null, bool $sameOrigin = false, bool $preflight = false): array
    {
        $allowed = $this->getAllowedOriginList();

        if ($allowed === []) {
            if ($requestOrigin !== null && $requestOrigin !== '' && !$sameOrigin) {
                self::warnOnce('unconfigured',
                    "CORS: refused cross-origin request from {$requestOrigin} — no policy is configured. "
                    . "If {$requestOrigin} should be allowed, set TINA4_CORS_ORIGINS={$requestOrigin} "
                    . '(a comma-separated list of the specific origins to allow).');
            }
            return [];
        }

        $headers = [];
        $isWildcard = in_array('*', $allowed, true);

        // An allow-list decision reads the request Origin, so the response
        // varies by it — on a MISS too, or a shared cache can serve this
        // no-ACAO response to an origin that should have been allowed.
        if (!$isWildcard) {
            $headers['Vary'] = 'Origin';
        }

        $origin = $this->resolveOrigin($requestOrigin);
        if ($origin === null) {
            if ($requestOrigin !== null && $requestOrigin !== '' && !$sameOrigin) {
                // Keyed by the REASON, never the origin (ADR-0048): the Origin
                // header is attacker-chosen, so a per-origin key grew this
                // ledger and the log by one entry per invented value.
                self::warnOnce('denied',
                    "CORS: origin {$requestOrigin} is not in TINA4_CORS_ORIGINS ({$this->allowedOrigins}) "
                    . "— the browser will block this response. If {$requestOrigin} should be allowed, "
                    . 'add it to TINA4_CORS_ORIGINS.');
            }
            return $headers;
        }

        $headers['Access-Control-Allow-Origin'] = $origin;
        $headers['Access-Control-Allow-Methods'] = $this->allowedMethods;
        $headers['Access-Control-Allow-Headers'] = $this->allowedHeaders;
        $headers['Access-Control-Max-Age'] = (string)$this->maxAge;
        // What browser code may read off the ACTUAL response (ADR-0048).
        if ($this->exposeHeaders !== '' && !$preflight) {
            $headers['Access-Control-Expose-Headers'] = $this->exposeHeaders;
        }

        if ($this->credentials) {
            if ($origin === '*') {
                self::warnOnce('wildcard-credentials',
                    "CORS: TINA4_CORS_CREDENTIALS is true but TINA4_CORS_ORIGINS is '*'. The Fetch Standard "
                    . 'forbids Access-Control-Allow-Origin: * with credentials, so credentials are NOT being '
                    . 'sent. Credentialed CORS requires an explicit origin list, e.g. '
                    . 'TINA4_CORS_ORIGINS=https://app.example.com.');
            } else {
                $headers['Access-Control-Allow-Credentials'] = 'true';
            }
        }

        return $headers;
    }

    /**
     * Check if the request method is OPTIONS.
     *
     * NOTE: this returns true for ANY OPTIONS, with no Origin check, so the
     * name overstates what it tests. The real preflight short-circuit in
     * beforeCors() does NOT use it — a bare OPTIONS belongs to the RFC 9110
     * s9.3.7 handler. Kept because existing tests pin this meaning.
     *
     * @param string $method The HTTP method
     * @return bool
     */
    public function isPreflight(string $method): bool
    {
        return strtoupper($method) === 'OPTIONS';
    }

    /**
     * Handle the middleware invocation.
     *
     * @param string $method The HTTP method
     * @param string|null $requestOrigin The Origin header from the request
     * @return array{headers: array<string, string>, preflight: bool}
     */
    public function handle(string $method, ?string $requestOrigin = null): array
    {
        return [
            'headers' => $this->getHeaders($requestOrigin),
            'preflight' => $this->isPreflight($method),
        ];
    }

    /**
     * Resolve which origin to include in the response, or null for none.
     *
     * @param string|null $requestOrigin The Origin header from the request.
     * @return string|null The resolved origin, or null when nothing is allowed.
     */
    private function resolveOrigin(?string $requestOrigin): ?string
    {
        $allowed = $this->getAllowedOriginList();
        if ($allowed === []) {
            return null;
        }
        if (in_array('*', $allowed, true)) {
            return '*';
        }
        if ($requestOrigin !== null && $requestOrigin !== '' && in_array($requestOrigin, $allowed, true)) {
            return $requestOrigin;
        }
        return null;
    }

    /**
     * Get the configured allowed origins string.
     *
     * @return string
     */
    public function getAllowedOrigins(): string
    {
        return $this->allowedOrigins;
    }

    /**
     * Get the configured allowed methods string.
     *
     * @return string
     */
    public function getAllowedMethods(): string
    {
        return $this->allowedMethods;
    }

    /**
     * Get the configured exposed headers string.
     *
     * @return string
     */
    public function getExposeHeaders(): string
    {
        return $this->exposeHeaders;
    }

    /**
     * Get the configured allowed headers string.
     *
     * @return string
     */
    public function getAllowedHeaders(): string
    {
        return $this->allowedHeaders;
    }

    /**
     * Whether the request's Origin is the request's own origin.
     *
     * The own origin is the scheme (Request::isSecure(): the connection, or
     * X-Forwarded-Proto's first hop from a proxy listed in
     * TINA4_TRUSTED_PROXIES) plus the Host header. Both sides are compared as
     * scheme://host:port with the default port filled in (http 80, https 443),
     * so http://app.example and http://app.example:80 are the same origin.
     *
     * @param string|null $requestOrigin The Origin header, if any
     * @param Request $request The request it arrived on
     * @return bool True when the Origin names the request's own origin
     */
    public static function isSameOrigin(?string $requestOrigin, Request $request): bool
    {
        $host = trim((string) $request->header('Host'));
        if ($requestOrigin === null || $requestOrigin === '' || $host === '') {
            return false;
        }
        $scheme = $request->isSecure() ? 'https' : 'http';
        $own = self::normalizeOrigin("{$scheme}://{$host}");
        return $own !== null && $own === self::normalizeOrigin($requestOrigin);
    }

    /** An origin as scheme://host:port with the default port made explicit, or null. */
    private static function normalizeOrigin(string $origin): ?string
    {
        $parts = parse_url(trim($origin));
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? match ($scheme) {
            'http' => 80,
            'https' => 443,
            default => null,
        };
        return $scheme . '://' . strtolower($parts['host']) . ($port === null ? '' : ':' . $port);
    }

    /**
     * Fold a new Vary field name into whatever Vary the response already has.
     *
     * @param array<string, string> $existingHeaders Headers already on the response.
     * @param string $fieldName The Vary field name to add (e.g. "Origin").
     * @return string The merged, comma-separated Vary value.
     */
    private static function mergeVary(array $existingHeaders, string $fieldName): string
    {
        $current = '';
        foreach ($existingHeaders as $name => $value) {
            if (strcasecmp($name, 'Vary') === 0) {
                $current = (string)$value;
                break;
            }
        }
        $parts = array_values(array_filter(array_map('trim', explode(',', $current)), static fn($p) => $p !== ''));
        foreach ($parts as $part) {
            if (strcasecmp($part, $fieldName) === 0) {
                return implode(', ', $parts);
            }
        }
        $parts[] = $fieldName;
        return implode(', ', $parts);
    }

    /**
     * Standardized middleware hook — sets CORS headers before the route handler.
     *
     * Delegates the whole policy decision to getHeaders() so there is ONE
     * implementation of the rules.
     *
     * @param Request $request
     * @param Response $response
     * @return array{0: Request, 1: Response}
     */
    public static function beforeCors(Request $request, Response $response): array
    {
        // Read the Origin off the REQUEST first and fall back to $_SERVER.
        // Reading only $_SERVER meant the header was invisible to anything not
        // running under a web SAPI — the in-process TestClient, the CLI, and
        // any Request built by hand — so the origin silently resolved to null.
        $requestOrigin = $request->header('Origin') ?? ($_SERVER['HTTP_ORIGIN'] ?? null);

        $existingHeaders = $response->getHeaders();
        $sameOrigin = self::isSameOrigin($requestOrigin, $request);
        $preflight = strtoupper($request->method) === 'OPTIONS' && $requestOrigin !== null && $requestOrigin !== '';
        // The one policy App::start() resolved; a registration with no start
        // (an embedding, a test) reads the environment as it stands.
        $policy = self::$resolved ?? new self();
        foreach ($policy->getHeaders($requestOrigin, $sameOrigin, $preflight) as $name => $value) {
            // Response::header() overwrites by key, so Vary is MERGED rather
            // than clobbering a value another layer already set (gzip sets
            // Vary: Accept-Encoding).
            if (strcasecmp($name, 'Vary') === 0) {
                $value = self::mergeVary($existingHeaders, $value);
            }
            $response->header($name, $value);
        }

        // Handle OPTIONS preflight — return 204 No Content to short-circuit.
        //
        // Only a REAL preflight short-circuits. A preflight carries an Origin
        // (browsers always send one); a bare OPTIONS does not, and belongs to
        // the RFC 9110 s9.3.7 handler in dispatch, which answers 204 WITH an
        // Allow header listing the path's method set.
        //
        // The status is deliberately the SAME whether the origin was allowed
        // or denied — the browser does the blocking, and inventing a 403 here
        // would be a second behaviour change for no gain.
        if ($preflight) {
            // Carry the resource's REAL method set as Allow (RFC 9110 s9.3.7)
            // so a preflight answers the same question a bare OPTIONS does, on
            // top of the CORS policy headers. Allow and
            // Access-Control-Allow-Methods are NOT interchangeable: Allow is
            // what the resource supports, ACAM is what the policy permits
            // cross-origin. A policy allowing DELETE on a GET-only route still
            // 405s. This is CONFORMANCE, not a deviation: the frameworks' own
            // OPTIONS handlers already emit Allow (Django's View.options(),
            // Express's router); only the add-on CORS libraries lose it, by
            // short-circuiting first. ADR-0013.
            $response->header('Allow', implode(', ', \Tina4\Router::methodsAllowedForPath($request->rawPath ?? $request->path)));
            $response->status(204);
        }

        return [$request, $response];
    }
}
