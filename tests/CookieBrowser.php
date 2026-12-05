<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


declare(strict_types=1);

// Global namespace, like FreePort and SocketPair: tests/bootstrap.php requires
// this file, so every test can just use it.

use Tina4\Request;
use Tina4\Response;
use Tina4\Router;
use Tina4\TestResponse;

// TestResponse is declared in TestClient.php, so loading TestClient loads it.
class_exists(\Tina4\TestClient::class);

/**
 * One visitor: a cookie jar sent with every request through the REAL
 * Router::dispatch.
 *
 * Each request is built exactly the way Tina4\TestClient builds one
 * (Request::create from a method, a path with its query string, headers and a
 * raw body) and dispatched through Router::dispatch, so the session the
 * dispatcher starts from the cookie, the matched route's flags, global and
 * per-route middleware and the auth gate all run as they do for live traffic.
 * TestClient has no HEAD or OPTIONS and no DELETE body, which the CSRF cases
 * need, hence its own send(). Every Set-Cookie the app sends back is kept and
 * replayed on the next request, the way a browser does.
 */
final class CookieBrowser
{
    /** @var array<string, string> */
    public array $cookies = [];

    public function get(string $path, array $headers = []): TestResponse
    {
        return $this->send('GET', $path, headers: $headers);
    }

    public function post(string $path, ?array $json = null, array $headers = [], ?string $body = null): TestResponse
    {
        return $this->send('POST', $path, $json, $headers, $body);
    }

    public function send(
        string $method,
        string $path,
        ?array $json = null,
        array $headers = [],
        ?string $body = null,
    ): TestResponse {
        $rawBody = $json !== null ? (string)json_encode($json) : ($body ?? '');
        $reqHeaders = [];
        foreach ($headers as $name => $value) {
            $reqHeaders[strtolower((string)$name)] = $value;
        }
        if ($json !== null && !isset($reqHeaders['content-type'])) {
            $reqHeaders['content-type'] = 'application/json';
        }
        if ($rawBody !== '' && !isset($reqHeaders['content-length'])) {
            $reqHeaders['content-length'] = (string)strlen($rawBody);
        }
        if ($this->cookies !== [] && !isset($reqHeaders['cookie'])) {
            $pairs = [];
            foreach ($this->cookies as $name => $value) {
                $pairs[] = "{$name}={$value}";
            }
            $reqHeaders['cookie'] = implode('; ', $pairs);
        }

        $query = null;
        $cleanPath = $path;
        $queryString = '';
        if (str_contains($path, '?')) {
            [$cleanPath, $queryString] = explode('?', $path, 2);
            $query = Request::parseQueryString($queryString);
        }

        $request = Request::create(
            method: $method,
            path: $cleanPath,
            query: $query,
            body: $rawBody !== '' ? $rawBody : null,
            headers: $reqHeaders,
            ip: '127.0.0.1',
            remoteIp: '127.0.0.1',
            queryString: $queryString,
        );
        $response = new TestResponse(Router::dispatch($request, new Response(testing: true)));

        foreach ($response->getList('set-cookie') as $line) {
            [$name, $rest] = explode('=', $line, 2);
            $this->cookies[trim($name)] = explode(';', $rest, 2)[0];
        }
        return $response;
    }
}
