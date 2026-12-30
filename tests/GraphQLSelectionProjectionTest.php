<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * A selection set returns the selected fields, whatever the resolver hands back.
 *
 * Same cases as tina4-ruby's spec/graphql_selection_projection_spec.rb, so the
 * four frameworks are held to one behaviour:
 *
 *  - a resolver returning `$db->fetch(...)` (a DatabaseResult) or `all()` /
 *    `where()` (a ModelCollection) came back as ONE object with every selected
 *    field null, though the field's type is a list. A result is now its rows and
 *    a collection its records;
 *  - an ORM record answered `secret_note` with null: the model holds it as the
 *    property `$secretNote`. A record is now read through toDict();
 *  - two GraphQL validation rules (spec 5.3.1 and 5.3.3) keep a response to the
 *    fields the schema declares. A field the type does not declare is refused, so
 *    a `SELECT *` resolver cannot be asked for a column the type leaves out
 *    (`hidden_hash` below), and an object-typed field with no selection set is
 *    refused. Before, `{ viaFetch }` sent every column, `hidden_hash` included.
 *
 * Real SQLite file, real ORM, the real GraphQL engine, and the real registered
 * endpoint through the real front controller (TestClient). No doubles.
 */

use PHPUnit\Framework\TestCase;
use Tina4\Database\Database;
use Tina4\GraphQL;
use Tina4\ORM;
use Tina4\Router;
use Tina4\TestClient;

class GqlSelItem extends ORM
{
    public string $tableName = 'gql_sel_item';
    public string $primaryKey = 'id';
    public ?int $id = null;
    public ?string $name = null;
    public ?string $secretNote = null;
    public ?bool $active = null;
}

class GraphQLSelectionProjectionTest extends TestCase
{
    private const ENDPOINT = '/gql-selection-projection';

