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
 * HTTP Request wrapper — provides clean access to superglobals.
 * Zero dependencies — uses only PHP built-in functions.
 */
class Request
{
    /** @var string HTTP method (GET, POST, PUT, PATCH, DELETE) */
    public readonly string $method;

    /**
     * @var string Request path without query string, as the router matches it:
     *             every percent-escape decoded once except %2F and %25 (see
     *             Router::matchablePath). A middleware that decides by path
     *             therefore reads the same path the router matches.
     */
    public readonly string $path;

    /** @var string Request path without query string, exactly as sent (still percent-encoded) */
    public readonly string $rawPath;

    /** @var string Full absolute URL (scheme://host[:port]/path[?query]) */
    public readonly string $url;

    /** @var string Raw query string (no leading "?") */
    public readonly string $queryString;

    /** @var array<string, mixed> Route dynamic parameters (e.g. {id}) */
    public array $params = [];

    /** @var array<string, string> Parsed query string parameters */
    public readonly array $query;

    /** @var mixed Parsed request body (JSON decoded or form data) */
    public readonly mixed $body;

    /** @var string Raw request body */
    public readonly string $rawBody;

    /**
     * Request headers — case-insensitive associative access.
     *
     * Behaves like an array for ArrayAccess / iteration / count, but
     * lookups are case-insensitive: ``$request->headers['Content-Type']``,
     * ``$request->headers['content-type']`` and
     * ``$request->headers['CONTENT-TYPE']`` all return the same value
     * (tina4-book#141 PY-10-03 — parity with Python/Ruby/Node).
     *
     * @var CaseInsensitiveArray
     */
    public readonly CaseInsensitiveArray $headers;

    /** @var string Client IP address (supports X-Forwarded-For) */
    public readonly string $ip;

    /**
     * Raw socket peer address — the immediate TCP client. Unlike {@see $ip}
     * this NEVER honours X-Forwarded-For (which any caller can spoof), so it
     * can be trusted for security decisions such as the MCP loopback/remote
     * authorisation gate. Empty for in-process / synthetic requests.
     *
     * @var string
     */
    public readonly string $remoteIp;

    /** @var array<string, array> Uploaded files */
    public readonly array $files;

    /**
     * Files extracted by parseBody() during multipart parsing. Populated
     * before $this->files is finalised so the constructor can merge them
     * into the readonly $files property in one assignment. Internal —
     * never read by user code.
     * @internal
     */
    private array $multipartFiles = [];

    /** @var string Content type of the request */
    public readonly string $contentType;

    /** @var array<string, string> Parsed cookies from Cookie header */
    public readonly array $cookies;

    /** @var Session|null Lazy-loaded session instance */
    public ?Session $session = null;

    /** @var mixed|null Authenticated user payload — set by auth middleware after token validation */
    public mixed $user = null;

    /** @var mixed|null Route handler reference — set by the router during dispatch */
    public mixed $handler = null;

    /**
     * Create a Request from PHP superglobals (convenience factory).
     */
    /**
     * Is this request HTTPS from the CLIENT's point of view?
     *
     * TLS is normally terminated at a proxy (nginx, HAProxy, ALB, Cloudflare,
     * most container deploys) which then forwards plain HTTP to PHP. So
     * $_SERVER['HTTPS'] is unset on exactly the deployments that ARE encrypted,
     * and it cannot be the only signal: x-forwarded-proto carries the scheme
     * the client actually used.
     *
     * This is the single source of truth for the URL scheme AND for the Secure
     * flag on both session cookies. They used to decide it independently and
     * disagreed, so $request->url said https:// while the cookies concluded
     * plain HTTP and dropped Secure (tina4-php#175).
     *
     * @param string|null $forwardedProto Forwarded proto when the caller already
     *                                    has parsed headers; pass '' for "absent".
     *                                    Null reads $_SERVER (a real request).
     * @return bool True when the client's scheme is https.
     */
    public static function isSecureScheme(?string $forwardedProto = null): bool
    {
        $forwarded = $forwardedProto ?? (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '');
        if ($forwarded !== '') {
            // A chain of proxies appends each hop: "https, http". The FIRST is
            // the client-facing one, which is the scheme the browser used.
            return strcasecmp(trim(explode(',', $forwarded)[0]), 'https') === 0;
        }
        $https = (string)($_SERVER['HTTPS'] ?? '');
        return $https !== '' && strcasecmp($https, 'off') !== 0;
    }

