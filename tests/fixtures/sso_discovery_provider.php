<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/*
 * A real OIDC discovery endpoint for SsoProviderUnreachableTest, served by
 * `php -S`. It counts every discovery fetch in the file named by
 * SSO_PROVIDER_COUNTER, and publishes SSO_PROVIDER_ISSUER as its issuer when that
 * is set (a document for another issuer), else its own address.
 */

declare(strict_types=1);

$self = 'http://127.0.0.1:' . (int)$_SERVER['SERVER_PORT'];
$path = parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_PATH);
header('Content-Type: application/json');
if ($path !== '/.well-known/openid-configuration') {
    http_response_code(404);
    echo '{}';
    return;
}
$counter = (string)getenv('SSO_PROVIDER_COUNTER');
$handle = fopen($counter, 'c+');
flock($handle, LOCK_EX);
$count = (int)stream_get_contents($handle);
ftruncate($handle, 0);
rewind($handle);
fwrite($handle, (string)($count + 1));
flock($handle, LOCK_UN);
fclose($handle);
echo json_encode([
    'issuer' => getenv('SSO_PROVIDER_ISSUER') ?: $self,
    'authorization_endpoint' => $self . '/authorize',
    'token_endpoint' => $self . '/token',
    'introspection_endpoint' => $self . '/introspect',
], JSON_UNESCAPED_SLASHES);
