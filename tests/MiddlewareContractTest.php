<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


declare(strict_types=1);

/**
 * Middleware hook-result contract - the PHP runner for middleware_contract.json
 * (Feature 33, ADR-0045 as amended 2026-12-08). A byte-identical copy of the
 * fixture lives in tests/fixtures/.
 *
 * The fixture is executable data. The child app READS the same file and, for
 * every scope and case, registers GET /mw/<scope>/<case id> with the probe
 * middleware between two witness middlewares. The probe applies the case's
 * `given` in place and returns what the case names; this runner sends one real
 * HTTP request per case and scope and asserts the case's `then`.
 *
 * NO MOCKS: one real Tina4 socket server, real HTTP, the server's real log.
 */

use PHPUnit\Framework\TestCase;

class MiddlewareContractTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/fixtures/middleware_contract.json';
    private const PROBE_CLASS = ['route' => 'RouteProbe', 'global' => 'GlobalProbe', 'pre_match' => 'PreMatchProbe'];

    private static ?TestServer $server = null;
    private static string $projectDir = '';

    private const APP = <<<'PHP'
<?php
use Tina4\Request;
use Tina4\Response;

$fixture = json_decode((string) file_get_contents(getenv('MW_FIXTURE')), true);
$GLOBALS['MW_CASES'] = [];
foreach ($fixture['invariants'] as $inv) {
    foreach ($inv['cases'] as $case) {
        $GLOBALS['MW_CASES'][strtolower($case['id'])] = $case;
    }
}

abstract class MwContractProbe
{
    public const SCOPE = '';

    private static function caseFor(Request $request): ?array
    {
        $prefix = '/mw/' . static::SCOPE . '/';
        if (!str_starts_with($request->path, $prefix)) {
            return null;
        }
        return $GLOBALS['MW_CASES'][substr($request->path, strlen($prefix))] ?? null;
    }

    private static function act(string $phase, Request $request, Response $response): mixed
    {
        $case = self::caseFor($request);
        if ($case === null || $case['given']['phase'] !== $phase) {
            return null;
        }
        $given = $case['given'];
        $sets = $given['sets'] ?? [];
        if (isset($sets['status'])) {
            $response->status($sets['status']);
        }
        if (isset($sets['text'])) {
            $response->text($sets['text']);
        }
        if (isset($sets['header'])) {
            $response->header($sets['header'][0], $sets['header'][1]);
        }
        switch ($given['returns']) {
            case 'nothing':
                return null;
            case 'pair':
                return [$request, $response];
            case 'foreign_pair':
                return [$request, new Response()];
            case 'false':
                return false;
            case 'true':
                return true;
            case 'text':
                return 'nope';
            case 'own_response':
                return $response;
            case 'response':
                $spec = $given['response'];
                $fresh = (new Response())->text($spec['text'], $spec['status']);
                if (isset($spec['location'])) {
                    $fresh->header('Location', $spec['location']);
                }
                return $fresh;
        }
        throw new \LogicException('unknown returns: ' . $given['returns']);
    }

    public static function beforeProbe(Request $request, Response $response): mixed
    {
        if ((self::caseFor($request)['given']['before_returns'] ?? null) === 'false') {
            return false;
        }
        return self::act('before', $request, $response);
    }

    public static function afterProbe(Request $request, Response $response): mixed
    {
        return self::act('after', $request, $response);
    }
}

abstract class MwContractWitness
{
    public const SCOPE = '';
    public const NUMBER = 0;

    public static function beforeWitness(Request $request, Response $response): mixed
    {
        if (str_starts_with($request->path, '/mw/' . static::SCOPE . '/')) {
            $response->header('X-W' . static::NUMBER . '-Before', '1');
        }
        return null;
    }

    public static function afterWitness(Request $request, Response $response): mixed
    {
        if (str_starts_with($request->path, '/mw/' . static::SCOPE . '/')) {
            $response->header('X-W' . static::NUMBER . '-After', '1');
        }
        return null;
    }
}