    /**
     * Whether the client reached this request over https: the connection's own
     * scheme, or X-Forwarded-Proto when the peer is a proxy listed in
     * TINA4_TRUSTED_PROXIES. The same decision $url is built from, so the
     * session cookies' Secure flag and the URL never disagree, and a header an
     * unlisted client sent never turns Secure on or off.
     */
    public function isSecure(): bool
    {
        return str_starts_with($this->url, 'https://');
    }

    public static function fromGlobals(): self
    {
        return new self();
    }

    /**
     * Create a Request from PHP superglobals or supplied data.
     *
     * @param string|null $method HTTP method override
     * @param string|null $path Path override
     * @param array|null $query Query params override
     * @param mixed $body Body override
     * @param array|null $headers Headers override
     * @param string|null $ip IP override
     * @param array|null $files Files override
     * @param string|null $remoteIp Raw socket peer override
     * @param string|null $queryString Raw query string (no leading "?"). When
     *        given, the path is taken verbatim (never split on "?") and
     *        $_SERVER['QUERY_STRING'] is never read
     * @param string|null $rawBody Raw request body bytes. When given, it is
     *        used as $rawBody even when $body is already parsed, and
     *        php://input is never read
     * @throws PayloadTooLarge When the declared Content-Length or the body
     *         received is over the matched route's maxBodySize, or over
     *         TINA4_MAX_UPLOAD_SIZE when the route sets none
     */
    public function __construct(
        ?string $method = null,
        ?string $path = null,
        ?array $query = null,
        mixed $body = null,
        ?array $headers = null,
        ?string $ip = null,
        ?array $files = null,
        ?string $remoteIp = null,
        ?string $queryString = null,
        ?string $rawBody = null,
    ) {
        $this->method = strtoupper($method ?? ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        // Normalise caller-provided header keys to lowercase. parseHeaders()
        // already lowercases when it builds the array itself, but a number
        // of upstream entry points (Apache+PHP-FPM with custom mappings,
        // some proxies, hand-written test fixtures) hand headers in with
        // the original case — `Content-Type`, `Authorization`, etc. The
        // constructor only ever looks them up by lowercase key, so without
        // this normalisation the content-type detection silently misses
        // and `multipart/form-data` bodies fall through as raw bytes
        // (issue tina4-book#135 follow-up — Kerneels' May-7 repro).
        // HTTP header field-names are case-insensitive (RFC 7230 §3.2).
        // Wrap the parsed/passed-in array in CaseInsensitiveArray so user
        // code can write `$request->headers['Content-Type']` or
        // `$request->headers['content-type']` interchangeably — matches
        // chapter 10 documented examples and Python/Ruby/Node parity
        // (tina4-book#141 PY-10-03). Caller-provided original-case keys
        // are preserved internally for round-tripping; lookups are
        // case-insensitive.
        $source = $headers === null ? self::parseHeaders() : $headers;
        $this->headers = new CaseInsensitiveArray($source);
        $this->contentType = $this->headers['content-type'] ?? '';

        // Parse cookies with the ONE parser the socket server's $_COOKIE uses,
        // so both agree on every name. Values stay exactly as sent.
        $this->cookies = self::parseCookieHeader((string)($this->headers['cookie'] ?? ''));

        // Parse path and resolve the raw query string before $this->query is
        // parsed - both the parsed dict and the original string are useful to
        // apps. See resolvePathAndQuery() for why only a request read from the
        // superglobals may take its query string from $_SERVER.
        [$this->rawPath, $this->queryString] = self::resolvePathAndQuery($path, $queryString);

        // The body cap: the matched route's maxBodySize, else
        // TINA4_MAX_UPLOAD_SIZE (default 10 MB). A value that is not a
        // positive whole number uses the default (ADR-0068): the (int) cast
        // used to turn "abc" into 0, which refused every request with a body.
        // Checked on the declared length here and on the received body below:
        // under php -S, PHP-FPM and Apache the host has read the body already,
        // and a chunked body declares no length at all.
        $rawUploadLimit = trim((string)($_ENV['TINA4_MAX_UPLOAD_SIZE'] ?? getenv('TINA4_MAX_UPLOAD_SIZE') ?: ''));
        $maxUploadSize = ctype_digit($rawUploadLimit) && (int)$rawUploadLimit > 0 ? (int)$rawUploadLimit : 10485760;
        [$bodyLimit, $bodyLimitSource] = BodyLimit::forRequest($this->method, $this->rawPath, $maxUploadSize);
        self::refuseBodyOver((int)($this->headers['content-length'] ?? 0), $bodyLimit, $bodyLimitSource);
        // Decoded once, from the path as sent, by the same function the router
        // matches with - never decoded a second time.
        $this->path = Router::matchablePath($this->rawPath);

        // Reconstruct the full absolute URL (scheme://host[:port]/path[?query]).
        // Honours x-forwarded-proto / x-forwarded-host so apps behind a proxy
        // still see the URL the client actually used. Matches Python/Ruby/Node parity.
        $peer = $remoteIp ?? ($_SERVER['REMOTE_ADDR'] ?? '');
        $trustedPeer = $peer !== '' && TrustedProxy::isTrusted($peer);
        $forwardedProto = $trustedPeer ? ($this->headers['x-forwarded-proto'] ?? '') : '';
        $scheme = self::isSecureScheme((string)$forwardedProto)
            ? 'https'
            : 'http';
        $host = ($trustedPeer ? ($this->headers['x-forwarded-host'] ?? null) : null)
            ?? ($this->headers['host'] ?? ($_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? 'localhost')));
        // Built from the path as sent: a URL keeps its percent-encoding.
        $url = "{$scheme}://{$host}{$this->rawPath}";
        if ($this->queryString !== '') {
            $url .= '?' . $this->queryString;
        }
        $this->url = $url;

        // Parse query
        if ($query !== null) {
            $this->query = $query;
        } else {
            $this->query = self::parseQueryString($this->queryString);
        }

        // Parse body. An explicit raw body wins: a transport that has already
        // parsed JSON or form data into $body still holds the exact bytes it
        // read (webhook signatures are computed over those bytes), and under
        // the socket server php://input is always empty.
        $this->rawBody = $rawBody
            ?? (($body !== null && is_string($body)) ? $body : (string)(file_get_contents('php://input') ?: ''));
        self::refuseBodyOver(strlen($this->rawBody), $bodyLimit, $bodyLimitSource);

        if ($body !== null && !is_string($body)) {
            $this->body = $body;
        } else {
            // parseBody() may stash multipart files into
            // $this->multipartFiles (a private mutable). Merge those
            // into the final readonly $this->files below.
            $this->body = $this->parseBody();
        }

        // Files — normalise PHP's $_FILES + the explicit $files arg + any
        // multipart files parsed by parseBody(). Single assignment so the
        // readonly property contract holds. Issue tina4-book#135: an
        // earlier version mutated $this->files inside parseBody() and
        // crashed with `Cannot modify readonly property`, which the error
        // handler swallowed and the route received the raw multipart bytes
        // as $request->body.
        $explicit = $files ?? ($_FILES ?? []);
        $this->files = self::normaliseFiles(array_merge($explicit, $this->multipartFiles));

        // Raw socket peer — explicit arg first (the built-in socket server
        // and PSR-7/Swoole transports pass the real peer), else REMOTE_ADDR
        // from the SAPI (php -S / FPM / Apache set it to the real client).
        // NEVER X-Forwarded-For: a trust decision must not read a spoofable
        // header. Empty string for in-process / synthetic requests.
        //
        // Resolved BEFORE $this->ip: the peer decides whether the forwarding
        // headers may be believed at all (TINA4_TRUSTED_PROXIES, ADR-0019).
        $this->remoteIp = $remoteIp ?? ($_SERVER['REMOTE_ADDR'] ?? '');

        // IP address
        $this->ip = $ip ?? $this->resolveIp($this->remoteIp);
    }

