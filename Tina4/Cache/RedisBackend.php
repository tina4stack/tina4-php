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
 * RedisBackend — Redis / Valkey backend. Uses ext-redis if loaded, otherwise
 * falls back to the raw RESP protocol over TCP (zero-dependency).
 *
 * Mirrors Python's tina4_python.cache._RedisBackend exactly:
 *   - URL form scheme://[user[:password]@]host[:port][/db]
 *   - credentials may also come from TINA4_CACHE_USERNAME / TINA4_CACHE_PASSWORD
 *     (parity with TINA4_DATABASE_USERNAME / _PASSWORD)
 *   - isAvailable() performs a real AUTH+PING handshake so wrong credentials
 *     also fall back to the file backend
 *   - values are JSON-encoded under the "tina4:cache:" key prefix
 */

namespace Tina4\Cache;

class RedisBackend extends CacheBackend
{
    protected string $host = 'localhost';
    protected int $port = 6379;
    protected int $db = 0;
    protected ?string $username = null;
    protected ?string $password = null;

    protected string $prefix = 'tina4:cache:';
    protected string $backendName;
    protected int $maxEntries;
    protected int $hits = 0;
    protected int $misses = 0;

    protected ?\Redis $client = null;
    protected bool $useRaw = false;
    protected bool $available = false;

    public function __construct(string $url = 'redis://localhost:6379', int $maxEntries = 1000, string $name = 'redis')
    {
        $this->maxEntries = $maxEntries;
        $this->backendName = $name;

        $this->parseUrl(str_contains($url, '://') ? $url : 'redis://' . $url);

        // Try ext-redis first (parity with Python's "redis package first").
        if (extension_loaded('redis')) {
            try {
                $client = new \Redis();
                $client->connect($this->host, $this->port, 5.0);
                if ($this->password !== null) {
                    $client->auth($this->username !== null ? [$this->username, $this->password] : $this->password);
                }
                // phpredis answers a refused SELECT with false, not an
                // exception; carrying on would serve database 0.
                if ($this->db !== 0 && $client->select($this->db) !== true) {
                    throw new \RuntimeException("redis SELECT {$this->db} rejected");
                }
                $client->ping();
                $this->client = $client;
                $this->available = true;
                return;
            } catch (\Throwable) {
                $this->client = null;
            }
        }

        // No usable client — fall back to raw RESP. Usable only if the server
        // answers (and authenticates).
        $this->useRaw = true;
        $this->available = $this->probe();
    }

    /**
     * Parse scheme://[user[:password]@]host[:port][/db], honouring env creds.
     */
    private function parseUrl(string $url): void
    {
        // The framework's one URL rule (GHSA-h2mr-m3v3-cq8c): a password
        // holding '/', '?' or '#' no longer becomes the host or the db index.
        $parts = \Tina4\DatabaseUrl::tryParseParts($url);
        if (is_array($parts)) {
            $this->host = $parts['host'] ?? 'localhost';
            $this->port = $parts['port'] ?? 6379;
            $path = ltrim($parts['path'] ?? '', '/');
            $this->db = ctype_digit($path) ? (int)$path : 0;
            $urlUser = isset($parts['user']) ? urldecode($parts['user']) : '';
            $urlPass = isset($parts['pass']) ? urldecode($parts['pass']) : '';
        } else {
            $urlUser = '';
            $urlPass = '';
        }

        $envUser = \Tina4\DotEnv::getEnv('TINA4_CACHE_USERNAME') ?? '';
        $envPass = \Tina4\DotEnv::getEnv('TINA4_CACHE_PASSWORD') ?? '';

        $username = $urlUser !== '' ? $urlUser : $envUser;
        $password = $urlPass !== '' ? $urlPass : $envPass;

        $this->username = $username !== '' ? $username : null;
        $this->password = $password !== '' ? $password : null;
    }

