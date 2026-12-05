<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/*
 * A real OpenID provider for SsoSigninChecksTest, served by `php -S`: discovery,
 * JWKS, token, introspection, UserInfo and end-session endpoints over a loopback
 * socket. The test writes what to answer into state.json in a temp directory named
 * after this server's port; the JWKS endpoint counts its fetches there.
 */

declare(strict_types=1);

$dir = sys_get_temp_dir() . '/tina4-sso-signin-provider-' . (int)$_SERVER['SERVER_PORT'];
$state = json_decode((string)file_get_contents($dir . '/state.json'), true, 512, JSON_THROW_ON_ERROR);
$issuer = $state['issuer'];
$path = parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_PATH);

header('Content-Type: application/json');
switch ($path) {
    case '/.well-known/openid-configuration':
        echo json_encode([
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer . '/authorize',
            'token_endpoint' => $issuer . '/token',
            'introspection_endpoint' => $issuer . '/introspect',
            'userinfo_endpoint' => $issuer . '/userinfo',
            'jwks_uri' => $issuer . '/jwks',
            'end_session_endpoint' => $issuer . '/logout',
        ], JSON_UNESCAPED_SLASHES);
        break;
    case '/jwks':
        $count = is_file($dir . '/fetches') ? (int)file_get_contents($dir . '/fetches') : 0;
        file_put_contents($dir . '/fetches', (string)($count + 1));
        echo json_encode(['keys' => $state['keys']], JSON_UNESCAPED_SLASHES);
        break;
    case '/userinfo':
        echo json_encode(['sub' => 'subject-1', 'email' => 'ada@example.test'], JSON_UNESCAPED_SLASHES);
        break;
    case '/introspect':
        echo json_encode(['active' => true, 'iss' => $issuer, 'client_id' => 'client-1', 'sub' => 'subject-1',
            'preferred_username' => 'ada'], JSON_UNESCAPED_SLASHES);
        break;
    case '/token':
        $tokens = ['access_token' => 'AT-1', 'refresh_token' => 'RT-SECRET-1', 'token_type' => 'Bearer',
            'id_token' => $state['id_token']];
        if ($state['expires_in'] !== null) {
            $tokens['expires_in'] = $state['expires_in'];
        }
        echo json_encode($tokens, JSON_UNESCAPED_SLASHES);
        break;
    default:
        http_response_code(404);
        echo '{}';
}
