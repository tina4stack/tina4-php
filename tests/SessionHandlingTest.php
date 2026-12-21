<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tina4\Request;
use Tina4\Response;
use Tina4\Router;
use Tina4\Session;
use Tina4\TestResponse;

/**
 * Session cookie and store rules, through the real dispatch.
 *
 * The same cases, with the same names, exist in all four frameworks:
 *
 *  - the cookie's Secure flag follows X-Forwarded-Proto only when the header
 *    comes from a proxy listed in TINA4_TRUSTED_PROXIES; TINA4_SESSION_SECURE=true
 *    forces it on for a TLS proxy that is not listed. Both cookies: tina4_session
 *    and the native PHPSESSID;
 *  - TINA4_SESSION_TTL=0 means never expires on both sides: the record keeps no
 *    deadline and the cookie carries no Expires, so the browser keeps it until
 *    it closes; a value that is not a whole number of zero or more is replaced
 *    by the default 3600;
 *  - ending a session sends a cookie that tells the browser to drop it;
 *  - every response for a stored session sends the cookie again, so the
 *    browser's copy slides with the stored deadline;
 *  - when the store fails to answer the read, the cookie's id is kept (not
 *    rotated) but nothing is written under it and no cookie of any kind is sent
 *    for that request; the native session under a web server never adopts a
 *    PHPSESSID it did not issue;
 *  - the file store is swept whichever of its two names selected it;
 *  - two requests of one session that save at the same instant, in two
 *    processes, never leave the record unreadable or end the session.
 *
 * No mocks. In-process requests are handed to Router::dispatch the way
 * Tina4\Server hands them over (the client's headers copied into $_SERVER as
 * HTTP_*); the web-server cases run a real `php -S`.
 */
class SessionHandlingTest extends TestCase
{
    private static bool $routes = false;
    /** @var callable|null Run by /session-handling/outage-write after its set(): the store answering again. */
    public static $recover = null;
    private string $store = '';
    /** @var array<string, string|false> */
    private array $savedEnv = [];
    /** @var array<string, mixed> */
    private array $savedServer = [];
    private ?\TestServer $server = null;

    private const ENV = [
        'TINA4_SESSION_PATH', 'TINA4_TRUSTED_PROXIES', 'TINA4_SESSION_SECURE', 'TINA4_SESSION_SAMESITE',
        'TINA4_SESSION_TTL', 'TINA4_SESSION_BACKEND', 'TINA4_SESSION_HANDLER', 'TINA4_SESSION_NAME',
        'TINA4_SESSION_STRICT', 'TINA4_DATABASE_URL',
    ];