    /**
     * Parse a query string or an application/x-www-form-urlencoded body the
     * way parse_str() does, the same on every supported PHP version.
     *
     * A raw NUL byte is parsed like its percent-encoded form %00: the value
     * keeps the byte and the pairs after it are kept. parse_str() throws
     * ValueError on a raw NUL from PHP 8.6, and PHP 8.2-8.5 cut the string at
     * it. Python's parse_qsl() returns the same pairs for the same bytes.
     *
     * @param string $encoded The raw query string or form body
     * @return array<string|int, mixed> The parsed fields
     */
    public static function parseQueryString(string $encoded): array
    {
        // php.ini's max_input_vars governs the field count, as under PHP-FPM:
        // parse_str() keeps the first max_input_vars fields and warns, and the
        // request runs. The warning is logged (PHP's own message, which holds
        // no request data) instead of reaching the application's error handler,
        // which under `tina4 serve` turns warnings into exceptions. Anything
        // else goes to the handler that was installed before this one.
        $previous = null;
        $previous = set_error_handler(static function (int $errno, string $message, string $file = '', int $line = 0) use (&$previous): bool {
            if ($errno === E_WARNING && preg_match('/Input variables exceeded \d+\. To increase the limit change max_input_vars in php\.ini\./', $message) === 1) {
                Log::warning(preg_replace('/^parse_str\(\): /', '', $message));
                return true;
            }
            return $previous !== null && $previous($errno, $message, $file, $line) !== false;
        });
        try {
            parse_str(str_replace("\0", '%00', $encoded), $parsed);
        } finally {
            restore_error_handler();
        }
        return $parsed;
    }

