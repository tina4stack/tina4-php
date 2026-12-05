<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


/**
 * One of several REAL processes writing to the same Tina4 log at once
 * (LoggerFixtureContractTest's concurrency case where pcntl_fork is absent).
 * Usage: php log_writer_child.php <logDir> <processNo> <count>
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $logDir, $process, $count] = $argv;

\Tina4\Log::configure(level: 'ALL', output: 'file', logDir: $logDir, rotateSize: 4096, rotateKeep: 2, format: 'json');
for ($seq = 0; $seq < (int) $count; $seq++) {
    \Tina4\Log::info('concurrent', ['process' => (int) $process, 'seq' => $seq]);
}
