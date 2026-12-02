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
 * Single-connection mode lends its one connection exclusively (ADR-0074): one
 * request's transaction is never committed, rolled back or joined by another
 * concurrent request.
 *
 * Cross-framework regression for tina4stack/tina4-nodejs#231. In Node and Ruby
 * two concurrent requests shared the default single connection: request B's
 * plain write ran inside request A's open transaction and B's auto-commit
 * committed it. PHP's built-in server serves each request in a forked child
 * (TINA4_SERVE_FORK, the default where pcntl exists), so the same scenario here
 * is two PROCESSES and the database the app opened at boot.
 *
 * NO MOCKS: a real `Tina4\App` server process, two genuinely concurrent HTTP
 * requests, and a real database per engine (file SQLite always; PostgreSQL /
 * MySQL when TINA4_TEST_PG_URL / TINA4_TEST_MYSQL_URL are set). The app opens
 * its database in the parent at boot, as startup migrations do.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SingleConnectionTransactionIsolationTest extends TestCase
{
    private const DDL = [
        'sqlite' => 'CREATE TABLE t4sc_ledger (id INTEGER PRIMARY KEY AUTOINCREMENT, note VARCHAR(100) NOT NULL)',
        'postgres' => 'CREATE TABLE t4sc_ledger (id SERIAL PRIMARY KEY, note VARCHAR(100) NOT NULL)',
        'mysql' => 'CREATE TABLE t4sc_ledger (id INT AUTO_INCREMENT PRIMARY KEY, note VARCHAR(100) NOT NULL) ENGINE=InnoDB',
    ];

    private string $appDir = '';
    /** @var resource|null */
    private $proc = null;
    private int $port = 0;

    protected function tearDown(): void
    {
        if (is_resource($this->proc)) {
            $status = proc_get_status($this->proc);
            if (($status['running'] ?? false) && function_exists('posix_kill')) {
                @posix_kill($status['pid'], SIGTERM);
            }
            proc_terminate($this->proc, SIGTERM);
            @proc_close($this->proc);
            $this->proc = null;
        }
    }

    /** @return array<string, array{string, string, bool}> */
    public static function engines(): array
    {
        $cases = [];
        $urls = ['sqlite' => ''];
        if ((string) getenv('TINA4_TEST_PG_URL') !== '') {
            $urls['postgres'] = (string) getenv('TINA4_TEST_PG_URL');
        }
        if ((string) getenv('TINA4_TEST_MYSQL_URL') !== '') {
            $urls['mysql'] = (string) getenv('TINA4_TEST_MYSQL_URL');
        }
        foreach ($urls as $engine => $url) {
            $cases["$engine forked"] = [$engine, $url, true];
            $cases["$engine serial"] = [$engine, $url, false];
        }
        return $cases;
    }

    private function boot(string $engine, string $url, bool $fork): void
    {
        if ($fork && !function_exists('pcntl_fork')) {
            $this->markTestSkipped('[needs:absent-ext=pcntl] per-request forking cannot run here');
        }
        $this->appDir = \TempPath::dir('tina4_single_conn_');
        if ($engine === 'sqlite') {
            $url = 'sqlite:///' . $this->appDir . '/ledger.db';
        }
        $db = \Tina4\Database\Database::create($url);
        try { $db->execute('DROP TABLE t4sc_ledger'); } catch (\Throwable) { /* first run */ }
        $db->execute(self::DDL[$engine]);
        $db->close();

        $this->port = FreePort::get();
        mkdir($this->appDir . '/src/routes', 0755, true);
        file_put_contents($this->appDir . '/src/routes/ledger.php', <<<'PHP'
<?php
use Tina4\App;

function sc_db(): \Tina4\Database\Database { return App::getDatabase(); }
function sc_notes(): array {
    return array_map(fn($r) => $r['note'] ?? $r['NOTE'], sc_db()->fetch('SELECT note FROM t4sc_ledger ORDER BY id', [], 1000)->records);
}
\Tina4\Router::get('/ping', fn($req, $res) => $res->json(['ok' => true]));
\Tina4\Router::get('/a/{action}', function ($req, $res) {
    $db = sc_db();
    $db->startTransaction();
    try {
        $db->execute('INSERT INTO t4sc_ledger (note) VALUES (?)', ['A ' . $req->params['action']]);
        usleep((int) (((float) ($req->query['hold'] ?? 0.8)) * 1000000));
    } finally {
        $req->params['action'] === 'commit' ? $db->commit() : $db->rollback();
    }
    return $res->json(['ok' => true]);
});
\Tina4\Router::get('/b', function ($req, $res) {
    usleep(250000);
    try {
        sc_db()->execute('INSERT INTO t4sc_ledger (note) VALUES (?)', ['B auto-committed']);
        return $res->json(['ok' => true]);
    } catch (\Throwable $e) {
        return $res->json(['ok' => false, 'error' => $e->getMessage()]);
    }
});
\Tina4\Router::get('/c', function ($req, $res) {
    usleep(250000);
    return $res->json(['n' => (int) (sc_db()->fetchOne('SELECT COUNT(*) AS n FROM t4sc_ledger')['n'] ?? -1)]);
});
\Tina4\Router::get('/notes', fn($req, $res) => $res->json(['notes' => sc_notes()]));
\Tina4\Router::get('/reset', function ($req, $res) {
    sc_db()->execute('DELETE FROM t4sc_ledger');
    return $res->json(['ok' => true]);
});
PHP);
        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        $urlExport = var_export($url, true);
        file_put_contents($this->appDir . '/index.php', <<<PHP
<?php
require '{$autoload}';
// The app's database is opened in the PARENT at boot, as startup migrations do.
\\Tina4\\App::setDatabase(\\Tina4\\Database\\Database::create({$urlExport}));
\\Tina4\\App::getDatabase()->fetchOne('SELECT COUNT(*) AS n FROM t4sc_ledger');
\$app = new \\Tina4\\App(__DIR__);
\$app->run('127.0.0.1', {$this->port});
PHP);
        file_put_contents($this->appDir . '/.env', "TINA4_OVERRIDE_CLIENT=true\nTINA4_NO_BROWSER=true\nTINA4_DEBUG=false\n"
            . 'TINA4_SERVE_FORK=' . ($fork ? 'true' : 'false') . "\nTINA4_DB_POOL=0\n"
            . 'TINA4_SECRET=tina4-php-single-connection-secret-0123456789abcdef' . "\n");
        $log = $this->appDir . '/server.log';
        $this->proc = proc_open([PHP_BINARY, 'index.php'], [1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes, $this->appDir);
        $deadline = microtime(true) + 20;
        while (microtime(true) < $deadline) {
            $sock = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.3);
            if ($sock) {
                fclose($sock);
                return;
            }
            usleep(150000);
        }
        $this->fail('the test server never accepted - log: ' . @file_get_contents($log));
    }

    /** @return array<string, mixed> */
    private function get(string $path): array
    {
        $body = @file_get_contents("http://127.0.0.1:{$this->port}{$path}", false,
            stream_context_create(['http' => ['timeout' => 30, 'ignore_errors' => true]]));
        $decoded = json_decode((string) $body, true);
        $this->assertIsArray($decoded, "$path answered " . var_export($body, true)
            . ' - log: ' . @file_get_contents($this->appDir . '/server.log'));
        return $decoded;
    }

    /** Fire `$first`, then `$second` while it is still running; both bodies. */
    private function concurrently(string $first, string $second): array
    {
        $mh = curl_multi_init();
        $handles = [];
        foreach ([$first, $second] as $path) {
            $ch = curl_init("http://127.0.0.1:{$this->port}{$path}");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
            curl_multi_add_handle($mh, $ch);
            $handles[] = $ch;
        }
        do {
            curl_multi_exec($mh, $running);
            curl_multi_select($mh, 0.05);
        } while ($running > 0);
        $bodies = [];
        foreach ($handles as $ch) {
            $bodies[] = json_decode((string) curl_multi_getcontent($ch), true);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $bodies;
    }

    #[DataProvider('engines')]
    public function testRollbackUndoesOnlyTheOwnerAndKeepsAConcurrentWrite(string $engine, string $url, bool $fork): void
    {
        $this->boot($engine, $url, $fork);
        $this->get('/reset');
        [, $b] = $this->concurrently('/a/rollback', '/b');
        $this->assertTrue($b['ok'] ?? false, json_encode($b));
        $this->assertSame(['B auto-committed'], $this->get('/notes')['notes'],
            "$engine: the rolled-back request's insert leaked through a shared connection");

        $this->get('/reset');
        $this->concurrently('/a/commit', '/b');
        $this->assertEqualsCanonicalizing(['A commit', 'B auto-committed'], $this->get('/notes')['notes']);

        $this->get('/reset');
        [, $c] = $this->concurrently('/a/rollback', '/c');
        $this->assertSame(0, $c['n'] ?? null, "$engine: a concurrent read saw another request's uncommitted row");
    }
}
