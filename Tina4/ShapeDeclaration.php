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
 * Checks a shape's `$fields` declaration once per class and normalises it
 * (ADR-0124). A type or a rule a shape cannot read is refused here, so no
 * field is ever left unchecked. Shape::declaration() is the public way in.
 */
final class ShapeDeclaration
{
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

    private const CONTAINER_RULES = ['type', 'required', 'default', 'of'];

    /** @var array<string, array{fields: array<string, array<string, mixed>>, refuseUnknown: bool}> */
    private static array $declarations = [];

    /**
     * A shape class's declaration, checked and normalised once per class.
     *
     * @param string $class A Shape subclass
     * @return array{fields: array<string, array<string, mixed>>, refuseUnknown: bool}
     * @throws \InvalidArgumentException When $class is not a Shape subclass, or a field
     *         names a type or a rule a shape cannot read
     */
    public static function of(string $class): array
    {
        return self::$declarations[$class] ??= self::build($class);
    }

    /**
     * @return array{fields: array<string, array<string, mixed>>, refuseUnknown: bool}
     * @throws \InvalidArgumentException
     */
    private static function build(string $class): array
    {
        if (!is_subclass_of($class, Shape::class)) {
            throw new \InvalidArgumentException("a shape must be a class that extends Tina4\\Shape, not {$class}");
        }
        $reflection = new \ReflectionClass($class);
        $defaults = $reflection->getDefaultProperties();
        // A shape extends the fields of the shape it extends: the parent's come
        // first, and a field declared again keeps its place with the new rules.
        $parent = $reflection->getParentClass();
        $fields = $parent !== false && $parent->getName() !== Shape::class
            ? self::of($parent->getName())['fields']
            : [];
        foreach ((array)($defaults['fields'] ?? []) as $name => $rules) {
            if (!is_string($name) || $name === '') {
                throw new \InvalidArgumentException("{$class}: a field name must be a non-empty string");
            }
            $fields[$name] = self::field($rules, "{$class}::\$fields['{$name}']");
        }
        return ['fields' => $fields, 'refuseUnknown' => ($defaults['refuseUnknown'] ?? false) === true];
    }

    /**
     * One field's rules, checked and normalised.
     *
     * @return array<string, mixed>
     * @throws \InvalidArgumentException
     */
    private static function field(mixed $rules, string $where): array
    {
        if (!is_array($rules)) {
            throw new \InvalidArgumentException("{$where} must be an array of rules such as ['type' => 'int']");
        }
        self::onlyRules($rules, self::RULES, $where, "isn't a rule a shape reads; use " . implode(', ', self::RULES));
        $kind = self::kind($rules, $where);
        if (array_key_exists('required', $rules) && !is_bool($rules['required'])) {
            throw new \InvalidArgumentException("{$where}: required must be true or false");
        }
        $field = [
            'kind' => $kind,
            'type' => $rules['type'],
            'required' => ($rules['required'] ?? false) === true,
            'default' => $rules['default'] ?? null,
        ];
        return $kind === 'shape' || $kind === 'list'
            ? self::container($field, $rules, $where)
            : self::scalar($field, $rules, $where);
    }

    /**
     * @param array<int|string, mixed> $rules
     * @param array<int, string>       $allowed
     * @throws \InvalidArgumentException
     */
    private static function onlyRules(array $rules, array $allowed, string $where, string $why): void
    {
        foreach (array_keys($rules) as $rule) {
            if (!in_array($rule, $allowed, true)) {
                throw new \InvalidArgumentException("{$where}: '{$rule}' {$why}");
            }
        }
    }

    /**
     * @param array<string, mixed> $rules
     * @throws \InvalidArgumentException
     */
    private static function kind(array $rules, string $where): string
    {
        $type = $rules['type'] ?? null;
        if (is_string($type) && isset(self::KINDS[$type])) {
            return self::KINDS[$type];
        }
        $named = is_string($type) ? "a '{$type}' field" : 'a field with no type';
        throw new \InvalidArgumentException("{$where}: {$named} can't be read from outside data; use "
            . 'int, float, decimal, bool, datetime, string, shape or list');
    }

