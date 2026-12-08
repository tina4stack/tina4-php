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
 * Strict, compact JSON for a response (ADR-0050).
 *
 * One conversion for every helper, the handler's automatic return and the
 * ORM's toJson(), so a value gives one answer whichever way it goes out:
 *
 *   - compact UTF-8, direct Unicode, the slash unescaped, insertion order kept;
 *   - NaN, an infinity, an integer outside +/-(2^53-1), a cycle, a string that
 *     is not UTF-8 and an unsupported object raise ResponseSerializationError
 *     with a bounded path such as `$.users[2].balance` - nothing is stringified;
 *   - ResponseData (ORM models, DatabaseResult, ModelCollection, application
 *     classes), JsonSerializable and toDict() are normalised and recursed;
 *   - a DateTimeInterface is ISO 8601 (see isoDateTime()), Bytes is base64 and
 *     BcMath\Number is its exact decimal string;
 *   - a backed enum is its value;
 *   - a stdClass is a map; an array is a list when its keys are 0..n-1.
 */
final class ResponseJson
{
    /** JavaScript's Number.MAX_SAFE_INTEGER: the largest integer every client reads exactly. */
    public const SAFE_INTEGER_MAX = 9007199254740991;

    /** Nesting deeper than this is refused rather than recursed. */
    public const MAX_DEPTH = 512;

    private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR;

    /** @var array<int, true> object ids on the current path */
    private array $objects = [];

    /** @var array<string, string> reference ids on the current path => where each was first seen */
    private array $references = [];

    /**
     * Encode a value as strict, compact JSON.
     *
     * @param mixed $value Any value the rules above accept
     * @return string The JSON text
     * @throws ResponseSerializationError When the value cannot be represented
     */
    public static function encode(mixed $value): string
    {
        $normalised = self::normalise($value);
        try {
            return json_encode($normalised, self::FLAGS);
        } catch (\JsonException $e) {
            throw new ResponseSerializationError('Unencodable value (' . $e->getMessage() . ')', '$');
        }
    }

    /**
     * Normalise a value to plain arrays, stdClass maps and scalars.
     *
     * @param mixed $value Any value the rules above accept
     * @return mixed The value json_encode() writes without converting anything
     * @throws ResponseSerializationError When the value cannot be represented
     */
    public static function normalise(mixed $value): mixed
    {
        return (new self())->value($value, '$', 0);
    }

    /**
     * ISO 8601 for a date-time: a `T` between date and time, the fraction only
     * when it is non-zero (trailing zeros trimmed), `Z` for a zero offset and
     * `+hh:mm` otherwise. A PHP DateTime always carries a zone, so it always
     * carries an offset.
     *
     * @param \DateTimeInterface $at The instant
     * @return string e.g. `2026-12-08T10:00:00.25Z`
     */
    public static function isoDateTime(\DateTimeInterface $at): string
    {
        $fraction = rtrim($at->format('u'), '0');
        $offset = $at->getOffset() === 0 ? 'Z' : $at->format('P');
        return $at->format('Y-m-d\TH:i:s') . ($fraction === '' ? '' : '.' . $fraction) . $offset;
    }

    private function value(mixed $value, string $path, int $depth): mixed
    {
        if ($value === null || is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            return self::text($value, $path);
        }
        if (is_int($value)) {
            return self::integer($value, $path);
        }
        if (is_float($value)) {
            return self::number($value, $path);
        }
        if ($depth >= self::MAX_DEPTH) {
            throw new ResponseSerializationError('Nesting deeper than ' . self::MAX_DEPTH, $path);
        }
        return is_array($value) ? $this->arrayValue($value, $path, $depth) : $this->objectValue($value, $path, $depth);
    }

    private static function text(string $value, string $path): string
    {
        if (preg_match('//u', $value) !== 1) {
            throw new ResponseSerializationError('A string that is not UTF-8 text (wrap binary data in Tina4\\Bytes)', $path);
        }
        return $value;
    }

