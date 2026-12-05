<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * AutoCrud secureReads: an opt-in token requirement on the read routes.
 *
 * ADR-0094, as amended on 2026-12-05: register(..., secureReads: true) and
 * discover(..., secureReads: true) make the list and get-by-id routes require a
 * token, exactly as ->secure() does, and the route list and Swagger report them
 * as secured. The default stays false: reads are public, with no change in
 * behaviour.
 *
 * NO MOCKS: a real SQLite database, real ORM models (one discovered from a real
 * model file on disk), real tokens, Router::dispatch through TestClient and the
 * real Swagger generator. Case names match tina4-python, tina4-ruby and
 * tina4-nodejs.
 */

use PHPUnit\Framework\TestCase;
use Tina4\Auth;
use Tina4\AutoCrud;
use Tina4\Database\SQLite3Adapter;
use Tina4\ORM;
use Tina4\Router;
use Tina4\Swagger;
use Tina4\TestClient;

class SecureReadItem extends ORM
{
    public string $tableName = 'secure_read_item';
    public string $primaryKey = 'id';
    public ?int $id = null;
    public ?string $name = null;
}

class AutoCrudSecureReadsTest extends TestCase
{
    private const SECRET = 'autocrud-secure-reads-secret-0123456789abcdef';

    private SQLite3Adapter $db;
    private string|false $priorSecret = false;
    private string $modelsDir = '';

    protected function setUp(): void
    {
        $this->priorSecret = getenv('TINA4_SECRET');
        putenv('TINA4_SECRET=' . self::SECRET);
        $_ENV['TINA4_SECRET'] = self::SECRET;
        Router::clear();
        $this->db = new SQLite3Adapter(':memory:');
        foreach (['secure_read_item', 'discovered_read_item'] as $table) {
            $this->db->exec("CREATE TABLE {$table} (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)");
            $this->db->exec("INSERT INTO {$table} (name) VALUES ('first row')");
        }
        ORM::bindDatabase($this->db);
    }

    protected function tearDown(): void
    {
        Router::clear();
        $this->db->close();
        if ($this->modelsDir !== '') {
            array_map('unlink', glob($this->modelsDir . '/*.php') ?: []);
            @rmdir($this->modelsDir);
        }
        if ($this->priorSecret === false) {
            putenv('TINA4_SECRET');
            unset($_ENV['TINA4_SECRET']);
        } else {
            putenv('TINA4_SECRET=' . $this->priorSecret);
            $_ENV['TINA4_SECRET'] = $this->priorSecret;
        }
    }

    private function registered(bool $secureReads): void
    {
        $crud = new AutoCrud($this->db);
        if ($secureReads) {
            $crud->register(SecureReadItem::class, secureReads: true);
        } else {
            $crud->register(SecureReadItem::class);
        }
        $crud->generateRoutes();
    }

    /** @return array<string, string> */
    private function token(): array
    {
        return ['Authorization' => 'Bearer ' . Auth::getToken(['sub' => 'reader'], self::SECRET, 600)];
    }

    /** @return array<string, mixed> */
    private function route(string $method, string $path): array
    {
        $matches = array_values(array_filter(Router::getRoutes(), static fn ($r) => $r['method'] === $method && $r['path'] === $path));
        $this->assertCount(1, $matches);
        return $matches[0];
    }

    /** @return array<int, string> */
    private function names(string $body): array
    {
        return array_map(static fn (array $r): string => $r['name'], json_decode($body, true)['records']);
    }

    public function testAutocrudSecureReadsRefusesAnAnonymousList(): void
    {
        $this->registered(true);
        $result = (new TestClient())->get('/api/secure_read_item');
        $this->assertSame(401, $result->status);
        $this->assertStringNotContainsString('first row', $result->body);
    }

    public function testAutocrudSecureReadsRefusesAnAnonymousGetById(): void
    {
        $this->registered(true);
        $result = (new TestClient())->get('/api/secure_read_item/1');
        $this->assertSame(401, $result->status);
        $this->assertStringNotContainsString('first row', $result->body);
    }

    public function testAutocrudSecureReadsServesAnAuthorisedRead(): void
    {
        $this->registered(true);
        $client = new TestClient();
        $listed = $client->get('/api/secure_read_item', $this->token());
        $this->assertSame(200, $listed->status);
        $this->assertSame(['first row'], $this->names($listed->body));
        $one = $client->get('/api/secure_read_item/1', $this->token());
        $this->assertSame(200, $one->status);
        $this->assertSame('first row', json_decode($one->body, true)['name']);
    }

    public function testAutocrudSecureReadsIsReportedInRouteListsAndSwagger(): void
    {
        $this->registered(true);
        foreach (['/api/secure_read_item', '/api/secure_read_item/{id}'] as $path) {
            $route = $this->route('GET', $path);
            $this->assertTrue($route['secure'], $path);
            $this->assertTrue($route['auth_required'], $path);
        }
        $spec = Swagger::generate();
        foreach (['/api/secure_read_item', '/api/secure_read_item/{id}'] as $path) {
            $operation = $spec['paths'][$path]['get'];
            $this->assertNotEmpty($operation['security'] ?? [], $path);
            $this->assertArrayHasKey('401', $operation['responses'], $path);
        }
    }

    public function testAutocrudReadsStayPublicByDefault(): void
    {
        $this->registered(false);
        $client = new TestClient();
        $listed = $client->get('/api/secure_read_item');
        $this->assertSame(200, $listed->status);
        $this->assertSame(['first row'], $this->names($listed->body));
        $one = $client->get('/api/secure_read_item/1');
        $this->assertSame(200, $one->status);
        $this->assertSame('first row', json_decode($one->body, true)['name']);
        $this->assertFalse($this->route('GET', '/api/secure_read_item')['auth_required']);
        $this->assertEmpty(Swagger::generate()['paths']['/api/secure_read_item']['get']['security'] ?? []);
        // Writes stay secure by default either way.
        $this->assertSame(401, $client->post('/api/secure_read_item', ['name' => 'x'])->status);
    }

    public function testAutocrudDiscoverHonoursSecureReads(): void
    {
        $this->modelsDir = sys_get_temp_dir() . '/tina4_secure_reads_' . bin2hex(random_bytes(4));
        mkdir($this->modelsDir);
        file_put_contents($this->modelsDir . '/DiscoveredReadItem.php', <<<'PHP'
            <?php
            class DiscoveredReadItem extends \Tina4\ORM
            {
                public string $tableName = 'discovered_read_item';
                public string $primaryKey = 'id';
                public ?int $id = null;
                public ?string $name = null;
            }
            PHP);
        $crud = new AutoCrud($this->db);
        $this->assertSame(['DiscoveredReadItem'], $crud->discover($this->modelsDir, secureReads: true));
        $crud->generateRoutes();
        $client = new TestClient();
        $this->assertSame(401, $client->get('/api/discovered_read_item')->status);
        $this->assertSame(401, $client->get('/api/discovered_read_item/1')->status);
        $listed = $client->get('/api/discovered_read_item', $this->token());
        $this->assertSame(200, $listed->status);
        $this->assertSame(['first row'], $this->names($listed->body));
    }
}