    /**
     * Real AUTH+PING handshake so wrong credentials also fall back to file.
     *
     * It talks to the socket directly, not through respCommand(): a probe that
     * fails is the factory's to report ("falling back to 'file'"), not a
     * swallowed operation, so it must not log "serving fail-open".
     */
    private function probe(): bool
    {
        try {
            return $this->respExchange('PING') === 'PONG';
        } catch (\Throwable) {
            return false;
        }
    }

    public function isAvailable(): bool
    {
        return $this->available;
    }

    /**
     * Encode one command as a RESP array of bulk strings.
     *
     * Shared with the rate limiter's Redis/Valkey provider, which speaks the
     * same raw RESP (one wire codec in the framework).
     *
     * @internal
     * @param string ...$args The command and its arguments
     * @return string The bytes to write
     */
    public static function respEncode(string ...$args): string
    {
        $wire = '*' . count($args) . "\r\n";
        foreach ($args as $arg) {
            $wire .= '$' . strlen($arg) . "\r\n" . $arg . "\r\n";
        }
        return $wire;
    }

    /**
     * Read exactly $length bytes, however many reads that takes.
     *
     * fread() on a socket returns whatever has ARRIVED, not what was asked for,
     * so a single call is only ever a lower bound on a large payload.
     *
     * @param  resource $stream
     */
    private static function respReadExact($stream, int $length): string
    {
        $buffer = '';
        while (strlen($buffer) < $length) {
            $chunk = fread($stream, $length - strlen($buffer));
            if ($chunk === false || $chunk === '') {
                break;  // EOF or read timeout - return what arrived.
            }
            $buffer .= $chunk;
        }
        return $buffer;
    }

    /**
     * Read ONE complete RESP reply from an open stream.
     *
     * Returns a string for a simple, bulk or integer reply, null for a nil or
     * an error reply, and an ARRAY for a multi-bulk reply (nested arrays
     * recurse). The reply is assembled in full: a bulk string is read by its
     * declared byte length and a multi-bulk by its declared element count.
     *
     * The previous implementation did a single fread(65536) and string-split
     * the result, which silently truncated any reply bigger than one read - so
     * a large cached value came back corrupt and a key scan came back short.
     *
     * Shared with the rate limiter's Redis/Valkey provider.
     *
     * A RESP error reply (the `-` prefix, e.g. WRONGTYPE) still returns null -
     * the caller stays fail-open - but its message is written to the optional
     * by-reference `$errorReply`, so the caller can log the swallowed backend
     * error instead of losing it silently. The callers that do not care (the
     * AUTH/SELECT handshake, the recursive multi-bulk read) omit it.
     *
     * @internal
     * @param  resource $stream
     * @param  string|null $errorReply Receives a RESP error reply's text (by ref)
     * @return string|array|null The reply; null for nil, an error reply or a closed stream
     */
    public static function respRead($stream, ?string &$errorReply = null): string|array|null
    {
        $line = fgets($stream);
        if ($line === false || $line === '') {
            return null;
        }
        $prefix = $line[0];
        $body = rtrim(substr($line, 1), "\r\n");

        if ($prefix === '+' || $prefix === ':') {
            return $body;
        }
        if ($prefix === '-') {
            $errorReply = $body;
            return null;
        }
        if ($prefix === '$') {
            $length = (int)$body;
            if ($length < 0) {
                return null;  // $-1 nil
            }
            // Value plus its trailing CRLF, which is consumed but not returned.
            return substr(self::respReadExact($stream, $length + 2), 0, $length);
        }
        if ($prefix === '*') {
            $count = (int)$body;
            if ($count < 0) {
                return null;  // *-1 nil array
            }
            $items = [];
            for ($index = 0; $index < $count; $index++) {
                $items[] = self::respRead($stream);
            }
            return $items;
        }
        return $body;
    }

