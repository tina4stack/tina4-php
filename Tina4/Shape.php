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
 * A shape: what outside data should look like (ADR-0124, feature 143).
 *
 * A shape is a model with no table. It is declared with a `$fields` array, the
 * form the ORM's own constraint overlay takes, with the ORM's logical type
 * names, plus two kinds that live only here: `shape` (one nested shape) and
 * `list` (a list of a shape or of one scalar kind). Type hints are never read.
 *
 *     class LineIn extends \Tina4\Shape
 *     {
 *         public array $fields = [
 *             'product'  => ['type' => 'string', 'required' => true],
 *             'quantity' => ['type' => 'int', 'required' => true, 'min' => 1],
 *         ];
 *     }
 *
 *     class OrderIn extends \Tina4\Shape
 *     {
 *         public array $fields = [
 *             'customer' => ['type' => 'string', 'required' => true, 'maxLength' => 80],
 *             'lines'    => ['type' => 'list', 'of' => LineIn::class, 'required' => true],
 *             'tags'     => ['type' => 'list', 'of' => ['type' => 'string'], 'default' => []],
 *         ];
 *     }
 *
 *     $order = OrderIn::read($data);
 *     $order->lines[0]->quantity;     // 2, an int, always
 *     $order['lines'][0]['quantity']; // the same value
 *     $order->toArray();              // plain arrays
 *
 * read() returns an instance of the shape, every declared field converted, or
 * throws ShapeError whose $problems lists every problem found, each
 * `['field' => 'lines[0].quantity', 'message' => 'lines[0].quantity must be an integer']`.
 *
 * Types: `int` (a whole number), `float` and `decimal` (a number), `bool`
 * (yes/no), `datetime` (a DateTimeImmutable in UTC), `string` (text), `shape`
 * and `list`. A `json`, `point` or any other type is refused when the shape is
 * first read, so no field is ever left unchecked. Rules: `required`,
 * `default`, `minLength`/`min_length`, `maxLength`/`max_length`, `min`, `max`,
 * `pattern` (a full PCRE pattern with delimiters) and `choices`. Set
 * `public bool $refuseUnknown = true;` to report a field the shape does not
 * name ("is_admin is not allowed") instead of dropping it; nested shapes keep
 * their own setting.
 *
 * A PHP value is read the way json_encode() would write it: a list array is a
 * list, any other array or a stdClass is an object, and an empty array is an
 * empty list. Decode JSON without the associative flag (json_decode($text))
 * so that {} stays an object; a route with ->accepts() does this itself.
 *
 * The conversion rules are the fixture's table and live in ShapeConvert.
 */
abstract class Shape implements \ArrayAccess, \JsonSerializable
{
    /** Data nested deeper than this is refused before any field is read. */
    public const MAX_DEPTH = 32;

    /** A form sends "" for an input left blank: on these kinds it is the field left out. */
    private const BLANK_IS_LEFT_OUT = ['whole', 'number', 'date'];

    private const KINDS = [
        'int' => 'whole',
        'float' => 'number',
        'decimal' => 'number',
        'bool' => 'yesno',
        'datetime' => 'date',
        'string' => 'text',
        'shape' => 'shape',
        'list' => 'list',
    ];

    private const RULES = [
        'type', 'required', 'default', 'minLength', 'min_length', 'maxLength', 'max_length',
        'min', 'max', 'pattern', 'choices', 'of',
    ];

    /**
     * The shape's fields, in the order problems are reported.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $fields = [];

    /** Report a field this shape does not name instead of dropping it quietly. */
    public bool $refuseUnknown = false;

    /** @var array<string, mixed> The clean values, by field name */
    private array $values = [];

    /** @var array<class-string, array{fields: array<string, array<string, mixed>>, refuseUnknown: bool}> */
    private static array $declarations = [];

