<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * The CSRF switch, the CSRF check's view of the Bearer header, and the debug
 * gallery exemption.
 *
 * Every request goes through the real Router::dispatch (TestClient) with the
 * CSRF middleware attached the way App::start() attaches it at boot.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Auth;
use Tina4\Middleware;
use Tina4\Middleware\CsrfMiddleware;
use Tina4\Request;
use Tina4\Response;
use Tina4\Router;
use Tina4\TestClient;

class CsrfAndRouteGuardsTest extends TestCase
{
    private const SECRET = 'csrf-and-guards-secret-0123456789abcdef';
    private const API_KEY = 'KKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKK';

    private const ENV_KEYS = [
        'TINA4_SECRET', 'TINA4_CSRF', 'TINA4_API_KEY', 'TINA4_DEBUG',
        'TINA4_SESSION_BACKEND', 'TINA4_SESSION_PATH',
    ];

    /** @var array<string, array{0: string|false, 1: bool, 2: mixed}> */
    private array $saved = [];

    private string $sessionPath;

    protected function setUp(): void
    {
        foreach (self::ENV_KEYS as $key) {
            $this->saved[$key] = [getenv($key), array_key_exists($key, $_ENV), $_ENV[$key] ?? null];
        }
        Router::clear();
        Middleware::reset();
        $this->sessionPath = sys_get_temp_dir() . '/tina4_csrf_guards_' . uniqid();
        mkdir($this->sessionPath, 0755, true);
        $this->setEnv('TINA4_SECRET', self::SECRET);
        $this->setEnv('TINA4_API_KEY', self::API_KEY);
        $this->setEnv('TINA4_CSRF', null);
        $this->setEnv('TINA4_DEBUG', 'false');
        $this->setEnv('TINA4_SESSION_BACKEND', 'file');
        $this->setEnv('TINA4_SESSION_PATH', $this->sessionPath);

        Router::get('/login', function (Request $request, Response $response) {
            $request->session->set('token', Auth::getToken(['sub' => 'victim']));
            return $response->json(['ok' => true]);
        });
        Router::post('/transfer', fn (Request $request, Response $response)
            => $response->json(['done_as' => $request->user]));
        Router::post('/public-write', fn (Request $request, Response $response)
            => $response->json(['ran' => true]))->noAuth();
    }

    protected function tearDown(): void
    {
        Router::clear();
        Middleware::reset();
        foreach ($this->saved as $key => [$env, $inEnvArray, $envArrayValue]) {
            $env === false ? putenv($key) : putenv("{$key}={$env}");
            if ($inEnvArray) {
                $_ENV[$key] = $envArrayValue;
            } else {
                unset($_ENV[$key]);
            }
        }
        foreach (glob($this->sessionPath . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->sessionPath);
    }

    private function setEnv(string $key, ?string $value): void
    {
        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
            return;
        }
        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
    }

    /** A value that reaches $_ENV without putenv(), as some loaders leave it. */
    private function setEnvArrayOnly(string $key, string $value): void
    {
        putenv($key);
        $_ENV[$key] = $value;
    }

    /** @return array<string, string> */
    private function victimCookie(TestClient $client): array
    {
        $line = $client->get('/login')->getList('set-cookie')[0];
        return ['Cookie' => explode(';', $line)[0]];
    }

    // ── The switch is read like every other setting ─────────────────────

    public function testTheCsrfSwitchSetOnlyInEnvArrayAttachesTheCheck(): void
    {
        $this->setEnvArrayOnly('TINA4_CSRF', 'true');
        $this->assertTrue(CsrfMiddleware::attachFromEnv());

        $client = new TestClient();
        $r = $client->post('/transfer', json: ['amount' => 100], headers: $this->victimCookie($client));
        $this->assertSame(403, $r->status, $r->body);
    }

    public function testTheCsrfOffSwitchSetOnlyInEnvArrayTurnsTheCheckOff(): void
    {
        Middleware::use(CsrfMiddleware::class);
        $this->setEnvArrayOnly('TINA4_CSRF', 'false');

        $r = (new TestClient())->post('/public-write', json: []);
        $this->assertSame(200, $r->status, $r->body);
    }

    public function testTheCsrfCheckIsOffWhenTheSwitchIsUnset(): void
    {
        $this->assertFalse(CsrfMiddleware::attachFromEnv());
        $this->assertSame(200, (new TestClient())->post('/public-write', json: [])->status);
    }

    public function testTheSampleSettingsFileStatesTheCsrfDefaultTheCodeUses(): void
    {
        $lines = array_values(array_filter(
            file(__DIR__ . '/../example/.env.example', FILE_IGNORE_NEW_LINES) ?: [],
            static fn (string $line) => str_contains($line, 'TINA4_CSRF=')
        ));
        $this->assertCount(1, $lines);
        $this->assertStringStartsWith('# TINA4_CSRF=false', $lines[0]);
        $this->assertStringContainsString('off by default', $lines[0]);
    }