    /**
     * Open an authenticated RESP socket. The caller closes it.
     *
     * Kept separate from respCommand() so a multi-step conversation (the SCAN
     * cursor loop) runs over ONE connection instead of reconnecting per
     * command. Throws, with a message that says which step failed: the server
     * is unreachable, it refused AUTH, or it refused SELECT (carrying on after
     * a refused SELECT would serve database 0).
     *
     * @return resource
     */
    private function respSession()
    {
        $sock = @fsockopen($this->host, $this->port, $errno, $errstr, 5);
        if (!$sock) {
            throw new \RuntimeException("cache backend unreachable: {$errstr}");
        }
        stream_set_timeout($sock, 5);
        try {
            if ($this->password !== null) {
                $auth = $this->username !== null
                    ? ['AUTH', $this->username, $this->password]
                    : ['AUTH', $this->password];
                fwrite($sock, self::respEncode(...$auth));
                if (self::respRead($sock) !== 'OK') {
                    throw new \RuntimeException('redis AUTH rejected');
                }
            }
            if ($this->db !== 0) {
                self::respCall($sock, 'SELECT', (string)$this->db);
            }
        } catch (\Throwable $exc) {
            fclose($sock);
            throw $exc;
        }
        return $sock;
    }

    /**
     * Send one command on an open session and return its reply. A RESP error
     * reply (WRONGTYPE, NOPERM, ...) throws with the server's text, so a caller
     * cannot mistake it for a nil and swallow it without a trace.
     *
     * @param  resource $sock
     * @return string|array|null
     */
    private static function respCall($sock, string ...$args): string|array|null
    {
        fwrite($sock, self::respEncode(...$args));
        $errorReply = null;
        $reply = self::respRead($sock, $errorReply);
        if ($errorReply !== null) {
            throw new \RuntimeException($errorReply);
        }
        return $reply;
    }

    /**
     * One command over a fresh authenticated session. Throws on failure.
     */
    private function respExchange(string ...$args): string|array|null
    {
        $sock = $this->respSession();
        try {
            return self::respCall($sock, ...$args);
        } finally {
            fclose($sock);
        }
    }

    /**
     * Run one cache operation over raw RESP, fail-open.
     *
     * $op is the operation name the warning reports (get, set, delete), never
     * the wire command. Returns a string for simple/bulk/integer replies, null
     * for a nil or a failure, and an array for a multi-bulk reply.
     */
    protected function respCommand(string $op, string ...$args): string|array|null
    {
        try {
            return $this->respExchange(...$args);
        } catch (\Throwable $exc) {
            $this->warnSwallowed($op, $exc);
            return null;
        }
    }

    /**
     * Run one ext-redis call. phpredis hands an error reply (WRONGTYPE,
     * NOPERM) back as false rather than throwing, so a false with a last
     * error is raised here; a false without one is an ordinary answer (a miss,
     * the end of a SCAN).
     */
    private function driverCall(callable $call): mixed
    {
        $this->client->clearLastError();
        $result = $call($this->client);
        if ($result === false) {
            $error = $this->client->getLastError();
            if ($error !== null) {
                throw new \RuntimeException($error);
            }
        }
        return $result;
    }

    public function get(string $key): mixed
    {
        $fullKey = $this->prefix . $key;
        $raw = null;
        if ($this->client !== null) {
            try {
                $value = $this->driverCall(fn (\Redis $client) => $client->get($fullKey));
                $raw = $value === false ? null : $value;
            } catch (\Throwable $exc) {
                $this->warnSwallowed('get', $exc);
                $raw = null;
            }
        } elseif ($this->useRaw) {
            $raw = $this->respCommand('get', 'GET', $fullKey);
        }

        // GET never answers with a multi-bulk, but respCommand() can return one
        // now, so anything that is not a string is a miss rather than a crash.
        if (!is_string($raw)) {
            $this->misses++;
            return null;
        }
        $this->hits++;
        $decoded = json_decode($raw, true);
        return $decoded === null && $raw !== 'null' ? $raw : $decoded;
    }

