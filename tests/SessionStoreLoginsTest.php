<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * MongoDB session store: logins, refusals and the expired-record sweep.
 *
 * The same cases, with the same names, exist in all four frameworks:
 *
 * - a store with credentials (in TINA4_SESSION_MONGO_URI, or in
 *   TINA4_SESSION_MONGO_USERNAME / TINA4_SESSION_MONGO_PASSWORD) signs in
 *   through the official driver (ext-mongodb + mongodb/mongodb), and a wrong
 *   password fails loudly;
 * - with credentials and no driver, every operation fails with an error that
 *   names the packages, instead of talking to the server without logging in;
 * - the built-in client fails loudly when the server refuses a command (here a
 *   database name the server will not accept), instead of losing the session;
 * - the sweep removes expired records and leaves a record whose stamp is zero.
 *
 * No test doubles. The server is the real MongoDB the suite already uses
 * (TINA4_TEST_MONGO_URI). The login cases create a real user on it: a server
 * that does not enforce logins still checks the password of a client that offers
 * one. "Without the driver" is a real `php -n` subprocess, which loads no
 * extension at all.
 */

use PHPUnit\Framework\TestCase;
use Tina4\Session;
use Tina4\Session\MongoSessionHandler;

class SessionStoreLoginsTest extends TestCase
{
    private const SETTINGS = ['TINA4_SESSION_BACKEND', 'TINA4_SESSION_HANDLER', 'TINA4_SESSION_MONGO_URI',
        'TINA4_SESSION_MONGO_URL', 'TINA4_SESSION_MONGO_DB', 'TINA4_SESSION_MONGO_COLLECTION',
        'TINA4_SESSION_MONGO_USERNAME', 'TINA4_SESSION_MONGO_PASSWORD', 'TINA4_SESSION_STRICT', 'TINA4_SESSION_TTL'];

    private array $saved = [];
    private string $mongoUri;
    private string $address;
    /** @var array{database: string, user: string, password: string}|null */
    private ?array $login = null;
    private ?object $observer = null;
    private array $dropDatabases = [];

    protected function setUp(): void
    {
        foreach (self::SETTINGS as $name) {
            $this->saved[$name] = getenv($name);
            putenv($name);
            unset($_ENV[$name]);
        }
        $this->mongoUri = getenv('TINA4_TEST_MONGO_URI') ?: 'mongodb://127.0.0.1:27017';
        preg_match('#^mongodb://(?:[^@/]*@)?([^/:?]+)(?::(\d+))?#', $this->mongoUri, $m);
        $host = $m[1] ?? '127.0.0.1';
        $port = (int) ($m[2] ?? 27017);
        $this->address = "{$host}:{$port}";
        $probe = @fsockopen($host, $port, $errno, $errstr, 2);
        if (!$probe) {
            $this->markTestSkipped("[needs:mongo] mongo not reachable at {$host}:{$port}");
        }
        fclose($probe);
    }

    protected function tearDown(): void
    {
        if ($this->observer !== null) {
            if ($this->login !== null) {
                $this->observer->selectDatabase($this->login['database'])->command(['dropUser' => $this->login['user']]);
                $this->dropDatabases[] = $this->login['database'];
            }
            foreach ($this->dropDatabases as $database) {
                $this->observer->dropDatabase($database);
            }
        }
        foreach ($this->saved as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }

    /** The driver, used here only to observe MongoDB from outside and to create the login. */
    private function observer(): object
    {
        if (!extension_loaded('mongodb')) {
            $this->markTestSkipped('[needs:absent-ext=mongodb] ext-mongodb is not loaded in this PHP');
        }
        return $this->observer ??= new \MongoDB\Client($this->mongoUri, [], [
            'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array'],
        ]);
    }

