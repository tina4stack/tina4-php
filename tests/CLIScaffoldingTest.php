<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


/**
 * Tina4 — The Intelligent Native Application 4ramework
 * Copyright (c) 2026 Code Infinity
 * License: MPL-2.0 https://mozilla.org/MPL/2.0/
 *
 * CLI Scaffolding — tests for the generator helper functions and
 * the generate model/route/migration/middleware commands.
 *
 * The generator functions are defined in bin/tina4php as top-level functions.
 * We require the file once (with $argv set to avoid side effects),
 * then test each generator by pointing it at a temp directory.
 */

use PHPUnit\Framework\TestCase;

class CLIScaffoldingTest extends TestCase
{
    private string $origCwd;
    private string $tempDir;

    /**
     * The field type map from the CLI script — defined here because
     * $FIELD_TYPE_MAP is a local variable in bin/tina4php, not global.
     */
    private static array $fieldTypeMap = [
        'string'   => ['php' => 'string',  'default' => "''",    'sql' => 'VARCHAR(255)', 'nullable' => false],
        'str'      => ['php' => 'string',  'default' => "''",    'sql' => 'VARCHAR(255)', 'nullable' => false],
        'int'      => ['php' => 'int',     'default' => 'null',  'sql' => 'INTEGER',      'nullable' => true],
        'integer'  => ['php' => 'int',     'default' => 'null',  'sql' => 'INTEGER',      'nullable' => true],
        'float'    => ['php' => 'float',   'default' => 'null',  'sql' => 'DECIMAL(10,2)','nullable' => true],
        'numeric'  => ['php' => 'float',   'default' => 'null',  'sql' => 'DECIMAL(10,2)','nullable' => true],
        'decimal'  => ['php' => 'float',   'default' => 'null',  'sql' => 'DECIMAL(10,2)','nullable' => true],
        'bool'     => ['php' => 'bool',    'default' => 'false', 'sql' => 'TINYINT(1)',   'nullable' => false],
        'boolean'  => ['php' => 'bool',    'default' => 'false', 'sql' => 'TINYINT(1)',   'nullable' => false],
        'text'     => ['php' => 'string',  'default' => "''",    'sql' => 'TEXT',         'nullable' => false],
        'datetime' => ['php' => 'string',  'default' => 'null',  'sql' => 'TIMESTAMP',   'nullable' => true],
        'blob'     => ['php' => 'string',  'default' => 'null',  'sql' => 'BLOB',        'nullable' => true],
    ];

