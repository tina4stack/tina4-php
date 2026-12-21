<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

use PHPUnit\Framework\TestCase;
use Tina4\Messenger;

/**
 * A line break in a mail field never leaves its header
 * (mail_line_break_contract.json). Every send goes through the real Messenger to
 * a real local SMTP listener that records each byte it is sent.
 */
class MailLineBreakContractTest extends TestCase
{
    /** @var resource|null */
    private $listener = null;

    private int $port = 0;

    private string $log = '';

    /** @var array<string, string|false> */
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (['TINA4_DEBUG', 'TINA4_MAIL_REDIRECT_TO', 'TINA4_MAIL_HOST'] as $name) {
            $this->saved[$name] = getenv($name);
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
        $this->port = \FreePort::get();
        $this->log = \TempPath::dir('tina4_mail_') . '/wire.log';
        file_put_contents($this->log, '');
        $null = ['file', \Tina4\Shell::nullDevice(), 'w'];
        $this->listener = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/smtp_raw_recording_server.php', (string) $this->port, $this->log],
            [0 => ['file', \Tina4\Shell::nullDevice(), 'r'], 1 => $null, 2 => $null],
            $pipes
        );
        $deadline = microtime(true) + 15;
        do {
            $probe = @stream_socket_client("tcp://127.0.0.1:{$this->port}", $errno, $errstr, 0.2);
            usleep(20000);
        } while ($probe === false && microtime(true) < $deadline);
        $this->assertNotFalse($probe, 'the SMTP listener never came up');
        fclose($probe);
    }

    protected function tearDown(): void
    {
        proc_terminate($this->listener, \PosixSignal::KILL);
        proc_close($this->listener);
        foreach ($this->saved as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }

    /** @return array<string, mixed> */
    private static function fixture(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/mail_line_break_contract.json'), true);
    }

    private function send(string $field = '', string $value = '', array $attachments = []): array
    {
        $m = ['to' => 'v@x.test', 'cc' => [], 'bcc' => [], 'subject' => 'Hello', 'reply_to' => null,
            'from_address' => 'a@b.test', 'from_name' => 'Shop', 'headers' => []];
        match ($field) {
            'header_value' => $m['headers'] = ['X-Note' => $value],
            'header_name' => $m['headers'] = [$value => 'one'],
            '' => null,
            default => $m[$field] = $value,
        };
        return (new Messenger(
            host: '127.0.0.1',
            port: $this->port,
            fromAddress: $m['from_address'],
            fromName: $m['from_name'],
            encryption: 'none',
        ))->send(
            $m['to'],
            $m['subject'],
            'the body',
            cc: $m['cc'],
            bcc: $m['bcc'],
            replyTo: $m['reply_to'],
            attachments: $attachments,
            headers: $m['headers'],
        );
    }

    public function testALineBreakInAnyFieldRefusesTheSendBeforeConnecting(): void
    {
        $fixture = self::fixture();
        foreach ($fixture['refused'] as $case) {
            foreach ($fixture['breaks'] as $break) {
                $answer = $this->send($case['field'], $case['value'] . $break . 'X-Injected: 1');
                $where = $case['field'] . ' ' . json_encode($break) . ' ' . json_encode($answer);
                $this->assertFalse($answer['success'], $where);
                $this->assertStringContainsString($case['refusal'], $answer['message'], $where);
                $this->assertStringContainsString('line break', $answer['message'], $where);
            }
        }
        $this->assertSame('', file_get_contents($this->log));
    }

    public function testAnAttachmentNameWithALineBreakIsRefused(): void
    {
        $answer = $this->send(attachments: [
            ['filename' => "a.txt\r\nX-Injected: 1", 'content' => 'x', 'mime' => 'text/plain'],
        ]);
        $this->assertFalse($answer['success']);
        $this->assertStringContainsString('an attachment file name or type', $answer['message']);
        $this->assertSame('', file_get_contents($this->log));
    }

    public function testAFoldedHeaderValueAndPlainValuesStillSend(): void
    {
        foreach (self::fixture()['accepted'] as $case) {
            $answer = $this->send('header_value', $case['header_value']);
            $this->assertTrue($answer['success'], json_encode($answer));
            $wire = explode("\r\n", (string) file_get_contents($this->log));
            foreach ($case['wire'] as $line) {
                $this->assertContains($line, $wire);
            }
        }
    }
}
