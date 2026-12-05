<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * Stored password hashes: the iteration count, the same rule in all four
 * frameworks (real PBKDF2, no doubles):
 *
 *   - The count is plain ASCII digits and a whole number from 1 to
 *     Auth::MAX_PASSWORD_ITERATIONS (5,000,000). Anything else - a sign, a
 *     blank, an underscore, other scripts' digits, trailing text, a count above
 *     the ceiling - is refused before any hashing work, so a stored value can
 *     never make one check run for minutes (a 20-digit count used to be cast to
 *     the largest integer and never finished).
 *   - hashPassword refuses to write a count outside the same range.
 *
 * The spelling list is the shared one: the Python, Ruby and Node suites carry
 * the same values.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Auth;

class PasswordHashLimitsTest extends TestCase
{
    private const PASSWORD = 'secret123';
    private const SALT = 'abcd';
    private const CEILING = 5000000;

    /** A stored hash whose count field reads $countText and whose digest is the real PBKDF2 at $iterations. */
    private static function stored(string $countText, int $iterations): string
    {
        $digest = hash_pbkdf2('sha256', self::PASSWORD, self::SALT, $iterations, 64, false);
        return "pbkdf2_sha256\${$countText}\$" . self::SALT . "\${$digest}";
    }

    public static function refusedSpellings(): array
    {
        $values = ['+1000', ' 1000', '1000 ', "1000\n", '1_000',
            "\u{FF11}\u{FF10}\u{FF10}\u{FF10}", "\u{0661}\u{0660}\u{0660}\u{0660}",
            '1000abc', '0x3e8', '1e3', '0', '-5', 'abc', '', '2147483647', '99999999999999999999'];
        $cases = [];
        foreach ($values as $value) {
            $cases[json_encode($value)] = [$value];
        }
        return $cases;
    }

    public function testTheCeilingIsFiveMillion(): void
    {
        $this->assertSame(self::CEILING, Auth::MAX_PASSWORD_ITERATIONS);
    }

    #[DataProvider('refusedSpellings')]
    public function testAnIterationCountThatIsNotPlainDigitsInRangeIsRefused(string $spelling): void
    {
        $this->assertFalse(Auth::checkPassword(self::PASSWORD, self::stored($spelling, 1000)));
    }

    public function testAPlainDigitCountStillVerifies(): void
    {
        $this->assertTrue(Auth::checkPassword(self::PASSWORD, self::stored('1000', 1000)));
        $this->assertTrue(Auth::checkPassword(self::PASSWORD, self::stored('01000', 1000)));
    }

    public function testACountAtTheCeilingStillVerifies(): void
    {
        $this->assertTrue(Auth::checkPassword(self::PASSWORD, self::stored((string)self::CEILING, self::CEILING)));
    }

    public function testACountAboveTheCeilingIsRefusedEvenWithTheRightDigest(): void
    {
        $this->assertFalse(Auth::checkPassword(self::PASSWORD, self::stored((string)(self::CEILING + 1), self::CEILING + 1)));
    }

    public static function outOfRangeCounts(): array
    {
        return ['zero' => [0], 'minus one' => [-1], 'ceiling + 1' => [self::CEILING + 1]];
    }

    #[DataProvider('outOfRangeCounts')]
    public function testHashPasswordRefusesACountOutsideTheRange(int $iterations): void
    {
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('iterations must be a whole number from 1 to 5000000');
        Auth::hashPassword(self::PASSWORD, self::SALT, $iterations);
    }

    public function testHashPasswordStillWritesTheDefaultCount(): void
    {
        $hashed = Auth::hashPassword(self::PASSWORD);
        $this->assertSame('260000', explode('$', $hashed)[1]);
        $this->assertTrue(Auth::checkPassword(self::PASSWORD, $hashed));
    }
}
