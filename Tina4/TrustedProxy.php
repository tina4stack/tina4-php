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
 */

namespace Tina4;

/**
 * Which upstream hops may speak for a client, and who the client is
 * (ADR-0019, ADR-0049).
 *
 * X-Forwarded-For is written by whoever sends it. Reading it unconditionally
 * lets any client choose its own rate-limit bucket, and - worse - choose
 * SOMEONE ELSE'S, which is a starvation primitive against a third party. So
 * the forwarding headers are believed only when the raw socket peer is a
 * proxy the operator has explicitly declared.
 *
 * Configured by TINA4_TRUSTED_PROXIES: exact addresses and/or CIDR ranges,
 * IPv4 and IPv6, as a comma list ("10.0.0.0/8, 192.168.1.5, ::1, fd00::/8")
 * or a JSON array of strings (["10.0.0.0/8", "fd00::/8"]). Empty or unset
 * means trust NOTHING, the secure default. An empty member, a port, brackets,
 * a zone id, a hostname, a zero-padded octet, an out-of-range prefix or a
 * value mixing the two forms stops startup (TrustedProxyConfigError): a
 * silently skipped entry leaves a real proxy untrusted, which looks like the
 * whole site over-limiting. A CIDR with host bits set names its network
 * (10.0.0.5/8 is 10.0.0.0/8).
 */
class TrustedProxy
{
    /** @var string|null The raw env value the cache was built from. */
    private static ?string $cachedRaw = null;

    /** @var array<int, array{0: string, 1: int, 2: string}> [packed network, prefix bits, canonical text] */
    private static array $cachedNetworks = [];

    /**
     * Parse a TINA4_TRUSTED_PROXIES value to its canonical networks.
     *
     * @param string $raw The setting's value
     * @return array<int, string> Each network as "address/prefix": IPv6 compressed lower case,
     *                            IPv4-mapped IPv6 unmapped, host bits cleared
     * @throws TrustedProxyConfigError naming TINA4_TRUSTED_PROXIES when an entry cannot work
     */
    public static function parse(string $raw): array
    {
        return array_column(self::parseNetworks($raw), 2);
    }

    /**
     * Parse a TINA4_TRUSTED_PROXIES value to [packed network, prefix bits, canonical text].
     *
     * @return array<int, array{0: string, 1: int, 2: string}>
     * @throws TrustedProxyConfigError
     */
    private static function parseNetworks(string $raw): array
    {
        $text = trim($raw);
        if ($text === '') {
            return [];
        }
        if ($text[0] === '[') {
            $entries = json_decode($text, true);
            if (!is_array($entries) || !array_is_list($entries)
                || array_filter($entries, static fn($entry): bool => !is_string($entry)) !== []) {
                throw new TrustedProxyConfigError(
                    "TINA4_TRUSTED_PROXIES='{$raw}' is not valid: a list must be a JSON array of "
                    . 'address or CIDR strings, e.g. ["10.0.0.0/8", "fd00::/8"].'
                );
            }
        } else {
            $entries = array_map('trim', explode(',', $text));
        }

        $networks = [];
        foreach ($entries as $entry) {
            $network = self::parseEntry($entry);
            if ($network === null) {
                throw new TrustedProxyConfigError(
                    "TINA4_TRUSTED_PROXIES='{$raw}' is not valid: '{$entry}' is not an IP address or CIDR "
                    . 'range. Use exact addresses or networks, e.g. 10.0.0.0/8, 192.168.1.5, fd00::/8 '
                    . '(no ports, brackets, zone ids or empty entries).'
                );
            }
            $networks[] = $network;
        }
        return $networks;
    }

    /**
     * One entry as [packed network, prefix bits, canonical text], or null when malformed.
     *
     * @return array{0: string, 1: int, 2: string}|null
     */
    private static function parseEntry(string $entry): ?array
    {
        if (!str_contains($entry, '/')) {
            $packed = self::strictPack($entry);
            if ($packed === null) {
                return null;
            }
            $bits = strlen($packed) * 8;
            return [$packed, $bits, self::format($packed) . '/' . $bits];
        }

        [$head, $prefix] = explode('/', $entry, 2);
        // An IPv4-mapped head keeps its IPv6 form in a CIDR, as Python's ipaddress does.
        $packed = self::strictPack($head, unmap: false);
        if ($packed === null || $prefix === '' || !ctype_digit($prefix)) {
            return null;
        }
        $bits = (int)$prefix;
        if ($bits > strlen($packed) * 8) {
            return null;
        }
        $network = self::mask($packed, $bits);
        return [$network, $bits, self::format($network) . '/' . $bits];
    }