    /**
     * Parse a Cookie request header into name => value pairs.
     *
     * A cookie NAME is kept byte for byte and never percent-decoded: browsers
     * enforce the `__Host-` / `__Secure-` prefixes on the literal name, so a
     * cookie sent as `%5F%5FHost-x` (which any subdomain or plain-HTTP page can
     * set) must never be read as `__Host-x`. When a name repeats, the FIRST
     * pair wins, as in PHP's own $_COOKIE. A pair without "=" or with an empty
     * name is ignored.
     *
     * @param string $header       The raw Cookie header value
     * @param bool   $decodeValues Url-decode each value, as PHP does for $_COOKIE
     * @return array<string, string> Cookie values keyed by their literal names
     */
    public static function parseCookieHeader(string $header, bool $decodeValues = false): array
    {
        $cookies = [];
        foreach (explode(';', $header) as $pair) {
            $equals = strpos($pair, '=');
            if ($equals === false) {
                continue;
            }
            $name = trim(substr($pair, 0, $equals));
            if ($name === '' || array_key_exists($name, $cookies)) {
                continue;
            }
            $value = trim(substr($pair, $equals + 1));
            $cookies[$name] = $decodeValues ? urldecode($value) : $value;
        }
        return $cookies;
    }

    /**
     * Split the request target into its path and raw query string.
     *
     * Only a request read from the superglobals ($path null) takes its query
     * string from $_SERVER['QUERY_STRING']. A caller that names the path is a
     * transport describing ONE request (the socket server, a worker runtime,
     * TestClient), and in a long-lived process $_SERVER still holds an
     * EARLIER request: reading it there handed request B request A's query.
     * An explicit $queryString is used as given and the path is then taken
     * verbatim, so a decoded "?" inside the path can never start a query.
     *
     * @param string|null $path        Explicit request target, or null for the superglobals
     * @param string|null $queryString Explicit raw query string, or null to derive it
     * @return array{0: string, 1: string} The path and the raw query string
     */
    /**
     * Refuse a body of $bytes over $limit with the 413 that names $source.
     *
     * @throws PayloadTooLarge When $bytes is over $limit
     */
    private static function refuseBodyOver(int $bytes, int $limit, string $source): void
    {
        if ($bytes > $limit) {
            http_response_code(413);
            throw new PayloadTooLarge(BodyLimit::message($bytes, $source, $limit));
        }
    }

    private static function resolvePathAndQuery(?string $path, ?string $queryString): array
    {
        $uri = $path ?? ($_SERVER['REQUEST_URI'] ?? '/');
        if ($queryString !== null) {
            return [$uri, $queryString];
        }
        $questionMark = strpos($uri, '?');
        if ($questionMark !== false) {
            return [substr($uri, 0, $questionMark), substr($uri, $questionMark + 1)];
        }
        return [$uri, $path === null ? (string)($_SERVER['QUERY_STRING'] ?? '') : ''];
    }

