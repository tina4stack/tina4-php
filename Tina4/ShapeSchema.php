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
 * A shape as OpenAPI JSON Schema, for Swagger (ADR-0124): a $ref to a
 * component named after the shape, nested shapes as their own components,
 * lists as arrays, the rules as their JSON Schema keywords, the required
 * fields listed in declaration order, and additionalProperties false on a
 * shape that refuses unknown fields.
 */
final class ShapeSchema
{
    private const TYPES = [
        'int' => ['type' => 'integer'],
        'float' => ['type' => 'number'],
        'decimal' => ['type' => 'number'],
        'bool' => ['type' => 'boolean'],
        'datetime' => ['type' => 'string', 'format' => 'date-time'],
        'string' => ['type' => 'string'],
    ];

    /**
     * A $ref to a shape's component, adding it and every shape nested in it to $components.
     *
     * @param string                              $shape      A Shape subclass
     * @param array<string, array<string, mixed>> $components by-ref: component schemas by name
     * @return array{'$ref': string}
     */
    public static function ref(string $shape, array &$components): array
    {
        $name = substr((string)strrchr('\\' . $shape, '\\'), 1);
        if (!isset($components[$name])) {
            // Named before it is built, so a shape nested in itself ends.
            $components[$name] = [];
            $components[$name] = self::component($shape, $components);
        }
        return ['$ref' => '#/components/schemas/' . $name];
    }

    /**
     * @param array<string, array<string, mixed>> $components
     * @return array<string, mixed>
     */
    private static function component(string $shape, array &$components): array
    {
        $declaration = Shape::declaration($shape);
        $properties = [];
        foreach ($declaration['fields'] as $name => $field) {
            $properties[$name] = self::field($field, $components);
        }
        $schema = ['type' => 'object', 'properties' => $properties === [] ? new \stdClass() : $properties];
        $required = array_keys(array_filter($declaration['fields'], static fn(array $field) => $field['required']));
        if ($required !== []) {
            $schema['required'] = $required;
        }
        if ($declaration['refuseUnknown']) {
            $schema['additionalProperties'] = false;
        }
        return $schema;
    }

    /**
     * @param array<string, mixed>                $field A normalised field from Shape::declaration()
     * @param array<string, array<string, mixed>> $components
     * @return array<string, mixed>
     */
    private static function field(array $field, array &$components): array
    {
        return match ($field['kind']) {
            'shape' => self::ref($field['of'], $components),
            'list' => ['type' => 'array', 'items' => self::field($field['of'], $components)],
            default => self::scalar($field),
        };
    }

    /**
     * @param array<string, mixed> $field
     * @return array<string, mixed>
     */
    private static function scalar(array $field): array
    {
        $schema = self::TYPES[$field['type']];
        $keywords = [
            'maxLength' => $field['type'] === 'string' ? $field['maxLength'] : null,
            'minLength' => $field['type'] === 'string' ? $field['minLength'] : null,
            'minimum' => $field['min'],
            'maximum' => $field['max'],
            'pattern' => self::pattern($field['pattern']),
            'enum' => $field['choices'] === [] ? null : $field['choices'],
        ];
        return $schema + array_filter($keywords, static fn($value) => $value !== null);
    }

    /**
     * Writes a PCRE pattern as JSON Schema's, anchored to the whole text.
     *
     * A PCRE pattern carries delimiters; JSON Schema's does not. Only a pattern
     * with no modifiers says the same thing once they are taken off. JSON
     * Schema's pattern matches anywhere and a shape matches the whole text, so
     * the body is published as ^(?:body)$ and a client checks the same rule.
     *
     * @param string|null $pattern The field's PCRE pattern, or null.
     * @return string|null The anchored JSON Schema pattern, or null when there is none to publish.
     */
    private static function pattern(?string $pattern): ?string
    {
        return $pattern !== null && preg_match('/^([\/#~])(.*)\1$/sD', $pattern, $m) === 1 ? '^(?:' . $m[2] . ')$' : null;
    }
}
