<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

require_once __DIR__ . '/ShapesContractShapes.php';

use PHPUnit\Framework\TestCase;
use ShapesContract\AddressIn;
use ShapesContract\CharsIn;
use ShapesContract\DeepIn;
use ShapesContract\FormIn;
use ShapesContract\FormRequiredIn;
use ShapesContract\LineIn;
use ShapesContract\OrderIn;
use ShapesContract\PatternIn;
use ShapesContract\RulesIn;
use ShapesContract\StrictIn;
use ShapesContract\ValueDate;
use ShapesContract\ValueNumber;
use ShapesContract\ValueText;
use ShapesContract\ValueWhole;
use ShapesContract\ValueYesNo;
use Tina4\Router;
use Tina4\Shape;
use Tina4\ShapeConvert;
use Tina4\ShapeDeclaration;
use Tina4\ShapeReader;
use Tina4\ShapeSchema;
use Tina4\ShapeError;
use Tina4\Validator;

use function ShapesContract\canonical;

/**
 * Shapes contract (feature 143, ADR-0124) - the PHP runner.
 *
 * The answer key is tina4-documentation/plan/v3/fixtures/shapes_contract.json;
 * tests/fixtures/shapes_contract.json is a byte-identical copy. Every case
 * reads its input and its expected answer from that file. Inputs are decoded
 * with objects kept as objects, so {} and [] stay apart the way they were
 * sent; expected answers are decoded to arrays, the canonical form.
 *
 * The read cases are pure logic over their input. The route cases boot the
 * framework's own socket server (what `tina4 serve` runs) in a child process
 * and talk to it over a real loopback socket; that server forks per request
 * on Linux, so the handler counts its calls in a file. Nothing is mocked.
 *
 * AC-1 (an app with no shape answers byte for byte as before) is its own file,
 * ShapesNoShapeUnchangedTest, because its recording is made on the release
 * before shapes, where this file cannot even load.
 */
class ShapesContractTest extends TestCase
{
    /** @var array<string, mixed> Cases by id, objects kept as objects (the inputs) */
    private static array $given = [];

    /** @var array<string, mixed> Cases by id, decoded to arrays (the answers) */
    private static array $then = [];

    /** @var array<string, mixed> The fixture decoded to arrays */
    private static array $fixture = [];

    private static ?SocketServerApp $server = null;

    private static string $callsFile = '';

    private const KIND_TYPES = [
        'whole' => 'int', 'number' => 'float', 'yesno' => 'bool', 'date' => 'datetime',
        'text' => 'string', 'shape' => 'shape', 'list' => 'list',
    ];

    private const SHAPES = [
        'LineIn' => LineIn::class, 'AddressIn' => AddressIn::class, 'OrderIn' => OrderIn::class,
        'StrictIn' => StrictIn::class, 'RulesIn' => RulesIn::class, 'CharsIn' => CharsIn::class,
        'PatternIn' => PatternIn::class,
        'DeepIn' => DeepIn::class, 'FormIn' => FormIn::class, 'FormRequiredIn' => FormRequiredIn::class,
        'ValueWhole' => ValueWhole::class, 'ValueNumber' => ValueNumber::class,
        'ValueYesNo' => ValueYesNo::class, 'ValueDate' => ValueDate::class, 'ValueText' => ValueText::class,
    ];