    /**
     * Read data against this shape.
     *
     * @param mixed $data The outside data: an object (a stdClass or a non-list array)
     * @return static The clean data, every declared field converted to its kind
     * @throws ShapeError When the data does not fit, with every problem found
     * @throws \InvalidArgumentException When the shape's own declaration is not one a shape can read
     */
    public static function read(mixed $data): static
    {
        $declaration = self::declaration(static::class);
        if ((new \ReflectionClass(static::class))->isAbstract()) {
            throw new \InvalidArgumentException(static::class . ' is abstract; read data with a shape class that extends it');
        }
        if ((is_array($data) || $data instanceof \stdClass) && self::tooDeep($data)) {
            throw new ShapeError([self::problem('data', 'must be at most ' . self::MAX_DEPTH . ' levels deep')]);
        }
        if (!self::isObject($data)) {
            throw new ShapeError([self::problem('data', 'must be an object')]);
        }
        $problems = [];
        $clean = self::readObject(static::class, $declaration, self::members($data), '', $problems);
        if ($problems !== []) {
            throw new ShapeError($problems);
        }
        return $clean;
    }

    /**
     * A shape class's declaration, checked and normalised once per class.
     *
     * Each field comes back with its `kind` (whole, number, yesno, date, text,
     * shape or list) and every rule it declares; Swagger and the router read it.
     *
     * @param string $class A Shape subclass
     * @return array{fields: array<string, array<string, mixed>>, refuseUnknown: bool}
     * @throws \InvalidArgumentException When $class is not a Shape subclass, or a field
     *         names a type or a rule a shape cannot read
     */
    public static function declaration(string $class): array
    {
        if (isset(self::$declarations[$class])) {
            return self::$declarations[$class];
        }
        if (!is_subclass_of($class, self::class)) {
            throw new \InvalidArgumentException("a shape must be a class that extends Tina4\\Shape, not {$class}");
        }
        $reflection = new \ReflectionClass($class);
        $defaults = $reflection->getDefaultProperties();
        // A shape extends the fields of the shape it extends: the parent's come
        // first, and a field declared again keeps its place with the new rules.
        $parent = $reflection->getParentClass();
        $fields = $parent !== false && $parent->getName() !== self::class
            ? self::declaration($parent->getName())['fields']
            : [];
        foreach ((array)($defaults['fields'] ?? []) as $name => $rules) {
            if (!is_string($name) || $name === '') {
                throw new \InvalidArgumentException("{$class}: a field name must be a non-empty string");
            }
            $fields[$name] = self::normaliseField($rules, "{$class}::\$fields['{$name}']");
        }
        return self::$declarations[$class] = [
            'fields' => $fields,
            'refuseUnknown' => ($defaults['refuseUnknown'] ?? false) === true,
        ];
    }

    /**
     * The clean data as plain arrays: nested shapes become arrays, lists stay
     * lists, dates stay DateTimeImmutable.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_map(self::plain(...), $this->values);
    }

    /**
     * The clean data for json_encode() and a Tina4 response (dates there are ISO 8601).
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * One declared field's clean value.
     *
     * @param string $name The field name
     * @return mixed The value
     * @throws \OutOfRangeException When the shape declares no such field
     */
    public function __get(string $name): mixed
    {
        if (!array_key_exists($name, $this->values)) {
            throw new \OutOfRangeException(static::class . " has no field '{$name}'");
        }
        return $this->values[$name];
    }

    /**
     * Whether a declared field holds a value other than null.
     *
     * @param string $name The field name
     * @return bool
     */
    public function __isset(string $name): bool
    {
        return isset($this->values[$name]);
    }

    /**
     * Clean data is read-only.
     *
     * @param string $name  The field name
     * @param mixed  $value The value
     * @throws \LogicException Always
     */
    public function __set(string $name, mixed $value): void
    {
        throw new \LogicException(static::class . ' is clean data and is read-only; build a new array from toArray()');
    }

    /**
     * Whether a declared field holds a value other than null.
     *
     * @param mixed $offset The field name
     * @return bool
     */
    public function offsetExists(mixed $offset): bool
    {
        return isset($this->values[$offset]);
    }

