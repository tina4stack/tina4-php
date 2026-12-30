<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * The shapes of shapes_contract.json (feature 143), declared with the real
 * PHP API: a `$fields` array of the ORM's logical types. ShapesContractTest
 * reads them in-process and requires this file from the route file of the
 * real server it boots, so the reader and the wire use one declaration.
 * ShapesContractTest also checks them against the fixture field for field.
 */

namespace ShapesContract;

use Tina4\Shape;

class LineIn extends Shape
{
    public array $fields = [
        'product' => ['type' => 'string', 'required' => true],
        'quantity' => ['type' => 'int', 'required' => true, 'min' => 1],
        'price' => ['type' => 'float', 'min' => 0],
        'gift' => ['type' => 'bool', 'default' => false],
    ];
}

class AddressIn extends Shape
{
    public array $fields = [
        'street' => ['type' => 'string', 'required' => true],
        'city' => ['type' => 'string', 'required' => true],
    ];
}

class OrderIn extends Shape
{
    public array $fields = [
        'customer' => ['type' => 'string', 'required' => true, 'maxLength' => 80],
        'placed' => ['type' => 'datetime'],
        'lines' => ['type' => 'list', 'of' => LineIn::class, 'required' => true],
        'tags' => ['type' => 'list', 'of' => ['type' => 'string'], 'default' => []],
        'address' => ['type' => 'shape', 'of' => AddressIn::class],
        'note' => ['type' => 'string'],
        'priority' => ['type' => 'int', 'default' => 3, 'choices' => [1, 2, 3, 4, 5]],
    ];
}

class StrictIn extends Shape
{
    public bool $refuseUnknown = true;

    public array $fields = [
        'name' => ['type' => 'string', 'required' => true],
        'address' => ['type' => 'shape', 'of' => AddressIn::class],
    ];
}

class RulesIn extends Shape
{
    public array $fields = [
        'code' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 5, 'pattern' => '/^[A-Z]+$/'],
        'size' => ['type' => 'int', 'min' => 1, 'max' => 10],
        'colour' => ['type' => 'string', 'choices' => ['red', 'green']],
    ];
}

class CharsIn extends Shape
{
    public array $fields = [
        'word' => ['type' => 'string', 'maxLength' => 4],
    ];
}

class PatternIn extends Shape
{
    public array $fields = [
        'code' => ['type' => 'string', 'pattern' => '/AB|CD/'],
    ];
}

class DeepIn extends Shape
{
    public array $fields = [
        'name' => ['type' => 'string'],
    ];
}

class FormIn extends Shape
{
    public array $fields = [
        'count' => ['type' => 'int'],
        'price' => ['type' => 'float'],
        'due' => ['type' => 'datetime'],
        'size' => ['type' => 'int', 'default' => 3],
        'label' => ['type' => 'string'],
    ];
}

class FormRequiredIn extends Shape
{
    public array $fields = [
        'count' => ['type' => 'int', 'required' => true],
        'price' => ['type' => 'float', 'required' => true],
        'due' => ['type' => 'datetime', 'required' => true],
    ];
}

class ValueWhole extends Shape
{
    public array $fields = ['value' => ['type' => 'int']];
}

class ValueNumber extends Shape
{
    public array $fields = ['value' => ['type' => 'float']];
}

class ValueYesNo extends Shape
{
    public array $fields = ['value' => ['type' => 'bool']];
}

class ValueDate extends Shape
{
    public array $fields = ['value' => ['type' => 'datetime']];
}

class ValueText extends Shape
{
    public array $fields = ['value' => ['type' => 'string']];
}

// ── not in the fixture: the PHP suite's own cases ─────────────────────

class Counts extends Shape
{
    public array $fields = ['counts' => ['type' => 'list', 'of' => ['type' => 'int']]];
}

class Named extends Shape
{
    public array $fields = ['name' => ['type' => 'string', 'required' => true]];
}

abstract class AbstractNamed extends Shape
{
    public array $fields = ['name' => ['type' => 'string', 'required' => true]];
}

class Person extends Named
{
    public array $fields = ['age' => ['type' => 'int']];
}

class BadJson extends Shape
{
    public array $fields = ['payload' => ['type' => 'json']];
}

class BadPoint extends Shape
{
    public array $fields = ['where' => ['type' => 'point']];
}

class BadNoType extends Shape
{
    public array $fields = ['age' => ['min' => 1]];
}

class BadRule extends Shape
{
    public array $fields = ['name' => ['type' => 'string', 'maxlength' => 5]];
}

class BadListOf extends Shape
{
    public array $fields = ['lines' => ['type' => 'list', 'of' => \stdClass::class]];
}

class BadListRule extends Shape
{
    public array $fields = ['lines' => ['type' => 'list', 'of' => LineIn::class, 'min' => 1]];
}

/**
 * The fixture's canonical form of clean data, for comparison only. It checks
 * the native type as well as the value: a whole number that comes back as a
 * float, or a yes/no that comes back as text, throws.
 *
 * @param mixed                     $value The clean value
 * @param array<string, mixed>|null $field Its normalised field, from Shape::declaration()
 * @return mixed The canonical value
 * @throws \UnexpectedValueException When the native type is not the field's kind
 */
function canonical(mixed $value, ?array $field = null): mixed
{
    if ($value instanceof Shape) {
        $out = [];
        foreach (Shape::declaration($value::class)['fields'] as $name => $declared) {
            $out[$name] = canonical($value[$name], $declared);
        }
        return $out;
    }
    if ($value === null) {
        return null;
    }
    $kind = $field['kind'] ?? null;
    $wrong = static fn(string $want) => new \UnexpectedValueException(
        "{$kind} came back as " . get_debug_type($value) . ", not {$want}: " . var_export($value, true)
    );
    switch ($kind) {
        case 'list':
            if (!is_array($value) || !array_is_list($value)) {
                throw $wrong('a list');
            }
            return array_map(static fn($item) => canonical($item, $field['of']), $value);
        case 'shape':
            throw $wrong('a shape');
        case 'whole':
            if (!is_int($value)) {
                throw $wrong('int');
            }
            return $value;
        case 'number':
            if (!is_float($value)) {
                throw $wrong('float');
            }
            return $value;
        case 'yesno':
            if (!is_bool($value)) {
                throw $wrong('bool');
            }
            return $value;
        case 'text':
            if (!is_string($value)) {
                throw $wrong('string');
            }
            return $value;
        case 'date':
            if (!$value instanceof \DateTimeImmutable || $value->getOffset() !== 0) {
                throw $wrong('a DateTimeImmutable in UTC');
            }
            return $value->format('Y-m-d\TH:i:s.') . substr($value->format('u'), 0, 3) . 'Z';
    }
    throw new \UnexpectedValueException('no field for ' . var_export($value, true));
}
