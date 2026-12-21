<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * One process of tests/SessionLogoutContractTest.php. The store comes from the
 * environment, as it does for an application.
 */

require __DIR__ . '/../../vendor/autoload.php';

use Tina4\Session;

$mode = $argv[1];
if ($mode === 'seed') {
    $ids = [];
    for ($i = 0; $i < (int) $argv[2]; $i++) {
        $session = new Session();
        $session->start();
        $session->set('user', 'alice');
        if (!$session->save()) {
            fwrite(STDERR, 'the session was not stored');
            exit(1);
        }
        $ids[] = $session->getSessionId();
    }
    echo json_encode($ids), "\n";
    exit;
}

$ids = explode(',', $argv[2]);
$resume = static function (string $sessionId): ?Session {
    $session = new Session();
    $session->start($sessionId);
    return $session->get('user') === 'alice' ? $session : null;
};
if ($mode === 'read') {
    echo json_encode(array_values(array_filter($ids, static fn ($id) => $resume($id) !== null))), "\n";
    exit;
}

$slot = (float) $argv[3];
$until = static function (float $moment): void {
    $left = $moment - microtime(true);
    if ($left > 0) {
        usleep((int) ($left * 1_000_000));
    }
};
$resume(str_repeat('0', 32)); // load everything before the clock starts
echo "READY\n";
$start = (float) fgets(STDIN);
$saves = 0;
foreach ($ids as $index => $sessionId) {
    $begins = $start + $index * $slot;
    if ($mode === 'logout') {
        $until($begins + $slot / 2);
        $resume($sessionId)?->destroy();
        continue;
    }
    $until($begins);
    while (microtime(true) < $begins + $slot) {
        $session = $resume($sessionId);
        if ($session === null) {
            break;
        }
        $session->set('saves', ++$saves);
        $session->save();
    }
}
echo json_encode($saves), "\n";
