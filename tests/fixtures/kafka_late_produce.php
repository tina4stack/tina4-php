<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


/**
 * KafkaIntegrationTest child: connect a real producer, say READY, wait
 * <delayMs>, then produce ONE record. A separate process (not pcntl_fork) so
 * the "record arrives during the wait" case runs on every OS.
 * Usage: php kafka_late_produce.php <brokers> <topic> <key> <value> <delayMs>
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $brokers, $topic, $key, $value, $delayMs] = $argv;

$producer = new \Tina4\Queue\KafkaBackend(['brokers' => $brokers]);
foreach (['ensureConnected' => [], 'ensureTopicMetadata' => [$topic]] as $name => $args) {
    (new \ReflectionMethod($producer, $name))->invoke($producer, ...$args);
}
echo 'READY' . PHP_EOL;
usleep((int) $delayMs * 1000);
(new \ReflectionMethod($producer, 'sendProduce'))->invoke($producer, $topic, $key, $value);
echo 'SENT' . PHP_EOL;
