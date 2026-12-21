<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

namespace Tina4\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Frond;

/**
 * Block output is text, never template code
 * (fixtures/frond_block_output_contract.json, the same file in all four
 * frameworks). Real engine, real template files.
 */
class FrondBlockOutputContractTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/tina4-frond-blocks-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function cases(): array
    {
        $cases = json_decode((string) file_get_contents(__DIR__ . '/fixtures/frond_block_output_contract.json'), true)['cases'];
        return array_combine(array_column($cases, 'name'), array_map(static fn (array $case): array => [$case], $cases));
    }

    #[DataProvider('cases')]
    public function testBlockOutputIsTextNeverTemplateCode(array $case): void
    {
        foreach ($case['templates'] as $name => $source) {
            file_put_contents($this->dir . '/' . $name, $source);
        }
        $engine = new Frond($this->dir);
        foreach (['first', 'cached'] as $attempt) {
            $output = $engine->render($case['render'], $case['data']);
            isset($case['expected'])
                ? $this->assertSame($case['expected'], $output, $attempt)
                : $this->assertStringContainsString($case['contains'], $output, $attempt);
        }
        if (isset($case['refresh'])) {
            $refresh = $case['refresh'];
            $this->assertSame($refresh['expected'], Frond::renderLive($refresh['fragment'], $refresh['data']));
        }
    }
}
