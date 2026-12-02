<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/*
 * A real OIDC provider for SsoJwksContractTest, served by `php -S`: discovery,
 * JWKS, token and UserInfo endpoints over a real loopback socket. The test writes
 * what to publish into state.json in a temp directory named after this server's
 * port (unique per server); the JWKS endpoint counts its fetches there so the test
 * can assert the cache's refetch rule.
 */

declare(strict_types=1);

$dir = sys_get_temp_dir() . '/tina4-sso-jwks-provider-' . (int)$_SERVER['SERVER_PORT'];
$state = json_decode((string)file_get_contents($dir . '/state.json'), true, 512, JSON_THROW_ON_ERROR);
$issuer = $state['issuer'];
$path = parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_PATH);

header('Content-Type: application/json');
switch ($path) {
    case '/.well-known/openid-configuration':
        $document = [
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer . '/authorize',
            'token_endpoint' => $issuer . '/token',
            'userinfo_endpoint' => $issuer . '/userinfo',
        ];
        if ($state['with_jwks_uri']) {
            $document['jwks_uri'] = $issuer . '/jwks';
        }
        if (($state['introspection'] ?? null) !== null) {
            $document['introspection_endpoint'] = $issuer . '/introspect';
        }
        echo json_encode($document, JSON_UNESCAPED_SLASHES);
        break;
    case '/jwks':
        $count = is_file($dir . '/fetches') ? (int)file_get_contents($dir . '/fetches') : 0;
        file_put_contents($dir . '/fetches', (string)($count + 1));
        echo json_encode(['keys' => $state['keys']], JSON_UNESCAPED_SLASHES);
        break;
    case '/userinfo':
        echo json_encode($state['userinfo'], JSON_UNESCAPED_SLASHES);
        break;
    case '/introspect':
        echo json_encode($state['introspection'] ?? ['active' => false], JSON_UNESCAPED_SLASHES);
        break;
    case '/token':
        $tokens = ['access_token' => 'opaque-access-token', 'token_type' => 'Bearer', 'expires_in' => 300, 'refresh_token' => 'refresh-token'];
        if ($state['id_token'] !== null) {
            $tokens['id_token'] = $state['id_token'];
        }
        echo json_encode($tokens, JSON_UNESCAPED_SLASHES);
        break;
    default:
        http_response_code(404);
        echo '{}';
}
