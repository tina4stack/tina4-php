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
 * Static file serving — serves files from public directories with MIME type detection.
 * Zero dependencies — uses only PHP built-in functions.
 */
class StaticFiles
{
    /** @var array<string, string> Extension-to-MIME-type mapping */
    private const MIME_TYPES = [
        // Text
        'html' => 'text/html; charset=utf-8',
        'css'  => 'text/css; charset=utf-8',
        'js'   => 'application/javascript; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'xml'  => 'application/xml; charset=utf-8',
        'txt'  => 'text/plain; charset=utf-8',
        'csv'  => 'text/csv; charset=utf-8',

        // Images
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif'  => 'image/gif',
        'svg'  => 'image/svg+xml',
        'ico'  => 'image/x-icon',
        'webp' => 'image/webp',

        // Documents
        'pdf'  => 'application/pdf',
        'zip'  => 'application/zip',

        // Fonts
        'woff'  => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf'   => 'font/ttf',
        'eot'   => 'application/vnd.ms-fontobject',

        // Media
        'mp3'  => 'audio/mpeg',
        'mp4'  => 'video/mp4',
        'webm' => 'video/webm',
        'ogg'  => 'audio/ogg',
    ];

    /**
     * Try to serve a static file from the public directory.
     * Returns a Response if a file was found, or null if not.
     *
     * A served asset always carries `Cache-Control: no-cache, must-revalidate`
     * plus two validators — a weak `ETag` (from mtime + size) and a
     * `Last-Modified` — so a browser may cache it but must revalidate before
     * use: a redeployed asset reaches the browser on the next load without a
     * manual hard refresh. When the incoming request revalidates with a
     * matching `If-None-Match` (weak comparison, or `*`) — or an
     * `If-Modified-Since` at least as new as the file — a bare `304 Not
     * Modified` (no body) is returned instead of re-streaming the bytes.
     *
     * @param string $path The request path (e.g. "/css/style.css")
     * @param string $basePath The application base path
     * @param string|null $ifNoneMatch Incoming `If-None-Match` request header (null when absent)
     * @param string|null $ifModifiedSince Incoming `If-Modified-Since` request header (null when absent)
     */
    public static function tryServe(string $path, string $basePath = '.', ?string $ifNoneMatch = null, ?string $ifModifiedSince = null): ?Response
    {
        // Security: traversal, control characters, dotfiles and PHP source are
        // refused before the filesystem is touched.
        if (self::isRefusedRequestPath($path)) {
            return null;
        }

        // The framework ships the Swagger UI as STATIC assets
        // (src/public/swagger/index.html + oauth2-redirect.html). Static files are
        // resolved BEFORE routes, and the index resolution below turns a bare
        // '/swagger' into 'swagger/index.html' -- so without this gate the Swagger
        // UI was served even when Swagger::isEnabled() is false (explicit
        // TINA4_SWAGGER_ENABLED=false, or debug off, or --production), silently
        // bypassing the documented production on/off switch. The tell was
        // /swagger returning 200 (static file) while /swagger/openapi.json (the
        // gated route) correctly returned 404.
        $normalisedPath = '/' . ltrim($path, '/');
        if (($normalisedPath === '/swagger' || str_starts_with($normalisedPath, '/swagger/'))
            && !Swagger::isEnabled()
        ) {
            return null;
        }

        // Search directories in ONE order shared across all four frameworks
        // (ST-SEARCHDIR-DIVERGE): TINA4_PUBLIC_DIR override first, then the app's
        // public then src/public, then the framework's built-in public
        // (tina4.min.js etc.) last so an app asset is never shadowed by a
        // framework one.
        $searchDirs = [];
        $customPublic = getenv('TINA4_PUBLIC_DIR');
        if ($customPublic !== false && $customPublic !== '') {
            $searchDirs[] = rtrim($customPublic, DIRECTORY_SEPARATOR);
        }
        $searchDirs[] = $basePath . DIRECTORY_SEPARATOR . 'public';
        $searchDirs[] = $basePath . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'public';
        $searchDirs[] = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'public';

        // Normalise the request path to a relative file path
        $relativePath = ltrim($path, '/');

        // Index resolution: '/' or '/foo/' -> append 'index.html' so a Vite/SPA
        // build with src/public/index.html serves at the matching URL — no
        // custom Router::get('/', ...) route needed.
        if ($relativePath === '' || str_ends_with($relativePath, '/')) {
            $relativePath .= 'index.html';
        }

        foreach ($searchDirs as $dir) {
            // Try exact file match, then index.html for directory-style requests
            $candidates = [
                $dir . DIRECTORY_SEPARATOR . $relativePath,
                $dir . DIRECTORY_SEPARATOR . $relativePath . DIRECTORY_SEPARATOR . 'index.html',
            ];

            foreach ($candidates as $filePath) {
                $realPath = realpath($filePath);

                // File must exist and be a regular file
                if ($realPath === false || !is_file($realPath)) {
                    continue;
                }

                // Security: ensure resolved path is inside the search directory.
                // realpath() collapses `..` and follows symlinks, so a symlink
                // (or a sibling-prefix dir like publicsecret) that escapes the
                // root is refused here; the trailing separator is what defeats
                // the sibling-prefix match. Reference guard, ADR-0050.
                $realDir = realpath($dir);
                if ($realDir === false || !str_starts_with($realPath, $realDir . DIRECTORY_SEPARATOR)) {
                    continue;
                }

                // Security: never emit bytes from a dotfile, even when a symlink
                // inside the public dir points AT one. Check the segments BELOW
                // the public dir so a public dir that itself lives under a
                // dot-directory is unaffected.
                $relative = substr($realPath, strlen($realDir) + 1);
                if (self::hasHiddenSegment($relative, DIRECTORY_SEPARATOR)) {
                    continue;
                }

                // Determine MIME type
                $fileExtension = strtolower(pathinfo($realPath, PATHINFO_EXTENSION));
                $contentType = self::getMimeType($fileExtension);
                $fileSize = filesize($realPath);
                $modifiedTime = filemtime($realPath);

                // Validators: a weak ETag from size + mtime, and an HTTP-date
                // Last-Modified. The asset may be cached but must be revalidated
                // before use, so a redeployed file reaches the browser on the
                // next load without a manual hard refresh. Format PINNED across
                // all four frameworks (feature 40, CE-DEC-02): decimal
                // `W/"<size>-<mtime>"`, integer-second mtime — a client behind a
                // reverse proxy sees an identical validator for the same file
                // regardless of backend language.
                $eTag = sprintf('W/"%d-%d"', $fileSize, $modifiedTime);
                $lastModified = gmdate('D, d M Y H:i:s', $modifiedTime) . ' GMT';

                // Conditional request — a matching validator means the browser
                // already has this exact asset, so revalidation is a cheap 304
                // round-trip rather than a re-download.
                if (self::isNotModified($ifNoneMatch, $ifModifiedSince, $eTag, $modifiedTime)) {
                    $notModified = new Response();
                    $notModified->status(304);
                    $notModified->header('Cache-Control', 'no-cache, must-revalidate');
                    $notModified->header('ETag', $eTag);
                    $notModified->header('Last-Modified', $lastModified);
                    $notModified->setBody('');

                    return $notModified;
                }

                $content = file_get_contents($realPath);

                $response = new Response();
                $response->status(200);
                $response->header('Content-Type', $contentType);
                $response->header('Content-Length', (string) $fileSize);
                $response->header('Cache-Control', 'no-cache, must-revalidate');
                $response->header('ETag', $eTag);
                $response->header('Last-Modified', $lastModified);
                $response->setBody($content);

                return $response;
            }
        }

        return null;
    }

