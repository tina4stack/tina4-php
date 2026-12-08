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
 * HTTP Response builder — fluent interface for constructing responses.
 * Zero dependencies — uses only PHP built-in functions.
 */
class Response
{
    /** @var Frond|null Singleton Frond instance for user templates */
    private static ?Frond $frond = null;

    /** @var Frond|null Singleton Frond instance for framework templates */
    private static ?Frond $frameworkFrond = null;

    /**
     * Get the singleton Frond instance for user templates.
     * Lazily creates one pointing at 'src/templates' on first call.
     *
     * @return Frond
     */
    public static function getFrond(): Frond
    {
        if (self::$frond === null) {
            self::$frond = new Frond('src/templates');
        }
        return self::$frond;
    }

    /**
     * Register a pre-configured Frond engine as the singleton.
     * Call this at startup to set custom filters/globals before any template renders.
     *
     * @param Frond $frond
     */
    public static function setFrond(Frond $frond): void
    {
        self::$frond = $frond;
    }

    /**
     * Get the singleton Frond instance for framework templates (Tina4/templates).
     * Lazily creates one and syncs custom filters/globals from the user Frond engine.
     *
     * @return Frond
     */
    public static function getFrameworkFrond(): Frond
    {
        if (self::$frameworkFrond === null) {
            self::$frameworkFrond = new Frond(__DIR__ . '/templates');

            // Sync custom filters and globals from the user engine
            $userFrond = self::getFrond();
            // Instance filters only: class filters reach every engine already.
            foreach ($userFrond->getInstanceFilters() as $name => $fn) {
                self::$frameworkFrond->addFilter($name, $fn);
            }
            // Instance globals only: class globals are read live by every engine.
            foreach ($userFrond->getInstanceGlobals() as $name => $value) {
                self::$frameworkFrond->addGlobal($name, $value);
            }
        }
        return self::$frameworkFrond;
    }

    /**
     * @var string Per-response CSP nonce (ADR-0088). Router::dispatch() mints
     * one per request and publishes it on the request-scoped Tina4\Csp holder,
     * so the framework's inline <style>/<script>, the Frond csp_nonce() global
     * and this property all carry the SAME value the security middleware names
     * in the Content-Security-Policy header. A Response built outside dispatch
     * still gets a usable nonce from this default.
     */
    public string $cspNonce;

    /** @var int HTTP status code */
    private int $statusCode = 200;

    /**
     * @var array<string, string> Response headers. One field per name whatever
     * the casing (RFC 9110): a later set replaces an earlier one under any case.
     */
    private array $headers = [];

    /**
     * True once the route set Content-Type with header(); $response($data)
     * then keeps it instead of detecting one (ADR-0072, tina4-python#144).
     */
    private bool $contentTypeFromHeader = false;

    /** @var string Response body content */
    private string $body = '';

    /** @var array<string, array> Cookies to set */
    private array $cookies = [];

    /** @var list<string> Raw Set-Cookie values given to header()/add_header(), one field each */
    private array $rawSetCookies = [];

    /** @var bool Whether a transport has committed this response */
    private bool $sent = false;

    /** @var bool Whether to suppress actual output (for testing) */
    private bool $testing = false;

    /**
     * @var bool Whether Tina4\Server (the built-in raw-socket engine) — not a
     * real PHP SAPI — owns delivering this Response.
     */
    private bool $rawSocket = false;

    /** @var callable|null Chunk source for a streamed body — set by stream() */
    private $streamSource = null;

    /** @var bool Whether the streamed body has already been emitted */
    private bool $streamEmitted = false;

    /** @var resource|null The open file a file() representation streams from */
    private $fileHandle = null;

    /** @var int How many times this builder has been changed (see getRevision()) */
    private int $revision = 0;

    /** Bytes read per chunk when a file representation is streamed. */
    public const FILE_CHUNK_BYTES = 65536;

    private const REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    /**
     * Create a new Response instance.
     *
     * @param bool $testing   If true, this Response is never transported (TestClient)
     * @param bool $rawSocket If true, this Response IS transported, but by
     *                        Tina4\Server's own socket writer rather than a
     *                        real PHP SAPI — see Router::emitSessionCookie()
     *                        and isRawSocket().
     */
    public function __construct(bool $testing = false, bool $rawSocket = false)
    {
        $this->testing = $testing;
        $this->rawSocket = $rawSocket;
        // Per-response CSP nonce (ADR-0088). Router::dispatch() overrides this
        // with the request nonce and publishes it on Tina4\Csp; a Response built
        // outside a dispatch still renders inline content under a usable nonce.
        $this->cspNonce = Csp::generateNonce();
    }

