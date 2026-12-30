<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


/**
 * Tina4 — The Intelligent Native Application 4ramework
 * Copyright (c) 2026 Code Infinity
 * License: MPL-2.0 https://mozilla.org/MPL/2.0/
 *
 * Live Kafka integration test — exercises a REAL broker (no mocks).
 *
 * PHP's KafkaBackend speaks the wire protocol by hand. This test produces a
 * unique payload to a real topic and consumes it back, proving the produce
 * (Produce request + message batch + CRC) and fetch (parse the message set)
 * paths round-trip against a live broker, not a stand-in.
 *
 * Gated on TINA4_TEST_KAFKA_URL (e.g. localhost:9092). Skips cleanly when the
 * env var is unset or the broker is unreachable, with a reason the
 * TINA4_REQUIRE_SERVICES gate recognises ("kafka ... not set / not reachable")
 * so CI fails if Kafka should be up but is not.
 *
 * A KRaft broker silently drops a produce to a leaderless (not-yet-created)
 * topic, so the topic is created up front via the broker's own kafka-topics.sh
 * (container from TINA4_TEST_KAFKA_CONTAINER, default tina4-kafka) — the same
 * approach the Node kafkaIntegration test uses.
 */

use PHPUnit\Framework\TestCase;
use Tina4\Queue;

class KafkaIntegrationTest extends TestCase
{
    private string $topic = '';
    private string $container = '';

    /** @return array{host:string,port:int} first broker from a comma list. */
    private static function firstBroker(string $url): array
    {
        $first = explode(',', $url)[0];
        $first = preg_replace('#^kafka://#', '', $first);
        $host = $first;
        $port = 9092;
        $colon = strrpos($first, ':');
        if ($colon !== false) {
            $host = substr($first, 0, $colon);
            $port = (int)substr($first, $colon + 1);
        }
        return ['host' => $host ?: 'localhost', 'port' => $port ?: 9092];
    }

    private static function reachable(string $host, int $port): bool
    {
        $fp = @fsockopen($host, $port, $errno, $errstr, 1.5);
        if ($fp) {
            fclose($fp);
            return true;
        }
        return false;
    }

    protected function setUp(): void
    {
        $url = getenv('TINA4_TEST_KAFKA_URL');
        if ($url === false || $url === '') {
            $this->markTestSkipped('TINA4_TEST_KAFKA_URL not set — kafka broker not available for the live integration test.');
        }

        $broker = self::firstBroker($url);
        if (!self::reachable($broker['host'], $broker['port'])) {
            $this->markTestSkipped('kafka broker not reachable at ' . $broker['host'] . ':' . $broker['port'] . '.');
        }

        putenv('TINA4_KAFKA_BROKERS=' . $url);
        $_ENV['TINA4_KAFKA_BROKERS'] = $url;
        $_SERVER['TINA4_KAFKA_BROKERS'] = $url;

        $this->container = getenv('TINA4_TEST_KAFKA_CONTAINER') ?: 'tina4-kafka';
        $this->topic = 'tina4_test_kafka_' . bin2hex(random_bytes(6));

        // Create the topic WITH a leader before producing (KRaft drops a produce
        // to a leaderless topic). Not a "not reachable / not set" condition, so a
        // failure here skips cleanly without tripping the require-services gate.
        $out = [];
        $rc = 0;
        exec(sprintf(
            'docker exec %s /opt/kafka/bin/kafka-topics.sh --bootstrap-server localhost:9092 --create --topic %s --partitions 1 --replication-factor 1 --if-not-exists 2>&1',
            escapeshellarg($this->container),
            escapeshellarg($this->topic)
        ), $out, $rc);
        if ($rc !== 0) {
            $this->markTestSkipped('could not create kafka topic via "docker exec ' . $this->container . '" (set TINA4_TEST_KAFKA_CONTAINER): ' . implode(' ', $out));
        }
    }

    protected function tearDown(): void
    {
        if ($this->topic !== '' && $this->container !== '') {
            @exec(sprintf(
                'docker exec %s /opt/kafka/bin/kafka-topics.sh --bootstrap-server localhost:9092 --delete --topic %s 2>&1',
                escapeshellarg($this->container),
                escapeshellarg($this->topic)
            ));
        }
    }

