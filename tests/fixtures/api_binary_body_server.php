<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


/**
 * Real HTTP endpoints for ApiBinaryBodyTest, served by `php -S`.
 *
 * Routes:
 *   GET  /photo.jpg    -> 200 image/jpeg, bytes that are not valid UTF-8
 *   GET  /text         -> 200 text/plain, UTF-8 text with a NUL byte
 *   GET  /json         -> 200 application/json
 *   GET  /missing.bin  -> 404 application/octet-stream, bytes that are not UTF-8
 *   POST /echo         -> 200 application/octet-stream, the request body as sent
 */

function apiBinaryBodyImage(): string
{
    $all = '';
    for ($i = 0; $i < 512; $i++) {
        $all .= chr($i % 256);
    }
    return "\xff\xd8\xff\xe0\x00\x10\x80\x9c\x00\x00" . $all;
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/octet-stream');
    echo file_get_contents('php://input');
    return;
}

switch ($path) {
    case '/photo.jpg':
        header('Content-Type: image/jpeg');
        echo apiBinaryBodyImage();
        break;
    case '/text':
        header('Content-Type: text/plain; charset=utf-8');
        echo "caf\xc3\xa9 \xe2\x9c\x93 a\x00b";
        break;
    case '/json':
        header('Content-Type: application/json');
        echo json_encode(['name' => "caf\xc3\xa9"]);
        break;
    case '/missing.bin':
        http_response_code(404);
        header('Content-Type: application/octet-stream');
        echo "\xff\xfe\x00gone";
        break;
    default:
        http_response_code(404);
        header('Content-Type: text/plain');
        echo 'not found';
}