    /**
     * One declared field's clean value.
     *
     * @param mixed $offset The field name
     * @return mixed The value
     * @throws \OutOfRangeException When the shape declares no such field
     */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->__get((string)$offset);
    }

    /**
     * Clean data is read-only.
     *
     * @param mixed $offset The field name
     * @param mixed $value  The value
     * @throws \LogicException Always
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->__set((string)$offset, $value);
    }

    /**
     * Clean data is read-only.
     *
     * @param mixed $offset The field name
     * @throws \LogicException Always
     */
    public function offsetUnset(mixed $offset): void
    {
        $this->__set((string)$offset, null);
    }

    // ── declaring ───────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     * @throws \InvalidArgumentException When the field is not one a shape can read
     */
    private static function normaliseField(mixed $rules, string $where): array
    {
        if (!is_array($rules)) {
            throw new \InvalidArgumentException("{$where} must be an array of rules such as ['type' => 'int']");
        }
        foreach (array_keys($rules) as $rule) {
            if (!in_array($rule, self::RULES, true)) {
                throw new \InvalidArgumentException("{$where}: '{$rule}' isn't a rule a shape reads; use "
                    . implode(', ', self::RULES));
            }
        }
        $type = $rules['type'] ?? null;
        if (!is_string($type) || !isset(self::KINDS[$type])) {
            $named = is_string($type) ? "a '{$type}' field" : 'a field with no type';
            throw new \InvalidArgumentException("{$where}: {$named} can't be read from outside data; use "
                . "int, float, decimal, bool, datetime, string, shape or list");
        }
        $kind = self::KINDS[$type];
        if (array_key_exists('required', $rules) && !is_bool($rules['required'])) {
            throw new \InvalidArgumentException("{$where}: required must be true or false");
        }
        $field = [
            'kind' => $kind,
            'type' => $type,
            'required' => ($rules['required'] ?? false) === true,
            'default' => $rules['default'] ?? null,
        ];
        if ($kind === 'shape' || $kind === 'list') {
            foreach (array_keys($rules) as $rule) {
                if (!in_array($rule, ['type', 'required', 'default', 'of'], true)) {
                    throw new \InvalidArgumentException("{$where}: a {$type} field takes no '{$rule}'");
                }
            }
            if ($kind === 'shape' && $field['default'] !== null) {
                throw new \InvalidArgumentException("{$where}: a shape field takes no default");
            }
            $of = $rules['of'] ?? null;
            if (is_string($of) && is_subclass_of($of, self::class) && !(new \ReflectionClass($of))->isAbstract()) {
                $field['of'] = $kind === 'shape' ? $of : ['kind' => 'shape', 'type' => 'shape', 'required' => false, 'default' => null, 'of' => $of];
            } elseif ($kind === 'list' && is_array($of)) {
                $field['of'] = self::normaliseField($of, "{$where} items");
            } else {
                throw new \InvalidArgumentException($kind === 'shape'
                    ? "{$where}: 'of' must name a Shape class"
                    : "{$where}: 'of' must name a Shape class or be a field such as ['type' => 'string']");
            }
            return $field;
        }
        if (array_key_exists('of', $rules)) {
            throw new \InvalidArgumentException("{$where}: only a shape or a list field takes 'of'");
        }
        $minLength = $rules['minLength'] ?? $rules['min_length'] ?? null;
        $maxLength = $rules['maxLength'] ?? $rules['max_length'] ?? null;
        foreach (['minLength' => $minLength, 'maxLength' => $maxLength] as $rule => $limit) {
            if ($limit !== null && (!is_int($limit) || $limit < 0)) {
                throw new \InvalidArgumentException("{$where}: {$rule} must be a whole number of 0 or more");
            }
        }
        foreach (['min', 'max'] as $rule) {
            $limit = $rules[$rule] ?? null;
            if ($limit !== null && !is_int($limit) && !is_float($limit)) {
                throw new \InvalidArgumentException("{$where}: {$rule} must be a number");
            }
        }
        $pattern = $rules['pattern'] ?? null;
        if ($pattern !== null && (!is_string($pattern) || @preg_match($pattern, '') === false)) {
            throw new \InvalidArgumentException("{$where}: pattern must be a full PCRE pattern with delimiters, such as '/^[A-Z]+$/'");
        }
        $choices = $rules['choices'] ?? null;
        if ($choices !== null && (!is_array($choices) || !array_is_list($choices))) {
            throw new \InvalidArgumentException("{$where}: choices must be a list");
        }
        return $field + [
            'minLength' => $minLength,
            'maxLength' => $maxLength,
            'min' => $rules['min'] ?? null,
            'max' => $rules['max'] ?? null,
            'pattern' => $pattern,
            'choices' => $choices,
        ];
    }

    // ── reading ─────────────────────────────────────────────────────────

    /**
     * @param array{fields: array<string, array<string, mixed>>, refuseUnknown: bool} $declaration
     * @param array<int|string, mixed> $members
     * @param array<int, array{field: string, message: string}> $problems
     */
    private static function readObject(string $class, array $declaration, array $members, string $prefix, array &$problems): self
    {
        /** @var self $shape */
        $shape = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $values = [];
        foreach ($declaration['fields'] as $name => $field) {
            $path = $prefix === '' ? $name : "{$prefix}.{$name}";
            if (!array_key_exists($name, $members) || self::leftBlank($field, $members[$name])) {
                if ($field['default'] !== null) {
                    $values[$name] = $field['default'];
                    continue;
                }
                if ($field['required']) {
                    $problems[] = self::problem($path, 'is required');
                }
                $values[$name] = null;
                continue;
            }
            $values[$name] = self::readValue($field, $members[$name], $path, $problems);
        }
        if ($declaration['refuseUnknown']) {
            foreach (array_keys($members) as $key) {
                if (!isset($declaration['fields'][(string)$key])) {
                    $problems[] = self::problem($prefix === '' ? (string)$key : "{$prefix}.{$key}", 'is not allowed');
                }
            }
        }
        $shape->values = $values;
        return $shape;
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
            return self::readObject($field['of'], self::declaration($field['of']), self::members($value), $path, $problems);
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
        $tails = [];
        if (is_string($value)) {
            $length = Str::length($value);
            if ($field['minLength'] !== null && $length < $field['minLength']) {
                $tails[] = "must be at least {$field['minLength']} characters";
            }
            if ($field['maxLength'] !== null && $length > $field['maxLength']) {
                $tails[] = "must be at most {$field['maxLength']} characters";
            }
            if ($field['pattern'] !== null && preg_match($field['pattern'], $value) !== 1) {
                $tails[] = 'does not match the required format';
            }
        }
        if (is_int($value) || is_float($value)) {
            if ($field['min'] !== null && $value < $field['min']) {
                $tails[] = "must be at least {$field['min']}";
            }
            if ($field['max'] !== null && $value > $field['max']) {
                $tails[] = "must be at most {$field['max']}";
            }
        }
        if ($field['choices'] !== null && !in_array($value, $field['choices'], true)) {
            $tails[] = 'must be one of ' . json_encode($field['choices'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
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
     * True when a container sits more than MAX_DEPTH levels down ([] and {} are
     * one level). Iterative, so a hostile body cannot exhaust the stack
     * measuring itself.
     */
    private static function tooDeep(array|\stdClass $data): bool
    {
        $stack = [[$data, 1]];
        while ($stack !== []) {
            [$value, $depth] = array_pop($stack);
            if ($depth > self::MAX_DEPTH) {
                return true;
            }
            foreach (($value instanceof \stdClass ? get_object_vars($value) : $value) as $child) {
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

    private static function plain(mixed $value): mixed
    {
        if ($value instanceof self) {
            return $value->toArray();
        }
        if (is_array($value)) {
            return array_map(self::plain(...), $value);
        }
        return $value;
    }
}