    /**
     * Whether a request path is refused before the filesystem is touched.
     *
     * Refused: directory traversal (".."), any control character (a NUL would
     * otherwise reach realpath() and throw), a leading-dot segment (.env,
     * .git/config, .htpasswd - tryServe() also refuses a symlink that points
     * AT a dotfile inside the public dir), and PHP source files.
     *
     * @param string $path The (decoded) request path
     * @return bool True when the path must not be served
     */
    private static function isRefusedRequestPath(string $path): bool
    {
        return str_contains($path, '..')
            || self::hasControlCharacter($path)
            || self::hasHiddenSegment(str_replace('\\', '/', $path), '/')
            || strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'php';
    }

    /**
     * Percent-decode a raw request path for a filesystem lookup.
     *
     * rawurldecode(), never urldecode(): "+" in a path is a literal plus, not
     * a space. Returns null when the decoded path holds a control character
     * (NUL, CR, LF, ...), which never names a servable file. The caller runs
     * every traversal and dotfile check on the DECODED result, so an encoded
     * "..", "/" or backslash is caught like a literal one.
     *
     * @param string $rawPath The request path as sent (still percent-encoded)
     * @return string|null The decoded path, or null when it must not be looked up
     */
    public static function decodeRequestPath(string $rawPath): ?string
    {
        $decoded = rawurldecode($rawPath);
        return self::hasControlCharacter($decoded) ? null : $decoded;
    }