class RouteProbe extends MwContractProbe { public const SCOPE = 'route'; }
class RouteW1 extends MwContractWitness { public const SCOPE = 'route'; public const NUMBER = 1; }
class RouteW2 extends MwContractWitness { public const SCOPE = 'route'; public const NUMBER = 2; }
class GlobalProbe extends MwContractProbe { public const SCOPE = 'global'; }
class GlobalW1 extends MwContractWitness { public const SCOPE = 'global'; public const NUMBER = 1; }
class GlobalW2 extends MwContractWitness { public const SCOPE = 'global'; public const NUMBER = 2; }
class PreMatchProbe extends MwContractProbe { public const SCOPE = 'pre_match'; public static bool $preMatch = true; }
class PreMatchW1 extends MwContractWitness { public const SCOPE = 'pre_match'; public const NUMBER = 1; public static bool $preMatch = true; }
class PreMatchW2 extends MwContractWitness { public const SCOPE = 'pre_match'; public const NUMBER = 2; public static bool $preMatch = true; }

foreach ([GlobalW1::class, GlobalProbe::class, GlobalW2::class, PreMatchW1::class, PreMatchProbe::class, PreMatchW2::class] as $class) {
    \Tina4\Router::use($class);
}

$handler = function (Request $request, Response $response) {
    $response->header('X-Handler', 'ran');
    $parts = explode('/', $request->path);
    $extra = $GLOBALS['MW_CASES'][end($parts)]['given']['handler_sets'] ?? [];
    if (isset($extra['header'])) {
        $response->header($extra['header'][0], $extra['header'][1]);
    }
    if (isset($extra['cookie'])) {
        $response->cookie($extra['cookie'][0], $extra['cookie'][1]);
    }
    if (isset($extra['content_disposition'])) {
        $response->header('Content-Disposition', $extra['content_disposition']);
    }
    return $response->json(['handler' => 'ran'], 200);
};
foreach (array_keys($GLOBALS['MW_CASES']) as $id) {
    \Tina4\Router::get('/mw/route/' . $id, $handler)->middleware([RouteW1::class, RouteProbe::class, RouteW2::class]);
    \Tina4\Router::get('/mw/global/' . $id, $handler);
    \Tina4\Router::get('/mw/pre_match/' . $id, $handler);
}
PHP;

    /** @return array<string, array<string, mixed>> */
    private static function cases(): array
    {
        $fixture = json_decode((string) file_get_contents(self::FIXTURE), true);
        $cases = [];
        foreach ($fixture['invariants'] as $inv) {
            foreach ($inv['cases'] as $case) {
                $cases[$case['id']] = $case;
            }
        }
        return $cases;
    }

    public static function setUpBeforeClass(): void
    {
        self::$projectDir = sys_get_temp_dir() . '/tina4-mw-contract-' . bin2hex(random_bytes(6));
        mkdir(self::$projectDir . '/src/routes', 0777, true);
        $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
        file_put_contents(
            self::$projectDir . '/index.php',
            "<?php\nrequire {$autoload};\n"
            . "(new \\Tina4\\App(basePath: __DIR__))->run('127.0.0.1', (int) \$argv[1]);\n"
        );
        file_put_contents(self::$projectDir . '/src/routes/mw_contract.php', self::APP);
        $env = [
            ...\ChildEnv::platform(), 'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'TMPDIR' => sys_get_temp_dir(),
            'TINA4_DEBUG' => 'false',
            'TINA4_SECRET' => 'mw-contract-php-secret-0123456789abcdef',
            'TINA4_OVERRIDE_CLIENT' => 'true',
            'TINA4_SUPPRESS' => 'true',
            'TINA4_NO_BROWSER' => 'true',
            'TINA4_AUTO_MIGRATE' => 'false',
            'TINA4_LOG_LEVEL' => 'DEBUG',
            'TINA4_RATE_LIMIT' => '100000',
            'MW_FIXTURE' => self::FIXTURE,
        ];
        self::$server = TestServer::startScript(self::$projectDir . '/index.php', [], $env, self::$projectDir);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
        if (self::$projectDir !== '' && is_dir(self::$projectDir)) {
            exec('rm -rf ' . escapeshellarg(self::$projectDir));
        }
    }

    /** @return array{status: int, headers: array<string, list<string>>, body: string} */
    private static function get(string $path): array
    {
        $context = stream_context_create(['http' => [
            'method' => 'GET', 'header' => "Accept: application/json\r\nConnection: close",
            'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 15,
        ]]);
        $body = (string) @file_get_contents(self::$server->base() . $path, false, $context);
        $status = 0;
        $headers = [];
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];
            } elseif (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($name))][] = trim($value);
            }
        }
        return ['status' => $status, 'headers' => $headers, 'body' => $body];
    }

    private static function header(array $reply, string $name): ?string
    {
        $values = $reply['headers'][strtolower($name)] ?? [];
        self::assertLessThanOrEqual(1, count($values), "{$name} sent " . count($values) . ' times');
        return $values[0] ?? null;
    }

    private function runCase(string $id): void
    {
        $case = self::cases()[$id];
        $then = $case['then'];
        $fixture = json_decode((string) file_get_contents(self::FIXTURE), true);
        foreach ($fixture['scopes'] as $scope) {
            $where = "{$id} [{$scope}]";
            $reply = self::get('/mw/' . $scope . '/' . strtolower($id));
            $this->assertSame($then['status'], $reply['status'], "{$where}: {$reply['body']}");
            if (array_key_exists('body', $then)) {
                $this->assertSame($then['body'], $reply['body'], $where);
            }
            if (isset($then['json_body'])) {
                $this->assertSame($then['json_body'], json_decode($reply['body'], true), $where);
            }
            if (isset($then['json_code'])) {
                $envelope = json_decode($reply['body'], true);
                $this->assertSame($then['json_code'], $envelope['code'] ?? null, "{$where}: {$reply['body']}");
                $this->assertSame($then['status'], $envelope['status'] ?? null, $where);
            }
            if (isset($then['location'])) {
                $this->assertSame($then['location'], self::header($reply, 'location'), $where);
            }
            foreach ($then['header_values'] ?? [] as $name => $value) {
                $this->assertSame($value, self::header($reply, $name), "{$where}: {$name}");
            }
            foreach ($then['headers_present'] ?? [] as $name) {
                $this->assertNotNull(self::header($reply, $name), "{$where}: missing {$name}");
            }
            foreach ($then['headers_absent'] ?? [] as $name) {
                $this->assertNull(self::header($reply, $name), "{$where}: present {$name}");
            }
            $cookieNames = array_map(
                static fn(string $v): string => trim(explode('=', $v, 2)[0]),
                $reply['headers']['set-cookie'] ?? []
            );
            foreach ($then['cookies_present'] ?? [] as $name) {
                $this->assertContains($name, $cookieNames, "{$where}: no Set-Cookie for {$name}");
            }
            if (!empty($then['logged'])) {
                usleep(100_000);
                $wanted = self::PROBE_CLASS[$scope] . '.' . $case['given']['phase'] . 'Probe' . (isset($then['log_contains']) ? ' ' . $then['log_contains'] : '');
                $this->assertStringContainsString($wanted, self::$server->log(), "{$where}: the log does not name {$wanted}");
            }
        }
    }

    public function testTheFixtureCopyIsTheSharedContract(): void
    {
        $source = strtolower((string) file_get_contents(__FILE__));
        $missing = array_filter(array_keys(self::cases()), fn(string $id): bool => !str_contains($source, str_replace('-', '', strtolower($id))));
        $this->assertSame([], array_values($missing), 'fixture cases with no test here');
        $fixture = json_decode((string) file_get_contents(self::FIXTURE), true);
        $this->assertStringContainsString('tina4-php/tests/fixtures/middleware_contract.json', implode("\n", $fixture['_comment']));
        $this->assertSame(['route', 'global', 'pre_match'], $fixture['scopes']);
        $this->assertCount(24, self::cases());
    }

    // ── before-hook-result-table ────────────────────────────────────────────

    public function testMwB01ABeforeHookThatReturnsAResponseAnswersWithItAndTheHandlerNeverRuns(): void
    {
        $this->runCase('MW-B01');
    }

    public function testMwB02ABeforeHookThatReturnsARedirectResponseSendsItWithItsLocation(): void
    {
        $this->runCase('MW-B02');
    }

    public function testMwB03ABeforeHookThatReturnsFalseOnAnUntouchedResponseSendsTheCanonical403(): void
    {
        $this->runCase('MW-B03');
    }

    public function testMwB04ABeforeHookThatReturnsFalseKeepsTheResponseItSet(): void
    {
        $this->runCase('MW-B04');
    }

    public function testMwB05ABeforeHookThatReturnsNothingContinuesToTheHandler(): void
    {
        $this->runCase('MW-B05');
    }

    public function testMwB06ABeforeHookThatReturnsTheRequestAndResponsePairContinuesToTheHandler(): void
    {
        $this->runCase('MW-B06');
    }

    public function testMwB07ABeforeHookThatLeavesA401AndReturnsNothingStopsTheChain(): void
    {
        $this->runCase('MW-B07');
    }

    public function testMwB08ABeforeHookThatLeavesA401AndReturnsThePairStopsTheChain(): void
    {
        $this->runCase('MW-B08');
    }

    public function testMwB09ABeforeHookThatLeavesExactly400StopsTheChain(): void
    {
        $this->runCase('MW-B09');
    }

    public function testMwB10ABeforeHookThatLeavesAStatusBelow400ContinuesToTheHandler(): void
    {
        $this->runCase('MW-B10');
    }

    public function testMwB11ABeforeHookThatReturnsTrueIsAProtocolErrorAndAClean500(): void
    {
        $this->runCase('MW-B11');
    }

    public function testMwB12ABeforeHookThatReturnsAStringIsAProtocolErrorAndAClean500(): void
    {
        $this->runCase('MW-B12');
    }

    public function testMwB13ABeforeHookThatReturnsAPairOfOtherObjectsIsAProtocolErrorAndAClean500(): void
    {
        $this->runCase('MW-B13');
    }

    public function testMwB14ABeforeHookThatLeavesABare401WithNoBodyStopsTheChain(): void
    {
        $this->runCase('MW-B14');
    }

    // ── after-hook-result-table ─────────────────────────────────────────────

    public function testMwA01AnAfterHookThatReturnsAResponseReplacesItAndTheAfterChainContinues(): void
    {
        $this->runCase('MW-A01');
    }

    public function testMwA02AnAfterHookThatReturnsNothingKeepsTheResponseAndTheAfterChainContinues(): void
    {
        $this->runCase('MW-A02');
    }

    public function testMwA03AnAfterHookThatReturnsFalseIsAProtocolErrorAClean500AndTheAfterChainContinues(): void
    {
        $this->runCase('MW-A03');
    }

    public function testMwA04AnAfterHookThatReturnsTheRequestAndResponsePairKeepsTheResponseLogsAWarningAndTheAfterChainContinues(): void
    {
        $this->runCase('MW-A04');
    }

    public function testMwA05AnAfterHookThatReturnsTrueIsAProtocolErrorAClean500AndTheAfterChainContinues(): void
    {
        $this->runCase('MW-A05');
    }

    public function testMwA06AnAfterHookThatLeavesA401DoesNotStopTheAfterChain(): void
    {
        $this->runCase('MW-A06');
    }

    public function testMwA07AnAfterHookThatReturnsTheResponseItWasGivenKeepsTheAfterChainGoing(): void
    {
        $this->runCase('MW-A07');
    }

    public function testMwA08AnAfterHookReplacesTheResponseAfterItsOwnBeforeHookRefused(): void
    {
        $this->runCase('MW-A08');
    }

    public function testMwA09AClean500FromAnAfterHookKeepsTheFieldsTheRequestSetAndDropsTheFailedBodys(): void
    {
        $this->runCase('MW-A09');
    }

    public function testMwA10AnAfterHookThatReturnsAPairWithAnotherResponseIsAProtocolErrorAClean500AndTheAfterChainContinues(): void
    {
        $this->runCase('MW-A10');
    }
}