    // ── Another user's token next to a session cookie ───────────────────

    /** @return array<string, array{0: string}> */
    public static function oddlySpacedBearers(): array
    {
        return [
            'trailing space' => ["Bearer %s "],
            'two spaces after the scheme' => ["Bearer  %s"],
            'trailing tab' => ["Bearer %s\t"],
        ];
    }

    #[DataProvider('oddlySpacedBearers')]
    public function testAnotherUsersTokenNeverCarriesOutTheWriteAsTheSessionsUser(string $format): void
    {
        $this->setEnv('TINA4_CSRF', 'true');
        CsrfMiddleware::attachFromEnv();
        $client = new TestClient();
        $cookie = $this->victimCookie($client);
        $other = Auth::getToken(['sub' => 'someone-else']);
        $header = ['Authorization' => sprintf($format, $other)];

        $r = $client->post('/transfer', json: [], headers: $cookie + $header);
        $this->assertNotSame(200, $r->status, $r->body);
        $this->assertStringNotContainsString('victim', $r->body);
    }

    #[DataProvider('oddlySpacedBearers')]
    public function testABearerValueTheGateWouldReadDifferentlyDoesNotSkipTheFormTokenCheck(string $format): void
    {
        // The gate reads the value after "Bearer " untrimmed and refuses a
        // padded one, so the form-token check must not step aside for it.
        $this->setEnv('TINA4_CSRF', 'true');
        CsrfMiddleware::attachFromEnv();
        $client = new TestClient();
        $cookie = $this->victimCookie($client);
        $header = ['Authorization' => sprintf($format, Auth::getToken(['sub' => 'someone-else']))];

        $r = $client->post('/public-write', json: [], headers: $cookie + $header);
        $this->assertSame(403, $r->status, $r->body);
    }

    public function testAWellFormedBearerTokenStillSkipsTheFormTokenCheck(): void
    {
        $this->setEnv('TINA4_CSRF', 'true');
        CsrfMiddleware::attachFromEnv();
        $token = Auth::getToken(['sub' => 'api-client']);

        $r = (new TestClient())->post('/transfer', json: [], headers: ['Authorization' => "Bearer {$token}"]);
        $this->assertSame(200, $r->status, $r->body);
    }

    /** @return array<string, array{0: string}> */
    public static function bearerSchemesInAnyCase(): array
    {
        return ['lower case' => ['bearer'], 'upper case' => ['BEARER'], 'mixed case' => ['BeArEr']];
    }

    #[DataProvider('bearerSchemesInAnyCase')]
    public function testTheBearerSchemeInAnyCaseSkipsTheFormTokenCheck(string $scheme): void
    {
        // The scheme name is case-insensitive (RFC 9110 s11.1): the CSRF check
        // reads it with the same helper as the route gate.
        $this->setEnv('TINA4_CSRF', 'true');
        CsrfMiddleware::attachFromEnv();
        $token = Auth::getToken(['sub' => 'api-client']);

        $r = (new TestClient())->post('/transfer', json: [], headers: ['Authorization' => "{$scheme} {$token}"]);
        $this->assertSame(200, $r->status, $r->body);
        $r = (new TestClient())->post('/public-write', json: [], headers: ['Authorization' => "{$scheme} " . self::API_KEY]);
        $this->assertSame(200, $r->status, $r->body);
    }

    public function testAPaddedValueAfterALowerCaseSchemeStillDoesNotSkip(): void
    {
        $this->setEnv('TINA4_CSRF', 'true');
        CsrfMiddleware::attachFromEnv();
        $client = new TestClient();
        $cookie = $this->victimCookie($client);
        $header = ['Authorization' => 'bearer ' . Auth::getToken(['sub' => 'someone-else']) . ' '];

        $r = $client->post('/public-write', json: [], headers: $cookie + $header);
        $this->assertSame(403, $r->status, $r->body);
    }

    // ── A role or permission guard on a route also marked public ────────

    private function guardedPublicRoutes(): void
    {
        $ran = fn (Request $request, Response $response) => $response->json(['ran' => true]);
        Router::post('/purge-a', $ran)->role('admin')->noAuth();
        Router::post('/purge-b', $ran)->noAuth()->role('admin');
        Router::post('/purge-p', $ran)->can('orders.delete')->noAuth();
        Router::get('/report-a', $ran)->role('admin')->noAuth();
    }

    public function testAGuardedRouteMarkedPublicRefusesAnAnonymousCaller(): void
    {
        $this->guardedPublicRoutes();
        $client = new TestClient();
        foreach (['/purge-a', '/purge-b', '/purge-p'] as $path) {
            $r = $client->post($path, json: []);
            $this->assertSame(401, $r->status, $path);
            $this->assertStringNotContainsString('ran', $r->body);
        }
        $this->assertSame(401, $client->get('/report-a')->status);
    }