    /**
     * The networks the process trusts, read per request and cached on the raw value.
     *
     * Startup validates the setting (an invalid one stops the boot); should the
     * environment change to an invalid value afterwards, nothing is trusted -
     * the safe reading - and that is logged once per value.
     *
     * @return array<int, array{0: string, 1: int, 2: string}>
     */
    public static function networks(): array
    {
        $raw = (string)DotEnv::getEnv('TINA4_TRUSTED_PROXIES', '');
        if ($raw === self::$cachedRaw) {
            return self::$cachedNetworks;
        }

        try {
            $networks = self::parseNetworks($raw);
        } catch (TrustedProxyConfigError $error) {
            try {
                Log::error($error->getMessage() . ' Trusting no proxy.');
            } catch (\Throwable) {
                // logging must never break a request
            }
            $networks = [];
        }

        self::$cachedRaw = $raw;
        self::$cachedNetworks = $networks;
        return $networks;
    }

    /**
     * Whether this socket peer address is a configured trusted proxy.
     *
     * @param string $address A socket peer address (brackets and a zone id are tolerated)
     * @return bool True when it lies in one of the trusted networks
     */
    public static function isTrusted(string $address): bool
    {
        $networks = self::networks();
        if ($networks === []) {
            return false;
        }
        $packed = self::peerPack($address);
        return $packed !== null && self::covered($packed, $networks);
    }

    /**
     * The canonical client address for a request (ADR-0049), or "" when the peer is unknown.
     *
     * Forwarding headers are consulted only when the socket peer is a trusted
     * proxy. From a trusted peer every X-Forwarded-For member must be exactly
     * one IP address; one malformed member (empty, a port, brackets, a zone id,
     * a hostname, a zero-padded octet) voids the whole chain and the peer is
     * used, so a malformed value can never choose a rate-limit bucket. In a
     * valid chain the RIGHTMOST hop that is not itself a trusted proxy wins (a
     * client can prepend, the proxy appends - Rack's algorithm); when every hop
     * is trusted, the leftmost. With no X-Forwarded-For one valid X-Real-IP is
     * used. Every result is canonical: IPv6 compressed lower case, IPv4-mapped
     * unmapped.
     *
     * @param string $peer The raw socket peer address
     * @param array<string, mixed>|\ArrayAccess<string, mixed> $headers The request headers
     * @return string The canonical client address, or "" for an unknown peer
     */
    public static function clientIp(string $peer, array|\ArrayAccess $headers): string
    {
        $peerPacked = self::peerPack($peer);
        if ($peerPacked === null) {
            return '';
        }
        $peerIp = self::format($peerPacked);
        $networks = self::networks();
        if ($networks === [] || !self::covered($peerPacked, $networks)) {
            return $peerIp;
        }

        $forwarded = self::headerValue($headers, 'x-forwarded-for');
        if (trim($forwarded) !== '') {
            return self::forwardedClient($forwarded, $networks) ?? $peerIp;
        }
        $realIp = self::strictPack(trim(self::headerValue($headers, 'x-real-ip')));
        return $realIp !== null ? self::format($realIp) : $peerIp;
    }

    /**
     * The client an X-Forwarded-For chain names, or null when any member is
     * malformed: the rightmost hop that is not a trusted proxy, else the leftmost.
     *
     * @param string $forwarded The header value
     * @param array<int, array{0: string, 1: int, 2: string}> $networks The trusted networks
     * @return string|null
     */
    private static function forwardedClient(string $forwarded, array $networks): ?string
    {
        $hops = [];
        foreach (explode(',', $forwarded) as $member) {
            $hop = self::strictPack(trim($member));
            if ($hop === null) {
                return null;
            }
            $hops[] = $hop;
        }
        foreach (array_reverse($hops) as $hop) {
            if (!self::covered($hop, $networks)) {
                return self::format($hop);
            }
        }
        return self::format($hops[0]);
    }

    /**
     * The canonical text of a socket peer address, or "" when it is not one.
     *
     * @param string $address The peer address (brackets and a zone id are tolerated)
     * @return string IPv6 compressed lower case, IPv4-mapped IPv6 as IPv4, or ""
     */
    public static function canonical(string $address): string
    {
        $packed = self::peerPack($address);
        return $packed !== null ? self::format($packed) : '';
    }

    /**
     * Reset the parsed cache. Test hook - config normally changes only at boot.
     *
     * @return void
     */
    public static function reset(): void
    {
        self::$cachedRaw = null;
        self::$cachedNetworks = [];
    }