    /**
     * A shape or a list field: what it holds.
     *
     * @param array<string, mixed> $field
     * @param array<string, mixed> $rules
     * @return array<string, mixed>
     * @throws \InvalidArgumentException
     */
    private static function container(array $field, array $rules, string $where): array
    {
        self::onlyRules($rules, self::CONTAINER_RULES, $where, "isn't taken by a {$field['type']} field");
        if ($field['kind'] === 'shape' && $field['default'] !== null) {
            throw new \InvalidArgumentException("{$where}: a shape field takes no default");
        }
        $of = $rules['of'] ?? null;
        if (self::isConcreteShape($of)) {
            $field['of'] = $field['kind'] === 'shape'
                ? $of
                : ['kind' => 'shape', 'type' => 'shape', 'required' => false, 'default' => null, 'of' => $of];
            return $field;
        }
        if ($field['kind'] === 'list' && is_array($of)) {
            $field['of'] = self::field($of, "{$where} items");
            return $field;
        }
        throw new \InvalidArgumentException($field['kind'] === 'shape'
            ? "{$where}: 'of' must name a Shape class"
            : "{$where}: 'of' must name a Shape class or be a field such as ['type' => 'string']");
    }

    private static function isConcreteShape(mixed $of): bool
    {
        return is_string($of) && is_subclass_of($of, Shape::class) && !(new \ReflectionClass($of))->isAbstract();
    }

    /**
     * A whole number, number, yes/no, date or text field: its rules.
     *
     * @param array<string, mixed> $field
     * @param array<string, mixed> $rules
     * @return array<string, mixed>
     * @throws \InvalidArgumentException
     */
    private static function scalar(array $field, array $rules, string $where): array
    {
        if (array_key_exists('of', $rules)) {
            throw new \InvalidArgumentException("{$where}: only a shape or a list field takes 'of'");
        }
        $field['minLength'] = self::length($rules['minLength'] ?? $rules['min_length'] ?? null, 'minLength', $where);
        $field['maxLength'] = self::length($rules['maxLength'] ?? $rules['max_length'] ?? null, 'maxLength', $where);
        $field['min'] = self::bound($rules['min'] ?? null, 'min', $where);
        $field['max'] = self::bound($rules['max'] ?? null, 'max', $where);
        $field['pattern'] = self::pattern($rules['pattern'] ?? null, $where);
        $field['choices'] = self::choices($rules['choices'] ?? null, $where);
        return $field;
    }

    /** @throws \InvalidArgumentException */
    private static function length(mixed $limit, string $rule, string $where): ?int
    {
        if ($limit !== null && (!is_int($limit) || $limit < 0)) {
            throw new \InvalidArgumentException("{$where}: {$rule} must be a whole number of 0 or more");
        }
        return $limit;
    }

    /** @throws \InvalidArgumentException */
    private static function bound(mixed $limit, string $rule, string $where): int|float|null
    {
        if ($limit !== null && !is_int($limit) && !is_float($limit)) {
            throw new \InvalidArgumentException("{$where}: {$rule} must be a number");
        }
        return $limit;
    }

    /** @throws \InvalidArgumentException */
    private static function pattern(mixed $pattern, string $where): ?string
    {
        if ($pattern !== null && (!is_string($pattern) || @preg_match($pattern, '') === false)) {
            throw new \InvalidArgumentException("{$where}: pattern must be a full PCRE pattern with delimiters, such as '/^[A-Z]+$/'");
        }
        return $pattern;
    }

    /**
     * @return array<int, mixed>|null
     * @throws \InvalidArgumentException
     */
    private static function choices(mixed $choices, string $where): ?array
    {
        if ($choices !== null && (!is_array($choices) || !array_is_list($choices))) {
            throw new \InvalidArgumentException("{$where}: choices must be a list");
        }
        return $choices;
    }
}
