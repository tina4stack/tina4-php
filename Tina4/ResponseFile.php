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
 * File selection for Response::file() (ADR-0050, confinement per ADR-0012).
 *
 * Decides what a file() call answers without reading the file:
 *   - a path with a `..` segment is 403 before anything opens;
 *   - with a root, the resolved file (symlinks followed) must stay inside it,
 *     else 403; without one, the application's path is served as given;
 *   - only a readable regular file is served: missing, a directory, a FIFO, a
 *     socket or a device is 404 `File not found`, checked before opening (a
 *     FIFO would block the open) and again on the opened handle;
 *   - the Content-Type comes from the explicit type or the shared table, and
 *     a download name is one safe basename with an RFC 6266 `filename*` when
 *     it is not ASCII.
 */
final class ResponseFile
{
    /** The shared extension table (response_types_contract.json constants.mime_table). */
    public const MIME_TABLE = [
        'html' => 'text/html; charset=utf-8', 'htm' => 'text/html; charset=utf-8',
        'css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8',
        'mjs' => 'text/javascript; charset=utf-8', 'json' => 'application/json',
        'xml' => 'application/xml; charset=utf-8', 'txt' => 'text/plain; charset=utf-8',
        'csv' => 'text/csv; charset=utf-8', 'md' => 'text/markdown; charset=utf-8',
        'pdf' => 'application/pdf', 'zip' => 'application/zip', 'png' => 'image/png',
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp',
        'svg' => 'image/svg+xml', 'ico' => 'image/x-icon', 'avif' => 'image/avif',
        'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'mp4' => 'video/mp4',
        'webm' => 'video/webm', 'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf',
        'otf' => 'font/otf', 'wasm' => 'application/wasm',
    ];

    /** POSIX file-type bits of a regular file in a stat() mode. */
    private const REGULAR_FILE = 0100000;

    private const TYPE_MASK = 0170000;

    /**
     * Open the file a file() call names.
     *
     * @param string      $path The caller's path
     * @param string|null $root The directory the read is confined to, or null
     * @return array{0:int, 1:resource|null, 2:int, 3:string} [status, handle, length, resolved path]:
     *         200 with an open handle, or 403/404 with none
     */
    public static function open(string $path, ?string $root): array
    {
        if (self::hasDotDotSegment($path)) {
            return [403, null, 0, ''];
        }
        $base = $root !== null ? realpath($root) : null;
        if ($base === false) {
            return [404, null, 0, ''];
        }
        $resolved = realpath(($base === null || self::isAbsolute($path)) ? $path : $base . DIRECTORY_SEPARATOR . $path);
        if ($resolved === false) {
            return [404, null, 0, ''];
        }
        if ($base !== null && !self::isInside($resolved, $base)) {
            return [403, null, 0, ''];
        }
        return self::openRegular($resolved);
    }

    /**
     * The Content-Type for a served file: the explicit type, else the table, else octet-stream.
     *
     * @param string      $path        The resolved path
     * @param string|null $contentType The caller's explicit type
     * @return string The media type
     */
    public static function contentType(string $path, ?string $contentType): string
    {
        if ($contentType !== null) {
            return $contentType;
        }
        return self::MIME_TABLE[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }

    /**
     * Refuse a download name that is not one safe basename.
     *
     * @param string $filename The caller's filename
     * @throws \InvalidArgumentException When it is empty, `.`/`..`, or carries a separator or control
     *         (CR, LF and NUL with the ADR-0068 header message)
     */
    public static function assertSafeFilename(string $filename): void
    {
        Response::assertSafeHeader('Content-Disposition', $filename);
        if ($filename === '' || $filename === '.' || $filename === '..'
            || strpbrk($filename, '/\\') !== false || preg_match('/[\x00-\x1F\x7F]/', $filename) === 1
        ) {
            throw new \InvalidArgumentException(
                'A download filename must be one basename with no separator or control character'
            );
        }
    }

    /**
     * The RFC 6266 attachment disposition for a name.
     *
     * @param string $filename A name assertSafeFilename() accepts
     * @return string e.g. `attachment; filename="r_sum_.pdf"; filename*=UTF-8''r%C3%A9sum%C3%A9.pdf`
     */
    public static function disposition(string $filename): string
    {
        $fallback = preg_match('//u', $filename) === 1
            ? (string)preg_replace('/[^\x00-\x7F]/u', '_', $filename)
            : (string)preg_replace('/[\x80-\xFF]/', '_', $filename);
        $header = 'attachment; filename="' . addcslashes($fallback, '"\\') . '"';
        if ($fallback !== $filename) {
            $header .= "; filename*=UTF-8''" . self::rfc5987($filename);
        }
        return $header;
    }

    private static function rfc5987(string $value): string
    {
        return (string)preg_replace_callback(
            '/[^A-Za-z0-9!#$&+\-.^_`|~]/',
            static fn (array $m): string => sprintf('%%%02X', ord($m[0])),
            $value
        );
    }

    private static function hasDotDotSegment(string $path): bool
    {
        return in_array('..', preg_split('#[\\\\/]#', $path), true);
    }

    private static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || str_starts_with($path, '\\')
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }

    private static function isInside(string $resolved, string $base): bool
    {
        $base = rtrim($base, '/\\');
        return $base === '' || $resolved === $base || str_starts_with($resolved, $base . DIRECTORY_SEPARATOR);
    }

    /**
     * Open a regular, readable file; anything else is 404.
     *
     * @return array{0:int, 1:resource|null, 2:int, 3:string}
     */
    private static function openRegular(string $resolved): array
    {
        // is_file() is false for a directory, FIFO, socket or device, so a
        // FIFO is never opened (opening one blocks until a writer appears).
        if (!is_file($resolved) || !is_readable($resolved)) {
            return [404, null, 0, ''];
        }
        $handle = @fopen($resolved, 'rb');
        if ($handle === false) {
            return [404, null, 0, ''];
        }
        $stat = fstat($handle);
        if ($stat === false || ($stat['mode'] & self::TYPE_MASK) !== self::REGULAR_FILE) {
            fclose($handle);
            return [404, null, 0, ''];
        }
        return [200, $handle, (int)$stat['size'], $resolved];
    }
}