    public function set(string $key, mixed $value, int $ttl): void
    {
        $fullKey = $this->prefix . $key;
        $serialized = json_encode($value);
        if ($this->client !== null) {
            try {
                $this->driverCall(fn (\Redis $client) => $ttl > 0
                    ? $client->setex($fullKey, $ttl, $serialized)
                    : $client->set($fullKey, $serialized));
            } catch (\Throwable $exc) {
                $this->warnSwallowed('set', $exc);
            }
        } elseif ($this->useRaw) {
            $wire = $ttl > 0 ? ['SETEX', $fullKey, (string)$ttl, $serialized] : ['SET', $fullKey, $serialized];
            $this->respCommand('set', ...$wire);
        }
    }

    /**
     * Atomic INCR. The key is first created at 0 with its TTL (SET NX EX), so
     * the expiry is set in the same step that creates it and INCR keeps it.
     *
     * Fail-open like every other operation: a backend error gives null (no
     * count) and logs the throttled `Cache increment failed` warning
     * (ADR-0024 amendment). phpredis hands an error reply back as false, so
     * the driver calls go through driverCall().
     */
    public function increment(string $key, int $ttl): ?int
    {
        $fullKey = $this->prefix . $key;
        $ttl = max(1, $ttl);
        try {
            if ($this->client !== null) {
                $this->driverCall(fn (\Redis $client) => $client->set($fullKey, '0', ['nx', 'ex' => $ttl]));
                $value = $this->driverCall(fn (\Redis $client) => $client->incr($fullKey));
                return is_int($value) ? $value : null;
            }
            if ($this->useRaw) {
                $this->respExchange('SET', $fullKey, '0', 'EX', (string)$ttl, 'NX');
                $value = $this->respExchange('INCR', $fullKey);
                return is_string($value) && ctype_digit($value) ? (int)$value : null;
            }
        } catch (\Throwable $exc) {
            $this->warnSwallowed('increment', $exc);
        }
        return null;
    }

    public function delete(string $key): bool
    {
        $fullKey = $this->prefix . $key;
        if ($this->client !== null) {
            try {
                return $this->driverCall(fn (\Redis $client) => $client->del($fullKey)) > 0;
            } catch (\Throwable $exc) {
                $this->warnSwallowed('delete', $exc);
                return false;
            }
        }
        if ($this->useRaw) {
            return $this->respCommand('delete', 'DEL', $fullKey) === '1';
        }
        return false;
    }

    /**
     * Remove EVERY entry this cache can serve - on BOTH transports.
     *
     * The raw RESP path used to do nothing at all: "no easy pattern delete, let
     * TTL handle cleanup". That made clear() a no-op on the ZERO-DEPENDENCY
     * default install, so a write never invalidated the persistent DB query
     * cache and every instance kept serving pre-write rows until the TTL ran
     * out (ADR-0024 rule 4: the default provider counts double).
     *
     * SCAN, not KEYS: clear() runs on every write in persistent DB-cache mode,
     * and KEYS is O(N) and blocks the whole server for its duration - Redis's
     * own documentation says to prefer SCAN. The scan is scoped to our prefix,
     * so another application sharing the server is untouched; FLUSHALL/FLUSHDB
     * would take their data with it and is never used here.
     */
    public function clear(): void
    {
        $this->hits = 0;
        $this->misses = 0;
        $this->walkPrefixedKeys(true);
    }