    /**
     * Load the generator functions from bin/tina4php without executing the CLI.
     * Uses the PHP tokenizer to extract function definitions, avoiding conflicts
     * with PortConfigTest which also loads resolveHostPort separately.
     */
    public static function setUpBeforeClass(): void
    {
        // NOTE: no early `return` on function_exists('tableNameFromClass'). Another
        // test (GenerateModelReservedTableTest) also extracts a SUBSET of these
        // functions; an early return here would skip the ones it did not define
        // (e.g. generateMigration) and fatal at call time. The per-function guard
        // (`function_exists($fname) continue`) and per-const guard below make the
        // scan idempotent, so re-running it fills only what is missing.
        $binPath = __DIR__ . '/../bin/tina4php';
        $source = file_get_contents($binPath);
        $tokens = token_get_all($source);

        $functionNames = [
            'tableNameFromClass', 'snakeSlug', 'parseFields', 'fieldsOrDefault', 'parseFlags',
            'aiFill', 'extendMarker', 'everyToCron',
            // Reserved-word / pluralize helpers (3.13.117 — Python parity).
            // generateModel / generateMigration route the table name through
            // toTableNameWithTransform, so this harness must extract it too
            // or the direct-call tests fatal with "undefined function".
            // resolveTable (issue #123) is now the entry point every generator
            // calls, so it MUST be extracted or generateModel/Crud/Seeder/Form/View
            // fatal with "undefined function resolveTable" at call time.
            'pluralizeTable', 'toTableNameWithTransform', 'resolveTable',
            'generateModel', 'generateRoute', 'generateMigration',
            'generateMiddleware', 'generateTest', 'generateForm',
            'generateView', 'generateCrud', 'generateCrudAdminRoute',
            'copyCrudTemplates', 'emitCrudGateTest', 'generateAuth',
            'generateService', 'generateQueue', 'generateValidator',
            'generateSeeder', 'generateWebsocket', 'generateListener',
            // Co-emitted-test helpers (Phase 4): the shared writer + the per-
            // generator content builders the generators above now call.
            'writeTest', 'pascalCase', 'sampleLiteral',
            // Checked-write helpers every generator now writes through (#232).
            'tina4Mkdirs', 'tina4MissingDirs', 'tina4WriteFile', 'tina4AssertWritable', 'tina4Track',
            'emitModelTest', 'emitRouteStubTest', 'emitMiddlewareTest',
            'emitServiceTest', 'emitQueueTest', 'emitValidatorTest',
            'emitSeederTest', 'emitWebsocketTest', 'emitListenerTest',
            'emitAuthTest', 'emitMigrationTest',
            // ADR-0122 foreign key field specs: generateModel/Crud/Migration parse
            // them, generateMigration checks the referenced table, and the model
            // and crud test emitters create a constrained parent's table first.
            'parseFkSpecs', 'migrationCreatesTable', 'fkParentSetupLines',
        ];

        // The extractor below pulls FUNCTIONS only, but fieldsOrDefault() and
        // emitModelTest() read the file-scope DEFAULT_FIELDS constant. Lift its
        // value straight out of the real source rather than restating the
        // literal here, so this harness can never drift from bin/tina4php.
        if (!defined('DEFAULT_FIELDS') && preg_match('/^const DEFAULT_FIELDS\s*=\s*(.+);$/m', $source, $dfMatch)) {
            eval('define(\'DEFAULT_FIELDS\', ' . $dfMatch[1] . ');');
        }
        // Same trick for SQL_RESERVED_TABLE_NAMES — the reserved-word list is a
        // top-level `const` that toTableNameWithTransform() reads. Lift its
        // literal (the entire array up to the trailing `];`) via a multiline
        // regex so the harness never restates it.
        if (!defined('SQL_RESERVED_TABLE_NAMES')
            && preg_match('/^const SQL_RESERVED_TABLE_NAMES\s*=\s*(\[[\s\S]*?\]);\s*$/m', $source, $rwMatch)) {
            eval('define(\'SQL_RESERVED_TABLE_NAMES\', ' . $rwMatch[1] . ');');
        }

        // ADR-0122: parseFkSpecs() reads the file-scope FK_ACTIONS constant.
        if (!defined('FK_ACTIONS') && preg_match('/^const FK_ACTIONS\s*=\s*(\[.*\]);$/m', $source, $fkMatch)) {
            eval('define(\'FK_ACTIONS\', ' . $fkMatch[1] . ');');
        }

        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
                continue;
            }
            // Find function name
            $nameIdx = null;
            for ($j = $i + 1; $j < $count; $j++) {
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) continue;
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                    $nameIdx = $j;
                }
                break;
            }
            if ($nameIdx === null) continue;
            $fname = $tokens[$nameIdx][1];
            if (!in_array($fname, $functionNames, true)) continue;
            if (function_exists($fname)) continue;

            // Extract from 'function' keyword to matching closing brace
            $startLine = $tokens[$i][2];
            // Find opening brace
            $braceDepth = 0;
            $foundOpen = false;
            $endIdx = $i;
            for ($j = $i; $j < $count; $j++) {
                $t = $tokens[$j];
                $ch = is_array($t) ? $t[1] : $t;
                if ($ch === '{') {
                    $braceDepth++;
                    $foundOpen = true;
                } elseif ($ch === '}') {
                    $braceDepth--;
                    if ($foundOpen && $braceDepth === 0) {
                        $endIdx = $j;
                        break;
                    }
                }
            }

            // Reconstruct function source from tokens
            $funcSource = '';
            for ($j = $i; $j <= $endIdx; $j++) {
                $funcSource .= is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
            }

            eval($funcSource);
        }
    }

    protected function setUp(): void
    {
        $this->origCwd = getcwd();
        $this->tempDir = sys_get_temp_dir() . '/tina4-cli-test-' . getmypid() . '-' . uniqid();
        mkdir($this->tempDir, 0755, true);
        chdir($this->tempDir);
    }

    protected function tearDown(): void
    {
        chdir($this->origCwd);
        if (is_dir($this->tempDir)) {
            $this->rmdirRecursive($this->tempDir);
        }
    }

    private function rmdirRecursive(string $dir): void
    {
        $entries = scandir($dir);
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $this->rmdirRecursive($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }

    // ── tableNameFromClass ─────────────────────────────────────────

    public function testTableNameSimple(): void
    {
        $this->assertEquals('product', tableNameFromClass('Product'));
    }

    public function testTableNameCamelCase(): void
    {
        $this->assertEquals('product_category', tableNameFromClass('ProductCategory'));
    }

    public function testTableNameSingleWord(): void
    {
        $this->assertEquals('user', tableNameFromClass('User'));
    }

    public function testTableNameMultipleWords(): void
    {
        $this->assertEquals('order_line_item', tableNameFromClass('OrderLineItem'));
    }

    public function testTableNameAllCaps(): void
    {
        // "API" => "api" (heuristic)
        $result = tableNameFromClass('API');
        $this->assertEquals(strtolower($result), $result);
    }

    // ── parseFields ────────────────────────────────────────────────

    public function testParseFieldsSimple(): void
    {
        $result = parseFields('name:string,price:float');
        $this->assertCount(2, $result);
        $this->assertEquals(['name', 'string'], $result[0]);
        $this->assertEquals(['price', 'float'], $result[1]);
    }

    public function testParseFieldsWithSpaces(): void
    {
        $result = parseFields(' name : string , price : float ');
        $this->assertCount(2, $result);
        $this->assertEquals(['name', 'string'], $result[0]);
        $this->assertEquals(['price', 'float'], $result[1]);
    }

    public function testParseFieldsDefaultsToString(): void
    {
        $result = parseFields('name,age');
        $this->assertCount(2, $result);
        $this->assertEquals(['name', 'string'], $result[0]);
        $this->assertEquals(['age', 'string'], $result[1]);
    }

    public function testParseFieldsEmpty(): void
    {
        $result = parseFields('');
        $this->assertEmpty($result);
    }

    public function testParseFieldsWhitespaceOnly(): void
    {
        $result = parseFields('   ');
        $this->assertEmpty($result);
    }

    public function testParseFieldsAllTypes(): void
    {
        $result = parseFields('a:string,b:int,c:float,d:bool,e:text,f:datetime,g:blob');
        $this->assertCount(7, $result);
        $this->assertEquals('int', $result[1][1]);
        $this->assertEquals('bool', $result[3][1]);
        $this->assertEquals('datetime', $result[5][1]);
    }

    public function testParseFieldsSingleField(): void
    {
        $result = parseFields('name:string');
        $this->assertCount(1, $result);
        $this->assertEquals(['name', 'string'], $result[0]);
    }

    // ── parseFlags ─────────────────────────────────────────────────

    public function testParseFlagsKeyValue(): void
    {
        [$flags, $positional] = parseFlags(['--fields', 'name:string']);
        $this->assertEquals('name:string', $flags['fields']);
        $this->assertEmpty($positional);
    }

    public function testParseFlagsEqualsSyntax(): void
    {
        [$flags, $positional] = parseFlags(['--fields=name:string,price:float']);
        $this->assertEquals('name:string,price:float', $flags['fields']);
    }

    public function testParseFlagsBooleanFlag(): void
    {
        [$flags, $positional] = parseFlags(['--no-migration']);
        $this->assertTrue($flags['no-migration']);
    }

    public function testParseFlagsPositionalArgs(): void
    {
        [$flags, $positional] = parseFlags(['model', 'Product', '--fields', 'name:string']);
        $this->assertEquals('name:string', $flags['fields']);
        $this->assertEquals(['model', 'Product'], $positional);
    }

    public function testParseFlagsEmpty(): void
    {
        [$flags, $positional] = parseFlags([]);
        $this->assertEmpty($flags);
        $this->assertEmpty($positional);
    }

    public function testParseFlagsMultipleFlags(): void
    {
        [$flags, ] = parseFlags(['--fields', 'name:string', '--model', 'Product', '--verbose']);
        $this->assertEquals('name:string', $flags['fields']);
        $this->assertEquals('Product', $flags['model']);
        $this->assertTrue($flags['verbose']);
    }

    // ── generateModel ──────────────────────────────────────────────

    public function testGenerateModelCreatesFile(): void
    {
        ob_start();
        generateModel('Product', ['no-migration' => true], self::$fieldTypeMap);
        ob_end_clean();

        $this->assertFileExists('src/orm/Product.php');
        $content = file_get_contents('src/orm/Product.php');
        $this->assertStringContainsString('class Product', $content);
        $this->assertStringContainsString("tableName = 'product'", $content);
        $this->assertStringContainsString('primaryKey', $content);
    }

    public function testGenerateModelWithFields(): void
    {
        ob_start();
        generateModel('Invoice', ['fields' => 'amount:float,status:string', 'no-migration' => true], self::$fieldTypeMap);
        ob_end_clean();

        $content = file_get_contents('src/orm/Invoice.php');
        $this->assertStringContainsString('$amount', $content);
        $this->assertStringContainsString('$status', $content);
        $this->assertStringContainsString('float', $content);
    }

    /**
     * The ONE pluralisation rule (regression for the double-pluralisation bug):
     * the route path, route file and list/page template are the SINGLE plural of
     * the singular base -- pluralizeTable(tableNameFromClass($name)) -- never the
     * plural of an already-pluralised table. `order` is a SQL reserved word, so
     * the TABLE is pluralised to `orders`; the route must be `orders`, NOT
     * `orderss`. The migration stays `create_orders`.
     */
    public function testCrudReservedWordClassKeysOffTheTable(): void
    {
        // ADR-0094: the admin route FILE, the /admin path and the AutoCrud REST
        // path all key off the TABLE. `order` is a SQL reserved word, so the
        // table is pluralised to `orders`; the route file is src/routes/orders.php
        // and the page is /admin/orders — never double-pluralised (orderss).
        ob_start();
        generateCrud('Order', ['fields' => 'total:float'], self::$fieldTypeMap);
        ob_end_clean();

        $this->assertFileExists('src/routes/orders.php');
        $this->assertFileDoesNotExist('src/routes/orderss.php');
        $route = file_get_contents('src/routes/orders.php');
        $this->assertStringContainsString('/admin/orders', $route);
        $this->assertStringNotContainsString('orderss', $route);

        $this->assertFileExists('src/orm/Order.php');
        $this->assertNotEmpty(glob('migrations/*create_orders.sql'));
        $this->assertEmpty(glob('migrations/*create_orderss.sql'));
    }

    public function testCrudPlainWordClassKeepsSingularTable(): void
    {
        ob_start();
        generateCrud('Product', ['fields' => 'name:string'], self::$fieldTypeMap);
        ob_end_clean();

        // non-reserved -> table stays SINGULAR -> route file + path key off it.
        $this->assertFileExists('src/routes/product.php');
        $this->assertFileDoesNotExist('src/routes/products.php');
        $route = file_get_contents('src/routes/product.php');
        $this->assertStringContainsString('/admin/product', $route);
        $this->assertStringNotContainsString('productss', $route);

        $this->assertFileExists('src/orm/Product.php');
        $this->assertNotEmpty(glob('migrations/*create_product.sql'));
    }

    // ── generate crud: AutoCrud-backed admin page (ADR-0094) ─────────────
    public function testCrudDefaultRegistersAutoCrudSecureAndRendersToCrud(): void
    {
        ob_start();
        generateCrud('Doohickey', ['fields' => 'name:string'], self::$fieldTypeMap);
        ob_end_clean();

        $src = file_get_contents('src/routes/doohickey.php');
        // Backend is AutoCrud, registered secure-by-default (public=false). The
        // route takes NO DB at load — AutoCrud resolves ORM::database() lazily so
        // the file registers during route discovery (parity with Python/Ruby).
        $this->assertStringContainsString('new \Tina4\AutoCrud()', $src);
        $this->assertStringNotContainsString('new \Tina4\AutoCrud(\Tina4\ORM::database())', $src);
        $this->assertStringContainsString('register(\Doohickey::class, false)', $src);
        $this->assertStringContainsString('generateRoutes()', $src);
        // The page renders via Crud::toCrud and is ->secure() by default.
        $this->assertStringContainsString('\Tina4\Crud::toCrud($request', $src);
        $this->assertStringContainsString("'model' => \Doohickey::class", $src);
        $this->assertStringContainsString('->secure()', $src);
        // No hand-written list/detail/write route (the backend is AutoCrud).
        $this->assertStringNotContainsString('Router::post', $src);
    }

    public function testCrudPublicOpensWritesAndPage(): void
    {
        ob_start();
        generateCrud('Contraption', ['fields' => 'name:string', 'public' => true], self::$fieldTypeMap);
        ob_end_clean();

        $src = file_get_contents('src/routes/contraption.php');
        $this->assertStringContainsString('register(\Contraption::class, true)', $src);
        // --public opens the page too: no ->secure() chained on the GET route.
        $this->assertStringNotContainsString('->secure()', $src);
    }

    public function testCrudCopiesOverridableTemplates(): void
    {
        ob_start();
        generateCrud('Gizmo', ['fields' => 'name:string'], self::$fieldTypeMap);
        ob_end_clean();

        foreach (['page', 'table', 'form', 'modals'] as $t) {
            $this->assertFileExists("src/templates/crud/{$t}.twig");
        }
    }

    public function testCrudNoTemplatesSkipsTemplateCopy(): void
    {
        ob_start();
        generateCrud('Sprocket', ['fields' => 'name:string', 'no-templates' => true], self::$fieldTypeMap);
        ob_end_clean();

        $this->assertFileDoesNotExist('src/templates/crud/page.twig');
        // The route is still generated.
        $this->assertFileExists('src/routes/sprocket.php');
    }

    public function testCrudEmitsGateTest(): void
    {
        ob_start();
        generateCrud('Trinket', ['fields' => 'name:string'], self::$fieldTypeMap);
        ob_end_clean();

        $this->assertFileExists('tests/TrinketCrudTest.php');
        $test = file_get_contents('tests/TrinketCrudTest.php');
        $this->assertStringContainsString('/api/trinket', $test);
        $this->assertStringContainsString('/admin/trinket', $test);
        $this->assertStringContainsString('401', $test);
    }

    public function testGenerateModelSkipsDuplicate(): void
    {
        ob_start();
        generateModel('Existing', ['no-migration' => true], self::$fieldTypeMap);
        $out1 = ob_get_clean();

        ob_start();
        generateModel('Existing', ['no-migration' => true], self::$fieldTypeMap);
        $out2 = ob_get_clean();

        $this->assertStringContainsString('already exists', $out2);
    }

    // ── generateRoute ──────────────────────────────────────────────

    public function testGenerateRouteCreatesFile(): void
    {
        ob_start();
        generateRoute('products', []);
        ob_end_clean();

        $this->assertFileExists('src/routes/products.php');
        $content = file_get_contents('src/routes/products.php');
        $this->assertStringContainsString('Router::get', $content);
        $this->assertStringContainsString('Router::post', $content);
        $this->assertStringContainsString('/products', $content);
    }

    public function testGenerateRouteWithModel(): void
    {
        ob_start();
        generateRoute('orders', ['model' => 'Order']);
        ob_end_clean();

        $content = file_get_contents('src/routes/orders.php');
        $this->assertStringContainsString('Order', $content);
        $this->assertStringContainsString('/orders', $content);
    }

    public function testGenerateRouteSkipsDuplicate(): void
    {
        ob_start();
        generateRoute('users', []);
        $out1 = ob_get_clean();

        ob_start();
        generateRoute('users', []);
        $out2 = ob_get_clean();

        $this->assertStringContainsString('already exists', $out2);
    }

    // ── generateMigration ──────────────────────────────────────────

    public function testGenerateMigrationCreatesFile(): void
    {
        ob_start();
        generateMigration('create_task', [], self::$fieldTypeMap);
        ob_end_clean();

        $files = glob('migrations/*.sql');
        $this->assertNotEmpty($files);

        // Find the main migration (not the .down.sql rollback)
        $mainFile = null;
        foreach ($files as $f) {
            if (!str_contains($f, '.down.sql')) {
                $mainFile = $f;
                break;
            }
        }
        $this->assertNotNull($mainFile, 'No main migration file found');
        $content = file_get_contents($mainFile);
        $this->assertStringContainsString('CREATE TABLE', $content);
    }

    public function testGenerateMigrationWithFields(): void
    {
        $fields = parseFields('title:string,done:bool');
        ob_start();
        generateMigration('create_todo', [], self::$fieldTypeMap, $fields, 'todo');
        ob_end_clean();

        $files = glob('migrations/*.sql');
        $this->assertNotEmpty($files);

        // Find the main migration (not the .down.sql rollback)
        $mainFile = null;
        foreach ($files as $f) {
            if (!str_contains($f, '.down.sql')) {
                $mainFile = $f;
                break;
            }
        }
        $this->assertNotNull($mainFile, 'No main migration file found');
        $content = file_get_contents($mainFile);
        $this->assertStringContainsString('title', $content);
    }

    // ── generateMiddleware ─────────────────────────────────────────

    public function testGenerateMiddlewareCreatesFile(): void
    {
        ob_start();
        generateMiddleware('AuthCheck', []);
        ob_end_clean();

        $this->assertFileExists('src/middleware/AuthCheck.php');
        $content = file_get_contents('src/middleware/AuthCheck.php');
        $this->assertStringContainsString('class AuthCheck', $content);
    }

    public function testGenerateMiddlewareSkipsDuplicate(): void
    {
        ob_start();
        generateMiddleware('DupeCheck', []);
        ob_end_clean();

        ob_start();
        generateMiddleware('DupeCheck', []);
        $out = ob_get_clean();

        $this->assertStringContainsString('already exists', $out);
    }

    // ── generateTest ───────────────────────────────────────────────

    public function testGenerateTestCreatesFile(): void
    {
        ob_start();
        generateTest('products', []);
        ob_end_clean();

        $this->assertFileExists('tests/ProductsTest.php');
        $content = file_get_contents('tests/ProductsTest.php');
        $this->assertStringContainsString('class ProductsTest', $content);
        $this->assertStringContainsString('TestCase', $content);
    }

    // ── Field type map ─────────────────────────────────────────────

    public function testFieldTypeMapHasAllTypes(): void
    {
        $expectedTypes = ['string', 'str', 'int', 'integer', 'float', 'numeric',
                          'decimal', 'bool', 'boolean', 'text', 'datetime', 'blob'];
        foreach ($expectedTypes as $type) {
            $this->assertArrayHasKey($type, self::$fieldTypeMap, "Missing field type: $type");
        }
    }

    public function testFieldTypeMapHasRequiredKeys(): void
    {
        foreach (self::$fieldTypeMap as $type => $info) {
            $this->assertArrayHasKey('php', $info, "Type '$type' missing 'php' key");
            $this->assertArrayHasKey('sql', $info, "Type '$type' missing 'sql' key");
            $this->assertArrayHasKey('default', $info, "Type '$type' missing 'default' key");
        }
    }
}
