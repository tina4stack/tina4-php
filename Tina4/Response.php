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

    /** @var array<string, string> Response headers */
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

    /** @var bool Whether the response has been sent */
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

    /**
     * Create a new Response instance.
     *
     * @param bool $testing   If true, suppresses actual header/output calls
     *                        (TestClient — nothing will ever transport this
     *                        Response at all).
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
     * Smart callable — auto-detects content type from data.
     *
     * Usage:
     *   return $response(["key" => "value"]);                  // JSON
     *   return $response(["ok" => true], HTTP_CREATED);        // JSON with status
     *   return $response("<h1>Hello</h1>");                    // HTML
     *   return $response("plain text", HTTP_OK);               // Plain text
     *   return $response($data, HTTP_OK, APPLICATION_JSON);    // Explicit
     */
    public function __invoke(mixed $data = null, ?int $statusCode = null, ?string $contentType = null): self
    {
        if ($contentType !== null) {
            self::assertSafeHeader('Content-Type', $contentType);
        }
        // No status given: keep the one already set (200 on a fresh response,
        // or whatever status() set before this call).
        $this->statusCode = $statusCode ?? $this->statusCode;

        // Normalise ORM models / collections / query results so handlers can
        // `return $response($model)` without serialising by hand.
        $data = $this->jsonable($data);

        if ($contentType !== null) {
            $this->setContentType($contentType);
            if (is_array($data)) {
                $this->body = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            } elseif ($data === null) {
                $this->body = '';
            } else {
                $this->body = (string)$data;
            }
        } elseif (is_array($data)) {
            $this->detectedContentType('application/json');
            $this->body = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } elseif (is_string($data)) {
            $trimmed = trim($data);
            if (str_starts_with($trimmed, '<') && str_ends_with($trimmed, '>')) {
                $this->detectedContentType('text/html; charset=UTF-8');
            } else {
                $this->detectedContentType('text/plain; charset=UTF-8');
            }
            $this->body = $data;
        } elseif ($data === null) {
            $this->body = '';
        } else {
            $this->detectedContentType('text/plain; charset=UTF-8');
            $this->body = (string)$data;
        }

        return $this;
    }

    /**
     * Set the HTTP status code.
     *
     * @return $this
     */
    public function status(int $code): self
    {
        $this->statusCode = $code;
        return $this;
    }

    /**
     * Set a response header.
     *
     * The name must be an HTTP token and the value may not contain CR, LF or
     * NUL (ADR-0068). Tina4\Server writes header lines to the socket itself, so
     * a line break in a value would end the header and start another one; the
     * value is refused here, where the stack trace points at the code that
     * built it, and is never quietly stripped.
     *
     * @return $this
     * @throws \InvalidArgumentException when the name or value is unsafe
     */
    public function header(string $name, string $value): self
    {
        self::assertSafeHeader($name, $value);
        $this->storeHeader($name, $value);
        return $this;
    }

    /**
     * Store one header. Content-Type (any case) is not a second header: it
     * replaces the response's one content type, and $response($data) keeps it
     * instead of detecting one (ADR-0072, tina4-python#144).
     */
    private function storeHeader(string $name, string $value): void
    {
        if (strcasecmp($name, 'Content-Type') === 0) {
            $this->setContentType($value);
            $this->contentTypeFromHeader = true;
            return;
        }
        $this->headers[$name] = $value;
    }

    /** Set the one Content-Type, whatever case an earlier writer used for its key. */
    private function setContentType(string $contentType): void
    {
        foreach (array_keys($this->headers) as $existing) {
            if (strcasecmp((string)$existing, 'Content-Type') === 0) {
                unset($this->headers[$existing]);
            }
        }
        $this->headers['Content-Type'] = $contentType;
    }

    /** A detected content type never replaces one the route set with header(). */
    private function detectedContentType(string $contentType): void
    {
        if (!$this->contentTypeFromHeader) {
            $this->setContentType($contentType);
        }
    }

    /** RFC 9110 `token`: one or more `tchar`. */
    private const HEADER_TOKEN_PATTERN = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/D';

    /**
     * Whether $name is a valid HTTP header (or cookie) name: an RFC 9110 token.
     */
    public static function isHeaderToken(string $name): bool
    {
        return preg_match(self::HEADER_TOKEN_PATTERN, $name) === 1;
    }

    /**
     * Whether $value carries a character that can end a header line: CR, LF or NUL.
     */
    public static function hasLineBreakOrNul(string $value): bool
    {
        return strpbrk($value, "\r\n\0") !== false;
    }

    /**
     * The caller's name as a JSON string literal, so a name that is itself
     * broken cannot break the error message or the log line that carries it.
     * Byte-identical to Python's json.dumps() for every string PHP can hold.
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
     * @throws \InvalidArgumentException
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
     * Set a response header (snake_case alias for parity with Python).
     *
     * @return $this
     */
    public function add_header(string $name, string $value): self
    {
        return $this->header($name, $value);
    }

    /**
     * Set multiple headers at once.
     *
     * @param array<string, string> $headers
     * @return $this
     */
    public function withHeaders(array $headers): self
    {
        // Check every entry before storing any, so a refused set leaves the
        // response exactly as it was.
        foreach ($headers as $name => $value) {
            self::assertSafeHeader((string)$name, (string)$value);
        }
        foreach ($headers as $name => $value) {
            $this->storeHeader((string)$name, (string)$value);
        }
        return $this;
    }

    /**
     * Send a JSON response.
     *
     * @return $this
     */
    public function json(mixed $data, ?int $status = null): self
    {
        $this->statusCode = $status ?? $this->statusCode;
        $this->headers['Content-Type'] = 'application/json';
        $this->body = json_encode($this->jsonable($data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        return $this;
    }

    /**
     * Normalise domain objects into JSON-serialisable structures so handlers can
     * `return $response($model)` / `$response->json($model)` without calling
     * ->toDict() by hand:
     *
     *   return $response($user);              // ORM model      -> array
     *   return $response(User::all());        // array<ORM>      -> array<array>
     *   return $response($db->fetch($sql));   // DatabaseResult  -> array<array>
     *
     * Plain arrays / scalars pass through unchanged (arrays still have any ORM
     * members converted, so ['user' => $model] serialises correctly too).
     */
    private function jsonable(mixed $data): mixed
    {
        if (is_object($data)) {
            if (method_exists($data, 'toDict')) {
                return $data->toDict();                 // ORM model
            }
            if (method_exists($data, 'toArray') && property_exists($data, 'records')) {
                return $data->toArray();                 // DatabaseResult
            }
        }
        if (is_array($data)) {
            return array_map(
                static fn ($item) => (is_object($item) && method_exists($item, 'toDict')) ? $item->toDict() : $item,
                $data
            );
        }
        return $data;
    }

    /**
     * Send an HTML response.
     *
     * @return $this
     */
    public function html(string $content, ?int $status = null): self
    {
        $this->statusCode = $status ?? $this->statusCode;
        $this->headers['Content-Type'] = 'text/html; charset=UTF-8';
        $this->body = $content;
        return $this;
    }

    /**
     * Send a plain text response.
     *
     * @return $this
     */
    public function text(string $content, ?int $status = null): self
    {
        $this->statusCode = $status ?? $this->statusCode;
        $this->headers['Content-Type'] = 'text/plain; charset=UTF-8';
        $this->body = $content;
        return $this;
    }

    /**
     * Return an XML response.
     */
    public function xml(string $content, ?int $status = null): self
    {
        $this->statusCode = $status ?? $this->statusCode;
        $this->headers['Content-Type'] = 'application/xml; charset=UTF-8';
        $this->body = $content;
        return $this;
    }

    /**
     * Send a redirect response.
     *
     * @return $this
     */
    public function redirect(string $url, int $status = 302): self
    {
        self::assertSafeHeader('Location', $url);
        $this->statusCode = $status;
        $this->headers['Location'] = $url;
        return $this;
    }

    /**
     * Set a cookie on the response.
     *
     * The name must be an HTTP token; the value and every attribute value may
     * not contain CR, LF, NUL or ';' (ADR-0068). The value is refused, never
     * repaired: encode structured data (base64, percent-encoding) yourself.
     *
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
     * @return array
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
     * Send a standard JSON error response (instance method, chainable).
     *
     * Usage:
     *   return $response->error("VALIDATION_FAILED", "Email is required", 400);
     *
     * @return $this
     */
    public function error(string $code, string $message, int $status = 400): self
    {
        return $this->json(self::errorResponse($code, $message, $status), $status);
    }

    /**
     * Flush the response to the client.
     */
    public function send(mixed $data = null, ?int $statusCode = null, ?string $contentType = null): self
    {
        // If data is provided, set it on the response and return (fluent API)
        if ($data !== null) {
            if (is_array($data) || is_object($data)) {
                return $this->json($data, $statusCode ?? 200);
            }
            if ($contentType !== null) {
                self::assertSafeHeader('Content-Type', $contentType);
                $this->setContentType($contentType);
            }
            $this->body = (string) $data;
            if ($statusCode !== null) {
                $this->statusCode = $statusCode;
            }
            return $this;
        }

        // No data — flush the response to the client. A streamed body has no
        // buffered content to write; hand it to the streaming emitter instead.
        if ($this->isStreaming()) {
            return $this->sendStream();
        }

        if ($this->sent) {
            return $this;
        }

        $this->sent = true;

        if ($this->testing) {
            return $this;
        }

        // Set status code
        http_response_code($this->statusCode);

        // Set headers
        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }

        // Set cookies
        foreach ($this->cookies as $name => $opts) {
            setcookie($name, $opts['value'], [
                'expires' => $opts['expires'],
                'path' => $opts['path'],
                'domain' => $opts['domain'],
                'secure' => $opts['secure'],
                'httponly' => $opts['httponly'],
                'samesite' => $opts['samesite'],
            ]);
        }

        // Output body
        echo $this->body;
        return $this;
    }

    /**
     * Stream a response from a generator callable — Server-Sent Events (SSE).
     *
     * Performs NO I/O of its own: it records the chunk source and sets the
     * streaming headers on this Response, and whichever transport is serving
     * the request drives the chunks. Tina4\Server writes them straight to the
     * client socket, App::handle()/sendStream() echoes them under a web SAPI,
     * and TestClient materialises them into the response body.
     *
     * That separation is what makes SSE work on the built-in `tina4php serve`
     * as well as under PHP-FPM/Apache/php -S. The socket server bypasses PHP's
     * SAPI output layer completely: header()/http_response_code() have no
     * client to write to (and warn "headers already sent" once the CLI has
     * printed anything), while echo lands on the SERVER's own stdout rather
     * than on the client's connection.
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
     * @param callable $source Generator function that yields string chunks
     * @param string $contentType Content type (default: text/event-stream)
     * @return self
     */
    public function stream(callable $source, string $contentType = 'text/event-stream'): self
    {
        self::assertSafeHeader('Content-Type', $contentType);
        $this->streamSource = $source;
        $this->headers['Content-Type'] = $contentType;
        $this->headers['Cache-Control'] = 'no-cache';
        $this->headers['Connection'] = 'keep-alive';
        $this->headers['X-Accel-Buffering'] = 'no';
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
     * headers and chunks to the client socket itself.
     *
     * Idempotent: a second call is a no-op rather than re-running the source
     * and emitting the body twice.
     *
     * @return $this
     */
    public function sendStream(): self
    {
        if (!$this->isStreaming() || $this->testing || $this->streamEmitted) {
            return $this;
        }

        // Pure CLI has no SAPI response channel: echo would land on the
        // process's own stdout (the server log, or a test runner's output),
        // never on a client. The built-in socket server runs under this SAPI
        // and writes the stream itself. Same guard, same reason, as
        // App::handle().
        if (php_sapi_name() === 'cli') {
            return $this;
        }

        $this->streamEmitted = true;
        $this->sent = true;

        // Nothing may sit between a yielded chunk and the client.
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        set_time_limit(0);

        if (!headers_sent()) {
            http_response_code($this->statusCode);
            foreach ($this->headers as $name => $value) {
                header("{$name}: {$value}");
            }
            foreach ($this->cookies as $name => $opts) {
                setcookie($name, $opts['value'], [
                    'expires' => $opts['expires'],
                    'path' => $opts['path'],
                    'domain' => $opts['domain'],
                    'secure' => $opts['secure'],
                    'httponly' => $opts['httponly'],
                    'samesite' => $opts['samesite'],
                ]);
            }
        }

        foreach ($this->streamChunks() as $chunk) {
            echo $chunk;
            if (ob_get_level() > 0) {
                ob_flush();
            }
            flush();

            // Client disconnected — end the stream cleanly.
            if (connection_aborted()) {
                break;
            }
        }

        return $this;
    }

    /**
     * Serve a file as the response.
     *
     * Reads the file, sets the appropriate Content-Type (auto-detected from
     * extension if not provided), and optionally forces a download via
     * Content-Disposition: attachment.
     *
     * @param string      $path        Path to the file
     * @param string|null $contentType MIME type (auto-detected if null)
     * @param bool        $download    If true, sets Content-Disposition: attachment
     * @return $this
     */
    public function file(string $path, ?string $contentType = null, bool $download = false, ?string $root = null): self
    {
        if ($contentType !== null) {
            self::assertSafeHeader('Content-Type', $contentType);
        }

        // SECURITY: confine the read. See tina4-python's Response.file() for the
        // full reasoning; the short version is that the natural spelling
        //
        //     $response->file('downloads/' . $name);   $name = '../secret.env'
        //
        // used to serve any file the process could read. Measured before the
        // fix: 200 with the contents of a .env one level above the intended
        // directory.
        //
        // TWO checks, because containment ALONE is not enough: that payload
        // resolves to <project>/secret.env, still inside the project root, and
        // the project root is exactly where .env lives. Rejecting '..' on the
        // way in is what closes it; containment then catches absolute paths and
        // symlinks, which carry no '..' segment.
        // Containment applies ONLY when the caller declared a root. Defaulting
        // it to getcwd() broke every legitimate absolute path (measured on the
        // Linux lab: a missing absolute path returned 403 instead of 404).
        $base = $root !== null ? realpath($root) : null;
        $isAbsolute = str_starts_with($path, DIRECTORY_SEPARATOR)
            || (bool)preg_match('/^[A-Za-z]:[\\\\\/]/', $path);

        $forbidden = false;
        foreach (preg_split('#[\\\\/]#', $path) as $segment) {
            if ($segment === '..') {
                $forbidden = true;
                break;
            }
        }

        $resolved = $forbidden ? false : realpath(($isAbsolute || $base === null) ? $path : $base . DIRECTORY_SEPARATOR . $path);
        if (!$forbidden && $base !== null && $resolved !== false && $base !== false && $base !== DIRECTORY_SEPARATOR) {
            if ($resolved !== $base && !str_starts_with($resolved, $base . DIRECTORY_SEPARATOR)) {
                $forbidden = true;
            }
        }

        if ($forbidden) {
            // Refuse BEFORE reading: never load bytes we will not send.
            $this->statusCode = 403;
            $this->headers['Content-Type'] = 'text/plain; charset=UTF-8';
            $this->body = 'Forbidden';
            return $this;
        }

        $path = $resolved !== false ? $resolved : $path;

        if (!file_exists($path) || !is_readable($path)) {
            $this->statusCode = 404;
            $this->headers['Content-Type'] = 'text/plain; charset=UTF-8';
            // Do NOT echo the path back: it leaked the absolute filesystem
            // layout to anyone who could probe a missing file. The other three
            // return a bare message and now so does this.
            $this->body = 'File not found';
            return $this;
        }

        // Auto-detect content type from extension
        if ($contentType === null) {
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $mimeMap = [
                'html' => 'text/html', 'htm' => 'text/html',
                'css' => 'text/css', 'js' => 'application/javascript',
                'json' => 'application/json', 'xml' => 'application/xml',
                'txt' => 'text/plain', 'csv' => 'text/csv',
                'pdf' => 'application/pdf',
                'zip' => 'application/zip', 'gz' => 'application/gzip',
                'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
                'gif' => 'image/gif', 'svg' => 'image/svg+xml', 'webp' => 'image/webp',
                'ico' => 'image/x-icon',
                'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg',
                'mp4' => 'video/mp4', 'webm' => 'video/webm',
                'woff' => 'font/woff', 'woff2' => 'font/woff2',
                'ttf' => 'font/ttf', 'otf' => 'font/otf',
                'doc' => 'application/msword',
                'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'xls' => 'application/vnd.ms-excel',
                'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ];
            $contentType = $mimeMap[$ext] ?? 'application/octet-stream';
        }

        $this->headers['Content-Type'] = $contentType;
        $this->headers['Content-Length'] = (string)filesize($path);

        if ($download) {
            // A filename on disk can carry a line break (POSIX allows it).
            $disposition = 'attachment; filename="' . basename($path) . '"';
            self::assertSafeHeader('Content-Disposition', $disposition);
            $this->headers['Content-Disposition'] = $disposition;
        }

        $this->body = file_get_contents($path);
        return $this;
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
        if (
            strlen($this->body) > 1024
            && str_contains($acceptEncoding, 'gzip')
            && self::isCompressibleContentType($this->headers['Content-Type'] ?? '')
        ) {
            $this->body = gzencode($this->body, 6);
            $this->headers['Content-Encoding'] = 'gzip';
            $this->headers['Vary'] = 'Accept-Encoding';
            // Only correct an ALREADY-declared length (e.g. StaticFiles'
            // filesize()-derived Content-Length) — most dynamic responses
            // never set one, and the transport measures the final body itself.
            if (isset($this->headers['Content-Length'])) {
                $this->headers['Content-Length'] = (string) strlen($this->body);
            }
        }

        if (!isset($this->headers['ETag']) && $this->body !== '' && $this->statusCode === 200) {
            $this->headers['ETag'] = '"' . substr(md5($this->body), 0, 16) . '"';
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
     * Get all response headers.
     *
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /**
     * Get a specific response header value.
     */
    public function getHeader(string $name): ?string
    {
        return $this->headers[$name] ?? null;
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
        return $lines;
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
        return $this->headers['Content-Type'] ?? null;
    }

    /**
     * Set the response body directly.
     */
    public function setBody(string $body): self
    {
        $this->body = $body;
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
     */
    public function render(string $templateName, array $data = [], ?int $status = null, string $templateDir = 'src/templates'): self
    {
        $frond = ($templateDir !== 'src/templates') ? new Frond($templateDir) : self::getFrond();
        $html = $frond->render($templateName, $data);

        $this->statusCode = $status ?? $this->statusCode;
        $this->headers['Content-Type'] = 'text/html; charset=UTF-8';
        $this->body = $html;

        return $this;
    }
}
