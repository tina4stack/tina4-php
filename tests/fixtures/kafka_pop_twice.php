<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


/**
 * KafkaIntegrationTest child: pop() a topic twice and report how long the
 * SECOND pop took. Runs as its own process so the test can cap it with a
 * wall-clock deadline (a spinning pop() is killed, not waited on forever).
 * Usage: php kafka_pop_twice.php <topic>   (TINA4_KAFKA_BROKERS from the env)
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$queue = new \Tina4\Queue('kafka', [], (string) $argv[1]);
$queue->pop(); // connects and reads the committed offset too
$started = microtime(true);
$queue->pop();
echo 'TOOK=' . (microtime(true) - $started) . PHP_EOL;
