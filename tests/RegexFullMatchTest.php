<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * A field's pattern must match the WHOLE value (owner ruling, 2026-12-30).
 *
 * Measured on 3.13.174: PHP's preg_match matched anywhere, so '/abc/' took
 * "xabc" and "abcx", '/a|b/' took "ab", and '/^abc$/' took "abc\n" (PCRE's $
 * matches before a trailing newline). Python matched from the start only. The
 * same table runs in all four:
 *   tina4-python/tests/test_regex_full_match.py
 *   tina4-ruby/spec/regex_full_match_spec.rb
 *   tina4-nodejs/test/regexFullMatch.test.ts
 * Pure logic over the real Validator and ORM, plus a real SQLite save.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Database\SQLite3Adapter;
use Tina4\ORM;
use Tina4\RegexMatch;
use Tina4\Validator;

class FullMatchCode extends ORM
{
    public string $tableName = 'fullmatch_code';
    public string $primaryKey = 'id';

    public ?int $id = null;
    public ?string $code = null;

    public array $fields = [];
}

final class RegexFullMatchTest extends TestCase
{
    /**
     * (pattern body, value, matches) - the same rows, the same answers, in all four.
     *
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function table(): array
    {
        $rows = [
            ['abc', 'abc', true], ['abc', 'xabc', false], ['abc', 'abcx', false],
            ['abc', 'a', false], ['abc', 'ab', false],
            ['^abc', 'abc', true], ['^abc', 'xabc', false], ['^abc', 'abcx', false],
            ['^abc', 'a', false], ['^abc', 'ab', false],
            ['abc$', 'abc', true], ['abc$', 'xabc', false], ['abc$', 'abcx', false],
            ['abc$', 'a', false], ['abc$', 'ab', false],
            ['a|b', 'abc', false], ['a|b', 'xabc', false], ['a|b', 'abcx', false],
            ['a|b', 'a', true], ['a|b', 'ab', false],
            // the other branch of an alternation is whole too
            ['a|b', 'b', true],
            // an already-anchored pattern still works
            ['^abc$', 'abc', true],
            // a trailing newline can't slip past $
            ['abc$', "abc\n", false],
            ['^abc$', "abc\n", false],
            // nor can a second line slip past ^ and $
            ['^abc$', "abc\nabc", false],
        ];
        $cases = [];
        foreach ($rows as [$pattern, $value, $matches]) {
            $cases[json_encode([$pattern, $value])] = [$pattern, $value, $matches];
        }
        return $cases;
    }

    private static function validatorAccepts(string $pattern, string $value): bool
    {
        return (new Validator(['code' => $value]))->regex('code', $pattern)->isValid();
    }

    private static function ormAccepts(string $pattern, string $value): bool
    {
        $model = new FullMatchCode();
        $model->fields = ['code' => ['pattern' => $pattern]];
        $model->code = $value;
        return $model->validate() === [];
    }

    #[DataProvider('table')]
    public function testTheValidatorRegexRuleMatchesTheWholeValue(string $body, string $value, bool $matches): void
    {
        $this->assertSame($matches, self::validatorAccepts("/{$body}/", $value));
    }

    #[DataProvider('table')]
    public function testAnOrmFieldPatternMatchesTheWholeValue(string $body, string $value, bool $matches): void
    {
        $this->assertSame($matches, self::ormAccepts("/{$body}/", $value));
    }

    public function testTheOldPartialMatchIsStillAvailableByWritingIt(): void
    {
        // The CHANGELOG's upgrading note: wrap the pattern in .* to match a part.
        $this->assertTrue(self::validatorAccepts('/.*abc.*/', 'xabcx'));
        $this->assertTrue(self::ormAccepts('/.*abc.*/', 'xabcx'));
    }

    public function testAPatternKeepsItsFlags(): void
    {
        $this->assertTrue(self::validatorAccepts('/ABC/i', 'abc'));
        $this->assertFalse(self::validatorAccepts('/ABC/i', 'abcx'));
        $this->assertTrue(self::ormAccepts('/ABC/i', 'abc'));
        $this->assertFalse(self::ormAccepts('/ABC/i', 'xabc'));
    }

    public function testAnyDelimiterWorks(): void
    {
        // An escaped delimiter in the body stays a literal; brackets pair up.
        $this->assertTrue(RegexMatch::whole('#a\#b#', 'a#b'));
        $this->assertFalse(RegexMatch::whole('#a\#b#', 'a#bc'));
        $this->assertTrue(RegexMatch::whole('/a\/b/', 'a/b'));
        $this->assertFalse(RegexMatch::whole('/a\/b/', 'xa/b'));
        $this->assertTrue(RegexMatch::whole('{a|b}', 'b'));
        $this->assertFalse(RegexMatch::whole('{a|b}', 'ab'));
        $this->assertTrue(RegexMatch::whole('(a(b)c)', 'abc'));
        $this->assertFalse(RegexMatch::whole('(a(b)c)', 'abcc'));
        $this->assertTrue(RegexMatch::whole('~abc~', 'abc'));
        $this->assertFalse(RegexMatch::whole('~abc~', 'abcx'));
        // a leading space before the delimiter is allowed by preg_match too
        $this->assertTrue(RegexMatch::whole(' /abc/', 'abc'));
        $this->assertFalse(RegexMatch::whole(' /abc/', 'xabc'));
    }

    public function testAnExtendedPatternEndingInACommentStillEndsAtTheValue(): void
    {
        $this->assertTrue(RegexMatch::whole('/abc # three letters/x', 'abc'));
        $this->assertFalse(RegexMatch::whole('/abc # three letters/x', 'abcx'));
        $this->assertFalse(RegexMatch::whole('/abc # three letters/x', 'xabc'));
    }

    public function testAUnicodePatternKeepsItsUModifier(): void
    {
        $this->assertTrue(RegexMatch::whole('/.{2}/u', 'éé'));
        $this->assertFalse(RegexMatch::whole('/.{2}/u', 'ééé'));
    }

    public function testAPatternWithNoDelimitersStillRefusesTheValue(): void
    {
        // preg_match warns about it, as it always has; the value is refused.
        $this->assertFalse(@RegexMatch::whole('abc', 'abc'));
        $this->assertFalse(@RegexMatch::whole('/abc', 'abc'));
        // a letter is never a delimiter, even when the pattern ends in one
        $this->assertFalse(@RegexMatch::whole('abca', 'bc'));
    }

    public function testAControlCharacterInTheBodyStaysPartOfThePattern(): void
    {
        // chr(1) is the delimiter the rewrite uses; one in the body is escaped.
        $this->assertTrue(RegexMatch::whole("/a\x01b/", "a\x01b"));
        $this->assertFalse(RegexMatch::whole("/a\x01b/", "a\x01bc"));
    }

    public function testAPartlyMatchingValueNeverReachesTheDatabase(): void
    {
        $db = new SQLite3Adapter(':memory:');
        $db->exec('CREATE TABLE fullmatch_code (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT)');
        ORM::bindDatabase($db);
        try {
            $bad = new FullMatchCode();
            $bad->fields = ['code' => ['pattern' => '/[A-Z]{3}/']];
            $bad->code = 'ABCD';
            $this->assertFalse($bad->save());

            $good = new FullMatchCode();
            $good->fields = ['code' => ['pattern' => '/[A-Z]{3}/']];
            $good->code = 'ABC';
            $this->assertNotFalse($good->save());

            $row = $db->fetchOne('SELECT COUNT(*) AS c, MIN(code) AS code FROM fullmatch_code');
            $this->assertSame(1, (int)$row['c']);
            $this->assertSame('ABC', $row['code']);
        } finally {
            $db->close();
        }
    }
}