    /**
     * Create a Request for testing with explicit parameters.
     *
     * @param string      $method      HTTP method
     * @param string      $path        Request path, optionally with "?query"
     * @param array|null  $query       Parsed query parameters
     * @param mixed       $body        Raw or parsed body
     * @param array       $headers     Request headers
     * @param string      $ip          Client IP
     * @param array       $files       Uploaded files
     * @param string|null $remoteIp    Raw socket peer
     * @param string|null $queryString Raw query string; the path is then taken verbatim
     * @param string|null $rawBody     Raw body bytes, kept beside a parsed body
     * @return self The request
     */
    public static function create(
        string $method = 'GET',
        string $path = '/',
        ?array $query = null,
        mixed $body = null,
        array $headers = [],
        string $ip = '127.0.0.1',
        array $files = [],
        ?string $remoteIp = null,
        ?string $queryString = null,
        ?string $rawBody = null,
    ): self {
        return new self(
            method: $method,
            path: $path,
            query: $query,
            body: $body,
            headers: $headers,
            ip: $ip,
            files: $files,
            remoteIp: $remoteIp,
            queryString: $queryString,
            rawBody: $rawBody,
        );
    }

    /**
     * Normalise PHP's $_FILES array into a consistent format matching all Tina4 frameworks.
     * Each file becomes: ['filename' => string, 'type' => string, 'content' => string (base64), 'size' => int]
     */
    private static function normaliseFiles(array $files): array
    {
        $result = [];
        foreach ($files as $field => $file) {
            if (!isset($file['tmp_name'])) {
                // Already normalised or custom format — keep as-is
                $result[$field] = $file;
                continue;
            }

            if (is_array($file['tmp_name'])) {
                // Multiple files under one field name
                $result[$field] = [];
                foreach ($file['tmp_name'] as $i => $tmpName) {
                    if ($file['error'][$i] !== UPLOAD_ERR_OK || empty($tmpName)) {
                        continue;
                    }
                    $result[$field][] = [
                        'filename' => $file['name'][$i] ?? '',
                        'type'     => $file['type'][$i] ?? '',
                        'content'  => file_get_contents($tmpName),
                        'size'     => $file['size'][$i] ?? 0,
                    ];
                }
            } else {
                // Single file
                if (($file['error'] ?? 0) !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
                    continue;
                }
                $result[$field] = [
                    'filename' => $file['name'] ?? '',
                    'type'     => $file['type'] ?? '',
                    'content'  => file_get_contents($file['tmp_name']),
                    'size'     => $file['size'] ?? 0,
                ];
            }
        }
        return $result;
    }

    /**
     * Persist an uploaded file's content inside $targetDir under a SAFE name.
     *
     * The client-supplied filename is untrusted. Directory components are
     * stripped (so "../../evil" or "/etc/passwd" becomes "evil"/"passwd"), a
     * NUL byte or an unusable name ('', '.', '..') is refused, and the resolved
     * path is confined to $targetDir (realpath containment) so an upload can
     * never write outside it.
     *
     * @param array       $file      An uploaded-file descriptor
     *                               ($request->files[$name]) carrying 'content'
     *                               (raw bytes); 'filename' is used when
     *                               $filename is not given.
     * @param string      $targetDir The directory to write into (created if missing).
     * @param string|null $filename  An explicit name to use instead of the client filename.
     * @return string The absolute path written.
     * @throws \InvalidArgumentException When the derived name is unsafe or would escape.
     */
    public static function saveUpload(array $file, string $targetDir, ?string $filename = null): string
    {
        $raw = $filename ?? ($file['filename'] ?? '');
        if (!is_string($raw)) {
            $raw = (string)$raw;
        }
        if (str_contains($raw, "\0")) {
            throw new \InvalidArgumentException('upload filename contains a null byte');
        }
        // Reduce to a single path segment, handling BOTH separators so a Windows
        // "..\\..\\evil" cannot smuggle a directory part past a POSIX basename.
        $base = str_replace('\\', '/', $raw);
        $slash = strrpos($base, '/');
        if ($slash !== false) {
            $base = substr($base, $slash + 1);
        }
        if ($base === '' || $base === '.' || $base === '..') {
            throw new \InvalidArgumentException("upload filename is not a usable name: {$raw}");
        }
        if (!is_dir($targetDir)) {
            @mkdir($targetDir, 0755, true);
        }
        $dest = rtrim($targetDir, '/') . '/' . $base;
        // Defence in depth: the resolved parent of the destination must be
        // exactly the resolved target dir.
        $realDir = realpath($targetDir);
        $realParent = realpath(dirname($dest));
        if ($realDir === false || $realParent === false || $realParent !== $realDir) {
            throw new \InvalidArgumentException("refusing to write outside {$targetDir}: {$raw}");
        }
        $content = $file['content'] ?? '';
        // Never write THROUGH a link already at target/base: a symlink (even a
        // dangling one) leads out of targetDir, and a hard link shares its
        // bytes with a file elsewhere. Such an entry is removed so the upload
        // gets a file of its own; a plain file is rewritten in place and keeps
        // its mode.
        // A newly CREATED upload is made owner-only (0o600): no group or other
        // read/write bit (CWE-732). PHP's fopen has no mode argument, so the
        // file would otherwise inherit 0666 & ~umask. A plain file rewritten in
        // place keeps its own mode, per the note above, so chmod only when we
        // created the file (nothing, or a symlink, was at the name first).
        $created = !is_file($dest) || is_link($dest);
        if (is_link($dest)) {
            @unlink($dest);
        }
        $handle = @fopen($dest, 'cb');
        if ($handle !== false && fstat($handle)['nlink'] > 1) {
            fclose($handle);
            @unlink($dest);
            $handle = @fopen($dest, 'xb');
            $created = true;
        }
        if ($handle === false) {
            throw new \RuntimeException("cannot write the upload in {$targetDir}: {$raw}");
        }
        ftruncate($handle, 0);
        fwrite($handle, is_string($content) ? $content : (string)$content);
        fclose($handle);
        if ($created) {
            @chmod($dest, 0600);
        }
        return $dest;
    }

