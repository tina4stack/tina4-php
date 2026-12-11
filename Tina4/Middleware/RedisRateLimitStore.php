<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

namespace Tina4\Middleware;

use Tina4\Cache\RedisBackend;

/**
 * The shared rate-limit provider (ADR-0049): one atomic Lua script over raw
 * RESP to Redis or Valkey, no client library. Every worker runs the same
 * script, so the consume is atomic across them and the clock is the server's
 * TIME. The stored key is "<prefix>:<key>".
 *
 * The connection belongs to the process that opened it: a forked child (the
 * built-in server's per-request fork or pool worker) opens its own instead of
 * writing into a socket its parent also reads.
 */
final class RedisRateLimitStore implements RateLimitStore
{
    /**
     * The shared provider's atomic consume. Byte-identical in the four
     * frameworks and in plan/v3/fixtures/rate_limit_contract.json
     * (algorithm.redis_script).
     */
    public const SCRIPT = "local limit = tonumber(ARGV[1])\n"
        . "local window = tonumber(ARGV[2])\n"
        . "local t = redis.call('TIME')\n"
        . "local now = tonumber(t[1]) + tonumber(t[2]) / 1000000\n"
        . "local s = redis.call('HMGET', KEYS[1], 'tokens', 'updated')\n"
        . "local tokens = tonumber(s[1])\n"
        . "local updated = tonumber(s[2])\n"
        . "if tokens == nil or updated == nil then tokens = limit; updated = now end\n"
        . "local elapsed = now - updated\n"
        . "if elapsed < 0 then elapsed = 0 end\n"
        . "tokens = math.min(limit, tokens + elapsed * limit / window)\n"
        . "local allowed = 0\n"
        . "if tokens >= 1 then tokens = tokens - 1; allowed = 1 end\n"
        . "local full_in = (limit - tokens) * window / limit\n"
        . "local retry = 0\n"
        . "if allowed == 0 then retry = math.max(1, math.ceil((1 - tokens) * window / limit)) end\n"
        . "local ttl = math.ceil(full_in * 1000)\n"
        . "if ttl > 0 then\n"
        . "  redis.call('HSET', KEYS[1], 'tokens', string.format('%.17g', tokens), 'updated', string.format('%.17g', now))\n"
        . "  redis.call('PEXPIRE', KEYS[1], ttl)\n"
        . "else\n"
        . "  redis.call('DEL', KEYS[1])\n"
        . "end\n"
        . "return {allowed, math.floor(tokens), math.ceil(now + full_in), retry}";

    /** @var resource|null */
    private $socket = null;

    /** The pid that opened $socket. */
    private int $owner = 0;

    /**
     * @param array{scheme: string, host: string, port: int, db: int, username: ?string, password: ?string, prefix: string, raw: string} $url
     *        A parsed TINA4_RATE_LIMIT_URL (RateLimitPolicy::parseUrl())
     * @param float $timeout Seconds to wait for a connection or a reply
     */
    public function __construct(private readonly array $url, private readonly float $timeout = 2.0)
    {
    }

    /**
     * The stored key for a bucket key.
     *
     * @param string $key The bucket key
     * @return string "<prefix>:<key>"
     */
    public function key(string $key): string
    {
        return $this->url['prefix'] . ':' . $key;
    }

    /**
     * {@inheritDoc}
     */
    public function consume(string $key, int $limit, int|float $window, ?float $mono = null, ?float $epoch = null): RateLimitDecision
    {
        $reply = $this->command('EVAL', self::SCRIPT, '1', $this->key($key), (string)$limit, var_export((float)$window, true));
        if (!is_array($reply) || count($reply) !== 4) {
            $this->drop();
            throw new RateLimitProviderUnavailable('the provider did not run the rate-limit script');
        }
        [$allowed, $remaining, $reset, $retry] = array_map('intval', $reply);
        return new RateLimitDecision($allowed === 1, $limit, $remaining, $reset, $retry);
    }

    /**
     * {@inheritDoc}
     */
    public function reset(?string $key = null): bool
    {
        if ($key === null) {
            return false;
        }
        return (int)$this->command('DEL', $this->key($key)) > 0;
    }

    /**
     * {@inheritDoc}
     */
    public function ping(): void
    {
        if ($this->command('PING') !== 'PONG') {
            $this->drop();
            throw new RateLimitProviderUnavailable('the provider did not answer PING');
        }
    }

    /**
     * {@inheritDoc}
     */
    public function close(): void
    {
        $this->drop();
    }

    /**
     * {@inheritDoc}
     */
    public function scheme(): string
    {
        return $this->url['scheme'];
    }

    /** Run one command, connecting first when needed; any failure drops the connection. */
    private function command(string ...$args): string|array|null
    {
        try {
            if ($this->socket === null || $this->owner !== getmypid()) {
                $this->connect();
            }
            $reply = $this->send(...$args);
        } catch (RateLimitProviderUnavailable $error) {
            $this->drop();
            throw $error;
        }
        return $reply;
    }

    private function send(string ...$args): string|array|null
    {
        $wire = RedisBackend::respEncode(...$args);
        $written = @fwrite($this->socket, $wire);
        if ($written !== strlen($wire)) {
            throw new RateLimitProviderUnavailable('the provider closed the connection');
        }
        $reply = RedisBackend::respRead($this->socket);
        $meta = stream_get_meta_data($this->socket);
        if ($reply === null && ($meta['timed_out'] || $meta['eof'])) {
            throw new RateLimitProviderUnavailable($meta['timed_out'] ? 'the provider did not answer in time' : 'the provider closed the connection');
        }
        return $reply;
    }

    private function connect(): void
    {
        $this->forget();
        $host = str_contains($this->url['host'], ':') ? '[' . $this->url['host'] . ']' : $this->url['host'];
        $socket = @stream_socket_client("tcp://{$host}:{$this->url['port']}", $errno, $error, $this->timeout);
        if ($socket === false) {
            throw new RateLimitProviderUnavailable(trim($error) !== '' ? trim($error) : "connection to port {$this->url['port']} refused");
        }
        stream_set_timeout($socket, (int)$this->timeout, (int)(fmod($this->timeout, 1.0) * 1e6));
        $this->socket = $socket;
        $this->owner = getmypid();
        if ($this->url['password'] !== null) {
            $auth = $this->url['username'] !== null
                ? ['AUTH', $this->url['username'], $this->url['password']]
                : ['AUTH', $this->url['password']];
            if ($this->send(...$auth) !== 'OK') {
                throw new RateLimitProviderUnavailable('the provider refused the URL credentials');
            }
        }
        if ($this->url['db'] !== 0 && $this->send('SELECT', (string)$this->url['db']) !== 'OK') {
            throw new RateLimitProviderUnavailable("the provider refused database {$this->url['db']}");
        }
    }

    /** Close this process's connection. */
    private function drop(): void
    {
        if ($this->socket !== null && $this->owner === getmypid()) {
            @fclose($this->socket);
        }
        $this->forget();
    }

    /**
     * Let go of the handle. A connection inherited across a fork is closed in
     * this process only (close() on a shared descriptor leaves the parent's
     * connection open), never shut down.
     */
    private function forget(): void
    {
        if ($this->socket !== null && $this->owner !== getmypid()) {
            @fclose($this->socket);
        }
        $this->socket = null;
        $this->owner = 0;
    }
}
