<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


namespace Tina4;

/**
 * Where an Sso keeps its provider's discovery document and its last failed fetch.
 *
 * After a failed fetch the next one waits RETRY_SECONDS, so a provider that is
 * down is not asked again on every sign-in attempt. Under a web server every
 * request is a new process, so the document and the failure are kept in a file
 * (TINA4_CACHE_DIR, default data/cache) for CACHE_SECONDS; when a refetch fails
 * because the provider cannot be reached, the expired document is served
 * instead. Under the CLI the process itself keeps them.
 */
final class SsoDiscoveryCache
{
    public const RETRY_SECONDS = 60;
    public const CACHE_SECONDS = 3600;
    public const FILE_PREFIX = 'sso-discovery-';

    /** @var array{at: int, unavailable: bool, message: string}|null */
    private ?array $failure = null;

    private function __construct(private readonly ?string $path)
    {
    }

    /** The cache for one issuer and verification mode; file-backed only under a web server. */
    public static function forIssuer(string $issuer, string $verify): self
    {
        if (PHP_SAPI === 'cli') {
            return new self(null);
        }
        $dir = rtrim((string)(DotEnv::getEnv('TINA4_CACHE_DIR') ?: 'data/cache'), '/\\');
        return new self($dir . DIRECTORY_SEPARATOR . self::FILE_PREFIX . hash('sha256', $issuer . '|' . $verify) . '.json');
    }

    /**
     * The document: the cached one while it is fresh, else a new fetch. A fetch
     * that fails is remembered and rethrown (or answered with the expired document
     * when the provider could not be reached); within RETRY_SECONDS of it nothing
     * is fetched. $force skips both the cache and the wait.
     *
     * @param callable(): array $fetch fetches and validates the document
     */
    public function resolve(callable $fetch, bool $force): array
    {
        $now = time();
        $entry = $this->read();
        $stale = is_array($entry['metadata'] ?? null) ? $entry['metadata'] : null;
        if (!$force && $stale !== null && $now - (int)($entry['fetched_at'] ?? 0) < self::CACHE_SECONDS) {
            return $stale;
        }
        $failure = $this->path !== null ? ($entry['failure'] ?? null) : $this->failure;
        if (!$force && self::recent($failure, $now)) {
            return self::fallback($stale, !empty($failure['unavailable']), self::rebuilt($failure));
        }
        return $this->fetch($fetch, $entry, $stale, $now);
    }

    private function fetch(callable $fetch, ?array $entry, ?array $stale, int $now): array
    {
        try {
            $result = $fetch();
        } catch (SsoError $e) {
            $unavailable = $e instanceof SsoProviderUnavailable;
            $this->failure = ['at' => $now, 'unavailable' => $unavailable, 'message' => $e->getMessage()];
            $this->write(['fetched_at' => $entry['fetched_at'] ?? null, 'metadata' => $stale, 'failure' => $this->failure]);
            return self::fallback($stale, $unavailable, $e);
        }
        $this->failure = null;
        $this->write(['fetched_at' => $now, 'metadata' => $result, 'failure' => null]);
        return $result;
    }

    private static function recent(mixed $failure, int $now): bool
    {
        return is_array($failure) && $now - (int)($failure['at'] ?? 0) < self::RETRY_SECONDS;
    }

    private static function rebuilt(array $failure): SsoError
    {
        $message = (string)($failure['message'] ?? 'OIDC provider is unavailable');
        return !empty($failure['unavailable']) ? new SsoProviderUnavailable($message) : new SsoError($message);
    }

    /** Forget a failed fetch, so the next use fetches at once (start-up tries once and moves on). */
    public function forget(): void
    {
        $this->failure = null;
    }

    private static function fallback(?array $stale, bool $unavailable, SsoError $error): array
    {
        if ($stale !== null && $unavailable) {
            return $stale;
        }
        throw $error;
    }

    private function read(): ?array
    {
        $raw = $this->path === null ? false : @file_get_contents($this->path);
        $entry = $raw === false ? null : json_decode($raw, true);
        return is_array($entry) ? $entry : null;
    }

    private function write(array $entry): void
    {
        if ($this->path === null) {
            return;
        }
        $dir = dirname($this->path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }
        $tmp = $this->path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, json_encode($entry, JSON_UNESCAPED_SLASHES)) === false || !@rename($tmp, $this->path)) {
            @unlink($tmp);
        }
    }
}