    /**
     * Check if the request method matches.
     */
    public function isMethod(string $method): bool
    {
        return $this->method === strtoupper($method);
    }

    /**
     * Check if the request expects JSON response.
     *
     * The shared content-negotiation rule (feature 42, ERR-DEC-02): an API
     * client sending `Accept: application/json` gets a JSON error body; a
     * browser (`text/html`, the wildcard media range, or no header at all)
     * gets the HTML error page. See {@see acceptPrefersJson()}.
     */
    public function wantsJson(): bool
    {
        return self::acceptPrefersJson($this->headers['accept'] ?? '');
    }

    /**
     * Content negotiation for an error response (feature 42, ERR-DEC-02): does
     * an Accept header prefer application/json over text/html?
     *
     * `Accept: application/json` (an API client) prefers JSON; a browser
     * Accept (`text/html`, `*\/*`, or no header at all) prefers HTML. A mixed
     * Accept header - a real browser's
     * `text/html,application/xhtml+xml,application/xml;q=0.9,*\/*;q=0.8` - is
     * resolved by q-value: whichever of the two media types this method cares
     * about is weighted higher wins; a tie or neither present defaults to
     * HTML, the historical/back-compatible behaviour for an unspecified
     * client. This is the ONE shared decision reused by the 403/404/405/500
     * error paths in Router::renderError, so a JSON API client sees the SAME
     * negotiated shape everywhere (ERR-403-SPLIT) - ported with the same
     * algorithm to Python/Ruby/Node.
     *
     * @param string $accept The raw Accept header value
     * @return bool True when JSON is preferred over HTML
     */
    public static function acceptPrefersJson(string $accept): bool
    {
        if ($accept === '') {
            return false;
        }
        $bestJson = -1.0;
        $bestHtml = -1.0;
        foreach (explode(',', $accept) as $part) {
            $segments = explode(';', trim($part));
            $media = strtolower(trim($segments[0]));
            $q = 1.0;
            foreach (array_slice($segments, 1) as $param) {
                $param = trim($param);
                if (str_starts_with($param, 'q=')) {
                    $qStr = substr($param, 2);
                    if (is_numeric($qStr)) {
                        $q = (float)$qStr;
                    }
                }
            }
            if ($media === 'application/json') {
                $bestJson = max($bestJson, $q);
            } elseif (in_array($media, ['text/html', '*/*', 'application/xhtml+xml'], true)) {
                $bestHtml = max($bestHtml, $q);
            }
        }
        if ($bestJson < 0) {
            return false;
        }
        if ($bestHtml < 0) {
            return true;
        }
        return $bestJson > $bestHtml;
    }

    /**
     * Check if the request body is JSON.
     */
    public function isJson(): bool
    {
        return str_contains($this->contentType, 'application/json');
    }

