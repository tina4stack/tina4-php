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
 * first used, so no field is ever left unchecked. Rules: `required`,
 * `default`, `minLength`/`min_length`, `maxLength`/`max_length`, `min`, `max`,
 * `pattern` (a full PCRE pattern with delimiters) and `choices`. Set
 * `public bool $refuseUnknown = true;` to report a field the shape does not
 * name ("is_admin is not allowed") instead of dropping it; nested shapes keep
 * their own setting. A shape that extends another adds to its fields.
 *
 * A PHP value is read the way json_encode() would write it: a list array is a
 * list, any other array or a stdClass is an object, and an empty array is an
 * empty list. Decode JSON without the associative flag (json_decode($text))
 * so that {} stays an object; a route with ->accepts() does this itself.
 *
 * The conversion rules are the fixture's table and live in ShapeConvert; the
 * declaration is checked by ShapeDeclaration and the data read by ShapeReader.
 */
abstract class Shape implements \ArrayAccess, \JsonSerializable
{
    /** Data nested deeper than this is refused before any field is read. */
    public const MAX_DEPTH = 32;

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

    /**
     * Read data against this shape.
     *
     * @param mixed $data The outside data: an object (a stdClass or a non-list array)
     * @return static The clean data, every declared field converted to its kind
     * @throws ShapeError When the data does not fit, with every problem found
     * @throws \InvalidArgumentException When the shape is abstract, or its own declaration
     *         is not one a shape can read
     */
    public static function read(mixed $data): static
    {
        return ShapeReader::read(static::class, $data);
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
        return ShapeDeclaration::of($class);
    }

    /**
     * Build an instance holding clean values; the reader's way in.
     *
     * @internal ShapeReader calls this once the values are converted and checked
     * @param string               $class  A concrete Shape subclass
     * @param array<string, mixed> $values The clean values, by field name
     * @return self
     */
    public static function withValues(string $class, array $values): self
    {
        /** @var self $shape */
        $shape = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $shape->values = $values;
        return $shape;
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