    public static function setUpBeforeClass(): void
    {
        $text = (string)file_get_contents(__DIR__ . '/fixtures/shapes_contract.json');
        self::$fixture = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        foreach (json_decode($text, false, 512, JSON_THROW_ON_ERROR)->invariants as $invariant) {
            foreach ($invariant->cases as $case) {
                self::$given[$case->id] = $case;
            }
        }
        foreach (self::$fixture['invariants'] as $invariant) {
            foreach ($invariant['cases'] as $case) {
                self::$then[$case['id']] = $case;
            }
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** @return array<int, array{field: string, message: string}> */
    private function problems(string $shape, mixed $data): array
    {
        try {
            $shape::read($data);
        } catch (ShapeError $e) {
            $this->assertSame($e->problems[0]['message'], $e->getMessage());
            return $e->problems;
        }
        $this->fail("{$shape}::read() did not refuse " . json_encode($data));
    }

    /** `$depth` lists inside each other, the innermost empty, built without recursion. */
    private static function nestedLists(int $depth): array
    {
        $value = [];
        for ($i = 1; $i < $depth; $i++) {
            $value = [$value];
        }
        return $value;
    }

    /** A read case: then.problems exactly, or then.clean in canonical form. */
    private function expectCase(string $id): void
    {
        $given = self::$given[$id]->given;
        $then = self::$then[$id]['then'];
        $shape = self::SHAPES[$given->shape];
        if (array_key_exists('problems', $then)) {
            $this->assertSame($then['problems'], $this->problems($shape, $given->data), $id);
        } else {
            $this->assertSame($then['clean'], canonical($shape::read($given->data)), $id);
        }
    }

    /** A case of rows, each with data and either clean or problems. */
    private function expectRows(string $id, string $shape): void
    {
        $answers = self::$then[$id]['given']['rows'];
        foreach (self::$given[$id]->given->rows as $i => $row) {
            if (array_key_exists('clean', $answers[$i])) {
                $this->assertSame($answers[$i]['clean'], canonical($shape::read($row->data)), "{$id} row {$i}");
            } else {
                $this->assertSame($answers[$i]['problems'], $this->problems($shape, $row->data), "{$id} row {$i}");
            }
        }
    }

    /** A conversion-table case: every accepted, refused and not_given row. */
    private function expectTable(string $id): void
    {
        $given = self::$given[$id]->given;
        $answers = self::$then[$id]['given'];
        $shape = self::SHAPES[$given->shape];
        $field = Shape::declaration($shape)['fields']['value'];
        $this->assertSame(self::KIND_TYPES[$given->kind], $field['type'], $id);
        $rows = 0;
        foreach ($given->accepted as $i => $row) {
            $clean = $shape::read((object)['value' => $row->in]);
            $this->assertSame($answers['accepted'][$i]['out'], canonical($clean['value'], $field), "{$id} accepts " . json_encode($row->in));
            $rows++;
        }
        foreach ($given->refused as $i => $row) {
            $this->assertSame(
                [['field' => 'value', 'message' => $answers['refused'][$i]['problem']]],
                $this->problems($shape, (object)['value' => $row->in]),
                "{$id} refuses " . json_encode($row->in)
            );
            $rows++;
        }
        foreach ($given->not_given ?? [] as $i => $row) {
            // Read as the field left out: null here, the field has no default.
            $clean = $shape::read((object)['value' => $row->in]);
            $this->assertSame($answers['not_given'][$i]['out'], canonical($clean['value'], $field), "{$id} not given");
            // The converter alone still refuses it.
            [$ok, $problem] = match ($given->kind) {
                'whole' => ShapeConvert::whole($row->in),
                'number' => ShapeConvert::number($row->in),
                'date' => ShapeConvert::date($row->in),
            };
            $this->assertFalse($ok, "{$id} converter accepts " . json_encode($row->in));
            $this->assertSame($answers['not_given'][$i]['converter_refuses'], "value {$problem}");
            $rows++;
        }
        $this->assertSame(count($given->accepted) + count($given->refused) + count($given->not_given ?? []), $rows);
    }

    // ── the fixture itself ──────────────────────────────────────────────

    public function testTheShapesDeclaredHereMatchTheFixtureFieldForField(): void
    {
        $this->assertSame(array_keys(self::$fixture['shapes']), array_keys(self::SHAPES));
        foreach (self::$fixture['shapes'] as $name => $spec) {
            $declaration = ShapeDeclaration::of(self::SHAPES[$name]);
            $this->assertSame($declaration, Shape::declaration(self::SHAPES[$name]), $name);
            $this->assertSame(!empty($spec['refuse_unknown']), $declaration['refuseUnknown'], $name);
            $this->assertSame(array_column($spec['fields'], 'name'), array_keys($declaration['fields']), $name);
            foreach ($spec['fields'] as $f) {
                $field = $declaration['fields'][$f['name']];
                $where = "{$name}.{$f['name']}";
                $this->assertSame(self::KIND_TYPES[$f['kind']], $field['type'], $where);
                if ($f['kind'] === 'shape') {
                    $this->assertSame(self::SHAPES[$f['of']], $field['of'], $where);
                } elseif ($f['kind'] === 'list') {
                    is_string($f['of'])
                        ? $this->assertSame(self::SHAPES[$f['of']], $field['of']['of'], $where)
                        : $this->assertSame(self::KIND_TYPES[$f['of']['kind']], $field['of']['type'], $where);
                } else {
                    $this->assertSame($f['min_length'] ?? null, $field['minLength'], $where);
                    $this->assertSame($f['max_length'] ?? null, $field['maxLength'], $where);
                    $this->assertSame($f['min_value'] ?? null, $field['min'], $where);
                    $this->assertSame($f['max_value'] ?? null, $field['max'], $where);
                    $this->assertSame($f['choices'] ?? null, $field['choices'], $where);
                    $this->assertSame(isset($f['regex']) ? '/' . $f['regex'] . '/' : null, $field['pattern'], $where);
                }
                $this->assertSame(!empty($f['required']), $field['required'], $where);
                $this->assertSame($f['default'] ?? null, $field['default'], $where);
            }
        }
    }

    // ── AC-4 to AC-9: reading ───────────────────────────────────────────

    public function testGoodDataComesBackWithEveryValueAsItsDeclaredType(): void
    {
        $this->expectCase('SHP-04');
        $order = OrderIn::read(self::$given['SHP-04']->given->data);
        $this->assertInstanceOf(LineIn::class, $order->lines[0]);
        $this->assertInstanceOf(AddressIn::class, $order->address);
        $this->assertSame(2, $order->lines[0]->quantity);
        $this->assertSame(2, $order['lines'][0]['quantity']);
        $this->assertSame(['product' => 'cake', 'quantity' => 1, 'price' => null, 'gift' => false], $order->toArray()['lines'][1]);
    }

    public function testSeveralProblemsAreAllReportedAtOnceEachWithItsPlace(): void
    {
        $this->expectCase('SHP-05');
    }

    public function testAFieldLeftOutTakesItsDefault(): void
    {
        $this->expectCase('SHP-06');
    }

    public function testARequiredFieldLeftOutIsAProblem(): void
    {
        $this->expectCase('SHP-07');
    }

    public function testAnOptionalFieldMayBeNullAndTheDefaultNeverFillsANull(): void
    {
        $this->expectCase('SHP-08');
    }

    public function testARequiredFieldSentAsNullOrBlankIsAProblem(): void
    {
        $this->expectCase('SHP-09');
    }

    public function testAFieldTheShapeDoesNotNameIsLeftOutAndIsNotAnError(): void
    {
        $this->expectCase('SHP-10');
        $order = OrderIn::read(self::$given['SHP-10']->given->data);
        $this->assertArrayNotHasKey('is_admin', $order->toArray());
        $this->assertArrayNotHasKey('zip', $order->address->toArray());
    }

    public function testAShapeThatAsksForUnknownFieldsToBeRefusedReportsEachOne(): void
    {
        $this->expectCase('SHP-11');
    }

    public function testTheWrongKindOfThingAltogetherIsAProblemNotAnException(): void
    {
        $answers = self::$then['SHP-12']['given']['rows'];
        foreach (self::$given['SHP-12']->given->rows as $i => $row) {
            $this->assertSame($answers[$i]['problems'], $this->problems(OrderIn::class, $row->data), json_encode($row->data));
        }
    }

    public function testDataNestedPastTheDepthLimitIsRefused(): void
    {
        foreach (self::$then['SHP-14']['given']['rows'] as $row) {
            $data = ['name' => 'x', 'extra' => self::nestedLists($row['extra_list_depth'])];
            if (array_key_exists('clean', $row)) {
                $this->assertSame($row['clean'], canonical(DeepIn::read($data)));
            } else {
                $this->assertSame($row['problems'], $this->problems(DeepIn::class, $data), (string)$row['extra_list_depth']);
            }
        }
    }

    public function testAnOptionalWholeNumberNumberOrDateSentAsEmptyTextReadsAsNotGiven(): void
    {
        $this->expectRows('SHP-26', FormIn::class);
    }

    public function testARequiredWholeNumberNumberOrDateSentAsEmptyTextIsRequired(): void
    {
        $this->expectRows('SHP-27', FormRequiredIn::class);
    }

    public function testEmptyTextInAListOfWholeNumbersIsStillRefused(): void
    {
        // The rule is for a field left blank on a form, not for an item of a list.
        $this->assertSame(
            [['field' => 'counts[1]', 'message' => 'counts[1] must be an integer']],
            $this->problems(\ShapesContract\Counts::class, (object)['counts' => ['1', '']])
        );
    }

    public function testPhpArraysReadTheWayJsonEncodeWritesThem(): void
    {
        // A PHP caller passes arrays: a list is a list, any other array an object.
        $order = OrderIn::read(['customer' => 'Ada', 'lines' => [['product' => 'tea', 'quantity' => '2']]]);
        $this->assertSame(2, $order->lines[0]->quantity);
        $this->assertSame([], $order->tags);
        // An empty array is an empty list, as json_encode([]) writes it.
        $this->assertSame([['field' => 'data', 'message' => 'data must be an object']], $this->problems(FormIn::class, []));
        $this->assertSame(
            ['count' => null, 'price' => null, 'due' => null, 'size' => 3, 'label' => null],
            canonical(FormIn::read(new \stdClass()))
        );
    }

    // ── AC-10: the conversion table ─────────────────────────────────────

    public function testWholeNumbersFollowTheConversionTable(): void
    {
        $this->expectTable('SHP-16');
    }

    public function testNumbersFollowTheConversionTable(): void
    {
        $this->expectTable('SHP-17');
    }

    public function testYesOrNoValuesFollowTheConversionTable(): void
    {
        $this->expectTable('SHP-18');
    }

    public function testDatesFollowTheConversionTable(): void
    {
        $this->expectTable('SHP-19');
    }

    public function testTextFollowsTheConversionTable(): void
    {
        $this->expectTable('SHP-20');
    }

    public function testATickedCheckboxsOnReadsAsYesAndOffIsStillRefused(): void
    {
        $this->expectTable('SHP-25');
    }

    public function testALengthCountsCharactersNotBytes(): void
    {
        $this->expectRows('SHP-21', CharsIn::class);
    }

    public function testAWholeNumberOfThousandsOfDigitsIsRefusedWithTheRangeWords(): void
    {
        $this->assertSame(
            [['field' => 'value', 'message' => 'value must be at most 9007199254740991']],
            $this->problems(ValueWhole::class, ['value' => str_repeat('9', 5000)])
        );
        $this->assertSame(
            [['field' => 'value', 'message' => 'value must be at least -9007199254740991']],
            $this->problems(ValueWhole::class, ['value' => '-' . str_repeat('9', 5000)])
        );
    }

    public function testADateWhoseOffsetReachesPastTheTableYearsIsRefused(): void
    {
        foreach (['0001-01-01T00:30:00+01:00', '9999-12-31T23:30:00-01:00'] as $edge) {
            $this->assertSame(
                [['field' => 'value', 'message' => 'value must be a valid date']],
                $this->problems(ValueDate::class, ['value' => $edge]),
                $edge
            );
        }
    }

    public function testAPatternMatchesTheWholeTextNotAPartOfIt(): void
    {
        $this->expectRows('SHP-28', PatternIn::class);
        $checked = 0;
        foreach (self::$then['SHP-28']['given']['rows'] as $row) {
            $this->assertSame('regex(code, AB|CD)', $row['validator']);
            $validator = (new Validator($row['data']))->regex('code', '/AB|CD/');
            $this->assertSame(
                array_column($row['problems'] ?? [], 'message'),
                array_column($validator->errors(), 'message'),
                json_encode($row['data'])
            );
            $checked++;
        }
        $this->assertSame(6, $checked);

        // Swagger publishes the pattern anchored, ^(?:AB|CD)$ (SHP-28).
        $components = [];
        ShapeSchema::ref(PatternIn::class, $components);
        $this->assertSame(self::$then['SHP-28']['then']['swagger_component'], $components['PatternIn']);
    }

    // ── AC-11: the Validator's words ────────────────────────────────────

    public function testProblemMessagesUseTheValidatorsExistingWords(): void
    {
        $rules = [
            'min_length(code, 3)' => static fn(Validator $v) => $v->minLength('code', 3),
            'max_length(code, 5)' => static fn(Validator $v) => $v->maxLength('code', 5),
            'regex(code, ^[A-Z]+$)' => static fn(Validator $v) => $v->regex('code', '/^[A-Z]+$/'),
            'min(size, 1)' => static fn(Validator $v) => $v->min('size', 1),
            'max(size, 10)' => static fn(Validator $v) => $v->max('size', 10),
            'integer(size)' => static fn(Validator $v) => $v->integer('size'),
            'in_list(colour, [red, green])' => static fn(Validator $v) => $v->inList('colour', ['red', 'green']),
        ];
        $answers = self::$then['SHP-22']['given']['rows'];
        $checked = 0;
        foreach (self::$given['SHP-22']->given->rows as $i => $row) {
            $this->assertSame($answers[$i]['problems'], $this->problems(RulesIn::class, $row->data), json_encode($row->data));
            if (isset($answers[$i]['validator'])) {
                $validator = new Validator($answers[$i]['data']);
                $rules[$answers[$i]['validator']]($validator);
                $this->assertSame(array_column($answers[$i]['problems'], 'message'), array_column($validator->errors(), 'message'));
                $checked++;
            }
        }
        $this->assertSame(7, $checked);
    }

    // ── declaring a shape ───────────────────────────────────────────────

    public function testAFieldAShapeCannotReadIsRefusedWhenTheShapeIsDeclared(): void
    {
        $refused = [
            \ShapesContract\BadJson::class => "a 'json' field can't be read",
            \ShapesContract\BadPoint::class => "a 'point' field can't be read",
            \ShapesContract\BadNoType::class => 'a field with no type',
            \ShapesContract\BadRule::class => "'maxlength' isn't a rule",
            \ShapesContract\BadListOf::class => "'of' must name a Shape class",
            \ShapesContract\BadListRule::class => "'min' isn't taken by a list field",
        ];
        foreach ($refused as $shape => $words) {
            try {
                Shape::declaration($shape);
                $this->fail("{$shape} was declared without a refusal");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($words, $e->getMessage(), $shape);
            }
        }
        try {
            Router::post('/shapes/not-a-shape', static fn($request, $response) => $response('x'))->accepts(\stdClass::class);
            $this->fail('accepts() took a class that is not a shape');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('extends Tina4\Shape', $e->getMessage());
        }
    }

    public function testAShapeExtendsTheFieldsOfTheShapeItExtends(): void
    {
        $this->assertSame(['name', 'age'], array_keys(Shape::declaration(\ShapesContract\Person::class)['fields']));
        $this->assertSame(['name' => 'Ada', 'age' => 36], canonical(\ShapesContract\Person::read(['name' => 'Ada', 'age' => '36'])));
        $this->assertSame(
            [['field' => 'name', 'message' => 'name is required']],
            $this->problems(\ShapesContract\Person::class, ['age' => 1])
        );
    }

    // ── AC-2, AC-3, AC-8, AC-9, AC-12, AC-13: over a real server ────────

    /** The route file: the fixture's routes, the handler counting its calls in a file. */
    private static function routes(): string
    {
        $shapes = var_export(__DIR__ . '/ShapesContractShapes.php', true);
        return <<<PHP
<?php
require_once {$shapes};

use ShapesContract\FormIn;
use ShapesContract\OrderIn;
use ShapesContract\StrictIn;
use Tina4\Router;

function shapesContractCount(): void
{
    \$file = (string)getenv('SHAPES_CALLS_FILE');
    \$handle = fopen(\$file, 'c+');
    flock(\$handle, LOCK_EX);
    \$calls = (int)stream_get_contents(\$handle);
    ftruncate(\$handle, 0);
    rewind(\$handle);
    fwrite(\$handle, (string)(\$calls + 1));
    flock(\$handle, LOCK_UN);
    fclose(\$handle);
}

function shapesContractShaped(\$request, \$response)
{
    shapesContractCount();
    return \$response(['body' => \$request->body, 'data' => \ShapesContract\canonical(\$request->data)]);
}

Router::post('/shapes/orders', 'shapesContractShaped')->accepts(OrderIn::class)->noAuth();
Router::post('/shapes/strict', 'shapesContractShaped')->noAuth()->accepts(StrictIn::class);
Router::post('/shapes/form', 'shapesContractShaped')->accepts(FormIn::class)->noAuth();
Router::post('/shapes/plain', function (\$request, \$response) {
    shapesContractCount();
    return \$response(['body' => \$request->body, 'data' => \$request->data]);
})->noAuth();
Router::get('/shapes/calls', function (\$request, \$response) {
    return \$response(['calls' => (int)file_get_contents((string)getenv('SHAPES_CALLS_FILE'))]);
});
PHP;
    }

    private static function wire(): SocketServerApp
    {
        if (self::$server === null) {
            self::$callsFile = TempPath::dir('shapes_php_calls_') . '/calls';
            file_put_contents(self::$callsFile, '0');
            self::$server = SocketServerApp::boot(self::routes(), [
                'SHAPES_CALLS_FILE' => self::$callsFile,
                'TINA4_SWAGGER_ENABLED' => 'true',
            ]);
        }
        return self::$server;
    }

    /**
     * Send a fixture request: json is serialised, raw sent byte for byte,
     * nested_list_depth N sends N '[' then N ']' as JSON.
     *
     * @return array{status: ?int, headers: array<string, list<string>>, body: string, raw: string}
     */
    private static function send(string $path, mixed $request): array
    {
        if (isset($request->json)) {
            $body = json_encode($request->json, JSON_THROW_ON_ERROR);
            $type = 'application/json';
        } elseif (isset($request->raw)) {
            $body = $request->raw;
            $type = $request->content_type;
        } else {
            $n = $request->nested_list_depth;
            $body = str_repeat('[', $n) . str_repeat(']', $n);
            $type = 'application/json';
        }
        return self::wire()->post($path, $body, $type, ['Accept: application/json']);
    }

    private static function calls(): int
    {
        $answer = self::wire()->get('/shapes/calls');
        if ($answer['status'] !== 200) {
            throw new \RuntimeException('GET /shapes/calls answered ' . var_export($answer['status'], true));
        }
        return json_decode($answer['body'], true, 512, JSON_THROW_ON_ERROR)['calls'];
    }

    /** @return mixed The body as parsed JSON (arrays) */
    private function json(array $answer): mixed
    {
        $this->assertStringStartsWith('application/json', $answer['headers']['content-type'][0] ?? '', $answer['raw']);
        return json_decode($answer['body'], true, 512, JSON_THROW_ON_ERROR);
    }

    public function testARouteWithAShapeIsCheckedAndTheRouteBesideItWithoutOneIsNot(): void
    {
        $request = self::$given['SHP-02']->given->request;
        $then = self::$then['SHP-02']['then'];
        $answer = self::send('/shapes/orders', $request);
        $this->assertSame($then['/shapes/orders']['status'], $answer['status'], $answer['raw']);
        $this->assertSame($then['/shapes/orders']['code'], $this->json($answer)['code']);
        $answer = self::send('/shapes/plain', $request);
        $this->assertSame($then['/shapes/plain']['status'], $answer['status'], $answer['raw']);
        $this->assertSame($then['/shapes/plain']['json_body'], $this->json($answer));
    }

    public function testTheRequestBodyStillHoldsWhatWasSentAndTheCleanDataSitsBesideIt(): void
    {
        $then = self::$then['SHP-03']['then'];
        $before = self::calls();
        $answer = self::send('/shapes/orders', self::$given['SHP-03']->given->request);
        $this->assertSame($then['status'], $answer['status'], $answer['raw']);
        $this->assertSame($then['json_body'], $this->json($answer));
        $this->assertSame($then['calls_added'], self::calls() - $before);
    }

    public function testBadDataOnARouteGetsTheValidationEnvelopeAndTheHandlerIsNotCalled(): void
    {
        $then = self::$then['SHP-23']['then'];
        $before = self::calls();
        $answer = self::send('/shapes/orders', self::$given['SHP-23']->given->request);
        $this->assertSame($then['status'], $answer['status'], $answer['raw']);
        $body = $this->json($answer);
        $this->assertSame($then['json_body'], $body);
        // Key order too: the envelope's keys come in the order the Validator idiom sends.
        $this->assertSame(['error', 'code', 'message', 'status', 'errors'], array_keys($body));
        $this->assertSame($then['calls_added'], self::calls() - $before);
    }

    public function testAnEmptyMalformedOrWrongKindOfBodyOnARouteIsA400NotA500(): void
    {
        $then = self::$then['SHP-13']['then']['each_row'];
        foreach (self::$given['SHP-13']->given->rows as $row) {
            $before = self::calls();
            $answer = self::send('/shapes/orders', $row->request);
            $this->assertSame($then['status'], $answer['status'], json_encode($row) . "\n" . $answer['raw']);
            $this->assertSame($then['json_body'], $this->json($answer), json_encode($row));
            $this->assertSame($then['calls_added'], self::calls() - $before, json_encode($row));
        }
    }

    public function testAHostileDeeplyNestedBodyOnARouteIsA400NotA500(): void
    {
        $then = self::$then['SHP-15']['then']['each_row'];
        foreach (self::$given['SHP-15']->given->rows as $row) {
            $before = self::calls();
            $answer = self::send('/shapes/orders', $row->request);
            $this->assertSame($then['status'], $answer['status'], substr($answer['raw'], 0, 400));
            $this->assertSame($then['code'], $this->json($answer)['code']);
            // GET /shapes/calls answering 200 is the server still answering.
            $this->assertSame($then['calls_added'], self::calls() - $before);
        }
        // 40 levels reach PHP's parser and the shape refuses the depth; 100000
        // is past json_decode's 512, so the shape sees text.
        $this->assertSame('data must be at most 32 levels deep', $this->json(self::send('/shapes/orders', (object)['nested_list_depth' => 40]))['message']);
        $this->assertSame('data must be an object', $this->json(self::send('/shapes/orders', (object)['nested_list_depth' => 100000]))['message']);
    }

    public function testAnEmptyJsonObjectIsAnObjectAndAnEmptyJsonListIsNot(): void
    {
        // json_decode(..., true) turns {} and [] into the same empty array; the
        // route reads the body as sent, so only [] is refused.
        $answer = self::send('/shapes/form', (object)['raw' => '{}', 'content_type' => 'application/json']);
        $this->assertSame(200, $answer['status'], $answer['raw']);
        $this->assertSame(['count' => null, 'price' => null, 'due' => null, 'size' => 3, 'label' => null], $this->json($answer)['data']);
        $answer = self::send('/shapes/form', (object)['raw' => '[]', 'content_type' => 'application/json']);
        $this->assertSame(400, $answer['status'], $answer['raw']);
        $this->assertSame([['field' => 'data', 'message' => 'data must be an object']], $this->json($answer)['errors']);
    }

    public function testAFormPostReadsTheWayAFormSendsIt(): void
    {
        // A blank input sends "", a ticked-off checkbox sends nothing: both the field left out.
        $answer = self::send('/shapes/form', (object)['raw' => 'count=&price=2.50&due=&size=&label=', 'content_type' => 'application/x-www-form-urlencoded']);
        $this->assertSame(200, $answer['status'], $answer['raw']);
        $this->assertSame(['count' => null, 'price' => 2.5, 'due' => null, 'size' => 3, 'label' => ''], $this->json($answer)['data']);
        $answer = self::send('/shapes/form', (object)['raw' => 'count=x', 'content_type' => 'application/x-www-form-urlencoded']);
        $this->assertSame(400, $answer['status'], $answer['raw']);
        $this->assertSame([['field' => 'count', 'message' => 'count must be an integer']], $this->json($answer)['errors']);
    }

    public function testARouteThatRefusesUnknownFieldsAnswersEachOneOnTheWire(): void
    {
        $before = self::calls();
        $answer = self::send('/shapes/strict', (object)['json' => ['name' => 'Ada', 'is_admin' => true]]);
        $this->assertSame(400, $answer['status'], $answer['raw']);
        $this->assertSame([['field' => 'is_admin', 'message' => 'is_admin is not allowed']], $this->json($answer)['errors']);
        $this->assertSame(0, self::calls() - $before);
    }

    public function testSwaggerShowsTheShapeAsTheRequestBodyWithNothingMoreWritten(): void
    {
        $then = self::$then['SHP-24']['then'];
        $answer = self::wire()->get('/swagger/openapi.json');
        $this->assertSame(200, $answer['status'], $answer['raw']);
        $spec = $this->json($answer);
        foreach ($then['request_bodies'] as $path => $expected) {
            $this->assertSame(self::sorted($expected), self::sorted($spec['paths'][$path]['post']['requestBody']), $path);
        }
        foreach ($then['components'] as $name => $expected) {
            $this->assertSame(self::sorted($expected), self::sorted($spec['components']['schemas'][$name]), $name);
        }
        // The route without a shape keeps the request body it always had.
        $this->assertSame(
            ['description' => 'Request payload', 'required' => false, 'content' => ['application/json' => ['schema' => ['type' => 'object']]]],
            $spec['paths']['/shapes/plain']['post']['requestBody']
        );
    }

    /** Key order aside: object keys sorted, list order kept. */
    private static function sorted(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $value = array_map(self::sorted(...), $value);
        if (!array_is_list($value)) {
            ksort($value);
        }
        return $value;
    }

    public function testAnAbstractShapeIsRefusedWhenItIsRead(): void
    {
        // An abstract shape may hold shared fields for others to extend; it never holds data.
        $this->assertSame(['name'], array_keys(Shape::declaration(\ShapesContract\AbstractNamed::class)['fields']));
        foreach ([
            static fn() => ShapeReader::read(\ShapesContract\AbstractNamed::class, ['name' => 'Ada']),
            static fn() => \ShapesContract\AbstractNamed::read(['name' => 'Ada']),
        ] as $read) {
            try {
                $read();
                $this->fail('an abstract shape was read');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('is abstract', $e->getMessage());
            }
        }
    }

    public function testTheSwaggerComponentsComeFromTheShapesAlone(): void
    {
        $components = [];
        $this->assertSame(['$ref' => '#/components/schemas/OrderIn'], ShapeSchema::ref(OrderIn::class, $components));
        $this->assertSame(['$ref' => '#/components/schemas/StrictIn'], ShapeSchema::ref(StrictIn::class, $components));
        $expected = self::$then['SHP-24']['then']['components'];
        $want = array_keys($expected);
        $got = array_keys($components);
        sort($want);
        sort($got);
        $this->assertSame($want, $got, 'exactly the four shapes, nested ones included');
        foreach ($expected as $name => $schema) {
            $this->assertSame(self::sorted($schema), self::sorted(json_decode(json_encode($components[$name]), true)), $name);
        }
    }

    public function testCleanDataIsReadOnly(): void
    {
        $order = OrderIn::read(self::$given['SHP-06']->given->data);
        foreach ([
            static fn() => $order->customer = 'Eve',
            static fn() => $order['customer'] = 'Eve',
        ] as $write) {
            try {
                $write();
                $this->fail('clean data took a write');
            } catch (\LogicException $e) {
                $this->assertStringContainsString('read-only', $e->getMessage());
            }
        }
        $this->expectException(\OutOfRangeException::class);
        $order->is_admin;
    }
}