    /**
     * Automatic selection (ADR-0050): the representation follows the value's type.
     *
     * Usage:
     *   return $response(["key" => "value"]);                  // JSON
     *   return $response(["ok" => true], HTTP_CREATED);        // JSON with status
     *   return $response("plain text");                        // text/plain, never sniffed as HTML
     *   return $response(new \Tina4\Bytes($png));              // application/octet-stream
     *   return $response($csv, HTTP_OK, "text/csv");           // explicit type, bytes as given
     *
     * A map, list, ORM model, DatabaseResult, boolean or number is strict JSON;
     * a string is text; Bytes is octet-stream; null selects nothing. A status
     * of null keeps the current one. A Content-Type set earlier with header()
     * is kept (ADR-0072).
     *
     * @param mixed       $data        The value to represent
     * @param int|null    $statusCode  The status, 200-599, or null to keep the current one
     * @param string|null $contentType An explicit media type; the bytes are sent as given
     * @return $this
     * @throws ResponseSerializationError When the value cannot be represented as JSON
     * @throws \InvalidArgumentException  When the status or content type is invalid
     * @throws \TypeError                 When structured data is given a non-JSON content type
     */
    public function __invoke(mixed $data = null, ?int $statusCode = null, ?string $contentType = null): self
    {
        $status = self::checkedStatus($statusCode);
        if ($contentType !== null) {
            self::assertMediaType($contentType);
        }
        if ($data === null) {
            return $status === null ? $this : $this->status($status);
        }
        [$body, $type] = $contentType !== null
            ? self::explicitRepresentation($data, $contentType)
            : self::automaticRepresentation($data);
        if ($contentType === null && $this->contentTypeFromHeader) {
            $type = $this->getHeader('Content-Type') ?? $type;
        }
        return $this->represent($body, $type, $status);
    }

    /**
     * The body and media type automatic selection picks for a value.
     *
     * @return array{0:string, 1:string}
     */
    private static function automaticRepresentation(mixed $data): array
    {
        if (is_string($data)) {
            return [$data, 'text/plain; charset=utf-8'];
        }
        if ($data instanceof Bytes) {
            return [$data->bytes, 'application/octet-stream'];
        }
        return [ResponseJson::encode($data), 'application/json'];
    }

    /**
     * The body for a value given an explicit media type.
     *
     * @return array{0:string, 1:string}
     */
    private static function explicitRepresentation(mixed $data, string $contentType): array
    {
        if (is_string($data) || $data instanceof Bytes) {
            return [(string)$data, $contentType];
        }
        if (stripos($contentType, 'json') !== false) {
            return [ResponseJson::encode($data), $contentType];
        }
        throw new \TypeError(get_debug_type($data) . ' cannot be sent as ' . $contentType . '; use json() or a string');
    }

    /**
     * Set the HTTP status code.
     *
     * @param int $code A final status, 200 to 599
     * @return $this
     * @throws \InvalidArgumentException When the code is outside 200-599
     */
    public function status(int $code): self
    {
        $this->statusCode = self::checkedStatus($code);
        $this->touch();
        return $this;
    }

    /**
     * Validate an optional status before anything changes.
     *
     * @throws \InvalidArgumentException When the code is outside 200-599
     */
    private static function checkedStatus(?int $code): ?int
    {
        if ($code !== null && ($code < 200 || $code > 599)) {
            throw new \InvalidArgumentException("A response status must be 200 to 599, {$code} given");
        }
        return $code;
    }

    /**
     * Set one response header, or several from a name => value map.
     *
     * The name must be an HTTP token and the value may not contain CR, LF or
     * NUL (ADR-0068). Tina4\Server writes header lines to the socket itself, so
     * a line break in a value would end the header and start another one; the
     * value is refused here, where the stack trace points at the code that
     * built it, and is never quietly stripped. A map is checked whole before
     * any of it is stored. Names are case-insensitive: a later set replaces an
     * earlier one under any casing.
     *
     * @param string|array<string, string> $name  The header name, or a name => value map
     * @param string|null                  $value The value (required with a name)
     * @return $this
     * @throws \InvalidArgumentException when a name or value is unsafe, or a name has no value
     */
    public function header(string|array $name, ?string $value = null): self
    {
        $fields = is_array($name) ? $name : [$name => $value];
        foreach ($fields as $fieldName => $fieldValue) {
            if ($fieldValue === null) {
                throw new \InvalidArgumentException('header() needs a value for ' . self::quoteHeaderName((string)$fieldName));
            }
            self::assertSafeHeader((string)$fieldName, (string)$fieldValue);
        }
        foreach ($fields as $fieldName => $fieldValue) {
            $this->storeHeader((string)$fieldName, (string)$fieldValue);
        }
        return $this;
    }

    /**
     * Store one header. Content-Type (any case) is not a second header: it
     * replaces the response's one content type, and $response($data) keeps it
     * instead of detecting one (ADR-0072, tina4-python#144). Set-Cookie is the
     * one field that is never folded: it becomes its own line.
     */
    private function storeHeader(string $name, string $value): void
    {
        if (strcasecmp($name, 'Set-Cookie') === 0) {
            $this->rawSetCookies = [$value];
            $this->touch();
            return;
        }
        $this->putHeader($name, $value);
        if (strcasecmp($name, 'Content-Type') === 0) {
            $this->contentTypeFromHeader = true;
        }
    }

    /** Replace a field case-insensitively, keeping the caller's spelling. */
    private function putHeader(string $name, string $value): void
    {
        $this->dropHeader($name);
        $this->headers[$name] = $value;
        $this->touch();
    }

    /** Remove every spelling of a field. */
    private function dropHeader(string $name): void
    {
        foreach (array_keys($this->headers) as $existing) {
            if (strcasecmp((string)$existing, $name) === 0) {
                unset($this->headers[$existing]);
            }
        }
    }