    public function testAGuardedRouteMarkedPublicAdmitsTheRightRoleAndRefusesTheWrongOne(): void
    {
        $this->guardedPublicRoutes();
        $client = new TestClient();
        $admin = ['Authorization' => 'Bearer ' . Auth::getToken(['sub' => 'a', 'roles' => ['admin']])];
        $user = ['Authorization' => 'Bearer ' . Auth::getToken(['sub' => 'u', 'roles' => ['user']])];
        $deleter = ['Authorization' => 'Bearer ' . Auth::getToken(['sub' => 'd', 'permissions' => ['orders.delete']])];

        foreach (['/purge-a', '/purge-b'] as $path) {
            $this->assertSame(200, $client->post($path, json: [], headers: $admin)->status, $path);
            $this->assertSame(403, $client->post($path, json: [], headers: $user)->status, $path);
        }
        $this->assertSame(200, $client->post('/purge-p', json: [], headers: $deleter)->status);
        $this->assertSame(403, $client->post('/purge-p', json: [], headers: $user)->status);
        $this->assertSame(200, $client->get('/report-a', headers: $admin)->status);
    }

    public function testSwaggerDocumentsAGuardedPublicRouteAsNeedingAToken(): void
    {
        $this->guardedPublicRoutes();
        Router::post('/public-write-2', fn (Request $request, Response $response)
            => $response->json(['ran' => true]))->noAuth();
        $spec = \Tina4\Swagger::generate();

        foreach ([['/purge-a', 'post'], ['/purge-b', 'post'], ['/purge-p', 'post'], ['/report-a', 'get']] as [$path, $method]) {
            $operation = $spec['paths'][$path][$method];
            $this->assertNotEmpty($operation['security'] ?? [], "{$method} {$path} documented as public");
            $this->assertArrayHasKey('401', $operation['responses'], "{$method} {$path}");
        }
        $this->assertEmpty($spec['paths']['/public-write-2']['post']['security'] ?? [], 'an unguarded ->noAuth() route stays public');
    }

    // ── Debug mode opens the shipped gallery demos, not the app's routes ─

    public function testDebugModeDoesNotOpenTheApplicationsOwnRoutesUnderTheGalleryPaths(): void
    {
        $this->setEnv('TINA4_DEBUG', 'true');
        $ran = fn (Request $request, Response $response) => $response->json(['handler_ran' => true]);
        Router::post('/api/gallery/orders', $ran);
        Router::delete('/api/gallery/orders/{id}', $ran);
        Router::get('/gallery/private', $ran)->secure();

        $client = new TestClient();
        $this->assertSame(401, $client->post('/api/gallery/orders', json: [])->status);
        $this->assertSame(401, $client->delete('/api/gallery/orders/7')->status);
        $this->assertSame(401, $client->get('/gallery/private')->status);
    }

    public function testTheShippedGalleryDemosAreOpenInDebugModeOnly(): void
    {
        Router::galleryRoutes(function (): void {
            Router::post('/api/gallery/products', fn (Request $request, Response $response)
                => $response->json(['created' => true]));
        });
        $client = new TestClient();

        $this->setEnv('TINA4_DEBUG', 'false');
        $this->assertSame(401, $client->post('/api/gallery/products', json: [])->status);

        $this->setEnv('TINA4_DEBUG', 'true');
        $this->assertSame(200, $client->post('/api/gallery/products', json: [])->status);
    }

    public function testEveryShippedGalleryRouteFileRegistersItsRoutesAsGalleryDemos(): void
    {
        $this->setEnv('TINA4_DEBUG', 'true');
        foreach (glob(__DIR__ . '/../Tina4/gallery/*/src/routes/{,*/}*.php', GLOB_BRACE) ?: [] as $file) {
            $source = (string)file_get_contents($file);
            $this->assertStringContainsString('Router::galleryRoutes(', $source, basename($file));
        }
        require __DIR__ . '/../Tina4/gallery/rest-api/src/routes/api/gallery_hello.php';
        $this->assertContains((new TestClient())->post('/api/gallery/hello', json: ['name' => 'x'])->status, [200, 201]);
    }

    // ── A write authenticated by the API key is not a browser form ──────

    public function testTheApiKeySkipsTheFormTokenCheck(): void
    {
        $this->setEnv('TINA4_CSRF', 'true');
        CsrfMiddleware::attachFromEnv();

        $r = (new TestClient())->post('/public-write', json: [], headers: ['Authorization' => 'Bearer ' . self::API_KEY]);
        $this->assertSame(200, $r->status, $r->body);
    }

    public function testAWrongApiKeyDoesNotSkipTheFormTokenCheck(): void
    {
        $this->setEnv('TINA4_CSRF', 'true');
        CsrfMiddleware::attachFromEnv();

        $r = (new TestClient())->post('/public-write', json: [], headers: ['Authorization' => 'Bearer ' . str_repeat('X', 40)]);
        $this->assertSame(403, $r->status, $r->body);
    }
}
