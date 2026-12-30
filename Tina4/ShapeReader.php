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
 * Reads outside data against a shape's declaration (ADR-0124): every field
 * converted by ShapeConvert, checked against its rules in the Validator's
 * words, every problem collected with its path. Shape::read() is the public
 * way in.
 */
final class ShapeReader
{
    /** A form sends "" for an input left blank: on these kinds it is the field left out. */
    private const BLANK_IS_LEFT_OUT = ['whole', 'number', 'date'];

    /**
     * Read data against a shape.
     *
     * @param string $class A concrete Shape subclass
     * @param mixed  $data  The outside data
     * @return Shape The clean data, an instance of $class
     * @throws ShapeError When the data does not fit, with every problem found
     * @throws \InvalidArgumentException When $class is abstract or its declaration is not one a shape can read
     */
    public static function read(string $class, mixed $data): Shape
    {
        $declaration = ShapeDeclaration::of($class);
        if ((new \ReflectionClass($class))->isAbstract()) {
            throw new \InvalidArgumentException("{$class} is abstract; read data with a shape class that extends it");
        }
        if ((is_array($data) || $data instanceof \stdClass) && self::tooDeep($data)) {
            throw new ShapeError([self::problem('data', 'must be at most ' . Shape::MAX_DEPTH . ' levels deep')]);
        }
        if (!self::isObject($data)) {
            throw new ShapeError([self::problem('data', 'must be an object')]);
        }
        $problems = [];
        $clean = self::readObject($class, $declaration, self::members($data), '', $problems);
        if ($problems !== []) {
            throw new ShapeError($problems);
        }
        return $clean;
    }

    /**
     * @param array{fields: array<string, array<string, mixed>>, refuseUnknown: bool} $declaration
     * @param array<int|string, mixed> $members
     * @param array<int, array{field: string, message: string}> $problems
     */
    private static function readObject(string $class, array $declaration, array $members, string $prefix, array &$problems): Shape
    {
        $values = [];
        foreach ($declaration['fields'] as $name => $field) {
            $path = $prefix === '' ? $name : "{$prefix}.{$name}";
            $values[$name] = !array_key_exists($name, $members) || self::leftBlank($field, $members[$name])
                ? self::leftOut($field, $path, $problems)
                : self::readValue($field, $members[$name], $path, $problems);
        }
        if ($declaration['refuseUnknown']) {
            self::refuseUnknown($declaration, $members, $prefix, $problems);
        }
        return Shape::withValues($class, $values);
    }

    /**
     * A field left out: its default, or null, and "is required" when it is.
     *
     * @param array<string, mixed> $field
     * @param array<int, array{field: string, message: string}> $problems
     */
    private static function leftOut(array $field, string $path, array &$problems): mixed
    {
        if ($field['default'] !== null) {
            return $field['default'];
        }
        if ($field['required']) {
            $problems[] = self::problem($path, 'is required');
        }
        return null;
    }

    /**
     * Each field the shape does not name, in the order received.
     *
     * @param array{fields: array<string, array<string, mixed>>, refuseUnknown: bool} $declaration
     * @param array<int|string, mixed> $members
     * @param array<int, array{field: string, message: string}> $problems
     */
    private static function refuseUnknown(array $declaration, array $members, string $prefix, array &$problems): void
    {
        foreach (array_keys($members) as $key) {
            if (!isset($declaration['fields'][(string)$key])) {
                $problems[] = self::problem($prefix === '' ? (string)$key : "{$prefix}.{$key}", 'is not allowed');
            }
        }
    }

    /**
     * One field's value as sent: null, or converted and checked.
     *
     * @param array<string, mixed> $field
     * @param array<int, array{field: string, message: string}> $problems
     */
    private static function readValue(array $field, mixed $value, string $path, array &$problems): mixed
    {
        if ($value === null) {
            if ($field['required']) {
                $problems[] = self::problem($path, 'is required');
            }
            return null;
        }
        return self::readItem($field, $value, $path, $problems);
    }

    /**
     * @param array<string, mixed> $field
     * @param array<int, array{field: string, message: string}> $problems
     */
    private static function readItem(array $field, mixed $value, string $path, array &$problems): mixed
    {
        if ($field['kind'] === 'shape') {
            if (!self::isObject($value)) {
                $problems[] = self::problem($path, 'must be an object');
                return null;
            }
            return self::readObject($field['of'], ShapeDeclaration::of($field['of']), self::members($value), $path, $problems);
        }
        if ($field['kind'] === 'list') {
            if (!is_array($value) || !array_is_list($value)) {
                $problems[] = self::problem($path, 'must be a list');
                return null;
            }
            $items = [];
            foreach ($value as $i => $item) {
                $items[] = self::readItem($field['of'], $item, "{$path}[{$i}]", $problems);
            }
            return $items;
        }
        return self::readScalar($field, $value, $path, $problems);
    }

