<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


/**
 * A REAL other process holding an exclusive flock() (LoggerFixtureContractTest).
 * Takes the lock, touches <ready>, holds until <release> exists (or 30s pass).
 * A spawned process rather than pcntl_fork, so the case runs on every OS.
 * Usage: php flock_holder.php <lockPath> <releaseFlag> <readyFlag>
 */

[, $lockPath, $releaseFlag, $readyFlag] = $argv;

$fh = fopen($lockPath, 'c');
flock($fh, LOCK_EX);
touch($readyFlag);
$until = microtime(true) + 30;
while (!is_file($releaseFlag) && microtime(true) < $until) {
    usleep(20000);
}
flock($fh, LOCK_UN);
fclose($fh);
