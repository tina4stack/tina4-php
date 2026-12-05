<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * Token time claims beyond the integer range, the same cases in all four
 * frameworks: the number is compared as it is, never cast into another number.
 * A far-future nbf keeps the token not-yet-valid, a far-future exp keeps it
 * valid, and a claim that is not a finite number is refused (401, never 500).
 * Casting an out-of-range float to int used to wrap it, so a post-dated token
 * was accepted and a long-lived one refused. Real HMAC tokens signed with the
 * application secret, through the real gate.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Auth;
use Tina4\Router;
use Tina4\TestClient;

class TokenTimeClaimRangeTest extends TestCase
{
    private const SECRET = 'token-time-claims-secret-0123456789abcdef';

    private string|false $savedSecret = false;

    protected function setUp(): void
    {
        $this->savedSecret = getenv('TINA4_SECRET');
        putenv('TINA4_SECRET=' . self::SECRET);
        Router::clear();
        Router::get('/claims/secure', fn ($request, $response) => $response->json(['ok' => true]))->secure();
    }

    protected function tearDown(): void
    {
        Router::clear();
        putenv($this->savedSecret === false ? 'TINA4_SECRET' : 'TINA4_SECRET=' . $this->savedSecret);
    }

    private static function sign(string $payloadJson): string
    {
        $b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $input = $b64('{"alg":"HS256","typ":"JWT"}') . '.' . $b64($payloadJson);
        return $input . '.' . $b64(hash_hmac('sha256', $input, self::SECRET, true));
    }

    public static function cases(): array
    {
        return [
            'nbf just past the integer range' => ['{"sub":"u","exp":%LATER%,"nbf":9300000000000000000}', false],
            'nbf 1e20' => ['{"sub":"u","exp":%LATER%,"nbf":1e20}', false],
            'nbf infinite' => ['{"sub":"u","exp":%LATER%,"nbf":1e400}', false],
            'exp just past the integer range' => ['{"sub":"u","exp":9300000000000000000}', true],
            'exp 1e20' => ['{"sub":"u","exp":1e20}', true],
            'exp a 20 digit integer' => ['{"sub":"u","exp":99999999999999999999}', true],
            'exp infinite' => ['{"sub":"u","exp":1e400}', false],
            'exp negative infinite' => ['{"sub":"u","exp":-1e400}', false],
        ];
    }

    #[DataProvider('cases')]
    public function testATimeClaimBeyondTheIntegerRangeIsComparedAsItIs(string $payload, bool $accepted): void
    {
        $token = self::sign(str_replace('%LATER%', (string)(time() + 600), $payload));
        $this->assertSame($accepted, Auth::validToken($token) !== null);
        $status = (new TestClient())->get('/claims/secure', ['Authorization' => 'Bearer ' . $token])->status;
        $this->assertSame($accepted ? 200 : 401, $status);
    }
}