    /**
     * Remove a header, whatever casing it was set under.
     *
     * @param string $name The header name
     * @return $this
     */
    public function removeHeader(string $name): self
    {
        $this->dropHeader($name);
        if (strcasecmp($name, 'Set-Cookie') === 0) {
            $this->rawSetCookies = [];
        }
        $this->touch();
        return $this;
    }

    /** RFC 9110 `token`: one or more `tchar`. */
    private const HEADER_TOKEN_PATTERN = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/D';

    /** A media type: `type/subtype`, optionally followed by parameters. */
    private const MEDIA_TYPE_PATTERN = '#^[!\#$%&\'*+\-.^_`|~0-9A-Za-z]+/[!\#$%&\'*+\-.^_`|~0-9A-Za-z]+(\s*;.*)?$#D';

    /**
     * Whether $name is a valid HTTP header (or cookie) name: an RFC 9110 token.
     *
     * @param string $name The candidate name
     * @return bool True for a token
     */
    public static function isHeaderToken(string $name): bool
    {
        return preg_match(self::HEADER_TOKEN_PATTERN, $name) === 1;
    }

    /**
     * Whether $value carries a character that can end a header line: CR, LF or NUL.
     *
     * @param string $value The candidate value
     * @return bool True when it carries one
     */
    public static function hasLineBreakOrNul(string $value): bool
    {
        return strpbrk($value, "\r\n\0") !== false;
    }

