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
 * The one conversion table for outside data (ADR-0124, feature 143): what
 * counts as a whole number, a number, a yes/no, a date and text.
 *
 * Every rule here is a row of shapes_contract.json, so the four frameworks
 * give the same answer for the same value. Each converter returns
 * `[true, $value]` or `[false, $problem]`, where the problem is the message
 * tail after the field's path ("must be an integer").
 *
 * PHP's own parsers never see outside text before the table has passed it:
 * filter_var() trims blanks, an (int) cast reads "12abc" as 12, a float cast
 * reads "1e3", and DateTime rolls 30 February over into March. Every
 * comparison is strict and the digit classes are ASCII [0-9].
 */
final class ShapeConvert
{
    /** The largest whole number JavaScript holds exactly; past it Node could not agree. */
    public const WHOLE_MAX = 9007199254740991;

    public const WHOLE = 'must be an integer';
    public const NUMBER = 'must be a number';
    public const YESNO = 'must be true or false';
    public const DATE = 'must be a valid date';
    public const TEXT = 'must be a string';

    private const WHOLE_TEXT = '/^[+-]?[0-9]+$/D';
    private const NUMBER_TEXT = '/^[+-]?[0-9]+(?:\.[0-9]+)?$/D';
    private const DATE_TEXT = '/^([0-9]{4})-([0-9]{2})-([0-9]{2})'
        . '(?:T([0-9]{2}):([0-9]{2})(?::([0-9]{2})(?:\.([0-9]{1,9}))?)?'
        . '(Z|[+-](?:[01][0-9]|2[0-3]):[0-5][0-9])?)?$/D';

    /**
     * A whole JSON number, or plain decimal digits with an optional sign, held
     * to +/-9007199254740991. A JSON 1.0 or 1e3 is judged by its value, since
     * it reaches JavaScript as an integer.
     *
     * @param mixed $value The value as sent
     * @return array{0: bool, 1: mixed} [true, int] or [false, problem]
     */
    public static function whole(mixed $value): array
    {
        if (is_string($value)) {
            return self::wholeText($value);
        }
        if (is_int($value)) {
            return self::range($value);
        }
        if (is_float($value) && is_finite($value) && floor($value) === $value) {
            if ($value > self::WHOLE_MAX) {
                return [false, 'must be at most ' . self::WHOLE_MAX];
            }
            if ($value < -self::WHOLE_MAX) {
                return [false, 'must be at least -' . self::WHOLE_MAX];
            }
            return [true, (int)$value];
        }
        return [false, self::WHOLE];
    }

    /**
     * Any finite JSON number, or plain decimal text such as "2.50". No
     * exponent, no NaN and no Infinity in text.
     *
     * @param mixed $value The value as sent
     * @return array{0: bool, 1: mixed} [true, float] or [false, problem]
     */
    public static function number(mixed $value): array
    {
        if (is_string($value)) {
            $number = preg_match(self::NUMBER_TEXT, $value) === 1 ? (float)$value : NAN;
        } elseif (is_int($value) || is_float($value)) {
            $number = (float)$value;
        } else {
            $number = NAN;
        }
        return is_finite($number) ? [true, $number] : [false, self::NUMBER];
    }

    /**
     * true/false, 1/0, their text forms "true"/"false"/"1"/"0", and "on" - the
     * text a ticked HTML checkbox with no value sends. "off", "yes" and "ON"
     * are refused.
     *
     * @param mixed $value The value as sent
     * @return array{0: bool, 1: mixed} [true, bool] or [false, problem]
     */
    public static function yesno(mixed $value): array
    {
        if (is_bool($value)) {
            return [true, $value];
        }
        if ($value === 1 || $value === 1.0 || $value === 'true' || $value === '1' || $value === 'on') {
            return [true, true];
        }
        if ($value === 0 || $value === 0.0 || $value === 'false' || $value === '0') {
            return [true, false];
        }
        return [false, self::YESNO];
    }

    /**
     * YYYY-MM-DD, optionally with a time and an offset; no offset means UTC.
     * The calendar must be real (no 30 February, hour 24 or second 60), and
     * the instant must fall in the years 0001 to 9999 once it is read as UTC.
     * A fraction is kept to the microsecond, truncated, never rounded.
     *
     * @param mixed $value The value as sent
     * @return array{0: bool, 1: mixed} [true, DateTimeImmutable in UTC] or [false, problem]
     */
    public static function date(mixed $value): array
    {
        if (!is_string($value) || preg_match(self::DATE_TEXT, $value, $m) !== 1) {
            return [false, self::DATE];
        }
        $m = array_pad($m, 9, '');
        [, $year, $month, $day, $hour, $minute, $second, $fraction, $zone] = $m;
        if ((int)$year < 1 || !checkdate((int)$month, (int)$day, (int)$year)
            || (int)$hour > 23 || (int)$minute > 59 || (int)$second > 59) {
            return [false, self::DATE];
        }
        $micro = substr(str_pad($fraction, 6, '0'), 0, 6);
        $offset = ($zone === '' || $zone === 'Z') ? '+00:00' : $zone;
        $moment = \DateTimeImmutable::createFromFormat(
            'Y-m-d H:i:s.u P',
            sprintf('%s-%s-%s %02d:%02d:%02d.%s %s', $year, $month, $day, (int)$hour, (int)$minute, (int)$second, $micro, $offset)
        );
        if ($moment === false) {
            return [false, self::DATE];
        }
        $utc = $moment->setTimezone(new \DateTimeZone('UTC'));
        $utcYear = (int)$utc->format('Y');
        if ($utcYear < 1 || $utcYear > 9999) {
            // 0001-01-01T00:30+01:00 is before the first instant the table holds.
            return [false, self::DATE];
        }
        return [true, $utc];
    }

    /**
     * A JSON string, kept exactly as sent. A number is not text.
     *
     * @param mixed $value The value as sent
     * @return array{0: bool, 1: mixed} [true, string] or [false, problem]
     */
    public static function text(mixed $value): array
    {
        return is_string($value) ? [true, $value] : [false, self::TEXT];
    }

    /** @return array{0: bool, 1: mixed} */
    private static function wholeText(string $text): array
    {
        if (preg_match(self::WHOLE_TEXT, $text) !== 1) {
            return [false, self::WHOLE];
        }
        $digits = ltrim(ltrim($text, '+-'), '0');
        if (strlen($digits) > 16) {
            // Too long for any int this table holds, whichever way it points;
            // never handed to an (int) cast, which would saturate.
            return $text[0] === '-'
                ? [false, 'must be at least -' . self::WHOLE_MAX]
                : [false, 'must be at most ' . self::WHOLE_MAX];
        }
        return self::range((int)$text);
    }

    /** @return array{0: bool, 1: mixed} */
    private static function range(int $n): array
    {
        if ($n > self::WHOLE_MAX) {
            return [false, 'must be at most ' . self::WHOLE_MAX];
        }
        if ($n < -self::WHOLE_MAX) {
            return [false, 'must be at least -' . self::WHOLE_MAX];
        }
        return [true, $n];
    }
}