    /** A real user on the test MongoDB, in a database of its own. */
    private function createLogin(): array
    {
        $database = 'tina4_login_' . bin2hex(random_bytes(5));
        $user = 'u' . bin2hex(random_bytes(5));
        $password = 'p' . bin2hex(random_bytes(16));
        $this->observer()->selectDatabase($database)->command([
            'createUser' => $user, 'pwd' => $password, 'roles' => [['role' => 'readWrite', 'db' => $database]],
        ]);
        return $this->login = ['database' => $database, 'user' => $user, 'password' => $password];
    }

    private function stored(string $sessionId): ?array
    {
        return $this->observer()->selectCollection($this->login['database'], 'sessions')->findOne(['_id' => $sessionId]);
    }

    private static function writeOneSession(): string
    {
        $session = new Session();
        $sessionId = $session->start();
        $session->set('user', 'alice');
        $session->save();
        return $sessionId;
    }

    // ── Credentials go through the driver ───────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testMongoCredentialsInTheUriSignInThroughTheDriver(): void
    {
        $login = $this->createLogin();
        putenv('TINA4_SESSION_BACKEND=mongodb');
        putenv("TINA4_SESSION_MONGO_URI=mongodb://{$login['user']}:{$login['password']}@{$this->address}/?authSource={$login['database']}");
        putenv("TINA4_SESSION_MONGO_DB={$login['database']}");
        putenv('TINA4_SESSION_STRICT=true');

        $sessionId = self::writeOneSession();
        $this->assertSame('alice', $this->stored($sessionId)['data']['user'] ?? null);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testMongoUsernameAndPasswordSettingsSignInThroughTheDriver(): void
    {
        $login = $this->createLogin();
        putenv('TINA4_SESSION_BACKEND=mongodb');
        putenv("TINA4_SESSION_MONGO_URI=mongodb://{$this->address}/?authSource={$login['database']}");
        putenv("TINA4_SESSION_MONGO_USERNAME={$login['user']}");
        putenv("TINA4_SESSION_MONGO_PASSWORD={$login['password']}");
        putenv("TINA4_SESSION_MONGO_DB={$login['database']}");
        putenv('TINA4_SESSION_STRICT=true');

        $sessionId = self::writeOneSession();
        $this->assertSame('alice', $this->stored($sessionId)['data']['user'] ?? null);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testMongoWrongPasswordFailsLoudly(): void
    {
        $login = $this->createLogin();
        putenv('TINA4_SESSION_BACKEND=mongodb');
        putenv("TINA4_SESSION_MONGO_URI=mongodb://{$this->address}/?authSource={$login['database']}");
        putenv("TINA4_SESSION_MONGO_USERNAME={$login['user']}");
        putenv("TINA4_SESSION_MONGO_PASSWORD=not-{$login['password']}");
        putenv("TINA4_SESSION_MONGO_DB={$login['database']}");
        putenv('TINA4_SESSION_STRICT=true');

        try {
            self::writeOneSession();
            $this->fail('a wrong password stored the session');
        } catch (\Throwable $refused) {
            $this->assertStringContainsStringIgnoringCase('auth', $refused->getMessage());
        }
    }

    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testMongoCredentialsWithoutTheDriverFailNamingThePackage(): void
    {
        $login = $this->createLogin();
        $autoload = realpath(__DIR__ . '/../vendor/autoload.php');
        $source = <<<PHP
            require {$this->export($autoload)};
            \$report = ['ext_mongodb' => extension_loaded('mongodb')];
            try {
                \$session = new \\Tina4\\Session();
                \$session->start();
                \$session->set('user', 'alice');
                \$session->save();
            } catch (\\Throwable \$error) {
                \$report['error'] = \$error->getMessage();
            }
            echo 'TINA4_REPORT ' . json_encode(\$report), "\\n";
            PHP;
        $report = $this->runWithoutExtensions($source, [
            'TINA4_SESSION_BACKEND' => 'mongodb',
            'TINA4_SESSION_MONGO_URI' => "mongodb://{$this->address}/?authSource={$login['database']}",
            'TINA4_SESSION_MONGO_USERNAME' => $login['user'],
            'TINA4_SESSION_MONGO_PASSWORD' => $login['password'],
            'TINA4_SESSION_MONGO_DB' => $login['database'],
            'TINA4_SESSION_STRICT' => 'true',
        ]);
        $this->assertFalse($report['ext_mongodb'], json_encode($report));
        $this->assertStringContainsString('composer require mongodb/mongodb', $report['error'] ?? '', json_encode($report));
        $this->assertSame(0, $this->observer()->selectCollection($login['database'], 'sessions')->countDocuments());
    }

    // ── The built-in client ─────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testMongoBuiltInClientFailsLoudlyWhenTheServerRefusesACommand(): void
    {
        // A space is not allowed in a database name: the server answers ok: 0.
        $handler = new MongoSessionHandler(['url' => $this->mongoUri, 'database' => 'tina4 refused']);
        try {
            $handler->write('refused-' . bin2hex(random_bytes(4)), ['user' => 'alice']);
            $this->fail('the refused write was taken as stored');
        } catch (\RuntimeException $refused) {
            $this->assertStringContainsString('Invalid namespace', $refused->getMessage());
        }
    }

    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testMongoBuiltInClientStillRoundTripsWithoutCredentials(): void
    {
        $this->observer(); // for the cleanup
        $database = 'tina4_builtin_' . bin2hex(random_bytes(5));
        $this->dropDatabases[] = $database;
        $handler = new MongoSessionHandler(['url' => $this->mongoUri, 'database' => $database]);
        $sessionId = 'builtin-' . bin2hex(random_bytes(6));
        $handler->write($sessionId, ['user' => 'alice']);
        $this->assertSame('alice', $handler->read($sessionId)['user'] ?? null);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testMongoSweepRemovesExpiredRecordsAndKeepsAZeroStamp(): void
    {
        $database = 'tina4_sweep_' . bin2hex(random_bytes(5));
        $this->dropDatabases[] = $database;
        $sessions = $this->observer()->selectCollection($database, 'sessions');
        $past = microtime(true) - 60;
        $sessions->insertMany([
            ['_id' => 'expired-1', 'data' => [], 'expires_at' => $past],
            ['_id' => 'expired-2', 'data' => [], 'expires_at' => $past],
            ['_id' => 'never-expires', 'data' => [], 'expires_at' => 0],
            ['_id' => 'still-live', 'data' => [], 'expires_at' => microtime(true) + 3600],
        ]);

        putenv('TINA4_SESSION_BACKEND=mongodb');
        putenv("TINA4_SESSION_MONGO_URI={$this->mongoUri}");
        putenv("TINA4_SESSION_MONGO_DB={$database}");
        putenv('TINA4_SESSION_STRICT=true');
        (new Session())->gc();

        $left = array_map(static fn ($doc) => $doc['_id'], $sessions->find([], ['sort' => ['_id' => 1]])->toArray());
        $this->assertSame(['never-expires', 'still-live'], $left);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function export(string $value): string
    {
        return var_export($value, true);
    }

    /**
     * Run a real php subprocess with no php.ini (`php -n`), so no shared
     * extension is loaded, and return its report.
     */
    private function runWithoutExtensions(string $source, array $environment): array
    {
        $script = \TempPath::dir('tina4-no-extensions-') . '/case.php';
        file_put_contents($script, "<?php\n" . $source);
        $env = array_merge(['PATH' => (string) getenv('PATH'), 'SystemRoot' => (string) getenv('SystemRoot'),
            'TEMP' => sys_get_temp_dir(), 'TMP' => sys_get_temp_dir()], $environment);
        $pipes = [];
        $process = proc_open([PHP_BINARY, '-n', '-d', 'display_startup_errors=0', $script],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, sys_get_temp_dir(), $env);
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        foreach (explode("\n", $stdout) as $line) {
            if (str_starts_with($line, 'TINA4_REPORT ')) {
                return json_decode(substr($line, strlen('TINA4_REPORT ')), true);
            }
        }
        $this->fail("no report (exit {$exit})\n{$stdout}\n{$stderr}");
    }
}