    /**
     * The caller's name as a JSON string literal, so a name that is itself
     * broken cannot break the error message or the log line that carries it.
     * Byte-identical to Python's json.dumps() for every string PHP can hold.
     *
     * @param string $name The name to quote
     * @return string The quoted name
     */
    public static function quoteHeaderName(string $name): string
    {
        // json_encode leaves DEL (0x7F) raw where json.dumps escapes it.
        return str_replace("\x7f", '\\u007f', (string)json_encode($name, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Refuse a header whose name is not a token or whose value carries CR, LF
     * or NUL, with the exact ADR-0068 message.
     *
     * @param string $name  The header name
     * @param string $value The header value
     * @throws \InvalidArgumentException When either is unsafe
     */
    public static function assertSafeHeader(string $name, string $value): void
    {
        if (!self::isHeaderToken($name)) {
            throw new \InvalidArgumentException('Header name must be a valid HTTP token [' . self::quoteHeaderName($name) . ']');
        }
        if (self::hasLineBreakOrNul($value)) {
            throw new \InvalidArgumentException('Invalid character in header content [' . self::quoteHeaderName($name) . ']');
        }
    }

    /**
     * Whether a value is a media type a response may send: `type/subtype`
     * with optional parameters, and no CR, LF or NUL.
     *
     * @param string $contentType The candidate
     * @return bool True for a usable media type
     */
    public static function isMediaType(string $contentType): bool
    {
        return !self::hasLineBreakOrNul($contentType) && preg_match(self::MEDIA_TYPE_PATTERN, $contentType) === 1;
    }

    /** Refuse an explicit content type that is not a safe `type/subtype` (CR, LF, NUL with the ADR-0068 message). */
    private static function assertMediaType(string $contentType): void
    {
        self::assertSafeHeader('Content-Type', $contentType);
        if (!self::isMediaType($contentType)) {
            throw new \InvalidArgumentException('Content-Type must be a media type such as type/subtype');
        }
    }

    /**
     * Refuse a cookie whose name is not a token, or whose value or any
     * attribute value carries CR, LF, NUL or ';' (ADR-0068). A ';' would add
     * cookie attributes the application never set.
     *
     * @param array<string, mixed> $options
     * @throws \InvalidArgumentException
     */
    private static function assertSafeCookie(string $name, string $value, array $options): void
    {
        if (!self::isHeaderToken($name)) {
            throw new \InvalidArgumentException('Cookie name must be a valid HTTP token [' . self::quoteHeaderName($name) . ']');
        }
        foreach ([$value, ...array_values($options)] as $content) {
            if ((is_string($content) || is_int($content) || is_float($content))
                && strpbrk((string)$content, "\r\n\0;") !== false
            ) {
                throw new \InvalidArgumentException('Invalid character in cookie content [' . self::quoteHeaderName($name) . ']');
            }
        }
    }

    /**
     * Append a header value (RFC 9110 list combination). A field already set
     * gains ", value"; Set-Cookie gains a separate field line instead.
     *
     * @param string $name  The header name
     * @param string $value The value to append
     * @return $this
     * @throws \InvalidArgumentException when the name or value is unsafe
     */
    public function add_header(string $name, string $value): self
    {
        self::assertSafeHeader($name, $value);
        if (strcasecmp($name, 'Set-Cookie') === 0) {
            $this->rawSetCookies[] = $value;
            $this->touch();
            return $this;
        }
        $existing = $this->getHeader($name);
        $this->storeHeader($this->headerKey($name) ?? $name, $existing === null ? $value : "{$existing}, {$value}");
        return $this;
    }

    /**
     * A JSON response: strict, compact UTF-8, `application/json` (ADR-0050).
     *
     * @param mixed    $data   Any value the strict JSON rules accept (see ResponseJson)
     * @param int|null $status The status, or null to keep the current one
     * @return $this
     * @throws ResponseSerializationError When the value cannot be represented; nothing changes
     * @throws \InvalidArgumentException  When the status is outside 200-599
     */
    public function json(mixed $data, ?int $status = null): self
    {
        $status = self::checkedStatus($status);
        return $this->represent(ResponseJson::encode($data), 'application/json', $status);
    }

    /**
     * An HTML response, `text/html; charset=utf-8`. The content is sent as given.
     *
     * @param mixed    $content The markup: a string (an object is never converted)
     * @param int|null $status  The status, or null to keep the current one
     * @return $this
     * @throws \TypeError                When the content is not a string
     * @throws \InvalidArgumentException When the status is outside 200-599
     */
    public function html(mixed $content, ?int $status = null): self
    {
        return $this->represent(self::textual('html', $content), 'text/html; charset=utf-8', self::checkedStatus($status));
    }

    /**
     * A plain text response, `text/plain; charset=utf-8`.
     *
     * @param mixed    $content The text: a string (an object is never converted)
     * @param int|null $status  The status, or null to keep the current one
     * @return $this
     * @throws \TypeError                When the content is not a string
     * @throws \InvalidArgumentException When the status is outside 200-599
     */
    public function text(mixed $content, ?int $status = null): self
    {
        return $this->represent(self::textual('text', $content), 'text/plain; charset=utf-8', self::checkedStatus($status));
    }

    /**
     * An XML response, `application/xml; charset=utf-8`. The XML is not parsed or repaired.
     *
     * @param mixed    $content The XML: a string (an object is never converted)
     * @param int|null $status  The status, or null to keep the current one
     * @return $this
     * @throws \TypeError                When the content is not a string
     * @throws \InvalidArgumentException When the status is outside 200-599
     */
    public function xml(mixed $content, ?int $status = null): self
    {
        return $this->represent(self::textual('xml', $content), 'application/xml; charset=utf-8', self::checkedStatus($status));
    }

    /**
     * A binary response: the bytes unchanged, `application/octet-stream` unless a type is given.
     *
     * @param mixed       $bytes       A string or Tina4\Bytes
     * @param int|null    $status      The status, or null to keep the current one
     * @param string|null $contentType A media type, validated
     * @return $this
     * @throws \TypeError                When the bytes are neither a string nor Bytes
     * @throws \InvalidArgumentException When the status or content type is invalid
     */
    public function binary(mixed $bytes, ?int $status = null, ?string $contentType = null): self
    {
        if (!is_string($bytes) && !$bytes instanceof Bytes) {
            throw new \TypeError('binary() expects a string or Tina4\\Bytes, ' . get_debug_type($bytes) . ' given');
        }
        if ($contentType !== null) {
            self::assertMediaType($contentType);
        }
        return $this->represent((string)$bytes, $contentType ?? 'application/octet-stream', self::checkedStatus($status));
    }

    /** The string a textual helper sends; anything else is a type error, never its string form. */
    private static function textual(string $helper, mixed $content): string
    {
        if (!is_string($content)) {
            throw new \TypeError("{$helper}() expects a string, " . get_debug_type($content) . ' given');
        }
        return $content;
    }

    /** Select a buffered representation: body, media type and (optionally) status. */
    private function represent(string $body, string $contentType, ?int $status): self
    {
        $this->releaseFile();
        $this->body = $body;
        $this->dropHeader('Content-Length');
        $this->putHeader('Content-Type', $contentType);
        if ($status !== null) {
            $this->statusCode = $status;
        }
        return $this;
    }

    /**
     * A redirect: one Location, no body and no Content-Type (ADR-0050).
     *
     * Non-ASCII is percent-encoded; cookies and unrelated fields are kept.
     *
     * @param string $url    A non-empty absolute or relative URI reference
     * @param int    $status 301, 302, 303, 307 or 308
     * @return $this
     * @throws \InvalidArgumentException When the status or location is invalid; nothing changes
     */
    public function redirect(string $url, int $status = 302): self
    {
        if (!in_array($status, self::REDIRECT_STATUSES, true)) {
            throw new \InvalidArgumentException("A redirect status must be 301, 302, 303, 307 or 308, {$status} given");
        }
        $location = self::redirectLocation($url);
        $this->dropBody();
        $this->dropHeader('Content-Type');
        $this->putHeader('Location', $location);
        $this->statusCode = $status;
        return $this;
    }

    /**
     * The Location a redirect sends: non-ASCII percent-encoded, anything else refused.
     *
     * @throws \InvalidArgumentException When the URI is empty, padded, or not a URI reference
     */
    private static function redirectLocation(string $url): string
    {
        self::assertSafeHeader('Location', $url);
        $encoded = (string)preg_replace_callback(
            '/[\x80-\xFF]/',
            static fn (array $m): string => sprintf('%%%02X', ord($m[0])),
            $url
        );
        // RFC 3986 URI-reference characters, with each % starting a valid escape.
        $valid = '/^(?:[A-Za-z0-9\-._~:\/?#\[\]@!$&\'()*+,;=]|%[0-9A-Fa-f]{2})+$/D';
        if (preg_match($valid, $encoded) !== 1) {
            throw new \InvalidArgumentException(
                'A redirect location must be a non-empty URI reference with no whitespace or control character'
            );
        }
        return $encoded;
    }

    /**
     * Set a cookie on the response.
     *
     * The name must be an HTTP token; the value and every attribute value may
     * not contain CR, LF, NUL or ';' (ADR-0068). The value is refused, never
     * repaired: encode structured data (base64, percent-encoding) yourself.
     * Each cookie is its own Set-Cookie field.
     *
     * @param string               $name    The cookie name
     * @param string               $value   The cookie value
     * @param array<string, mixed> $options Cookie options: path, domain, secure, httponly, samesite, expires
     * @return $this
     * @throws \InvalidArgumentException when the name, value or an attribute is unsafe
     */
    public function cookie(string $name, string $value, array $options = []): self
    {
        self::assertSafeCookie($name, $value, $options);
        $this->cookies[$name] = [
            'value' => $value,
            'expires' => $options['expires'] ?? 0,
            'path' => $options['path'] ?? '/',
            'domain' => $options['domain'] ?? '',
            'secure' => $options['secure'] ?? false,
            'httponly' => $options['httponly'] ?? true,
            'samesite' => $options['samesite'] ?? (getenv('TINA4_SESSION_SAMESITE') ?: 'Lax'),
        ];
        $this->touch();
        return $this;
    }

    /**
     * Build a standard error response envelope array.
     *
     * Usage:
     *   $data = Response::errorResponse("VALIDATION_FAILED", "Email is required", 400);
     *
     * @param string $code    Machine-readable error code (e.g. "VALIDATION_FAILED")
     * @param string $message Human-readable error message
     * @param int    $status  HTTP status code (default 400)
     * @return array The envelope, keys in order: error, code, message, status
     */
    public static function errorResponse(string $code, string $message, int $status = 400): array
    {
        return [
            'error' => true,
            'code' => $code,
            'message' => $message,
            'status' => $status,
        ];
    }

    /**
     * Send the standard JSON error object (instance method, chainable).
     *
     * Usage:
     *   return $response->error("VALIDATION_FAILED", "Email is required", 400);
     *
     * @param string $code    Machine-readable error code
     * @param string $message Human-readable message
     * @param int    $status  The status (default 400)
     * @return $this
     * @throws \InvalidArgumentException When the status is outside 200-599
     */
    public function error(string $code, string $message, int $status = 400): self
    {
        return $this->json(self::errorResponse($code, $message, $status), $status);
    }

    /**
     * Automatic selection by another name (ADR-0050). It never writes to the
     * client: the transport commits the response once, after the after-hooks.
     * With no arguments it changes nothing.
     *
     * @param mixed       $data        The value to represent (see __invoke())
     * @param int|null    $statusCode  The status, or null to keep the current one
     * @param string|null $contentType An explicit media type
     * @return $this
     * @throws ResponseSerializationError When the value cannot be represented as JSON
     * @throws \InvalidArgumentException  When the status or content type is invalid
     */
    public function send(mixed $data = null, ?int $statusCode = null, ?string $contentType = null): self
    {
        return $this($data, $statusCode, $contentType);
    }

    /**
     * Stream a response from a generator callable — Server-Sent Events (SSE).
     *
     * Performs NO I/O of its own: it records the chunk source and sets the
     * streaming headers on this Response, and whichever transport is serving
     * the request drives the chunks. Tina4\Server writes them straight to the
     * client socket, App::handle()/sendStream() echoes them under a web SAPI,
     * and TestClient materialises them into the response body. A stream
     * commits on its first chunk, so it is the one representation the
     * bodyless rules do not apply to (ADR-0050).
     *
     * Usage:
     *   Router::get("/events", function ($request, $response) {
     *       return $response->stream(function () {
     *           for ($i = 0; $i < 10; $i++) {
     *               yield "data: message {$i}\n\n";
     *               sleep(1);
     *           }
     *       });
     *   });
     *
     * @param callable $source      Generator function that yields string chunks
     * @param string   $contentType Content type (default: text/event-stream)
     * @return self
     * @throws \InvalidArgumentException When the content type is unsafe
     */
    public function stream(callable $source, string $contentType = 'text/event-stream'): self
    {
        self::assertSafeHeader('Content-Type', $contentType);
        $this->releaseFile();
        $this->streamSource = $source;
        $this->putHeader('Content-Type', $contentType);
        $this->putHeader('Cache-Control', 'no-cache');
        $this->putHeader('Connection', 'keep-alive');
        $this->putHeader('X-Accel-Buffering', 'no');
        $this->sent = true;

        if ($this->testing) {
            // Testing mode has no transport, so materialise the chunks here.
            $this->body = '';
            foreach ($this->streamChunks() as $chunk) {
                $this->body .= $chunk;
            }
        }

        return $this;
    }

    /**
     * Whether this response streams its body from a generator (see stream()).
     *
     * Transports check this to emit chunk-by-chunk with no Content-Length
     * instead of writing a buffered body.
     *
     * @return bool True for a stream() response
     */
    public function isStreaming(): bool
    {
        return $this->streamSource !== null;
    }

    /**
     * Iterate the chunks of a streamed response.
     *
     * Shared by every transport so they all get identical failure semantics: a
     * source that raises — when it is called or part-way through — is logged
     * via Log::error and the stream ENDS cleanly, keeping whatever was already
     * yielded. The request worker never crashes and the failure never leaks to
     * the client. Yields nothing when the response is not streaming.
     *
     * @return \Generator<string>
     */
    public function streamChunks(): \Generator
    {
        if ($this->streamSource === null) {
            return;
        }

        try {
            foreach (($this->streamSource)() as $chunk) {
                yield (string) $chunk;
            }
        } catch (\Throwable $exc) {
            Log::error('SSE/stream source error: ' . $exc->getMessage());
        }
    }

    /**
     * Emit a streamed response under a web SAPI (PHP-FPM / Apache / php -S).
     *
     * Only for SAPIs where PHP's output layer IS the client connection. The
     * built-in socket server never calls this — it writes the status line,
     * headers and chunks to the client socket itself. Idempotent: a second
     * call is a no-op rather than re-running the source.
     *
     * @return $this
     */
    public function sendStream(): self
    {
        if (!$this->isStreaming() || $this->testing || $this->streamEmitted || php_sapi_name() === 'cli') {
            return $this;
        }
        $this->streamEmitted = true;
        $this->sent = true;
        ResponseFinaliser::streamToSapi($this);
        return $this;
    }

    /**
     * Serve a file (ADR-0050; confinement per ADR-0012).
     *
     * The file is opened, never read here: the transport streams it in
     * bounded chunks. A `..` segment is 403 before anything opens; with a
     * root, the resolved file (symlinks followed) must stay inside it or it
     * is 403; without one an application-chosen path, absolute or relative,
     * is served as given. Only a readable regular file is served: missing, a
     * directory, a FIFO, a socket or a device is 404 `File not found`.
     *
     * @param string      $path        The file
     * @param int|null    $status      The status, or null to keep the current one (200 on a fresh response)
     * @param string|null $contentType An explicit media type; else the shared extension table, else octet-stream
     * @param bool        $download    Add an attachment Content-Disposition
     * @param string|null $filename    The download name, one basename; else the file's own
     * @param string|null $root        A directory the read must stay inside
     * @return $this
     * @throws \InvalidArgumentException When the status, content type or filename is invalid; nothing changes
     */
    public function file(
        string $path,
        ?int $status = null,
        ?string $contentType = null,
        bool $download = false,
        ?string $filename = null,
        ?string $root = null
    ): self {
        $status = self::checkedStatus($status);
        if ($contentType !== null) {
            self::assertMediaType($contentType);
        }
        if ($filename !== null) {
            ResponseFile::assertSafeFilename($filename);
        }
        [$outcome, $handle, $length, $resolved] = ResponseFile::open($path, $root);
        if ($handle === null) {
            $message = $outcome === 403 ? 'Forbidden' : 'File not found';
            return $this->represent($message, 'text/plain; charset=utf-8', $outcome);
        }
        $disposition = $download ? $this->dispositionFor($handle, $filename ?? basename($resolved)) : null;
        $this->represent('', ResponseFile::contentType($resolved, $contentType), $status);
        $this->fileHandle = $handle;
        $this->putHeader('Content-Length', (string)$length);
        if ($disposition !== null) {
            $this->putHeader('Content-Disposition', $disposition);
        }
        return $this;
    }

    /** The disposition for a download, closing the handle when the on-disk name is unsafe. */
    private function dispositionFor($handle, string $name): string
    {
        try {
            ResponseFile::assertSafeFilename($name);
        } catch (\InvalidArgumentException $e) {
            fclose($handle);
            throw $e;
        }
        return ResponseFile::disposition($name);
    }

    /**
     * Whether the representation is a body held in memory: neither a file
     * nor a stream, which the transport reads as it sends.
     *
     * @return bool True for a buffered body
     */
    public function isBuffered(): bool
    {
        return $this->fileHandle === null && $this->streamSource === null;
    }

    /**
     * Whether the body is a file the transport streams (see file()).
     *
     * @return bool True for a file() representation
     */
    public function isFile(): bool
    {
        return $this->fileHandle !== null;
    }

    /**
     * Read a file representation in bounded chunks, from the start. Yields
     * nothing for any other representation. Transports stream from this; it
     * never holds more than one chunk.
     *
     * @param int $size Bytes per chunk
     * @return \Generator<string>
     */
    public function fileChunks(int $size = self::FILE_CHUNK_BYTES): \Generator
    {
        $handle = $this->fileHandle;
        if ($handle === null) {
            return;
        }
        rewind($handle);
        while (!feof($handle)) {
            $chunk = fread($handle, $size);
            if ($chunk === false || $chunk === '') {
                break;
            }
            yield $chunk;
        }
    }

    /**
     * Drop the representation (a buffered body or a file) and keep everything
     * else. The finaliser uses it for HEAD and the bodyless statuses.
     *
     * @return $this
     */
    public function dropBody(): self
    {
        $this->releaseFile();
        $this->body = '';
        $this->touch();
        return $this;
    }

    /** Close an open file representation. */
    private function releaseFile(): void
    {
        if ($this->fileHandle !== null) {
            fclose($this->fileHandle);
            $this->fileHandle = null;
        }
    }

    /**
     * How many times this builder has been changed. Dispatch compares it
     * before and after a handler: a handler that returned nothing and changed
     * nothing answers 204, one that changed something sends what it left.
     *
     * @return int A counter that only grows
     */
    public function getRevision(): int
    {
        return $this->revision;
    }

    /**
     * Record that a transport has committed this response.
     *
     * @return $this
     */
    public function markSent(): self
    {
        $this->sent = true;
        return $this;
    }

    private function touch(): void
    {
        $this->revision++;
    }

    /** The stored key for a header name in any casing, or null. */
    private function headerKey(string $name): ?string
    {
        foreach (array_keys($this->headers) as $existing) {
            if (strcasecmp((string)$existing, $name) === 0) {
                return (string)$existing;
            }
        }
        return null;
    }

    /**
     * Gzip-compress the body when eligible and attach an ETag. Mirrors the
     * Python master's ``build_headers()`` (feature 40, CE-DEC-01) — the SAME
     * header builder every response (dynamic or static) funnels through, so
     * a static-file response gets compression too and a dynamic response
     * finally gets a validator.
     *
     * Compression: the body exceeds 1024 bytes AND `$acceptEncoding` offers
     * gzip AND the content type is compressible. Uses core `gzencode` — zero
     * new dependency.
     *
     * ETag: a strong md5 hash (first 16 hex chars) over the FINAL
     * (post-compression) body, UNLESS a validator is already set — a
     * static-file response (StaticFiles::tryServe) pins its own weak
     * size+mtime ETag before this runs (CE-DEC-02), so this never
     * overwrites it with a content hash.
     *
     * @param string $acceptEncoding The incoming `Accept-Encoding` request header
     */
    public function compressAndTag(string $acceptEncoding): void
    {
        if ($this->fileHandle !== null || $this->streamSource !== null) {
            // A file or a stream is never held in memory, so it is never compressed or hashed here.
            return;
        }
        if (
            strlen($this->body) > 1024
            && str_contains($acceptEncoding, 'gzip')
            && self::isCompressibleContentType($this->getHeader('Content-Type') ?? '')
        ) {
            $this->body = gzencode($this->body, 6);
            $this->putHeader('Content-Encoding', 'gzip');
            $this->putHeader('Vary', 'Accept-Encoding');
            // Only correct an ALREADY-declared length (e.g. StaticFiles'
            // filesize()-derived Content-Length) — most dynamic responses
            // never set one, and the transport measures the final body itself.
            if ($this->getHeader('Content-Length') !== null) {
                $this->putHeader('Content-Length', (string) strlen($this->body));
            }
        }

        if ($this->getHeader('ETag') === null && $this->body !== '' && $this->statusCode === 200) {
            $this->putHeader('ETag', '"' . substr(md5($this->body), 0, 16) . '"');
        }
    }

    /**
     * Whether a content type benefits from gzip compression (text-ish, JSON,
     * XML, JS, SVG). Mirrors the Python master's `_is_compressible`.
     */
    public static function isCompressibleContentType(string $contentType): bool
    {
        foreach (['text/', 'application/json', 'application/xml', 'application/javascript', 'image/svg'] as $needle) {
            if (str_contains($contentType, $needle)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Match an `If-None-Match` header value against `$etag`.
     *
     * RFC 7232 S3.2 weak comparison: an optional `W/` prefix is ignored on
     * both sides, the header may carry a comma-separated candidate list, and
     * `*` matches any current representation. Shared by StaticFiles (its
     * conditional-GET) and the dynamic conditional-GET path (feature 40,
     * CE-INM-SEMANTICS) so both use IDENTICAL matching semantics.
     *
     * @param string $ifNoneMatch The raw `If-None-Match` header value
     * @param string $etag The validator this response would carry
     * @return bool True when any candidate tag matches (or is `*`)
     */
    public static function etagMatches(string $ifNoneMatch, string $etag): bool
    {
        if ($etag === '') {
            return false;
        }
        $target = self::stripWeakEtagPrefix($etag);
        foreach (explode(',', $ifNoneMatch) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*' || self::stripWeakEtagPrefix($candidate) === $target) {
                return true;
            }
        }
        return false;
    }

    /**
     * Strip an optional leading `W/` weak-validator prefix from an ETag.
     *
     * @param string $etag The ETag value (possibly weak, e.g. `W/"abc"`)
     * @return string The ETag with any `W/` prefix removed
     */
    public static function stripWeakEtagPrefix(string $etag): string
    {
        return str_starts_with($etag, 'W/') ? substr($etag, 2) : $etag;
    }

    /**
     * Get the current status code.
     */
    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * Get all response headers. A Set-Cookie given to header()/add_header()
     * is under 'Set-Cookie': a string for one cookie, a list for several
     * (each its own line on the wire). Cookies from cookie() are in
     * getCookies().
     *
     * @return array<string, string|list<string>>
     */
    public function getHeaders(): array
    {
        if ($this->rawSetCookies === []) {
            return $this->headers;
        }
        $cookies = $this->rawSetCookies;
        return $this->headers + ['Set-Cookie' => count($cookies) === 1 ? $cookies[0] : $cookies];
    }

    /**
     * Whether a header name is Set-Cookie, which a transport writes from
     * getRawSetCookies()/cookieHeaderLines() rather than from getHeaders().
     *
     * @param string $name The header name, in any case
     * @return bool True for Set-Cookie
     */
    public static function isSetCookie(string $name): bool
    {
        return strcasecmp($name, 'Set-Cookie') === 0;
    }

    /**
     * Get a response header value, whatever casing it was set under. For
     * Set-Cookie it is the last one given to header()/add_header().
     *
     * @param string $name The header name, in any case
     * @return string|null The value, or null when it is not set
     */
    public function getHeader(string $name): ?string
    {
        if (self::isSetCookie($name)) {
            return $this->rawSetCookies === [] ? null : $this->rawSetCookies[array_key_last($this->rawSetCookies)];
        }
        $key = $this->headerKey($name);
        return $key === null ? null : $this->headers[$key];
    }

    /**
     * Raw Set-Cookie values given to header()/add_header(), one field each.
     *
     * @return list<string>
     */
    public function getRawSetCookies(): array
    {
        return $this->rawSetCookies;
    }

    /**
     * Get the response body.
     */
    public function getBody(): string
    {
        return $this->body;
    }

    /**
     * Get all cookies that will be sent.
     *
     * @return array<string, array>
     */
    public function getCookies(): array
    {
        return $this->cookies;
    }

    /**
     * Render each cookie as a Set-Cookie VALUE string ("name=value; Path=...;
     * ..." — no "Set-Cookie:" prefix, no line terminator), one entry per
     * cookie, in the order cookie() was called.
     *
     * The ONE shared builder: the raw-socket server (Server::cookieHeaderLines(),
     * which wraps each value in "Set-Cookie: ...\r\n") and the in-process
     * TestClient (TestResponse::getList('set-cookie')) both render from this,
     * so two cookies set on the same response come out byte-identical whether
     * the request went over a real socket or through TestClient (feature 131,
     * TC-DEC-02 — cookies live in $this->cookies, separate from $this->headers,
     * precisely so more than one can survive; this is where they are turned
     * back into wire-shaped strings for a caller that needs them).
     *
     * @return string[] Zero or more rendered cookie value strings.
     */
    public function cookieHeaderLines(): array
    {
        $lines = [];
        foreach ($this->cookies as $name => $opts) {
            // The name goes out verbatim: cookie() already refused anything that
            // is not a token, and encoding it would change the name the client
            // sends back (a browser never decodes a cookie name).
            $cookie = $name . '=' . urlencode($opts['value']);
            if (!empty($opts['expires'])) {
                $cookie .= '; Expires=' . gmdate('D, d M Y H:i:s T', $opts['expires']);
            }
            $cookie .= '; Path=' . ($opts['path'] ?? '/');
            if (!empty($opts['domain'])) {
                $cookie .= '; Domain=' . $opts['domain'];
            }
            if (!empty($opts['secure'])) {
                $cookie .= '; Secure';
            }
            if (!empty($opts['httponly'])) {
                $cookie .= '; HttpOnly';
            }
            if (!empty($opts['samesite'])) {
                $cookie .= '; SameSite=' . $opts['samesite'];
            }
            $lines[] = $cookie;
        }
        // Raw values given to header()/add_header('Set-Cookie', ...) follow, one field each.
        return [...$lines, ...$this->rawSetCookies];
    }

    /**
     * Whether this Response was built for testing (TestClient) — no real
     * transport will ever call send() on it. Real header()/setcookie() calls
     * are pointless (nothing reads them) or actively wrong (CLI headers_sent()
     * never flips true the way a live SAPI request's does, so a check gated on
     * it silently picks the wrong branch for a Response nobody will send) — see
     * Router::emitSessionCookie(), the case this was added for (feature 131).
     */
    public function isTesting(): bool
    {
        return $this->testing;
    }

    /**
     * Whether Tina4\Server (the framework's own raw-socket engine, `tina4
     * serve`) owns transporting this Response — real (a live socket writes
     * it), but NOT via a PHP SAPI, so header()/setcookie() have no client to
     * reach and headers_sent() never legitimately flips true. See
     * Router::emitSessionCookie(), which reads this to attach a first-time
     * session cookie onto the Response (read by Server::cookieHeaderLines()
     * via getHeaders()) instead of calling native setcookie() into the void.
     */
    public function isRawSocket(): bool
    {
        return $this->rawSocket;
    }

    /**
     * Check if the response has been sent.
     */
    public function isSent(): bool
    {
        return $this->sent;
    }

    /**
     * Get the Content-Type header value.
     */
    public function getContentType(): ?string
    {
        return $this->getHeader('Content-Type');
    }

    /**
     * Replace the buffered body, keeping the status and headers. A file
     * representation is closed: the body is now these bytes.
     *
     * @param string $body The new body
     * @return $this
     */
    public function setBody(string $body): self
    {
        $this->releaseFile();
        $this->body = $body;
        $this->touch();
        return $this;
    }

    /**
     * Allow the response to be cast to a string (e.g. echo $app()).
     * Note: prefer $app->handle() for proper header sending.
     */
    public function __toString(): string
    {
        return $this->body;
    }

    /**
     * Get the decoded JSON body (for testing).
     */
    public function getJsonBody(): mixed
    {
        return json_decode($this->body, true);
    }

    /**
     * Render a Twig template via the Frond engine and return as HTML response.
     *
     * Usage:
     *   return $res->render("dashboard.twig", ["title" => "Dashboard"]);
     *
     * @param string $templateName Template file relative to the template directory
     * @param array  $data         Variables to pass into the template
     * @param int|null $status     HTTP status code (default: keep the current one, 200 on a fresh response)
     * @param string $templateDir  Template directory (default 'src/templates')
     * @return $this
     * @throws \InvalidArgumentException When the status is outside 200-599
     */
    public function render(string $templateName, array $data = [], ?int $status = null, string $templateDir = 'src/templates'): self
    {
        $frond = ($templateDir !== 'src/templates') ? new Frond($templateDir) : self::getFrond();
        return $this->html($frond->render($templateName, $data), $status);
    }
}