    /**
     * Walk every key under our prefix, optionally deleting as it goes.
     *
     * ONE walk drives BOTH clear() and stats(), on BOTH transports, so the two
     * can never disagree about what this cache holds. stats() used to compute
     * size only on the ext-redis client path and returned a hard 0 on the raw
     * RESP transport - the zero-dependency default install - so every reader of
     * that number (a dashboard, cacheStats(), an operator checking whether a
     * clear worked) was reading a constant. Same root cause as the clear()
     * no-op: the default transport had no coverage.
     *
     * SCAN, not KEYS, on both paths: clear() runs on every write in persistent
     * DB-cache mode, and KEYS is O(N) and blocks the whole server for its
     * duration - Redis's own documentation says to prefer SCAN. The walk is
     * scoped to our prefix, so another application sharing the server is
     * untouched; FLUSHALL/FLUSHDB would take their data with it and is never
     * used here.
     *
     * @param  bool $delete DELETE each page as it is walked
     * @return int  How many keys were seen (0 when deleting - clear() has no
     *              use for a count, and accumulating every key of a large cache
     *              purely to count it would be a needless allocation). When
     *              counting, keys are de-duplicated: SCAN guarantees it never
     *              MISSES a key that was present throughout, but it may return
     *              one twice if the keyspace is resized mid-walk.
     */
    private function walkPrefixedKeys(bool $delete): int
    {
        // One swallow site for both transports, reported under the operation
        // that asked. A failed walk reports 0 rather than a partial count.
        try {
            if ($this->client !== null) {
                return $this->walkWithClient($delete);
            }
            if ($this->useRaw) {
                return $this->walkWithRawResp($delete);
            }
        } catch (\Throwable $exc) {
            $this->warnSwallowed($delete ? 'clear' : 'stats', $exc);
        }
        return 0;
    }

    /** The walk over ext-redis; an error reply raises (driverCall). */
    private function walkWithClient(bool $delete): int
    {
        $seen = [];
        $cursor = null;
        do {
            // The cursor is by reference, so a closure that binds it, not an
            // arrow function (which would scan page one forever).
            $keys = $this->driverCall(function (\Redis $client) use (&$cursor) {
                return $client->scan($cursor, $this->prefix . '*', 500);
            });
            if ($keys === false) {
                break;
            }
            if ($keys !== [] && $delete) {
                $this->driverCall(fn (\Redis $client) => $client->del(...$keys));
            } elseif ($keys !== []) {
                $seen += array_fill_keys($keys, true);
            }
            // A page may legitimately come back empty while the cursor is still
            // open, so the cursor - not the page - ends this.
        } while ((int)$cursor !== 0);
        return count($seen);
    }

    /**
     * The walk over raw RESP. The whole cursor loop runs over ONE connection,
     * so a DEL batch never reconnects mid-walk; an error reply to SCAN or DEL
     * throws (respCall) instead of ending the walk as if it were empty.
     */
    private function walkWithRawResp(bool $delete): int
    {
        $seen = [];
        $sock = $this->respSession();
        try {
            $cursor = '0';
            do {
                $reply = self::respCall($sock, 'SCAN', $cursor, 'MATCH', $this->prefix . '*', 'COUNT', '500');
                if (!is_array($reply) || count($reply) !== 2) {
                    break;
                }
                [$cursor, $keys] = $reply;
                $keys = is_array($keys) ? array_filter($keys, 'is_string') : [];
                if ($keys !== [] && $delete) {
                    self::respCall($sock, 'DEL', ...$keys);
                } elseif ($keys !== []) {
                    $seen += array_fill_keys($keys, true);
                }
            } while (is_string($cursor) && $cursor !== '' && $cursor !== '0');
        } finally {
            fclose($sock);
        }
        return count($seen);
    }

    public function stats(): array
    {
        return [
            'hits' => $this->hits,
            'misses' => $this->misses,
            // The SAME scoped walk clear() uses, so size is a real number on
            // BOTH transports rather than a hard 0 on the default install.
            'size' => $this->walkPrefixedKeys(false),
            'backend' => $this->backendName,
        ];
    }

    public function name(): string
    {
        return $this->backendName;
    }

    /**
     * @internal Test seam — expose parsed connection params (host/port/db/
     * username/password) so credential parsing can be verified without a live
     * server (parity with Python's test_*_credentials_parsed).
     *
     * @return array{host: string, port: int, db: int, username: ?string, password: ?string}
     */
    public function _credentials(): array
    {
        return [
            'host' => $this->host,
            'port' => $this->port,
            'db' => $this->db,
            'username' => $this->username,
            'password' => $this->password,
        ];
    }
}
