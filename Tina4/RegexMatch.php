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
 * Whole-value matching for a field's pattern (owner ruling, 2026-12-30).
 *
 * A pattern must match the whole value, from the first character to the last,
 * as Python's re.fullmatch does: '/abc/' refuses "xabc" and "abcx", '/a|b/'
 * takes only "a" or "b", and '/^abc$/' refuses "abc\n". preg_match alone
 * matches anywhere, and its $ matches before a trailing newline.
 *
 * The pattern keeps its own modifiers. Its body is wrapped as \A(?:body)\z
 * under a delimiter of its own (chr(1)), so an escaped delimiter in the body
 * stays a literal and bracket delimiters ({...}, (...)) work. Under the x
 * modifier a newline ends the body first, so a trailing # comment can't
 * swallow the closing \z.
 *
 * @internal Used by Validator::regex(), ORM::validate() and Shapes.
 */
final class RegexMatch
{
    private const BRACKETS = ['(' => ')', '[' => ']', '{' => '}', '<' => '>'];

    /**
     * Tells whether a pattern matches the whole of a value.
     *
     * @param string $pattern A full PCRE pattern with delimiters, such as '/^[A-Z]+$/i'.
     * @param string $value   The text to check.
     * @return bool True when the pattern matches from the first character of
     *              $value to the last. False otherwise, and false with
     *              preg_match's own warning for a pattern that does not compile.
     */
    public static function whole(string $pattern, string $value): bool
    {
        $anchored = self::anchor($pattern);
        if ($anchored === null) {
            // Not a delimited pattern: preg_match reports it the way it
            // always has (a warning, and false), so the value is refused.
            return preg_match($pattern, $value) === 1;
        }
        return preg_match($anchored, $value) === 1;
    }

    /**
     * Rewrites a pattern so it matches only the whole subject.
     *
     * @param string $pattern A full PCRE pattern with delimiters.
     * @return string|null The anchored pattern, or null when the pattern has
     *                     no delimiters to find its body by.
     */
    private static function anchor(string $pattern): ?string
    {
        $pattern = ltrim($pattern);
        // PHP refuses a letter, a digit or a backslash as the delimiter.
        if ($pattern === '' || preg_match('/[A-Za-z0-9\\\\]/', $pattern[0]) === 1) {
            return null;
        }
        $close = self::BRACKETS[$pattern[0]] ?? $pattern[0];
        $end = strrpos($pattern, $close);
        if ($end === false || $end === 0) {
            return null;
        }
        $body = str_replace("\x01", '\x01', substr($pattern, 1, $end - 1));
        $modifiers = substr($pattern, $end + 1);
        $endOfBody = str_contains($modifiers, 'x') ? "\n" : '';
        return "\x01\\A(?:" . $body . $endOfBody . ")\\z\x01" . $modifiers;
    }
}