    protected function setUp(): void
    {
        foreach (self::ENV as $name) {
            $this->savedEnv[$name] = getenv($name);
            putenv($name);
        }
        $this->savedServer = $_SERVER;
        $this->store = \TempPath::dir('tina4-session-handling-');
        putenv('TINA4_SESSION_PATH=' . $this->store);

        class_exists(\Tina4\TestClient::class); // TestResponse lives in the same file
        if (!self::$routes) {
            self::$routes = true;
            Router::get('/session-handling/touch', function ($request, $response) {
                $request->session->set('seen', ($request->session->get('seen') ?? 0) + 1);
                return $response->json(['seen' => $request->session->get('seen')]);
            });
            Router::get('/session-handling/read', function ($request, $response) {
                return $response->json(['seen' => $request->session->get('seen')]);
            });
            Router::get('/session-handling/logout', function ($request, $response) {
                $request->session->destroy();
                return $response->json(['logged_out' => true]);
            });
            Router::get('/session-handling/outage-write', function ($request, $response) {
                $request->session->set('theme', 'dark');
                if (self::$recover !== null) {
                    (self::$recover)();
                }
                return $response->json(['id' => $request->session->getSessionId()]);
            });
            Router::get('/session-handling/outage-logout', function ($request, $response) {
                $kept = $request->session->getSessionId();
                $request->session->destroy();
                return $response->json(['id' => $kept]);
            });
            Router::get('/session-handling/ended-elsewhere', function ($request, $response) {
                // Another request logs this session out while this one is in flight.
                $other = new Session();
                $other->start($request->session->getSessionId());
                $other->destroy();
                $request->session->set('late', 1);
                return $response->json(['ok' => true]);
            });
            Router::get('/session-handling/fresh-logout', function ($request, $response) {
                $request->session->set('x', 1);
                $request->session->destroy();
                return $response->json(['ok' => true]);
            });
        }
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        $this->server = null;
        foreach ($this->savedEnv as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
        $_SERVER = $this->savedServer;
    }

    /**
     * One request, handed over the way Tina4\Server does it: the peer address
     * from the socket and every client header copied into $_SERVER as HTTP_*.
     */
    private function send(string $path, array $headers = [], string $peer = '203.0.113.9', bool $tls = false): TestResponse
    {
        foreach (array_keys($_SERVER) as $key) {
            if (str_starts_with($key, 'HTTP_')) {
                unset($_SERVER[$key]);
            }
        }
        unset($_SERVER['HTTPS']);
        if ($tls) {
            $_SERVER['HTTPS'] = 'on';
        }
        $_SERVER['REMOTE_ADDR'] = $peer;
        $lower = [];
        foreach ($headers as $name => $value) {
            $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
            $lower[strtolower($name)] = $value;
        }
        $request = Request::create(method: 'GET', path: $path, headers: $lower, ip: $peer, remoteIp: $peer);
        return new TestResponse(Router::dispatch($request, new Response(testing: true)));
    }

    private static function cookie(array $lines, string $name = 'tina4_session'): ?string
    {
        foreach ($lines as $line) {
            if (str_starts_with($line, $name . '=')) {
                return $line;
            }
        }
        return null;
    }

    /** @return string[] the attributes of a Set-Cookie line, lower-cased */
    private static function attrs(string $line): array
    {
        return array_map(static fn ($a) => strtolower(trim($a)), array_slice(explode(';', $line), 1));
    }

    private static function pair(string $line): string
    {
        return explode(';', $line, 2)[0];
    }

    private static function secondsLeft(string $line): ?int
    {
        foreach (array_slice(explode(';', $line), 1) as $attr) {
            [$name, $value] = array_pad(explode('=', trim($attr), 2), 2, '');
            if (strcasecmp($name, 'Max-Age') === 0) {
                return (int)$value;
            }
            if (strcasecmp($name, 'Expires') === 0) {
                return strtotime($value) - time();
            }
        }
        return null;
    }

    // ── Secure flag and forwarded headers ────────────────────────────────

    public function testForwardedProtoFromAnUnlistedPeerDoesNotMakeTheCookieSecure(): void
    {
        $line = self::cookie($this->send('/session-handling/touch', ['X-Forwarded-Proto' => 'https'])->getList('set-cookie'));
        $this->assertNotNull($line);
        $this->assertNotContains('secure', self::attrs($line), $line);
    }

    public function testForwardedProtoFromAnUnlistedPeerDoesNotTakeSecureOffARealHttpsRequest(): void
    {
        $line = self::cookie($this->send('/session-handling/touch', ['X-Forwarded-Proto' => 'http'], tls: true)->getList('set-cookie'));
        $this->assertNotNull($line);
        $this->assertContains('secure', self::attrs($line), $line);
    }

    public function testForwardedProtoFromAListedProxyMakesTheCookieSecure(): void
    {
        putenv('TINA4_TRUSTED_PROXIES=127.0.0.1');
        $line = self::cookie($this->send('/session-handling/touch', ['X-Forwarded-Proto' => 'https'], '127.0.0.1')->getList('set-cookie'));
        $this->assertNotNull($line);
        $this->assertContains('secure', self::attrs($line), $line);
    }

    public function testSessionSecureSettingForcesSecureBehindAnUnlistedProxy(): void
    {
        putenv('TINA4_SESSION_SECURE=true');
        $line = self::cookie($this->send('/session-handling/touch', ['X-Forwarded-Proto' => 'https'], '127.0.0.1')->getList('set-cookie'));
        $this->assertNotNull($line);
        $this->assertContains('secure', self::attrs($line), $line);
    }

    /**
     * Under a web server PHP fills $_SERVER itself. Both cookies, the
     * tina4_session one and the native PHPSESSID, follow the same rule.
     *
     * @return array<string, array{array<string,string>, bool}>
     */
    public static function webServerSecureCases(): array
    {
        return [
            'unlisted peer says https' => [[], false],
            'listed proxy says https' => [['TINA4_TRUSTED_PROXIES' => '127.0.0.1'], true],
            'TINA4_SESSION_SECURE forces it' => [['TINA4_SESSION_SECURE' => 'true'], true],
        ];
    }

    #[DataProvider('webServerSecureCases')]
    public function testForwardedProtoUnderAWebServerFollowsTheTrustedProxyRule(array $env, bool $secure): void
    {
        $port = $this->bootWebServer($env);
        $reply = $this->rawGet($port, '/touch', ['X-Forwarded-Proto: https']);
        foreach (['tina4_session', 'PHPSESSID'] as $name) {
            $line = self::cookie($reply, $name);
            $this->assertNotNull($line, "{$name} cookie missing: " . json_encode($reply) . ' log: ' . $this->server->log());
            $this->assertSame($secure, in_array('secure', self::attrs($line), true), "{$name}: {$line}");
        }
    }

    // ── TINA4_SESSION_TTL values ─────────────────────────────────────────

    public function testTtlZeroKeepsTheRecordAndSendsACookieTheBrowserKeeps(): void
    {
        putenv('TINA4_SESSION_TTL=0');
        $line = self::cookie($this->send('/session-handling/touch')->getList('set-cookie'));
        $this->assertNotNull($line);
        $this->assertNull(self::secondsLeft($line), $line);
        $stored = array_map(
            static fn ($f) => json_decode((string)file_get_contents($f), true)['_meta']['expires_at'] ?? 'none',
            glob($this->store . '/*.json') ?: []
        );
        $this->assertSame([0], $stored);
        // Past the first second: a 0 stamp was compared as a lifetime of 0 seconds,
        // so the record was read once and deleted.
        sleep(2);
        $again = $this->send('/session-handling/read', ['Cookie' => self::pair($line)]);
        $this->assertSame(['seen' => 1], $again->json());
    }

    /** @return array<string, array{string}> */
    public static function ttlValuesThatAreNotWholeNumbers(): array
    {
        return ['-1' => ['-1'], 'abc' => ['abc'], '1e3' => ['1e3'], '12.5' => ['12.5'], 'blank' => [' ']];
    }

    #[DataProvider('ttlValuesThatAreNotWholeNumbers')]
    public function testTtlThatIsNotAWholeNumberUsesTheDefault(string $value): void
    {
        putenv("TINA4_SESSION_TTL={$value}");
        $first = $this->send('/session-handling/touch');
        $this->assertSame(['seen' => 1], $first->json());
        $line = self::cookie($first->getList('set-cookie'));
        $this->assertNotNull($line, 'no session cookie');
        $left = self::secondsLeft($line);
        $this->assertNotNull($left, $line);
        $this->assertEqualsWithDelta(3600, $left, 5, $line);
        $again = $this->send('/session-handling/read', ['Cookie' => self::pair($line)]);
        $this->assertSame(['seen' => 1], $again->json());
    }

    // ── Ending a session ─────────────────────────────────────────────────

    public function testDestroySendsACookieThatEndsTheSessionInTheBrowser(): void
    {
        $line = self::cookie($this->send('/session-handling/touch')->getList('set-cookie'));
        $logout = $this->send('/session-handling/logout', ['Cookie' => self::pair($line)]);
        $cleared = self::cookie($logout->getList('set-cookie'));
        $this->assertNotNull($cleared, json_encode($logout->getList('set-cookie')));
        $this->assertSame('tina4_session=', self::pair($cleared));
        $this->assertLessThanOrEqual(0, self::secondsLeft($cleared), $cleared);
    }

    public function testASessionEndedByAnotherRequestIsForgottenWithNoCookie(): void
    {
        $line = self::cookie($this->send('/session-handling/touch')->getList('set-cookie'));
        $reply = $this->send('/session-handling/ended-elsewhere', ['Cookie' => self::pair($line)]);
        $this->assertSame([], $reply->getList('set-cookie'));
        $this->assertSame([], glob($this->store . '/*.json') ?: []);
    }

    public function testDestroyOfASessionTheBrowserNeverHeldSendsNoCookie(): void
    {
        $this->assertNull(self::cookie($this->send('/session-handling/fresh-logout')->getList('set-cookie')));
    }

    // ── Sliding expiry ───────────────────────────────────────────────────

    public function testEveryResponseForAStoredSessionSendsTheCookieAgain(): void
    {
        $line = self::cookie($this->send('/session-handling/touch')->getList('set-cookie'));
        $again = self::cookie($this->send('/session-handling/read', ['Cookie' => self::pair($line)])->getList('set-cookie'));
        $this->assertNotNull($again);
        $this->assertSame(self::pair($line), self::pair($again));
        $this->assertEqualsWithDelta(3600, self::secondsLeft($again), 5, $again);
    }

    // ── A store whose read fails ─────────────────────────────────────────

    /** Path of the record for $sid in the file store under test. */
    private function record(string $sid): string
    {
        return $this->store . '/' . hash('sha256', $sid) . '.json';
    }

    /**
     * Make the read of $sid's record fail for real: a directory where its file
     * should be. Returns the step that puts the record back (the store
     * answering again).
     */
    private function block(string $sid): \Closure
    {
        $record = $this->record($sid);
        $aside = $record . '.aside';
        if (is_file($record)) {
            rename($record, $aside);
        }
        mkdir($record, 0777, true);
        return static function () use ($record, $aside): void {
            if (is_dir($record)) {
                rmdir($record);
            }
            if (is_file($aside)) {
                rename($aside, $record);
            }
        };
    }

    /** @return array<string, array{string}> */
    public static function writeOutcomes(): array
    {
        return ['read fails, write fails' => ['fails'], 'read fails, write works' => ['works']];
    }

    #[DataProvider('writeOutcomes')]
    public function testAFailedReadRequestNeitherSavesNorSendsACookie(string $write): void
    {
        $line = self::cookie($this->send('/session-handling/touch')->getList('set-cookie'));
        $sid = explode('=', self::pair($line), 2)[1];
        $recover = $this->block($sid);
        self::$recover = $write === 'works' ? $recover : null;
        try {
            $reply = $this->send('/session-handling/outage-write', ['Cookie' => "tina4_session={$sid}"]);
        } finally {
            self::$recover = null;
            $recover();
        }
        $this->assertSame(['id' => $sid], $reply->json(), 'the id must not be rotated');
        $this->assertSame([], $reply->getList('set-cookie'), 'no cookie of any kind');
        $stored = json_decode((string)file_get_contents($this->record($sid)), true);
        unset($stored['_meta']);
        $this->assertSame(['seen' => 1], $stored, "the user's real record must be untouched");
    }

    #[DataProvider('writeOutcomes')]
    public function testAFailedReadRequestStoresNothingUnderAClientChosenId(string $write): void
    {
        $chosen = 'ClientChosenSessionId0001';
        $recover = $this->block($chosen);
        self::$recover = $write === 'works' ? $recover : null;
        try {
            $reply = $this->send('/session-handling/outage-write', ['Cookie' => "tina4_session={$chosen}"]);
        } finally {
            self::$recover = null;
            $recover();
        }
        $this->assertSame([], $reply->getList('set-cookie'));
        $this->assertFileDoesNotExist($this->record($chosen));
    }

    public function testALogoutDuringAFailedReadSendsNoCookie(): void
    {
        $line = self::cookie($this->send('/session-handling/touch')->getList('set-cookie'));
        $sid = explode('=', self::pair($line), 2)[1];
        $recover = $this->block($sid);
        try {
            $reply = $this->send('/session-handling/outage-logout', ['Cookie' => "tina4_session={$sid}"]);
        } finally {
            $recover();
        }
        $this->assertSame(['id' => $sid], $reply->json());
        $this->assertSame([], $reply->getList('set-cookie'));
    }

    public function testAnUnreachableDatabaseStoreKeepsTheIdAndSendsNoCookie(): void
    {
        // The database store with a database that cannot be opened: a plain
        // file sits where its folder should be. Read and write both fail.
        $blocker = \TempPath::file('tina4-session-blocker-');
        file_put_contents($blocker, 'x');
        putenv('TINA4_SESSION_BACKEND=database');
        putenv('TINA4_DATABASE_URL=sqlite:///' . str_replace('\\', '/', $blocker) . '/sessions.db');

        $chosen = 'ClientChosenSessionId0001';
        $session = new Session();
        $this->assertSame($chosen, $session->start($chosen), 'an outage must not rotate the id');
        $this->assertTrue($session->isUnconfirmed());

        $reply = $this->send('/session-handling/outage-write', ['Cookie' => "tina4_session={$chosen}"]);
        $this->assertSame(['id' => $chosen], $reply->json());
        $this->assertSame([], $reply->getList('set-cookie'), 'a cookie went out during the outage');
    }

    // ── The file store's two names ───────────────────────────────────────

    /** @return array<string, array{string, string}> */
    public static function fileStoreNames(): array
    {
        return [
            'TINA4_SESSION_BACKEND=file' => ['TINA4_SESSION_BACKEND', 'file'],
            'TINA4_SESSION_BACKEND=filesystem' => ['TINA4_SESSION_BACKEND', 'filesystem'],
            'TINA4_SESSION_HANDLER=filesystem' => ['TINA4_SESSION_HANDLER', 'filesystem'],
        ];
    }

    #[DataProvider('fileStoreNames')]
    public function testExpiredFileRecordsAreSweptWhicheverNameSelectedTheStore(string $variable, string $name): void
    {
        putenv("{$variable}={$name}");
        putenv('TINA4_SESSION_TTL=1');
        for ($i = 0; $i < 5; $i++) {
            $session = new Session();
            $session->start();
            $session->set('n', $i);
        }
        $this->assertCount(5, glob($this->store . '/*.json') ?: []);
        sleep(2);
        (new Session())->gc();
        $this->assertSame([], glob($this->store . '/*.json') ?: []);
    }

    // ── The native session under a web server ────────────────────────────

    public function testTheNativeSessionUnderAWebServerNeverAdoptsAnIdItDidNotIssue(): void
    {
        $port = $this->bootWebServer([], ['session.use_strict_mode' => '0']);
        $madeUp = 'clientchosenid00000000000a';
        $first = $this->rawGetBody($port, '/cart', ["Cookie: PHPSESSID={$madeUp}"]);
        $second = $this->rawGetBody($port, '/cart', ["Cookie: PHPSESSID={$madeUp}"]);
        $this->assertNotSame($madeUp, $first['php_session_id'] ?? null, json_encode($first));
        $this->assertSame(1, $second['items'] ?? null, json_encode($second));
    }

    // ── Two saves of one session at the same instant ────────────────────

    public function testTwoSavesOfOneSessionAtTheSameInstantNeverLoseTheWholeSession(): void
    {
        $rounds = 120;
        $plan = [];
        $start = microtime(true) + 3.0;
        for ($i = 0; $i < $rounds; $i++) {
            $session = new Session('file', ['path' => $this->store, 'ttl' => 3600]);
            $session->start();
            $session->set('base', 1);
            $plan[] = ['sid' => $session->getSessionId(), 'at' => $start + $i * 0.04];
        }
        $planFile = $this->store . '/plan.txt';
        file_put_contents($planFile, json_encode($plan));

        $child = \TempPath::file('tina4-session-race-', '.php');
        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        file_put_contents($child, <<<'PHP'
        <?php
        [, $autoload, $dir, $planFile, $key] = $argv;
        ini_set('display_errors', 'stderr');
        require $autoload;
        $out = [];
        foreach (json_decode(file_get_contents($planFile), true) as $round) {
            $s = new \Tina4\Session('file', ['path' => $dir, 'ttl' => 3600]);
            $resumed = $s->start($round['sid']) === $round['sid'];
            if ($key === 'reader') {
                // A third request that starts the session again and again while
                // the other two save it: it must find the session every time.
                while (microtime(true) < $round['at'] + 0.03) {
                    $r = new \Tina4\Session('file', ['path' => $dir, 'ttl' => 3600]);
                    $resumed = $resumed && $r->start($round['sid']) === $round['sid'];
                }
                $out[] = ['resumed' => $resumed, 'ended' => false];
                continue;
            }
            while (microtime(true) < $round['at']) {
            }
            $s->set($key, $key === 'cart' ? array_fill(0, 200, 'book') : 'dark');
            $out[] = ['resumed' => $resumed, 'ended' => $s->getSessionId() === ''];
        }
        echo json_encode($out);
        PHP);

        // stderr goes to a file: three children writing to pipes the parent
        // drains one at a time can block each other.
        $procs = [];
        foreach (['cart', 'theme', 'reader'] as $key) {
            $errFile = \TempPath::file("tina4-session-race-{$key}-", '.log');
            $procs[$key] = [proc_open(
                [PHP_BINARY, $child, $autoload, $this->store, $planFile, $key],
                [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
                $pipes
            ), $pipes, $errFile];
        }
        $reports = [];
        foreach ($procs as $key => [$proc, $pipes, $errFile]) {
            $reports[$key] = json_decode((string)stream_get_contents($pipes[1]), true);
            proc_close($proc);
            $this->assertIsArray($reports[$key], "child {$key} failed: " . substr((string)@file_get_contents($errFile), 0, 2000));
        }

        $outcomes = [];
        $ended = 0;
        foreach ($plan as $i => $round) {
            $raw = @file_get_contents($this->store . '/' . hash('sha256', $round['sid']) . '.json');
            $record = is_string($raw) ? json_decode($raw, true) : null;
            $keys = is_array($record) ? array_keys(array_diff_key($record, ['_meta' => 1])) : ['<unreadable>'];
            sort($keys);
            $outcomes[implode(',', $keys)] = ($outcomes[implode(',', $keys)] ?? 0) + 1;
            foreach ($reports as $report) {
                $ended += ($report[$i]['ended'] ?? false) || !($report[$i]['resumed'] ?? false) ? 1 : 0;
            }
        }
        ksort($outcomes);
        fwrite(STDERR, 'two-process saves, keys kept per round: ' . json_encode($outcomes) . "\n");
        $whole = array_sum(array_filter($outcomes, static fn ($k) => str_starts_with($k, 'base'), ARRAY_FILTER_USE_KEY));
        $this->assertSame($rounds, $whole, 'a record lost its other keys or became unreadable: ' . json_encode($outcomes));
        $this->assertSame(0, $ended, 'a request found its session gone while another saved it: ' . json_encode($outcomes));
    }

    // ── helpers for the real web server ──────────────────────────────────

    /** @param array<string,string> $env @param array<string,string> $ini */
    private function bootWebServer(array $env, array $ini = []): int
    {
        $docRoot = \TempPath::dir('tina4-session-handling-web-');
        $autoload = str_replace('\\', '/', dirname(__DIR__) . '/vendor/autoload.php');
        $iniLines = '';
        foreach ($ini as $k => $v) {
            $iniLines .= "ini_set('{$k}', '{$v}');\n";
        }
        file_put_contents($docRoot . '/index.php', <<<PHP
        <?php
        {$iniLines}require_once '{$autoload}';
        \\Tina4\\Router::get('/touch', function (\$request, \$response) {
            \$request->session->set('seen', 1);
            \$_SESSION['seen'] = true;
            return \$response->json(['ok' => true]);
        });
        \\Tina4\\Router::get('/cart', function (\$request, \$response) {
            \$_SESSION['items'] = (\$_SESSION['items'] ?? 0) + 1;
            return \$response->json(['php_session_id' => session_id(), 'items' => \$_SESSION['items']]);
        });
        \$result = \\Tina4\\Router::dispatch(new \\Tina4\\Request(), new \\Tina4\\Response());
        echo \$result->getBody();
        PHP);
        $childEnv = getenv();
        foreach (self::ENV as $name) {
            unset($childEnv[$name]);
        }
        $childEnv['TINA4_SESSION_PATH'] = $docRoot . '/sessions';
        $childEnv['TINA4_PHP_SESSION_PATH'] = $docRoot . '/sessions-php';
        $childEnv['TINA4_OVERRIDE_CLIENT'] = 'true';
        $childEnv['TINA4_SUPPRESS'] = 'true';
        $childEnv['TINA4_AUTO_MIGRATE'] = 'false';
        $childEnv['TINA4_DEBUG'] = 'false';
        $this->server = \TestServer::start($docRoot . '/index.php', array_merge($childEnv, $env), $docRoot);
        return $this->server->port;
    }

    /** @param string[] $headers @return string[] the Set-Cookie lines */
    private function rawGet(int $port, string $path, array $headers = []): array
    {
        return $this->raw($port, $path, $headers)[0];
    }

    /** @param string[] $headers @return array<string, mixed> */
    private function rawGetBody(int $port, string $path, array $headers = []): array
    {
        $body = $this->raw($port, $path, $headers)[1];
        return json_decode(trim($body), true) ?? ['raw' => $body];
    }

    /** @param string[] $headers @return array{string[], string} */
    private function raw(int $port, string $path, array $headers): array
    {
        $socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 5.0);
        $this->assertIsResource($socket, "could not connect: {$errstr}");
        fwrite($socket, implode("\r\n", array_merge(["GET {$path} HTTP/1.1", "Host: 127.0.0.1:{$port}", 'Connection: close'], $headers)) . "\r\n\r\n");
        $raw = stream_get_contents($socket);
        fclose($socket);
        [$head, $body] = array_pad(explode("\r\n\r\n", (string)$raw, 2), 2, '');
        $cookies = [];
        foreach (explode("\r\n", $head) as $line) {
            if (stripos($line, 'Set-Cookie:') === 0) {
                $cookies[] = trim(substr($line, 11));
            }
        }
        return [$cookies, $body];
    }
}