    private string $file;
    private Database $db;
    private GraphQL $gql;

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'gqlsel') . '.db';
        $this->db = new Database('sqlite:///' . $this->file);
        ORM::bindDatabase($this->db);
        $this->db->execute('CREATE TABLE gql_sel_item (id INTEGER PRIMARY KEY, name VARCHAR(20), '
            . 'secret_note VARCHAR(20), active BOOLEAN, hidden_hash VARCHAR(40))');
        foreach ([[1, 'alpha', 's0', 1, 'h-alpha'], [2, 'bravo', 's1', 0, 'h-bravo']] as $row) {
            $this->db->execute('INSERT INTO gql_sel_item (id, name, secret_note, active, hidden_hash) VALUES (?, ?, ?, ?, ?)', $row);
        }

        $db = $this->db;
        $gql = new GraphQL();
        $gql->fromOrm(new GqlSelItem($db));
        // fromOrm() declares the TABLE's columns, hidden_hash included. The other
        // three frameworks declare the model's fields; declare those here so the
        // cases match.
        $gql->addType('GqlSelItem', ['id' => 'ID', 'name' => 'String', 'secret_note' => 'String', 'active' => 'Boolean']);
        $gql->addQuery('viaFetch', [], '[GqlSelItem]', fn () => $db->fetch('SELECT * FROM gql_sel_item ORDER BY id'));
        $gql->addQuery('viaAll', [], '[GqlSelItem]', fn () => (new GqlSelItem())->all());
        $gql->addQuery('viaWhere', [], '[GqlSelItem]', fn () => (new GqlSelItem())->where('id > ?', [1]));
        $gql->addQuery('viaRecords', [], '[GqlSelItem]', fn () => [GqlSelItem::findById(1), GqlSelItem::findById(2)]);
        $gql->addQuery('viaFind', [], 'GqlSelItem', fn () => GqlSelItem::findById(1));
        // Rows holding a real false, the way a resolver maps DB rows.
        $gql->addQuery('viaRows', [], '[GqlSelItem]', fn () => array_map(
            static fn (array $row): array => array_merge($row, ['active' => (int) $row['active'] === 1]),
            $db->fetch('SELECT * FROM gql_sel_item ORDER BY id')->toArray()
        ));
        $gql->addQuery('viaRow', [], 'GqlSelItem', fn () => ['name' => 'bravo', 'active' => false]);
        $gql->addQuery('itemCount', [], 'Int', fn () => 2);
        $this->gql = $gql;
    }

    protected function tearDown(): void
    {
        Router::clear();
        $this->db->close();
        @unlink($this->file);
    }

    private function data(string $query, string $field): mixed
    {
        $result = $this->gql->execute($query);
        $this->assertArrayNotHasKey('errors', $result, json_encode($result));
        return $result['data'][$field];
    }

    private function assertRefused(string $query, string $message): void
    {
        $result = $this->gql->execute($query);
        $this->assertNull($result['data'], json_encode($result));
        $this->assertSame([$message], array_column($result['errors'], 'message'), json_encode($result));
    }

    public function testFromOrmListAndSingleQueriesKeepToTheSelectedFields(): void
    {
        $this->assertSame([['name' => 'alpha'], ['name' => 'bravo']], $this->data('{ gqlSelItems { name } }', 'gqlSelItems'));
        $this->assertSame(['name' => 'alpha'], $this->data('{ gqlSelItem(id: "1") { name } }', 'gqlSelItem'));
    }

    public function testDatabaseResultIsProjectedToTheSelectedFields(): void
    {
        $this->assertSame([['name' => 'alpha'], ['name' => 'bravo']], $this->data('{ viaFetch { name } }', 'viaFetch'));
    }

    public function testOrmRecordIsProjectedToTheSelectedFields(): void
    {
        $this->assertSame(['name' => 'alpha'], $this->data('{ viaFind { name } }', 'viaFind'));
        $this->assertSame(['secret_note' => 's0'], $this->data('{ viaFind { secret_note } }', 'viaFind'));
    }

    public function testEachRecordInAModelCollectionResolvesItsFields(): void
    {
        $this->assertSame([['id' => 1, 'name' => 'alpha'], ['id' => 2, 'name' => 'bravo']], $this->data('{ viaAll { id name } }', 'viaAll'));
        $this->assertSame([['name' => 'bravo']], $this->data('{ viaWhere { name } }', 'viaWhere'));
        $this->assertSame([['name' => 'alpha'], ['name' => 'bravo']], $this->data('{ viaRecords { name } }', 'viaRecords'));
        $this->assertSame([['secret_note' => 's0'], ['secret_note' => 's1']], $this->data('{ viaRecords { secret_note } }', 'viaRecords'));
    }

    public function testAFalseFieldStaysFalse(): void
    {
        $this->assertSame(
            [['name' => 'alpha', 'active' => true], ['name' => 'bravo', 'active' => false]],
            $this->data('{ viaRows { name active } }', 'viaRows')
        );
        $this->assertSame(['active' => false], $this->data('{ viaRow { active } }', 'viaRow'));
    }

    public function testAFieldTheTypeDoesNotDeclareIsRefused(): void
    {
        $message = 'Cannot query field "hidden_hash" on type "GqlSelItem".';
        $this->assertRefused('{ viaFetch { name hidden_hash } }', $message);
        $this->assertRefused('{ viaFind { hidden_hash } }', $message);
        $this->assertRefused('{ viaFetch { ...F } } fragment F on GqlSelItem { name hidden_hash }', $message);
        $this->assertRefused('{ viaFetch { ... on GqlSelItem { hidden_hash } } }', $message);
    }

    public function testAnObjectFieldWithoutASelectionSetIsRefused(): void
    {
        $this->assertRefused('{ viaFetch }', 'Field "viaFetch" of type "[GqlSelItem]" must have a selection of subfields.');
        $this->assertRefused('{ viaFind }', 'Field "viaFind" of type "GqlSelItem" must have a selection of subfields.');
    }

    public function testScalarsAndTypenameAreStillAnswered(): void
    {
        $this->assertSame(2, $this->data('{ itemCount }', 'itemCount'));
        $this->assertSame('alpha', $this->data('{ viaFind { __typename name } }', 'viaFind')['name']);
    }

    public function testUnselectedAndUndeclaredColumnsStayOutOfTheHttpResponse(): void
    {
        Router::clear();
        $this->gql->register(self::ENDPOINT);
        $client = new TestClient();
        foreach (['viaFetch', 'viaFind', 'viaAll'] as $field) {
            $r = $client->post(self::ENDPOINT, ['query' => "{ {$field} { name } }"]);
            $this->assertSame(200, $r->status);
            $this->assertStringContainsString('alpha', $r->body);
            foreach (['secret_note', 's0', 'hidden_hash', 'h-alpha'] as $leaked) {
                $this->assertStringNotContainsString($leaked, $r->body, "{$field} sent {$leaked}: {$r->body}");
            }
        }
        foreach (['{ viaFetch }', '{ viaFind }', '{ viaFetch { name hidden_hash } }'] as $query) {
            $r = $client->post(self::ENDPOINT, ['query' => $query]);
            $this->assertSame(200, $r->status);
            $this->assertStringNotContainsString('h-alpha', $r->body, "{$query}: {$r->body}");
            $this->assertArrayHasKey('errors', $r->json() ?? [], "{$query}: {$r->body}");
        }
    }
}
