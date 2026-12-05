<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * TINA4_SSO_CLOCK_SKEW and TINA4_SSO_JWKS_MAX_AGE, the same rule in all four
 * frameworks: plain ASCII digits (surrounding blanks allowed), at most 300 and
 * 86400 seconds. Anything else fails configuration with an error naming the
 * variable. A huge value used to be accepted (and saturated to the largest
 * integer), which switched the ID token's expiry check off. Configuration
 * only: nothing here contacts a provider.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Sso;
use Tina4\SsoError;

class SsoTimeSettingLimitsTest extends TestCase
{
    private const BASE = ['issuer' => 'http://127.0.0.1:9', 'client_id' => 'app', 'client_secret' => 's',
        'redirect_uri' => 'http://127.0.0.1:7148/auth/callback'];
    private const NAMES = ['TINA4_SSO_CLOCK_SKEW', 'TINA4_SSO_JWKS_MAX_AGE'];

    /** @var array<string, string|false> */
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (self::NAMES as $name) {
            $this->saved[$name] = getenv($name);
            self::unset($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $value) {
            if ($value === false) {
                self::unset($name);
            } else {
                self::set($name, $value);
            }
        }
    }

    private static function set(string $name, string $value): void
    {
        putenv("{$name}={$value}");
        $_ENV[$name] = $value;
    }

    private static function unset(string $name): void
    {
        putenv($name);
        unset($_ENV[$name]);
    }

    public static function settings(): array
    {
        return [
            'clock skew' => ['TINA4_SSO_CLOCK_SKEW', 'clock_skew', 'clockSkew', 300],
            'jwks max age' => ['TINA4_SSO_JWKS_MAX_AGE', 'jwks_max_age', 'jwksMaxAge', 86400],
        ];
    }

    public static function refused(): array
    {
        $cases = [];
        foreach (self::settings() as $label => [$name, $option, , $ceiling]) {
            foreach ([(string)($ceiling + 1), '99999999999999999999', '-1', '+60', '6_0', '60s', '1e3',
                         "\u{FF16}\u{FF10}", "\u{0666}\u{0660}", '', ' 60', '60 ', ' 45 '] as $value) {
                $cases["{$label} " . json_encode($value)] = [$name, $option, $value];
            }
        }
        return $cases;
    }

    public function testTheCeilingsAre300And86400(): void
    {
        $this->assertSame([300, 86400], [Sso::MAX_CLOCK_SKEW, Sso::MAX_JWKS_MAX_AGE]);
    }

    #[DataProvider('refused')]
    public function testASettingThatIsNotPlainDigitsWithinItsCeilingFailsConfiguration(string $name, string $option, string $value): void
    {
        self::set($name, $value);
        try {
            new Sso(self::BASE);
            $this->fail("{$name}={$value} was accepted from the environment");
        } catch (SsoError $e) {
            $this->assertStringContainsString($name, $e->getMessage());
        }
        self::unset($name);
        $this->expectException(SsoError::class);
        $this->expectExceptionMessage($name);
        new Sso(self::BASE + [$option => $value]);
    }

    #[DataProvider('settings')]
    public function testAnArgumentAboveTheCeilingFailsConfiguration(string $name, string $option, string $property, int $ceiling): void
    {
        $this->expectException(SsoError::class);
        $this->expectExceptionMessage($name);
        new Sso(self::BASE + [$option => $ceiling + 1]);
    }

    #[DataProvider('settings')]
    public function testPlainDigitsWithinTheCeilingAreAccepted(string $name, string $option, string $property, int $ceiling): void
    {
        foreach (['0' => 0, '45' => 45, (string)$ceiling => $ceiling] as $text => $expected) {
            self::set($name, (string)$text);
            $this->assertSame($expected, (new Sso(self::BASE))->$property);
            self::unset($name);
            $this->assertSame($expected, (new Sso(self::BASE + [$option => $expected]))->$property);
        }
    }

    public function testTheDefaultsAreUnchanged(): void
    {
        $sso = new Sso(self::BASE);
        $this->assertSame([60, 3600], [$sso->clockSkew, $sso->jwksMaxAge]);
    }
}
