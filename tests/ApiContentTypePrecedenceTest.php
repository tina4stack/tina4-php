<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


/**
 * Content-Type precedence for post/put/patch, sendRequest and streamBytes
 * (cross-framework rule, same as tina4-ruby):
 *   1. an explicit per-call $contentType wins,
 *   2. else a Content-Type configured on the client (constructor headers /
 *      addHeaders, or a stream's per-call headers) applies,
 *   3. else application/json.
 *
 * NO MOCKS - a real TCP listener records the exact bytes each request wrote
 * (fixtures/api_raw_capture_server.php), so every assertion is on the
 * Content-Type line(s) that actually crossed the wire - exactly one each.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Api;

final class ApiContentTypePrecedenceTest extends TestCase
{
    private const FORM = 'application/x-www-form-urlencoded';

    private static TestServer $server;
    private static string $base;
    private static string $capture;

    public static function setUpBeforeClass(): void
    {
        self::$capture = (string)tempnam(sys_get_temp_dir(), 'tina4-capture-');
        self::$server = TestServer::startScript(__DIR__ . '/fixtures/api_raw_capture_server.php', [self::$capture]);
        self::$base = self::$server->base();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
        @unlink(self::$capture);
    }

    protected function setUp(): void
    {
        file_put_contents(self::$capture, '');
    }

    /** @return list<string> every Content-Type value in the request head the listener received */
    private function sentContentTypes(): array
    {
        clearstatcache();
        $head = explode("\r\n\r\n", (string)file_get_contents(self::$capture), 2)[0];
        $types = [];
        foreach (array_slice(explode("\r\n", $head), 1) as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            if (strtolower(trim($name)) === 'content-type') {
                $types[] = trim($value);
            }
        }
        return $types;
    }

    /** The raw body the listener received. */
    private function sentBody(): string
    {
        $parts = explode("\r\n\r\n", (string)file_get_contents(self::$capture), 2);
        return explode("\n--END-OF-CONNECTION--", $parts[1] ?? '', 2)[0];
    }

    private function assertSent(string $expected, array $result): void
    {
        $this->assertSame(200, $result['http_code'], (string)$result['error']);
        $this->assertSame([$expected], $this->sentContentTypes());
    }

    /** @return array<string, array{0: string}> */
    public static function verbs(): array
    {
        return ['post' => ['post'], 'put' => ['put'], 'patch' => ['patch']];
    }

    #[DataProvider('verbs')]
    public function testExplicitContentTypeIsSent(string $verb): void
    {
        $this->assertSent(self::FORM, (new Api(self::$base))->{$verb}('/x', 'a=b', self::FORM));
    }

    #[DataProvider('verbs')]
    public function testExplicitContentTypeBeatsConfigured(string $verb): void
    {
        $api = new Api(self::$base, headers: ['Content-Type' => 'text/plain']);
        $this->assertSent(self::FORM, $api->{$verb}('/x', 'a=b', self::FORM));
    }

    #[DataProvider('verbs')]
    public function testExplicitContentTypeBeatsConfiguredInAnyCase(string $verb): void
    {
        $api = new Api(self::$base, headers: ['content-type' => 'text/plain']);
        $this->assertSent(self::FORM, $api->{$verb}('/x', 'a=b', self::FORM));
    }

    #[DataProvider('verbs')]
    public function testConfiguredContentTypeAppliesWhenNoneGiven(string $verb): void
    {
        $api = new Api(self::$base, headers: ['Content-Type' => 'application/vnd.api+json']);
        $this->assertSent('application/vnd.api+json', $api->{$verb}('/x', ['a' => 1]));
        $this->assertSame('{"a":1}', $this->sentBody());
    }

    #[DataProvider('verbs')]
    public function testAddHeadersContentTypeAppliesToAStringBody(string $verb): void
    {
        $api = new Api(self::$base);
        $api->addHeaders(['content-type' => 'text/plain']);
        $this->assertSent('text/plain', $api->{$verb}('/x', 'hi'));
    }

    #[DataProvider('verbs')]
    public function testDefaultsToApplicationJson(string $verb): void
    {
        $this->assertSent('application/json', (new Api(self::$base))->{$verb}('/x', ['a' => 1]));
        $this->assertSame('{"a":1}', $this->sentBody());
    }

    public function testSendRequestPassesAnExplicitContentTypeThrough(): void
    {
        $this->assertSent(self::FORM, (new Api(self::$base))->sendRequest('POST', '/x', 'a=b', self::FORM));
    }

    public function testSendRequestLetsAConfiguredContentTypeApply(): void
    {
        $api = new Api(self::$base, headers: ['Content-Type' => 'text/plain']);
        $this->assertSent('text/plain', $api->sendRequest('PUT', '/x', 'hi'));
    }

    public function testSendRequestDefaultsToApplicationJson(): void
    {
        $this->assertSent('application/json', (new Api(self::$base))->sendRequest('PATCH', '/x', ['a' => 1]));
    }

    public function testBodilessPostStillSendsTheConfiguredContentType(): void
    {
        $api = new Api(self::$base, headers: ['Content-Type' => 'text/plain']);
        $this->assertSent('text/plain', $api->post('/x'));
    }

    /** @param array<string, mixed> $opts */
    private function stream(Api $api, array $opts): void
    {
        $body = implode('', iterator_to_array($api->streamBytes('/x', $opts + ['method' => 'POST']), false));
        $this->assertSame('{"ok":true}', $body);
    }

    public function testStreamPerCallHeaderAppliesWhenNoneGiven(): void
    {
        $api = new Api(self::$base, headers: ['Content-Type' => 'text/plain']);
        $this->stream($api, ['body' => 'hi', 'headers' => ['Content-Type' => 'text/csv']]);
        $this->assertSame(['text/csv'], $this->sentContentTypes());
    }

    public function testStreamConfiguredHeaderAppliesWhenNoneGiven(): void
    {
        $api = new Api(self::$base, headers: ['Content-Type' => 'text/plain']);
        $this->stream($api, ['body' => 'hi']);
        $this->assertSame(['text/plain'], $this->sentContentTypes());
    }

    public function testStreamExplicitContentTypeBeatsPerCallHeader(): void
    {
        $this->stream(new Api(self::$base), [
            'body' => 'a=b', 'content_type' => self::FORM, 'headers' => ['content-type' => 'text/csv'],
        ]);
        $this->assertSame([self::FORM], $this->sentContentTypes());
    }

    public function testStreamDefaultsToApplicationJson(): void
    {
        $this->stream(new Api(self::$base), ['body' => ['a' => 1]]);
        $this->assertSame(['application/json'], $this->sentContentTypes());
    }
}