    private static function integer(int $value, string $path): int
    {
        if ($value > self::SAFE_INTEGER_MAX || $value < -self::SAFE_INTEGER_MAX) {
            throw new ResponseSerializationError('An integer outside +/-(2^53-1) (send it as a string)', $path);
        }
        return $value;
    }

    private static function number(float $value, string $path): float
    {
        if (!is_finite($value)) {
            throw new ResponseSerializationError('A non-finite number (NaN or an infinity)', $path);
        }
        return $value;
    }

    /** @param array<int|string, mixed> $value */
    private function arrayValue(array $value, string $path, int $depth): array
    {
        $isList = array_is_list($value);
        $out = [];
        foreach ($value as $key => $item) {
            $itemPath = $isList ? "{$path}[{$key}]" : self::memberPath($path, (string)$key);
            if (is_string($key)) {
                self::text($key, $itemPath);
            }
            $refId = is_array($item) ? self::referenceId($value, $key) : null;
            $out[$key] = $refId === null
                ? $this->value($item, $itemPath, $depth + 1)
                : $this->referenced($refId, $item, $itemPath, $depth);
        }
        return $out;
    }

    /** A referenced array element: a cycle when the same reference is already on the path. */
    private function referenced(string $refId, array $item, string $path, int $depth): mixed
    {
        if (isset($this->references[$refId])) {
            throw new ResponseSerializationError('A cycle', $this->references[$refId]);
        }
        $this->references[$refId] = $path;
        try {
            return $this->value($item, $path, $depth + 1);
        } finally {
            unset($this->references[$refId]);
        }
    }

    /** @param array<int|string, mixed> $array */
    private static function referenceId(array $array, int|string $key): ?string
    {
        return \ReflectionReference::fromArrayElement($array, $key)?->getId();
    }

    private function objectValue(object $value, string $path, int $depth): mixed
    {
        $id = spl_object_id($value);
        if (isset($this->objects[$id])) {
            throw new ResponseSerializationError('A cycle', $path);
        }
        $this->objects[$id] = true;
        try {
            return $this->convertObject($value, $path, $depth);
        } finally {
            unset($this->objects[$id]);
        }
    }

    private function convertObject(object $value, string $path, int $depth): mixed
    {
        $leaf = self::leafObject($value);
        if ($leaf !== null) {
            return $leaf;
        }
        if ($value instanceof \stdClass) {
            return $this->mapObject($value, $path, $depth);
        }
        if ($value instanceof \BackedEnum) {
            return $this->value($value->value, $path, $depth + 1);
        }
        return $this->value($this->protocolValue($value, $path), $path, $depth + 1);
    }

    /** An object whose JSON form is one string, or null when it is not one of those. */
    private static function leafObject(object $value): ?string
    {
        return match (true) {
            $value instanceof \DateTimeInterface => self::isoDateTime($value),
            $value instanceof Bytes => base64_encode($value->bytes),
            $value instanceof \BcMath\Number => (string)$value,
            default => null,
        };
    }

    /** The value an object's documented protocol produces, to be recursed. */
    private function protocolValue(object $value, string $path): mixed
    {
        if ($value instanceof ResponseData) {
            return $value->toResponseData();
        }
        if ($value instanceof \JsonSerializable) {
            return $value->jsonSerialize();
        }
        if (method_exists($value, 'toDict')) {
            return $value->toDict();
        }
        throw new ResponseSerializationError('An unsupported value of type ' . get_debug_type($value), $path);
    }

    private function mapObject(\stdClass $value, string $path, int $depth): \stdClass
    {
        $out = new \stdClass();
        foreach (get_object_vars($value) as $key => $item) {
            $out->{$key} = $this->value($item, self::memberPath($path, (string)$key), $depth + 1);
        }
        return $out;
    }

    /** `$.name` for a plain key, `$["odd key"]` otherwise; a long key is cut so the path stays bounded. */
    private static function memberPath(string $path, string $key): string
    {
        $key = substr($key, 0, 64);
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $key) === 1
            ? "{$path}.{$key}"
            : $path . '[' . json_encode($key, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . ']';
    }
}
