<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


namespace Tina4\Tests;

use PHPUnit\Framework\TestCase;
use Tina4\Frond;
use Tina4\SafeString;

/**
 * Frond auto-escaping hardening -- F1, F2, F3, F5, F7 (ADR-0077). Real renders.
 * Payloads are inert markup used only to prove the escaper transforms the
 * dangerous characters. Mutation-proved (revert the fix, watch each go red).
 */
class FrondEscapingHardeningTest extends TestCase
{
    private function frond(): Frond
    {
        return new Frond(__DIR__ . '/templates');
    }

    public function testUnicodeEscapeStrategiesWithoutMbstring(): void
    {
        $script = 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';'
            . '$f = new \Tina4\Frond();'
            . 'foreach (["js", "css", "html_attr"] as $strategy) {'
            . 'echo $f->renderString("{{ value|e(\\"" . $strategy . "\\") }}", ["value" => "é😀<"]), "\\n"; }';
        $process = proc_open([PHP_BINARY, '-n', '-r', $script],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $error);
        $this->assertSame("\\u00E9\\uD83D\\uDE00\\x3C\n\\0000E9 \\01F600 \\00003C \n&#xE9;&#x1F600;&#x3C;\n", $output);
    }

    // F1: trusted output is a SafeString type, never an in-band marker string.
    public function testMarkerBytesInUserDataAreNotTreatedAsRaw(): void
    {
        $f = $this->frond();
        // A user value that contains the old marker bytes must still be escaped.
        $payload = "\x00FROND_RAW\x00<i>x</i>";
        $out = $f->renderString('{{ q }}', ['q' => $payload]);
        // The marker bytes are now inert data; the markup after them is escaped.
        $this->assertStringNotContainsString('<i>x</i>', $out);
        $this->assertStringContainsString('&lt;i&gt;', $out);
    }

    // F2: a filter after e/escape/raw yields a plain string -> re-escaped.
    public function testFilterAfterEscapeReescapes(): void
    {
        $f = $this->frond();
        $out = $f->renderString("{{ 'Hi @@'|e|replace({'@@': u}) }}", ['u' => '<i>x</i>']);
        $this->assertStringNotContainsString('<i>x</i>', $out);
    }

    public function testSetBlockThenReplaceReescapes(): void
    {
        $f = $this->frond();
        $out = $f->renderString("{% set t %}Hi @@{% endset %}{{ t|replace({'@@': u}) }}", ['u' => '<i>x</i>']);
        $this->assertStringNotContainsString('<i>x</i>', $out);
    }

    // F3: data_uri must not let a client MIME type break out of the attribute.
    public function testDataUriMimeIsSanitised(): void
    {
        $f = $this->frond();
        $out = $f->renderString('<img src="{{ f|data_uri }}">', [
            'f' => ['type' => 'image/png"><i>x</i>', 'content' => 'x'],
        ]);
        // The malformed MIME type is rejected -> no attribute breakout.
        $this->assertStringNotContainsString('<i>x</i>', $out);
        $this->assertStringContainsString('data:application/octet-stream;base64,', $out);
    }

    // F5: js_escape neutralises HTML-significant characters.
    public function testJsEscapeNeutralisesMarkup(): void
    {
        $f = $this->frond();
        $out = $f->renderString('{{ u|js_escape }}', ['u' => "</i>&'\""]);
        foreach (['<', '>', '&', '/', "'", '"'] as $bad) {
            $this->assertStringNotContainsString($bad, $out, "left $bad literal");
        }
    }

    // F7: e(strategy) honours js/url/css/html_attr.
    public function testEUrlStrategyPercentEncodes(): void
    {
        $f = $this->frond();
        $this->assertSame('a%20b%26c%2Fd', $f->renderString("{{ u|e('url') }}", ['u' => 'a b&c/d']));
    }

    public function testEHtmlAttrStrategy(): void
    {
        $f = $this->frond();
        $this->assertSame('a&#x22;b', $f->renderString("{{ u|e('html_attr') }}", ['u' => 'a"b']));
    }

    // positive: normal escaping and safe values unchanged.
    public function testPlainStringStillEscapes(): void
    {
        $f = $this->frond();
        $this->assertSame('&lt;i&gt;x&lt;/i&gt;', $f->renderString('{{ s }}', ['s' => '<i>x</i>']));
    }

    public function testSafeStringStillRendersVerbatim(): void
    {
        $f = $this->frond();
        Frond::addFilter('wrap_i', fn($v) => new SafeString('<i>' . htmlspecialchars((string)$v) . '</i>'));
        $this->assertSame('<i>hi</i>', $this->frond()->renderString('{{ v|wrap_i }}', ['v' => 'hi']));
    }

    // F6: a string in template data must not be invoked as a PHP function.
    public function testDataStringIsNotCalledAsFunction(): void
    {
        $f = $this->frond();
        $out = $f->renderString("{{ u.n('x') }}", ['u' => ['n' => 'strtoupper']]);
        $this->assertSame('', $out);
    }

    public function testSandboxDataStringIsNotCalledAsFunction(): void
    {
        $f = $this->frond();
        $f->sandbox([], ['if', 'for', 'set'], ['user']);
        $out = $f->renderString("{{ user.name('x') }}", ['user' => ['name' => 'strtoupper']]);
        $this->assertSame('', $out);
    }