    /** One header's value, whatever case its name was stored under. */
    private static function headerValue(array|\ArrayAccess $headers, string $name): string
    {
        if ($headers instanceof \ArrayAccess) {
            $value = $headers[$name] ?? null;
            return is_array($value) ? implode(',', $value) : (string)$value;
        }
        foreach ($headers as $key => $value) {
            if (strcasecmp((string)$key, $name) === 0) {
                return is_array($value) ? implode(',', $value) : (string)$value;
            }
        }
        return '';
    }

    /** @param array<int, array{0: string, 1: int, 2: string}> $networks */
    private static function covered(string $packed, array $networks): bool
    {
        foreach ($networks as [$network, $bits]) {
            if (strlen($network) === strlen($packed) && self::prefixMatches($packed, $network, $bits)) {
                return true;
            }
        }
        return false;
    }

    /**
     * A socket peer, read leniently: the transport's own "[::1]" bracket form
     * and an IPv6 zone id ("fe80::1%eth0") are stripped. Configuration and
     * forwarded headers go through strictPack(), which refuses both.
     */
    private static function peerPack(string $value): ?string
    {
        $value = trim($value);
        if ($value !== '' && $value[0] === '[' && ($close = strpos($value, ']')) !== false) {
            $value = substr($value, 1, $close - 1);
        }
        if (($pct = strpos($value, '%')) !== false) {
            $value = substr($value, 0, $pct);
        }
        return self::strictPack($value);
    }

    /**
     * Exactly one IP address, packed, or null: no surrounding blanks, brackets,
     * ports, zone ids, hostnames or zero-padded octets. IPv4-mapped IPv6 is
     * unmapped unless $unmap is false.
     */
    private static function strictPack(string $value, bool $unmap = true): ?string
    {
        if ($value === '' || $value !== trim($value) || str_contains($value, '%')) {
            return null;
        }
        // FILTER_VALIDATE_IP also refuses a zero-padded octet (ambiguous: octal
        // in some parsers), in an IPv4 address and in an IPv6 one's dotted tail.
        if (filter_var($value, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $packed = @inet_pton($value);
        if ($packed === false) {
            return null;
        }
        if ($unmap && strlen($packed) === 16 && str_starts_with($packed, str_repeat("\x00", 10) . "\xff\xff")) {
            return substr($packed, 12);
        }
        return $packed;
    }

    /**
     * Canonical text for a packed address: dotted IPv4, or IPv6 as lower-case
     * hextets with the longest run of two or more zero groups compressed (the
     * first such run on a tie), exactly as Python's ipaddress writes it.
     */
    private static function format(string $packed): string
    {
        if (strlen($packed) === 4) {
            return implode('.', array_map('ord', str_split($packed)));
        }
        $groups = array_map(static fn(string $pair): string => dechex(unpack('n', $pair)[1]), str_split($packed, 2));
        $bestStart = -1;
        $bestLength = 0;
        for ($i = 0; $i < 8; $i++) {
            if ($groups[$i] !== '0') {
                continue;
            }
            $length = 0;
            while ($i + $length < 8 && $groups[$i + $length] === '0') {
                $length++;
            }
            if ($length > $bestLength) {
                [$bestStart, $bestLength] = [$i, $length];
            }
            $i += $length;
        }
        if ($bestLength < 2) {
            return implode(':', $groups);
        }
        $head = implode(':', array_slice($groups, 0, $bestStart));
        $tail = implode(':', array_slice($groups, $bestStart + $bestLength));
        return $head . '::' . $tail;
    }

    /** Clear every bit past the first $bits. */
    private static function mask(string $packed, int $bits): string
    {
        $out = '';
        for ($i = 0, $n = strlen($packed); $i < $n; $i++) {
            $keep = max(0, min(8, $bits - $i * 8));
            $out .= chr(ord($packed[$i]) & ((0xFF << (8 - $keep)) & 0xFF));
        }
        return $out;
    }

    /**
     * Do the first $bits bits of two packed addresses agree?
     */
    private static function prefixMatches(string $candidate, string $network, int $bits): bool
    {
        $wholeBytes = intdiv($bits, 8);
        if ($wholeBytes > 0 && strncmp($candidate, $network, $wholeBytes) !== 0) {
            return false;
        }

        $remainder = $bits % 8;
        if ($remainder === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainder)) & 0xFF;
        return (ord($candidate[$wholeBytes]) & $mask) === (ord($network[$wholeBytes]) & $mask);
    }
}
