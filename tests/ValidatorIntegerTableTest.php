<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

use PHPUnit\Framework\TestCase;
use Tina4\Validator;

/**
 * Validator::integer follows the shapes conversion table (ADR-0124 decision 11).
 *
 * On 3.13.173 the four Validator.integer checks disagreed on 1.5, true,
 * "0x1A", "1_000" and "1e3"; PHP accepted true (filter_var() reads it as 1),
 * digits with a blank round them (it trims them) and whole numbers past
 * 9007199254740991, and refused "007". Every row of the whole-number table in
 * shapes_contract.json (case SHP-16) now gets the same answer from the
 * Validator as from a shape, with the same message. Pure logic over the
 * fixture's rows; nothing mocked.
 */
class ValidatorIntegerTableTest extends TestCase
{
    /** @return object SHP-16's table, decoded with objects kept as objects */
    private static function table(): object
    {
        $fixture = json_decode((string)file_get_contents(__DIR__ . '/fixtures/shapes_contract.json'), false, 512, JSON_THROW_ON_ERROR);
        foreach ($fixture->invariants as $invariant) {
            foreach ($invariant->cases as $case) {
                if ($case->id === 'SHP-16') {
                    return $case->given;
                }
            }
        }
        throw new \RuntimeException('SHP-16 is missing from the fixture');
    }

    /** @return array<int, array{field: string, message: string}> */
    private static function errors(mixed $value): array
    {
        return (new Validator(['value' => $value]))->integer('value')->errors();
    }

    public function testValidatorIntegerPassesEveryWholeNumberTheTableAccepts(): void
    {
        foreach (self::table()->accepted as $row) {
            $this->assertSame([], self::errors($row->in), json_encode($row->in));
        }
    }

    public function testValidatorIntegerRefusesEveryValueTheTableRefusesWithItsWords(): void
    {
        foreach (self::table()->refused as $row) {
            $this->assertSame([['field' => 'value', 'message' => $row->problem]], self::errors($row->in), json_encode($row->in));
        }
    }

    public function testValidatorIntegerRefusesWhatPhpAcceptedBefore(): void
    {
        foreach ([true, ' 12', '12 ', ' 12 ', 9007199254740992, PHP_INT_MAX] as $value) {
            $this->assertNotSame([], self::errors($value), var_export($value, true));
        }
        $this->assertSame([['field' => 'value', 'message' => 'value must be an integer']], self::errors(true));
        $this->assertSame([], self::errors('007'));
    }

    public function testValidatorIntegerStillRefusesEmptyTextWhichOnlyAShapeReadsAsNotGiven(): void
    {
        foreach (self::table()->not_given as $row) {
            $this->assertSame([['field' => 'value', 'message' => $row->converter_refuses]], self::errors($row->in));
        }
    }

    public function testValidatorIntegerStillSkipsAFieldThatIsNotThere(): void
    {
        $this->assertSame([], (new Validator([]))->integer('value')->errors());
        $this->assertSame([], self::errors(null));
    }
}