    /**
     * @param array<string, mixed> $field
     * @param array<int, array{field: string, message: string}> $problems
     */
    private static function readScalar(array $field, mixed $value, string $path, array &$problems): mixed
    {
        [$ok, $converted] = match ($field['kind']) {
            'whole' => ShapeConvert::whole($value),
            'number' => ShapeConvert::number($value),
            'yesno' => ShapeConvert::yesno($value),
            'date' => ShapeConvert::date($value),
            default => ShapeConvert::text($value),
        };
        if (!$ok) {
            $problems[] = self::problem($path, $converted);
            return null;
        }
        foreach (self::ruleProblems($field, $converted) as $tail) {
            $problems[] = self::problem($path, $tail);
        }
        return $converted;
    }

    /**
     * The declared rules a converted value breaks, in the Validator's words
     * (feature 19): blank required text, lengths, the pattern, the bounds, the choices.
     *
     * @param array<string, mixed> $field
     * @return array<int, string> Message tails after the path
     */
    private static function ruleProblems(array $field, mixed $value): array
    {
        if ($field['required'] && $field['default'] === null && is_string($value) && trim($value) === '') {
            return ['is required'];
        }
        $tails = match (true) {
            is_string($value) => self::textProblems($field, $value),
            is_int($value) || is_float($value) => self::boundProblems($field, $value),
            default => [],
        };
        if ($field['choices'] !== null && !in_array($value, $field['choices'], true)) {
            $tails[] = 'must be one of ' . json_encode($field['choices'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        return $tails;
    }

    /**
     * @param array<string, mixed> $field
     * @return array<int, string>
     */
    private static function textProblems(array $field, string $value): array
    {
        $tails = [];
        $length = Str::length($value);
        if ($field['minLength'] !== null && $length < $field['minLength']) {
            $tails[] = "must be at least {$field['minLength']} characters";
        }
        if ($field['maxLength'] !== null && $length > $field['maxLength']) {
            $tails[] = "must be at most {$field['maxLength']} characters";
        }
        // The whole text must match the pattern, not a part of it (SHP-28).
        if ($field['pattern'] !== null && !RegexMatch::whole($field['pattern'], $value)) {
            $tails[] = 'does not match the required format';
        }
        return $tails;
    }

    /**
     * @param array<string, mixed> $field
     * @return array<int, string>
     */
    private static function boundProblems(array $field, int|float $value): array
    {
        $tails = [];
        if ($field['min'] !== null && $value < $field['min']) {
            $tails[] = "must be at least {$field['min']}";
        }
        if ($field['max'] !== null && $value > $field['max']) {
            $tails[] = "must be at most {$field['max']}";
        }
        return $tails;
    }

    /** @param array<string, mixed> $field */
    private static function leftBlank(array $field, mixed $value): bool
    {
        return $value === '' && in_array($field['kind'], self::BLANK_IS_LEFT_OUT, true);
    }

    /** An object the way json_encode() would write one: a stdClass or a non-list array. */
    private static function isObject(mixed $value): bool
    {
        return $value instanceof \stdClass || (is_array($value) && !array_is_list($value));
    }

    /** @return array<int|string, mixed> */
    private static function members(array|\stdClass $value): array
    {
        return $value instanceof \stdClass ? get_object_vars($value) : $value;
    }

    /**
     * True when a container sits more than Shape::MAX_DEPTH levels down ([] and
     * {} are one level). Iterative, so a hostile body cannot exhaust the stack
     * measuring itself.
     */
    private static function tooDeep(array|\stdClass $data): bool
    {
        $stack = [[$data, 1]];
        while ($stack !== []) {
            [$value, $depth] = array_pop($stack);
            if ($depth > Shape::MAX_DEPTH) {
                return true;
            }
            foreach (self::members($value) as $child) {
                if (is_array($child) || $child instanceof \stdClass) {
                    $stack[] = [$child, $depth + 1];
                }
            }
        }
        return false;
    }

    /** @return array{field: string, message: string} */
    private static function problem(string $path, string $tail): array
    {
        return ['field' => $path, 'message' => "{$path} {$tail}"];
    }
}