    /**
     * Produce a unique payload to the real broker and consume it back through the
     * Queue facade. The id round-trips and the payload matches — proof the
     * hand-rolled produce + fetch are well-formed against a live Kafka.
     */
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testRealProduceConsumeRoundTrip(): void
    {
        $queue = new Queue('kafka', [], $this->topic);

        $payload = [
            'task' => 'kafka-integration',
            'value' => 98765,
            'nonce' => bin2hex(random_bytes(4)),
        ];
        $id = $queue->push($payload);
        $this->assertNotEmpty($id, 'push() must return a message id.');

        // Allow a moment for the broker to surface the freshly produced record.
        $msg = null;
        for ($i = 0; $i < 10; $i++) {
            $msg = $queue->pop();
            if ($msg !== null) {
                break;
            }
            usleep(400000);
        }

        // pop() returns a Tina4\Job now (ADR-0024 parity), and the array read
        // below still resolves through ArrayAccess - both halves asserted so
        // neither can regress alone.
        $this->assertInstanceOf(
            \Tina4\Job::class,
            $msg,
            'pop() must return the produced message from the real broker, as a Job.'
        );
        $body = $msg['payload'] ?? $msg;
        $this->assertSame('kafka-integration', $body['task'] ?? null, 'The produced task must round-trip.');
        $this->assertSame(98765, $body['value'] ?? null, 'The produced value must round-trip.');
        $this->assertSame($payload['nonce'], $body['nonce'] ?? null, 'The unique nonce must round-trip.');
    }

    /**
     * Produce ONE record with the broker's own console producer, in its own
     * batch (the client decodes only the first record of a fetched batch). A
     * value equal to the null marker is written as null: a real tombstone, the
     * record Debezium writes after a delete.
     */
    private function produceRecord(string $key, string $value): void
    {
        $this->produceLines("{$key},{$value}");
    }

    /** The console producer inside the broker container, as an argv (no shell). */
    private function producerArgv(): array
    {
        return [
            'docker', 'exec', '-i', $this->container,
            '/opt/kafka/bin/kafka-console-producer.sh', '--bootstrap-server', 'localhost:9092',
            '--topic', $this->topic,
            '--property', 'parse.key=true', '--property', 'key.separator=,', '--property', 'null.marker=TOMBSTONE',
        ];
    }

    /**
     * Produce newline-separated key,value lines in one console-producer run
     * (one batch), fed on the producer's stdin. Not `printf ... | docker exec`:
     * cmd.exe has no printf, and a newline inside a quoted cmd.exe argument
     * ends the command, so on Windows only the first line was ever produced.
     */
    private function produceLines(string $lines): void
    {
        $proc = proc_open($this->producerArgv(), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc, 'could not start the console producer');
        fwrite($pipes[0], rtrim($lines, "\n") . "\n"); // exactly one newline: an empty line is not a record
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $rc = proc_close($proc);
        $this->assertSame(0, $rc, 'console producer failed: ' . $out);
    }

    /**
     * A tombstone (null-value record) is stepped over: the record after it is
     * delivered. The fetch answered a null value with "no message" and never
     * moved its offset, so every later pop() fetched the tombstone again and
     * nothing after it was ever consumed -- silently, with no error.
     */
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testATombstoneIsSteppedOverAndTheNextRecordDelivered(): void
    {
        $this->produceRecord('k1', '{"n":1}');
        $this->produceRecord('k1', 'TOMBSTONE');
        $this->produceRecord('k2', '{"n":2}');

        // ONE pass, no retry after a null: a single-pass drain treats null as an
        // empty queue, so the tombstone must be stepped over within the pop.
        $queue = new Queue('kafka', [], $this->topic);
        $got = [];
        while (count($got) < 5 && ($job = $queue->pop()) !== null) {
            $got[] = $job->payload['n'] ?? null;
            $job->complete();
        }

        $this->assertSame([1, 2], $got, 'the consumer stopped at the tombstone');
    }

