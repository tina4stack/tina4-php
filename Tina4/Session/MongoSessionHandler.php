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
 * MongoDB Session Handler — stores sessions in MongoDB via raw TCP sockets.
 * Zero external dependencies.
 *
 * Environment variables:
 *   TINA4_SESSION_MONGO_URI        — MongoDB connection URI (default: mongodb://localhost:27017).
 *                                    TINA4_SESSION_MONGO_URL is accepted as a legacy alias.
 *   TINA4_SESSION_MONGO_DB         — database name (default: tina4)
 *   TINA4_SESSION_MONGO_COLLECTION — collection name (default: sessions)
 *   TINA4_SESSION_MONGO_USERNAME   — login user, for a server that requires one
 *   TINA4_SESSION_MONGO_PASSWORD   — login password
 *   TINA4_SESSION_TTL              — session TTL in seconds (default: 3600)
 *
 * A server that requires a login needs ext-mongodb and mongodb/mongodb:
 * credentials (in the URI or the USERNAME/PASSWORD pair) are only ever sent
 * through that driver. Without it every operation fails with an error naming
 * the packages, rather than talking to the server without logging in.
 */

namespace Tina4\Session;

class MongoSessionHandler
{
    private string $mongoUrl;
    private string $database;
    private string $collection;
    private int $ttl;

    /** @var resource|null TCP socket - the process's shared connection to this server */
    private $socket = null;

    /**
     * One live connection per process and server, shared by every handler.
     *
     * Session builds a handler per request, so a connection owned by the
     * handler meant a NEW TCP connection to MongoDB for every request a
     * long-lived process served. Keyed by pid as well as host:port, so a
     * process forked after a connection was opened never writes into its
     * parent's socket.
     *
     * @var array<string, resource>
     */
    private static array $connections = [];

    /** @var bool Whether the current connection was opened by an EARLIER call (a candidate for having gone stale) */
    private bool $reusedConnection = false;

    /** @var int Request ID counter */
    private int $requestId = 0;

    /** What the store says when it has credentials but no driver to log in with. */
    public const NEEDS_DRIVER_MESSAGE = 'the MongoDB session store has login credentials (in TINA4_SESSION_MONGO_URI '
        . 'or TINA4_SESSION_MONGO_USERNAME/TINA4_SESSION_MONGO_PASSWORD) but ext-mongodb and mongodb/mongodb are '
        . 'not both installed, and the built-in client cannot log in. Install them: pecl install mongodb, '
        . 'then composer require mongodb/mongodb';

    private ?string $username;

    private ?string $password;

    /** @var bool Whether credentials are configured, in the URI or the USERNAME/PASSWORD pair */
    private bool $hasLogin;

    /** @var object|null The driver's collection (MongoDB\Collection), used whenever credentials are set */
    private ?object $driverCollection = null;

    /** @var string Parsed host */
    private string $host;

    /** @var int Parsed port */
    private int $port;

    /**
     * @param array $config Configuration overrides:
     *   'url'        => string  MongoDB URL
     *   'database'   => string  Database name
     *   'collection' => string  Collection name
     *   'ttl'        => int     Session TTL in seconds
     */
    public function __construct(array $config = [])
    {
        // Canonical TINA4_SESSION_MONGO_URI; TINA4_SESSION_MONGO_URL is a legacy alias.
        $this->mongoUrl = $config['url'] ?? (getenv('TINA4_SESSION_MONGO_URI') ?: getenv('TINA4_SESSION_MONGO_URL') ?: 'mongodb://localhost:27017');
        $this->database = $config['database'] ?? (getenv('TINA4_SESSION_MONGO_DB') ?: 'tina4');
        // TINA4_SESSION_MONGO_COLLECTION reaches this handler the way every other
        // coordinate does — EXPLICIT CONFIGURATION FIRST, THEN THE ENVIRONMENT,
        // THEN THE DEFAULT. Python, Ruby and Node have all read this variable;
        // PHP read nothing, so Session::getMongoHandler() (which constructs with
        // NO config at all) wrote every session to `sessions` no matter what the
        // .env said. One .env, four frameworks, three of them agreeing — the
        // ADR-0024 failure mode: identical configuration, different observable
        // outcome, and silent, because writing to the wrong collection is not an
        // error, so the backend-failure policy can never fire.
        $this->collection = $config['collection'] ?? (getenv('TINA4_SESSION_MONGO_COLLECTION') ?: 'sessions');
        $this->ttl = isset($config['ttl']) ? (int)$config['ttl'] : \Tina4\Session::configuredTtl();

        // The framework's one URL rule (GHSA-h2mr-m3v3-cq8c): the host named
        // in a connect error is never a piece of the password.
        $parsed = \Tina4\DatabaseUrl::tryParseParts($this->mongoUrl) ?? [];
        $this->host = $parsed['host'] ?? 'localhost';
        $this->port = $parsed['port'] ?? 27017;

        $this->resolveLogin($config, isset($parsed['user']));
    }

    /**
     * Credentials: the USERNAME/PASSWORD pair (config first, then the
     * environment), or user info in the URI.
     */
    private function resolveLogin(array $config, bool $urlHasLogin): void
    {
        $this->username = self::setting($config, 'username', 'TINA4_SESSION_MONGO_USERNAME');
        $this->password = self::setting($config, 'password', 'TINA4_SESSION_MONGO_PASSWORD');
        $this->hasLogin = $urlHasLogin || $this->username !== null || $this->password !== null;
    }

    /** A config value, else the environment variable; blank means unset. */
    private static function setting(array $config, string $key, string $env): ?string
    {
        $value = (string) ($config[$key] ?? getenv($env) ?: '');
        return $value === '' ? null : $value;
    }

    /**
     * The driver's collection, for a store that has to log in. The built-in
     * client has no login, so with credentials it is never used.
     */
    private function driver(): object
    {
        if (!extension_loaded('mongodb') || !class_exists('\MongoDB\Client')) {
            throw new \RuntimeException(self::NEEDS_DRIVER_MESSAGE);
        }
        if ($this->driverCollection === null) {
            $options = [];
            if ($this->username !== null) {
                $options['username'] = $this->username;
                $options['password'] = (string) $this->password;
            }
            $client = new \MongoDB\Client($this->mongoUrl, $options, [
                'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array'],
            ]);
            $this->driverCollection = $client->selectCollection($this->database, $this->collection);
        }
        return $this->driverCollection;
    }

    /**
     * Read session data by session ID.
     *
     * @param string $sessionId The session ID
     * @return array Session data or empty array
     */
    public function read(string $sessionId): array
    {
        if ($this->hasLogin) {
            $result = $this->driver()->findOne(['_id' => $sessionId]);
        } else {
            $this->ensureConnected();
            $result = $this->findOne(
                $this->database . '.' . $this->collection,
                ['_id' => $sessionId]
            );
        }

        if ($result === null) {
            return [];
        }

        // Expiry is an ABSOLUTE deadline stamped at write time, and an absent or
        // zero stamp means "never expires" — so it is guarded OUT of the
        // comparison, never fed INTO it.
        //
        // This previously read `time() - ($result['last_accessed'] ?? 0) > $this->ttl`,
        // which puts a missing stamp (0) into a subtraction that is then always
        // true, so an unstamped document was DESTROYED on read. It survived only
        // because this handler's own write() always stamps; any document written
        // by another framework, an older version, or a direct insert was destroyed.
        $expiresAt = (float)($result['expires_at'] ?? 0);
        if ($expiresAt > 0 && $expiresAt < microtime(true)) {
            $this->destroy($sessionId);
            return [];
        }

        return $result['data'] ?? [];
    }

    /**
     * Write session data.
     *
     * @param string $sessionId The session ID
     * @param array  $data      Session data to store
     */
    public function write(string $sessionId, array $data, int $ttl = 0): void
    {
        $this->store($sessionId, $data, $ttl, true);
    }

    /**
     * Write a session only if it is still there (the same write without the
     * upsert): false when another request ended it.
     */
    public function update(string $sessionId, array $data, int $ttl = 0): bool
    {
        return $this->store($sessionId, $data, $ttl, false) > 0;
    }

    /** @return int how many documents the server matched (or created) */
    private function store(string $sessionId, array $data, int $ttl, bool $upsert): int
    {
        $this->ensureConnected();

        // The ttl is consumed HERE, at write time, and baked into an absolute
        // deadline. Nothing at read time needs to know what the ttl was, so a
        // read can never fabricate an expiry for a record that carries none.
        $effectiveTtl = $ttl > 0 ? $ttl : $this->ttl;
        $doc = [
            '_id' => $sessionId,
            'data' => $data,
            'expires_at' => $effectiveTtl > 0 ? microtime(true) + $effectiveTtl : 0,
            'last_accessed' => time(),
            'created_at' => time(),
        ];

        if ($this->hasLogin) {
            return $this->driver()->replaceOne(['_id' => $sessionId], $doc, ['upsert' => $upsert])->getMatchedCount();
        }
        $reply = $this->command([
            'update' => $this->collection,
            'updates' => [['q' => ['_id' => $sessionId], 'u' => $doc, 'upsert' => $upsert]],
            '$db' => $this->database,
        ]);
        return (int) ($reply['n'] ?? 0);
    }

    /**
     * Delete a session.
     *
     * @param string $sessionId The session ID
     */
    public function destroy(string $sessionId): void
    {
        if ($this->hasLogin) {
            $this->driver()->deleteOne(['_id' => $sessionId]);
            return;
        }
        $this->ensureConnected();

        $this->deleteOne(
            $this->database . '.' . $this->collection,
            ['_id' => $sessionId]
        );
    }

    /**
     * Remove expired sessions. Only a stamp that is present and in the past
     * makes a record a candidate: a zero stamp means "never expires" and is
     * never swept.
     *
     * @param int $maxLifetime Accepted for interface parity; expiry is the stamp written with each record
     * @return int The number of records removed
     */
    public function gc(int $maxLifetime = 0): int
    {
        $expired = ['expires_at' => ['$gt' => 0, '$lt' => microtime(true)]];
        if ($this->hasLogin) {
            return (int) $this->driver()->deleteMany($expired)->getDeletedCount();
        }
        $this->ensureConnected();
        $reply = $this->command([
            'delete' => $this->collection,
            'deletes' => [['q' => $expired, 'limit' => 0]],
            '$db' => $this->database,
        ]);
        return (int) ($reply['n'] ?? 0);
    }

    /**
     * Close this process's shared connection to the server.
     *
     * Every handler in the process shares the connection, so the next read or
     * write from any of them opens a fresh one.
     *
     * @return void
     */
    public function close(): void
    {
        $key = $this->connectionKey();
        if (isset(self::$connections[$key])) {
            @fclose(self::$connections[$key]);
            unset(self::$connections[$key]);
        }
        $this->socket = null;
    }

    // ── MongoDB Wire Protocol (OP_MSG) ──────────────────────────

    private function connectionKey(): string
    {
        return getmypid() . '|' . $this->host . ':' . $this->port;
    }

    /**
     * Point this handler at the process's live connection, opening one only
     * when there is none or the one there has been closed by the peer.
     */
    private function ensureConnected(): void
    {
        $key = $this->connectionKey();
        $shared = self::$connections[$key] ?? null;
        if (!is_resource($shared) || feof($shared)) {
            $this->close();
            $this->connect();
            $this->reusedConnection = false;
            return;
        }
        $this->socket = $shared;
        $this->reusedConnection = true;
    }

    private function connect(): void
    {
        $socket = @fsockopen($this->host, $this->port, $errno, $errstr, 10);
        if (!$socket) {
            throw new \RuntimeException("MongoDB connection failed: [{$errno}] {$errstr}");
        }
        stream_set_timeout($socket, 30);
        self::$connections[$this->connectionKey()] = $socket;
        $this->socket = $socket;
    }

    /**
     * Send an OP_MSG command and read the response.
     *
     * A shared connection can die between requests (a MongoDB restart, an idle
     * timeout) in a way feof() only sees once it is used. A failure on a
     * REUSED connection therefore drops it and retries once on a fresh one;
     * every command this handler sends (find, upsert, delete by _id) is
     * idempotent, so the retry cannot apply a change twice. A failure on a
     * connection opened for this very call is the server's answer and raises.
     *
     * @param array $command The command document
     * @return array Response document
     */
    private function command(array $command): array
    {
        $reply = $this->roundTrip($command);
        // A healthy server can still refuse the command (a login it needs, a
        // name it will not accept). That answer is ok: 0, and it must fail
        // loudly: ignoring it lost every session without a word in the log.
        if ((float) ($reply['ok'] ?? 0) !== 1.0) {
            throw new \RuntimeException('MongoDB command failed: ' . ($reply['errmsg'] ?? json_encode($reply)));
        }
        return $reply;
    }

    /**
     * One command, retried once on a fresh connection when a reused one has died.
     *
     * @param array $command The command document
     * @return array Response document
     */
    private function roundTrip(array $command): array
    {
        try {
            return $this->sendCommand($command);
        } catch (\RuntimeException $failure) {
            if (!$this->reusedConnection) {
                $this->close();
                throw $failure;
            }
            $this->reusedConnection = false;
            $this->close();
            $this->connect();
            try {
                return $this->sendCommand($command);
            } catch (\RuntimeException $retryFailure) {
                // Never leave a half-read connection behind for the next caller.
                $this->close();
                throw $retryFailure;
            }
        }
    }

    /**
     * One OP_MSG round trip on the current connection.
     *
     * @param array $command The command document
     * @return array Response document
     */
    private function sendCommand(array $command): array
    {
        $this->requestId++;
        $bsonCmd = \Tina4\MongoBson::encode($command);

        // OP_MSG body section: flagBits(4) + sectionKind(1) + BSON
        $sections = pack('V', 0)         // flagBits = 0
            . pack('C', 0)               // section kind = body
            . $bsonCmd;

        // Message header: length(4) + requestID(4) + responseTo(4) + opCode(4)
        $totalLength = 16 + strlen($sections);
        $header = pack('V', $totalLength)
            . pack('V', $this->requestId)
            . pack('V', 0)               // responseTo
            . pack('V', 2013);           // OP_MSG opcode

        $message = $header . $sections;
        if (@fwrite($this->socket, $message) !== strlen($message)) {
            throw new \RuntimeException('Failed to send MongoDB command');
        }

        // Read response
        return $this->readResponse();
    }

    private function readResponse(): array
    {
        $headerData = (string) @fread($this->socket, 16);
        if (strlen($headerData) < 16) {
            throw new \RuntimeException('Failed to read MongoDB response header');
        }

        $header = unpack('VmsgLen/VrequestId/VresponseTo/Vopcode', $headerData);
        $remaining = $header['msgLen'] - 16;

        $payload = '';
        while ($remaining > 0) {
            $chunk = @fread($this->socket, min($remaining, 8192));
            if ($chunk === false || $chunk === '') {
                throw new \RuntimeException('Failed to read MongoDB response');
            }
            $payload .= $chunk;
            $remaining -= strlen($chunk);
        }

        // OP_MSG: skip flagBits(4) + sectionKind(1), then BSON
        $bsonData = substr($payload, 5);
        return \Tina4\MongoBson::decode($bsonData);
    }

    private function findOne(string $namespace, array $filter): ?array
    {
        $parts = explode('.', $namespace, 2);
        $result = $this->command([
            'find' => $parts[1],
            'filter' => $filter,
            'limit' => 1,
            '$db' => $parts[0],
        ]);

        $docs = $result['cursor']['firstBatch'] ?? [];
        return !empty($docs) ? $docs[0] : null;
    }

    private function deleteOne(string $namespace, array $filter): void
    {
        $parts = explode('.', $namespace, 2);
        $this->command([
            'delete' => $parts[1],
            'deletes' => [
                [
                    'q' => $filter,
                    'limit' => 1,
                ],
            ],
            '$db' => $parts[0],
        ]);
    }
}
