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
 * The one place a buffered response is finished and committed (ADR-0050).
 *
 * Helpers only change the request-local builder. After the after-hooks have
 * unwound, dispatch applies the bodyless rules here, and the transport
 * commits the response once: Tina4\Server writes it to its socket itself,
 * and a web SAPI (PHP-FPM, Apache, php -S) commits through commitToSapi().
 * A stream commits on its first chunk, so the bodyless rules leave it alone.
 */
final class ResponseFinaliser
{
    /** Statuses that never carry a representation (RFC 9110 s15.3.5, s15.3.6, s15.4.5). */
    public const BODYLESS_STATUSES = [204, 205, 304];

    /**
     * Apply the bodyless rules to a finished response.
     *
     * 204, 205 and 304 drop the body and any Content-Type and Content-Length;
     * a 304 keeps its validators. HEAD drops the body and keeps the headers
     * the GET would have sent, Content-Length included.
     *
     * @param string   $method   The request method
     * @param Response $response The response, changed in place
     * @return Response The same response
     */
    public static function applyBodyless(string $method, Response $response): Response
    {
        if ($response->isStreaming()) {
            return $response;
        }
        if (self::isBodylessStatus($response->getStatusCode())) {
            $response->dropBody();
            $response->removeHeader('Content-Type');
            $response->removeHeader('Content-Length');
            return $response;
        }
        if (strtoupper($method) === 'HEAD') {
            $length = $response->isFile()
                ? $response->getHeader('Content-Length')
                : ($response->getBody() !== '' ? (string)strlen($response->getBody()) : $response->getHeader('Content-Length'));
            $response->dropBody();
            if ($length !== null) {
                $response->header('Content-Length', $length);
            }
        }
        return $response;
    }

    /**
     * Whether a status never carries a representation.
     *
     * @param int $status The status code
     * @return bool True for 204, 205 and 304
     */
    public static function isBodylessStatus(int $status): bool
    {
        return in_array($status, self::BODYLESS_STATUSES, true);
    }

    /**
     * Commit a finished response through a web SAPI: status, fields,
     * cookies, then the body or the file in bounded chunks. Runs once; a
     * response already committed is left alone.
     *
     * @param Response $response The finished response
     * @return void
     */
    public static function commitToSapi(Response $response): void
    {
        if ($response->isTesting()) {
            return;
        }
        if ($response->isStreaming()) {
            // stream() marks the response started; sendStream() runs the source once.
            $response->sendStream();
            return;
        }
        if ($response->isSent()) {
            return;
        }
        $response->markSent();
        if (headers_sent()) {
            // The handler echoed and flushed its own head and part of its body,
            // so the status can no longer change. An error after that is logged
            // by the router and ends here; anything else keeps its body.
            if ($response->getStatusCode() < 500) {
                self::writeBody($response);
            }
            return;
        }
        self::writeHead($response);
        self::writeBody($response);
    }

    /**
     * Emit a streamed response through a web SAPI: the head, then each chunk
     * flushed as the source yields it, ending when the client goes away.
     *
     * @param Response $response A stream() response
     * @return void
     */
    public static function streamToSapi(Response $response): void
    {
        // Nothing may sit between a yielded chunk and the client.
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        set_time_limit(0);
        if (!headers_sent()) {
            self::writeHead($response);
        }
        foreach ($response->streamChunks() as $chunk) {
            echo $chunk;
            flush();
            if (connection_aborted()) {
                break;
            }
        }
    }

    /** Status line, fields and cookies through the SAPI. */
    private static function writeHead(Response $response): void
    {
        http_response_code($response->getStatusCode());
        if ($response->getHeader('Content-Type') === null) {
            // A response with no representation (204, 205, 304, a redirect)
            // has no Content-Type: stop PHP adding its default_mimetype.
            ini_set('default_mimetype', '');
        }
        foreach ($response->getHeaders() as $name => $value) {
            // Set-Cookie (a list when given several times) appends, one field
            // each, and never replaces a cookie PHP already queued.
            $replace = strcasecmp((string)$name, 'Set-Cookie') !== 0;
            foreach ((array)$value as $one) {
                header("{$name}: {$one}", $replace);
            }
        }
        self::writeCookies($response);
    }

    /** cookie() cookies through setcookie(). */
    private static function writeCookies(Response $response): void
    {
        foreach ($response->getCookies() as $name => $opts) {
            setcookie((string)$name, $opts['value'], [
                'expires' => $opts['expires'] ?? 0,
                'path' => $opts['path'] ?? '/',
                'domain' => $opts['domain'] ?? '',
                'secure' => $opts['secure'] ?? false,
                'httponly' => $opts['httponly'] ?? true,
                'samesite' => $opts['samesite'] ?? 'Lax',
            ]);
        }
    }

    /** The buffered body, or the file in bounded chunks with a flush after each. */
    private static function writeBody(Response $response): void
    {
        if (!$response->isFile()) {
            echo $response->getBody();
            return;
        }
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        foreach ($response->fileChunks() as $chunk) {
            echo $chunk;
            flush();
            if (connection_aborted()) {
                break;
            }
        }
    }
}