    /**
     * Whether a string holds an ASCII control character (0x00-0x1F, 0x7F).
     *
     * @param string $value The string to inspect
     * @return bool True when any control character is present
     */
    private static function hasControlCharacter(string $value): bool
    {
        return preg_match('/[\x00-\x1F\x7F]/', $value) === 1;
    }

    /**
     * Decide whether a conditional request may be answered with 304 Not Modified.
     *
     * `If-None-Match` takes precedence over `If-Modified-Since` (RFC 7232 §6):
     * when it is present its result is authoritative and the date is ignored.
     *
     * @param string|null $ifNoneMatch Incoming `If-None-Match` header (null when absent)
     * @param string|null $ifModifiedSince Incoming `If-Modified-Since` header (null when absent)
     * @param string $eTag The validator this response would carry
     * @param int $modifiedTime The file's modification time (Unix timestamp)
     * @return bool True when the client's cached copy is still current
     */
    private static function isNotModified(?string $ifNoneMatch, ?string $ifModifiedSince, string $eTag, int $modifiedTime): bool
    {
        if ($ifNoneMatch !== null && $ifNoneMatch !== '') {
            // Shared with the dynamic conditional-GET path (Response::etagMatches,
            // feature 40) so both use IDENTICAL RFC-7232 weak-comparison semantics.
            return Response::etagMatches($ifNoneMatch, $eTag);
        }

        if ($ifModifiedSince !== null && $ifModifiedSince !== '') {
            $since = strtotime($ifModifiedSince);
            // 304 when the client's copy is at least as new as the file
            // (If-Modified-Since >= Last-Modified).
            return $since !== false && $modifiedTime <= $since;
        }

        return false;
    }

    /**
     * Whether any segment of a path is hidden (starts with a dot).
     *
     * Used to refuse serving a dotfile (`.env`, `.git/config`, `.htpasswd`). A
     * `..` segment also starts with a dot, so this doubles as a belt on traversal.
     *
     * @param string $path The path to inspect (already separator-normalised)
     * @param string $separator The path separator to split on
     * @return bool True when a segment begins with `.`
     */
    private static function hasHiddenSegment(string $path, string $separator): bool
    {
        foreach (explode($separator, $path) as $segment) {
            if ($segment !== '' && $segment[0] === '.') {
                return true;
            }
        }

        return false;
    }

    /**
     * Get MIME type for a file extension.
     */
    private static function getMimeType(string $extension): string
    {
        return self::MIME_TYPES[$extension] ?? 'application/octet-stream';
    }
}