    public function testClosureInContextStillCallable(): void
    {
        // positive: a real Closure placed by the app still works.
        $f = $this->frond();
        $out = $f->renderString("{{ u.n('hi') }}", ['u' => ['n' => fn($x) => strtoupper($x)]]);
        $this->assertSame('HI', $out);
    }

    /** @var array<int, mixed> Arguments seen by recordCall(). */
    public static array $calls = [];

    public static function recordCall(mixed $arg = null): string
    {
        self::$calls[] = $arg;
        return 'CALLED';
    }

    /**
     * The shapes PHP's is_callable() accepts that render data can carry and
     * that record a call: a "Class::method" string and a [class, method] array
     * (a query string such as fmt[]=Class&fmt[]=method builds the latter).
     * A plain function name is covered by the strtoupper tests below.
     *
     * @return array<string, array{mixed}>
     */
    public static function dataCallableShapes(): array
    {
        return [
            'static method string' => [__CLASS__ . '::recordCall'],
            'class method array' => [[__CLASS__, 'recordCall']],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function callSites(): array
    {
        return [
            'bare call' => ['{{ fmt(v) }}'],
            'bare call with filter' => ['{{ fmt(v)|upper }}'],
            'bare call in condition' => ['{% if fmt(v) %}y{% endif %}'],
            'bare call in concat' => ['{{ "a" ~ fmt(v) }}'],
            'bare call then member' => ['{{ fmt(v).x }}'],
            'dotted call then member' => ['{{ u.fmt(v).x }}'],
            'dotted call then index' => ['{{ u.fmt(v)[0] }}'],
        ];
    }

    /**
     * F6 at the remaining call sites: a bare {{ name(...) }} and a method
     * segment inside a longer path must not run a string or array from data.
     */
    public function testDataCallableShapesAreNotInvokedAtAnyCallSite(): void
    {
        foreach (self::dataCallableShapes() as $shapeName => [$shape]) {
            foreach (self::callSites() as $siteName => [$source]) {
                foreach ([false, true] as $sandboxed) {
                    self::$calls = [];
                    $f = $this->frond();
                    if ($sandboxed) {
                        $f->sandbox(null, null, ['fmt', 'u', 'v']);
                    }
                    $f->renderString($source, ['fmt' => $shape, 'u' => ['fmt' => $shape], 'v' => 'x']);
                    $this->assertSame(
                        [],
                        self::$calls,
                        "$shapeName via $siteName" . ($sandboxed ? ' (sandboxed)' : '') . ' was invoked'
                    );
                }
            }
        }
    }

    public function testDataStringIsNotCalledThroughFileRender(): void
    {
        $dir = sys_get_temp_dir() . '/frond-f6-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/page.twig', 'Created: {{ fmt(created) }}');
        try {
            $out = (new Frond($dir))->render('page.twig', ['fmt' => 'strtoupper', 'created' => 'marker']);
        } finally {
            unlink($dir . '/page.twig');
            rmdir($dir);
        }
        $this->assertSame('Created: ', $out);
    }

    public function testDataValueDoesNotHideOrReplaceGlobal(): void
    {
        self::$calls = [];
        $f = $this->frond();
        $f->addGlobal('fmt', fn($v) => "[$v]");
        $this->assertSame('[x]', $f->renderString('{{ fmt(v) }}', ['v' => 'x']));
        $this->assertSame('[x]', $f->renderString('{{ fmt(v) }}', ['fmt' => 'strtoupper', 'v' => 'x']));
        $this->assertSame('[x]', $f->renderString('{{ fmt(v) }}', ['fmt' => [__CLASS__, 'recordCall'], 'v' => 'x']));
        $this->assertSame([], self::$calls);
    }

    public function testDataStringDoesNotHideClassGlobal(): void
    {
        Frond::addGlobal('f6_class_helper', fn($v) => "<$v>");
        try {
            $out = $this->frond()->renderString('{{ f6_class_helper(v)|raw }}', ['f6_class_helper' => 'strtoupper', 'v' => 'x']);
        } finally {
            Frond::clearRegistry();
        }
        $this->assertSame('<x>', $out);
    }

    public function testDataClosureStillOverridesGlobal(): void
    {
        $f = $this->frond();
        $f->addGlobal('fmt', fn($v) => "[$v]");
        $this->assertSame('(x)', $f->renderString('{{ fmt(v) }}', ['fmt' => fn($v) => "($v)", 'v' => 'x']));
    }

    public function testInvokableObjectAndGlobalsStillCallable(): void
    {
        $f = $this->frond();
        $f->addGlobal('now', fn() => 'NOW');
        $f->addGlobal('wrap', fn($v) => "<$v>");
        $invokable = new class {
            public function __invoke(string $v): string
            {
                return strtoupper($v);
            }
        };
        $out = $f->renderString(
            '{{ now() }} {{ now }} {{ wrap(v)|raw }} {{ inv(v) }} {{ u.n(v)|upper }}',
            ['v' => 'x', 'inv' => $invokable, 'u' => ['n' => fn($v) => "n$v"]]
        );
        $this->assertSame('NOW NOW <x> X NX', $out);
    }
}