    /**
     * Get a specific header value.
     */
    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /**
     * Get a specific query parameter.
     */
    public function queryParam(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    /**
     * Get a value from the parsed body.
     */
    public function input(string $key, mixed $default = null): mixed
    {
        if (is_array($this->body)) {
            return $this->body[$key] ?? $default;
        }
        if (is_object($this->body)) {
            return $this->body->$key ?? $default;
        }
        return $default;
    }

    /**
     * Get a parameter by key from merged params (query + body + route params).
     */
    public function param(string $key, mixed $default = null): mixed
    {
        return $this->params[$key] ?? $this->query[$key] ?? $default;
    }

    /**
     * Get the bearer token from the Authorization header.
     */
    public function bearerToken(): ?string
    {
        // The scheme is matched without regard to case, blanks ignored.
        return Auth::bearerFromHeader($this->headers['authorization'] ?? '');
    }

    /**
     * Parse request headers from $_SERVER.
     *
     * @return array<string, string>
     */
    private static function parseHeaders(): array
    {
        $headers = [];

        if (function_exists('getallheaders')) {
            foreach (getallheaders() as $name => $value) {
                $headers[strtolower($name)] = $value;
            }
            return $headers;
        }

        // Fallback: parse from $_SERVER
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = $value;
            }
        }

        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }

        if (isset($_SERVER['CONTENT_LENGTH'])) {
            $headers['content-length'] = $_SERVER['CONTENT_LENGTH'];
        }

        return $headers;
    }

    /**
     * Parse the request body based on content type.
     */
    public function parseBody(): mixed
    {
        if ($this->rawBody === '') {
            // Fall back to $_POST for form submissions
            if (!empty($_POST)) {
                return $_POST;
            }
            return null;
        }

        // JSON body
        if (str_contains($this->contentType, 'application/json')) {
            $decoded = json_decode($this->rawBody, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $decoded;
            }
        }

        // Form-encoded body
        if (str_contains($this->contentType, 'application/x-www-form-urlencoded')) {
            return self::parseQueryString($this->rawBody);
        }

        // Multipart form data (XHR FormData or standard form POST).
        // Files are stashed on the private $multipartFiles property so
        // the constructor can fold them into the readonly $files
        // property in a single assignment. Trying to write $this->files
        // here used to throw `Cannot modify readonly property` and the
        // body fell back to the raw multipart bytes (#135).
        if (str_contains($this->contentType, 'multipart/form-data')) {
            $parsed = Server::parseMultipartBody($this->rawBody, $this->contentType);
            if (!empty($parsed['files'])) {
                $this->multipartFiles = $parsed['files'];
            }
            return $parsed['fields'];
        }

        // Return raw body for other content types
        return $this->rawBody;
    }

    /**
     * Resolve the client IP, honouring forwarding headers ONLY behind a trusted proxy.
     *
     * X-Forwarded-For is set by whoever sends it, so an unfiltered read lets
     * any client choose its own rate-limit bucket - and, worse, choose SOMEONE
     * ELSE'S. The header is therefore consulted only when the raw socket peer
     * is listed in TINA4_TRUSTED_PROXIES; otherwise the peer IS the client.
     * See ADR-0019.
     *
     * Within the chain the RIGHTMOST entry that is not itself a trusted proxy
     * wins. Taking the leftmost would be no safer than trusting the header
     * outright: a client can prepend its own hop, and the proxy appends rather
     * than replaces. This is the algorithm Rack uses (Rack::Request#ip).
     *
     * Headers are read from the Request first and $_SERVER only as a fallback,
     * so the value is visible to the in-process TestClient, the CLI and a
     * hand-built Request - not just under a web SAPI. (Same fix ADR-0013 made
     * for CorsMiddleware's Origin read.)
     */
    private function resolveIp(string $peer = ''): string
    {
        if ($peer === '' || !TrustedProxy::isTrusted($peer)) {
            return $peer !== '' ? $peer : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        }

        $forwarded = (string)($this->headers['x-forwarded-for']
            ?? $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        if (trim($forwarded) !== '') {
            $hops = array_values(array_filter(array_map('trim', explode(',', $forwarded)), 'strlen'));
            foreach (array_reverse($hops) as $hop) {
                if (!TrustedProxy::isTrusted($hop)) {
                    return $hop;
                }
            }
            // Every hop is itself a trusted proxy - the peer is the best we have.
            return $peer;
        }

        $realIp = trim((string)($this->headers['x-real-ip'] ?? $_SERVER['HTTP_X_REAL_IP'] ?? ''));
        return $realIp !== '' ? $realIp : $peer;
    }
}