    /**
     * A tombstone batched ahead of a record must not loop the fetch. The broker
     * returns the whole batch and the client decodes only its first record, so
     * the tombstone comes back at an offset already passed; stepping over it
     * must then stop at once rather than fetch the same offset until the
     * deadline. (The record after it is still not delivered by this client:
     * that is the separate batch-decoding limit, not covered here.) An alarm
     * caps the test so a regression fails here instead of hanging the suite.
     */
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testATombstoneThatCannotBeSteppedOverDoesNotSpin(): void
    {
        $this->produceLines("k1,TOMBSTONE\nk2,{\"n\":1}\n");

        // The pops run in a real php child (fixtures/kafka_pop_twice.php) under
        // a 30s wall-clock cap, so a spinning pop() fails this case instead of
        // hanging the suite. It was a SIGALRM inside phpunit, which needs pcntl
        // and so never ran on Windows.
        // Output to files, not pipes: a Windows pipe cannot be read
        // non-blocking, and a blocking read would wait out a spin.
        $outFile = \TempPath::file('tina4_kafka_spin_out_');
        $errFile = \TempPath::file('tina4_kafka_spin_err_');
        $proc = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/kafka_pop_twice.php', $this->topic],
            [0 => ['file', \Tina4\Shell::nullDevice(), 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'w']],
            $pipes
        );
        $this->assertIsResource($proc);
        $deadline = microtime(true) + 30;
        while (proc_get_status($proc)['running'] && microtime(true) < $deadline) {
            usleep(50000);
        }
        $spun = proc_get_status($proc)['running'];
        if ($spun) {
            proc_terminate($proc, \PosixSignal::KILL);
        }
        proc_close($proc);
        $out = (string) file_get_contents($outFile);
        $err = (string) file_get_contents($errFile);

        $this->assertFalse($spun, 'pop() spun on the tombstone for 30s');
        $this->assertMatchesRegularExpression('/TOOK=([0-9.Ee-]+)/', $out, "the child did not finish its pops: {$err}");
        preg_match('/TOOK=([0-9.Ee-]+)/', $out, $m);
        $this->assertLessThan(0.5, (float) $m[1], sprintf('pop() re-fetched the same offset for %.2fs', (float) $m[1]));
    }

    /**
     * Past a tombstone the broker's long-poll wait is held to the deadline. The
     * fetch asks the broker to wait up to 5 s for data; after stepping past
     * tombstones to the end of the topic, the next fetch sat out the whole 5 s.
     */
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testPopKeepsItsDeadlineWhenTheTombstonesEndTheTopic(): void
    {
        $this->produceRecord('k0', '{"n":0}');
        $queue = new Queue('kafka', [], $this->topic);
        $warm = $queue->pop();
        $this->assertSame(0, $warm?->payload['n'] ?? null);
        $warm->complete();
        for ($i = 0; $i < 3; $i++) {
            $this->produceRecord('k', 'TOMBSTONE');
        }

        $started = microtime(true);
        $this->assertNull($queue->pop());
        $took = microtime(true) - $started;
        $this->assertLessThan(1.6, $took, sprintf('pop() took %.1fs past the tombstones (deadline ~1s)', $took));
    }

    /**
     * Capping the broker's wait past a tombstone must not turn it into no wait:
     * a record produced while the capped fetch waits is delivered by that same
     * pop(). A forked child produces it 0.4 s into the wait.
     */
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testPopStillWaitsOutItsDeadlineForARecordAfterTombstones(): void
    {
        $url = getenv('TINA4_TEST_KAFKA_URL');
        $this->produceRecord('k0', '{"n":0}');
        $this->produceRecord('k1', 'TOMBSTONE');
        $this->produceRecord('k1', 'TOMBSTONE');
        $backend = new \Tina4\Queue\KafkaBackend([
            'brokers' => $url, 'group_id' => 'tina4_php_tomb_wait_' . bin2hex(random_bytes(4)),
        ]);
        $this->assertSame(0, $backend->dequeueRecord($this->topic)['payload']['n'] ?? null);

        // A real producer process (fixtures/kafka_late_produce.php): it connects
        // first, says READY, then sends the record 400ms later, while the
        // pop() below is waiting. (It was a pcntl_fork, so it never ran on Windows.)
        $readyFile = \TempPath::file('tina4_kafka_late_');
        $child = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/kafka_late_produce.php', $url, $this->topic, 'k2', '{"n":"late"}', '400'],
            [0 => ['file', \Tina4\Shell::nullDevice(), 'r'], 1 => ['file', $readyFile, 'w'], 2 => ['file', $readyFile, 'a']],
            $pipes
        );
        $this->assertIsResource($child);
        try {
            $readyBy = microtime(true) + 30;
            while (!str_contains((string) file_get_contents($readyFile), 'READY')) {
                $this->assertTrue(proc_get_status($child)['running'], 'the producer died: ' . file_get_contents($readyFile));
                $this->assertLessThan($readyBy, microtime(true), 'the producer never connected');
                usleep(20000);
            }
            $started = microtime(true);
            $job = $backend->dequeueRecord($this->topic);
            $took = microtime(true) - $started;
        } finally {
            proc_close($child);
        }
        $this->assertSame('late', $job['payload']['n'] ?? null, 'the capped fetch did not wait for the record');
        $this->assertSame("{$this->topic}:0:3", $job['id'] ?? null);
        $this->assertLessThan(1.6, $took, sprintf('pop() took %.1fs (deadline ~1s)', $took));
        $offsets = new \ReflectionProperty($backend, 'offsets');
        $this->assertSame(4, $offsets->getValue($backend)[$this->topic]);
    }

    /**
     * A backlog of skipped records longer than one deadline is cut off at it.
     * Each fetch of a skipped record returns at once, so only the deadline check
     * stops the loop: without it one pop() walked the whole backlog. The backlog
     * is empty values (skipped like tombstones) written one record per batch by
     * the backend's own producer, because the console producer is far too slow
     * to write thousands of single-record batches.
     */
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testPopKeepsItsDeadlineThroughABacklogOfSkippedRecords(): void
    {
        $url = getenv('TINA4_TEST_KAFKA_URL');
        $producer = new \Tina4\Queue\KafkaBackend(['brokers' => $url]);
        foreach (['ensureConnected' => [], 'ensureTopicMetadata' => [$this->topic]] as $name => $args) {
            $call = new \ReflectionMethod($producer, $name);
            $call->invoke($producer, ...$args);
        }
        $produce = new \ReflectionMethod($producer, 'sendProduce');
        $total = 9000;
        for ($i = 0; $i < $total; $i++) {
            $produce->invoke($producer, $this->topic, 'k', '');
        }

        $backend = new \Tina4\Queue\KafkaBackend([
            'brokers' => $url, 'group_id' => 'tina4_php_tomb_backlog_' . bin2hex(random_bytes(4)),
        ]);
        $started = microtime(true);
        $this->assertNull($backend->dequeueRecord($this->topic));
        $took = microtime(true) - $started;
        $this->assertLessThan(1.6, $took, sprintf('pop() took %.1fs on a backlog (deadline ~1s)', $took));
        $offsets = new \ReflectionProperty($backend, 'offsets');
        $this->assertLessThan($total, $offsets->getValue($backend)[$this->topic], 'one pop() walked the whole backlog');
    }

    /**
     * An empty value is stepped over like a null one; both used to stop the
     * consumer on the spot for ever.
     */
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testAnEmptyValueIsSteppedOver(): void
    {
        $this->produceRecord('k1', '');
        $this->produceRecord('k2', '{"n":2}');

        $job = (new Queue('kafka', [], $this->topic))->pop();
        $this->assertSame(2, $job?->payload['n'] ?? null, 'the consumer stopped at the empty value');
    }

    /**
     * pop() keeps its ~1 s deadline while a stream of tombstones arrives
     * (unbounded it ran as long as the stream, 14 s here).
     * Stepping over one went straight back to the fetch and never checked a
     * deadline, so one pop() blocked for as long as the tombstones kept coming.
     */
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testPopKeepsItsDeadlineUnderAStreamOfTombstones(): void
    {
        $this->produceRecord('k0', '{"n":0}');
        $queue = new Queue('kafka', [], $this->topic);
        $warm = $queue->pop();
        $this->assertSame(0, $warm?->payload['n'] ?? null);
        $warm->complete();

        // Up to 60 tombstones, one console-producer run each so every one lands
        // in its own batch (one producer reading stdin packs several per batch,
        // and the decoder reads only a batch's first record). A counted loop:
        // proc_open runs /bin/sh, which is dash on Debian/Ubuntu, and dash has
        // no $SECONDS. After each run the feeder touches a marker file: the
        // console producer exits only once its record is acknowledged.
        $sent = sys_get_temp_dir() . '/tina4_tomb_sent_' . bin2hex(random_bytes(6));
        // The feeder is a php child (not a /bin/sh loop, which cmd.exe cannot
        // run) driving the same console producer by argv, record by record.
        $feederCode = '$argv0 = ' . var_export($this->producerArgv(), true) . ";\n"
            . 'for ($i = 0; $i < 60; $i++) {'
            . ' $p = proc_open($argv0, [0 => ["pipe", "r"], 1 => ["file", ' . var_export(\Tina4\Shell::nullDevice(), true) . ', "w"], 2 => ["file", ' . var_export(\Tina4\Shell::nullDevice(), true) . ', "w"]], $pp);'
            . ' fwrite($pp[0], "k,TOMBSTONE" . PHP_EOL); fclose($pp[0]); proc_close($p);'
            . ' touch(' . var_export($sent, true) . ');'
            . ' }';
        $feeder = proc_open([PHP_BINARY, '-r', $feederCode], [], $pipes);
        try {
            // Start timing only once the first tombstone is on the topic: each
            // console-producer run starts a JVM, which can take seconds on a busy
            // runner, and a pop() on an empty topic waits out the broker's 5 s
            // long-poll on any code.
            $waitUntil = microtime(true) + 45;
            while (!file_exists($sent)) {
                $this->assertLessThan($waitUntil, microtime(true), 'no tombstone reached the topic in 45 s');
                usleep(50000);
            }
            $started = microtime(true);
            $job = $queue->pop();
            $took = microtime(true) - $started;
            $this->assertNull($job);
            $this->assertLessThan(2.5, $took, sprintf('pop() took %.1fs under a tombstone stream (deadline ~1s)', $took));
        } finally {
            proc_terminate($feeder);
            proc_close($feeder);
            @unlink($sent);
        }
    }

    /**
     * Nothing commits on the tombstone path; acknowledging the record after it
     * commits past both, so a restarted consumer in the same group neither stops
     * at the tombstone nor redelivers anything.
     */
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testAFreshProcessGetsPastATombstoneThroughTheNormalAcknowledge(): void
    {
        $url = getenv('TINA4_TEST_KAFKA_URL');
        $group = 'tina4_php_tomb_restart_' . bin2hex(random_bytes(4));
        // One record per batch: the decoder reads only a batch's first record.
        $this->produceRecord('k1', '{"n":1}');
        $this->produceRecord('k1', 'TOMBSTONE');
        $this->produceRecord('k2', '{"n":2}');
        $committed = function () use ($url, $group): int {
            $probe = new \Tina4\Queue\KafkaBackend(['brokers' => $url, 'group_id' => $group]);
            $connect = new \ReflectionMethod($probe, 'ensureConnected');
            $connect->invoke($probe);
            $read = new \ReflectionMethod($probe, 'fetchCommittedOffset');
            return $read->invoke($probe, $this->topic, 0);
        };

        $first = new \Tina4\Queue\KafkaBackend(['brokers' => $url, 'group_id' => $group]);
        $job = $first->dequeueRecord($this->topic);
        $this->assertSame(1, $job['payload']['n'] ?? null);
        $first->acknowledge($this->topic, (string) $job['id']);
        $this->assertSame(1, $committed(), 'the ack did not commit up to the tombstone');

        $second = new \Tina4\Queue\KafkaBackend(['brokers' => $url, 'group_id' => $group]);
        $job = $second->dequeueRecord($this->topic);
        $this->assertSame(2, $job['payload']['n'] ?? null, 'a restart did not get past the tombstone');
        $second->acknowledge($this->topic, (string) $job['id']);
        $this->assertSame(3, $committed());

        $third = new \Tina4\Queue\KafkaBackend(['brokers' => $url, 'group_id' => $group]);
        $this->assertNull($third->dequeueRecord($this->topic));
    }

    /**
     * #264: push(raw=true) produces the value with NO Tina4 envelope and no
     * injected id, so a non-Tina4 consumer reads the exact top-level schema. Read
     * the raw bytes back with the low-level KafkaBackend::dequeue — what a foreign
     * consumer sees off the wire — and assert there is no payload/priority/
     * attempts/id wrapper around it.
     */
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testRawPushEmitsUnenvelopedValue(): void
    {
        $url = getenv('TINA4_TEST_KAFKA_URL');
        $schema = [
            'event_type' => 'order.created',
            'order_id' => 4242,
            'amount' => 9.99,
            'nonce' => bin2hex(random_bytes(4)),
        ];

        $queue = new Queue('kafka', [], $this->topic);
        $queue->push($schema, 0, 0, true);

        $reader = new \Tina4\Queue\KafkaBackend(['brokers' => $url]);
        $value = null;
        for ($i = 0; $i < 10; $i++) {
            $value = $reader->dequeue($this->topic);
            if ($value !== null) {
                break;
            }
            usleep(400000);
        }

        $this->assertIsArray($value, 'the raw record must be readable off the wire');
        $this->assertSame($schema, $value, 'a raw produce must carry the value exactly as given');
        $this->assertArrayNotHasKey('payload', $value, 'raw must omit the {payload,...} envelope');
        $this->assertArrayNotHasKey('id', $value, 'raw must not inject an id into the value');
    }

    /**
     * NEGATIVE: a push to an unreachable broker (a real closed port) RAISES; it
     * never returns an id as if the job had been accepted. The positive twin is
     * testRealProduceConsumeRoundTrip against the live broker.
     */
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testPushToAnUnreachableBrokerRaisesInsteadOfReportingSuccess(): void
    {
        $queue = new Queue('kafka', ['brokers' => '127.0.0.1:1'], $this->topic);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Kafka connection failed: could not connect to any broker in [127.0.0.1:1]');
        $queue->push(['task' => 'must-not-be-accepted']);
    }

    /**
     * TINA4_QUEUE_URL serves three backends with three URL schemes. An amqp://
     * URL exported for a RabbitMQ queue must not become a kafka queue's broker
     * list (it used to: host "amqp", connect failed). A kafka queue ignores a
     * URL whose scheme is not kafka:// and uses its own broker setting.
     */
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testAnAmqpQueueUrlIsNotUsedAsTheKafkaBrokerList(): void
    {
        $savedQueueUrl = getenv('TINA4_QUEUE_URL');
        $savedBrokers = getenv('TINA4_KAFKA_BROKERS');
        putenv('TINA4_QUEUE_URL=amqp://guest:rabbit-s3cret@127.0.0.1:5672/');
        putenv('TINA4_KAFKA_BROKERS');
        try {
            $queue = new Queue('kafka', [], $this->topic);
            $backend = (new \ReflectionProperty($queue, 'externalBackend'))->getValue($queue);
            // Reads the real backend's resolved broker list; substitutes nothing.
            $brokers = (new \ReflectionProperty($backend, 'brokers'))->getValue($backend);
            $this->assertSame('localhost:9092', $brokers, 'an amqp:// TINA4_QUEUE_URL became the kafka broker list');
        } finally {
            putenv($savedQueueUrl === false ? 'TINA4_QUEUE_URL' : "TINA4_QUEUE_URL={$savedQueueUrl}");
            putenv($savedBrokers === false ? 'TINA4_KAFKA_BROKERS' : "TINA4_KAFKA_BROKERS={$savedBrokers}");
        }
    }

    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testAKafkaQueueUrlIsStillUsedWhenNoBrokersAreGiven(): void
    {
        $savedQueueUrl = getenv('TINA4_QUEUE_URL');
        $savedBrokers = getenv('TINA4_KAFKA_BROKERS');
        putenv('TINA4_QUEUE_URL=kafka://broker-a.example:9093,broker-b.example:9093');
        putenv('TINA4_KAFKA_BROKERS');
        try {
            $queue = new Queue('kafka', [], $this->topic);
            $backend = (new \ReflectionProperty($queue, 'externalBackend'))->getValue($queue);
            $brokers = (new \ReflectionProperty($backend, 'brokers'))->getValue($backend);
            $this->assertSame('broker-a.example:9093,broker-b.example:9093', $brokers);
        } finally {
            putenv($savedQueueUrl === false ? 'TINA4_QUEUE_URL' : "TINA4_QUEUE_URL={$savedQueueUrl}");
            putenv($savedBrokers === false ? 'TINA4_KAFKA_BROKERS' : "TINA4_KAFKA_BROKERS={$savedBrokers}");
        }
    }

    /**
     * NEGATIVE: popping a topic that does not exist yields null, not an exception.
     *
     * A real broker answers a fetch for an unknown topic with
     * UNKNOWN_TOPIC_OR_PARTITION (3), and auto-creation is asynchronous, so a
     * consumer that starts before its producer hits this on every cold start.
     * pop() is documented to return null when there is nothing to read, so error
     * code 3 must not surface as a RuntimeException.
     */
    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testPopOnAnUnknownTopicReturnsNullAndDoesNotThrow(): void
    {
        $absent = 'tina4_absent_' . bin2hex(random_bytes(6));
        $queue = new Queue('kafka', [], $absent);

        $this->assertNull(
            $queue->pop(),
            'A fetch against a never-created topic must read as "nothing available".'
        );
    }
}
