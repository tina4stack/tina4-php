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
 * The signed CSRF cookie - the runner for the ADR-0119 cases of csrf_contract.json.
 *
 * tests/fixtures/csrf_contract.json is a byte-identical copy of
 * tina4-documentation/plan/v3/fixtures/csrf_contract.json; the Python, Ruby and
 * Node suites read the same file and carry the same case names.
 *
 * A visitor with no session gets a form token bound to the signed tina4_csrf
 * cookie, and nothing is stored in the session store. A visitor with a session
 * keeps the session binding. A page that carries a cookie-bound token is never
 * cached. Every case runs against a REAL Tina4 socket server: real HTTP, real
 * cookies on real requests, the real response cache. The signature and binding
 * are checked with an independent hash_hmac, never with the framework's helper.
 */

use PHPUnit\Framework\TestCase;

final class CsrfCookieContractTest extends TestCase
{
    private const SECRET = 'csrf-cookie-contract-secret-0123456789abcdef';

    /** @var array<string, mixed> */
    private static array $cookie = [];

    private static string $name = '';

    private static ?TestServer $server = null;

    private static string $projectDir = '';

    public static function setUpBeforeClass(): void
    {
        $fixture = json_decode((string)file_get_contents(__DIR__ . '/fixtures/csrf_contract.json'), true, 512, JSON_THROW_ON_ERROR);
        self::$cookie = $fixture['csrf_cookie'];
        self::$name = self::$cookie['name'];

        self::$projectDir = sys_get_temp_dir() . '/tina4-csrf-cookie-' . bin2hex(random_bytes(6));
        mkdir(self::$projectDir . '/src/routes', 0777, true);
        mkdir(self::$projectDir . '/src/templates', 0777, true);
        mkdir(self::$projectDir . '/sessions', 0777, true);
        mkdir(self::$projectDir . '/sessions-php', 0777, true);
        file_put_contents(self::$projectDir . '/src/templates/form.twig', '{{ form_token_value() }}');
        $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
        file_put_contents(
            self::$projectDir . '/index.php',
            "<?php\nrequire {$autoload};\n"
            . "(new \\Tina4\\App(basePath: __DIR__))->run('127.0.0.1', (int) \$argv[1]);\n"
        );
        file_put_contents(self::$projectDir . '/src/routes/csrf_cookie_contract.php', <<<'PHP'
<?php
use Tina4\Router;

Router::get('/csrf-cookie/form', fn ($request, $response) => $response->render('form.twig', []));
Router::get('/csrf-cookie/public-form', function ($request, $response) {
    $response->header('Cache-Control', 'public, max-age=600');
    return $response->render('form.twig', []);
});
Router::get('/csrf-cookie/login', function ($request, $response) {
    $request->session->set('user', 'visitor');
    return $response->json(['signed_in' => true]);
});
Router::get('/csrf-cookie/cached-form', fn ($request, $response) => $response->render('form.twig', []))
    ->middleware(['ResponseCache']);
Router::get('/csrf-cookie/cached-plain', fn ($request, $response) => $response->json(['plain' => true]))
    ->middleware(['ResponseCache']);
Router::post('/csrf-cookie/contact', fn ($request, $response) => $response->json(['sent' => true]))->noAuth();
PHP);

        $env = [
            ...\ChildEnv::platform(), 'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'TMPDIR' => sys_get_temp_dir(),
            'TINA4_DEBUG' => 'false',
            'TINA4_SECRET' => self::SECRET,
            'TINA4_CSRF' => 'true',
            'TINA4_OVERRIDE_CLIENT' => 'true',
            'TINA4_SUPPRESS' => 'true',
            'TINA4_NO_BROWSER' => 'true',
            'TINA4_AUTO_MIGRATE' => 'false',
            'TINA4_RATE_LIMIT' => '100000',
            'TINA4_SESSION_BACKEND' => 'file',
            'TINA4_SESSION_PATH' => self::$projectDir . '/sessions',
            'TINA4_PHP_SESSION_PATH' => self::$projectDir . '/sessions-php',
            'TINA4_TRUSTED_PROXIES' => '127.0.0.1',
            // The file backend: under tina4 serve on Linux each request may be
            // served by a forked child, so an in-memory cache would never HIT.
            'TINA4_CACHE_BACKEND' => 'file',
            'TINA4_CACHE_DIR' => self::$projectDir . '/cache',
        ];
        self::$server = TestServer::startScript(self::$projectDir . '/index.php', [], $env, self::$projectDir);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
        if (self::$projectDir !== '' && is_dir(self::$projectDir)) {
            exec('rm -rf ' . escapeshellarg(self::$projectDir));
        }
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function signature(string $value): string
    {
        return self::b64(hash_hmac('sha256', 'tina4-csrf-cookie|' . $value, self::SECRET, true));
    }

    private static function binding(string $value): string
    {
        return self::b64(hash_hmac('sha256', 'tina4-csrf-binding|' . $value, self::SECRET, true));
    }

    /** @return array<string, mixed> */
    private static function claims(string $token): array
    {
        $body = explode('.', $token)[1];
        return json_decode((string)base64_decode(strtr($body, '-_', '+/')), true) ?? [];
    }

    private function browser(): CsrfCookieBrowser
    {
        return new CsrfCookieBrowser(self::$server->base());
    }

    /** @return list<string> */
    private static function storedSessions(): array
    {
        $files = array_merge(
            glob(self::$projectDir . '/sessions/*') ?: [],
            glob(self::$projectDir . '/sessions-php/*') ?: []
        );
        sort($files);
        return $files;
    }

    // -- csrf-anon-cookie-issued ---------------------------------------------

    public function testAnAnonymousFormRenderSetsTheSignedCsrfCookie(): void
    {
        $visitor = $this->browser();
        $token = $visitor->token();

        $setCookie = $visitor->csrfSetCookie(self::$name);
        $this->assertNotNull($setCookie, 'no ' . self::$name . ' cookie in ' . json_encode($visitor->setCookies));
        $parts = array_map('trim', explode(';', $setCookie));
        $pair = array_shift($parts);
        $cookie = explode('=', $pair, 2)[1];
        [$value, $signature] = explode('.', $cookie);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $value);
        $this->assertSame(self::signature($value), $signature);
        $this->assertSame(self::$cookie['attributes'], $parts);

        $claims = self::claims($token);
        $this->assertSame('form', $claims['type']);
        $this->assertArrayNotHasKey('session_id', $claims);
        $this->assertSame(self::binding($value), $claims[self::$cookie['binding_claim']] ?? null);
        $this->assertStringNotContainsString($value, $token);
        foreach ($visitor->setCookies as $line) {
            $this->assertStringStartsNotWith('tina4_session=', $line);
            $this->assertStringStartsNotWith('PHPSESSID=', $line);
        }
    }

    public function testTheCsrfCookieIsSecureOnAnHttpsRequest(): void
    {
        $plain = $this->browser();
        $https = $this->browser();
        $plain->token();
        $https->token('/csrf-cookie/form', ['X-Forwarded-Proto' => 'https']);

        $this->assertNotContains('Secure', array_map('trim', explode(';', (string)$plain->csrfSetCookie(self::$name))));
        $parts = array_map('trim', explode(';', (string)$https->csrfSetCookie(self::$name)));
        array_shift($parts);
        $this->assertSame([...self::$cookie['attributes'], 'Secure'], $parts);
    }

    public function testAnAnonymousFormRenderStoresNoSession(): void
    {
        $before = self::storedSessions();
        $visitor = $this->browser();
        for ($i = 0; $i < 3; $i++) {
            $visitor->token();
        }
        $this->browser()->token();

        $this->assertSame($before, self::storedSessions());
        $this->assertArrayNotHasKey('tina4_session', $visitor->cookies);
        $this->assertArrayNotHasKey('PHPSESSID', $visitor->cookies);
    }

    public function testAValidCsrfCookieIsReusedNotReissued(): void
    {
        $visitor = $this->browser();
        $first = $visitor->token();
        $this->assertArrayHasKey(self::$name, $visitor->cookies, 'the first render sets the cookie');
        $cookie = $visitor->cookies[self::$name];
        $second = $visitor->token();

        $this->assertNull($visitor->csrfSetCookie(self::$name), 'a valid cookie must not be replaced');
        $this->assertSame($cookie, $visitor->cookies[self::$name]);
        $claim = self::$cookie['binding_claim'];
        $this->assertSame(self::claims($first)[$claim], self::claims($second)[$claim]);
        $this->assertSame(200, $visitor->post($first));
        $this->assertSame(200, $visitor->post($second));
    }

    public function testTheCsrfCookieAndBindingMatchTheKnownAnswer(): void
    {
        $answer = self::$cookie['known_answer'];
        $this->assertSame(self::$name, \Tina4\CsrfCookie::COOKIE_NAME);
        $this->assertSame(self::$cookie['binding_claim'], \Tina4\CsrfCookie::BINDING_CLAIM);
        $this->assertSame($answer['cookie'], \Tina4\CsrfCookie::sign($answer['value'], $answer['secret']));
        $this->assertSame($answer['binding'], \Tina4\CsrfCookie::binding($answer['value'], $answer['secret']));
        $this->assertSame($answer['value'], \Tina4\CsrfCookie::verifiedValue($answer['cookie'], $answer['secret']));
        $this->assertNull(\Tina4\CsrfCookie::verifiedValue($answer['cookie'], $answer['secret'] . 'x'));
        $this->assertSame(43, strlen(\Tina4\CsrfCookie::newValue()));
    }

    // -- csrf-anon-cookie-binding --------------------------------------------

    public function testAnAnonymousFormTokenWithItsCsrfCookiePasses(): void
    {
        $visitor = $this->browser();
        $this->assertSame(200, $visitor->post($visitor->token()));
    }

    public function testAnAnonymousFormTokenWithoutItsCsrfCookieIsRejected(): void
    {
        $visitor = $this->browser();
        $token = $visitor->token();
        unset($visitor->cookies[self::$name]);

        [$status, $body] = $visitor->request('POST', '/csrf-cookie/contact', ['formToken' => $token]);
        $this->assertSame(403, $status);
        $this->assertStringContainsString('CSRF_INVALID', $body);
    }

    public function testATamperedCsrfCookieIsRejected(): void
    {
        $visitor = $this->browser();
        $token = $visitor->token();
        $this->assertArrayHasKey(self::$name, $visitor->cookies);
        [$value, $signature] = explode('.', $visitor->cookies[self::$name]);
        $visitor->cookies[self::$name] = $value . '.' . ($signature[0] !== 'A' ? 'A' : 'B') . substr($signature, 1);

        $this->assertSame(403, $visitor->post($token));
    }

    public function testAnUnsignedCsrfCookieIsRejected(): void
    {
        $visitor = $this->browser();
        $token = $visitor->token();
        $this->assertArrayHasKey(self::$name, $visitor->cookies);
        $visitor->cookies[self::$name] = explode('.', $visitor->cookies[self::$name])[0];

        $this->assertSame(403, $visitor->post($token));
    }

    public function testACsrfCookieFromAnotherVisitorIsRejected(): void
    {
        $victim = $this->browser();
        $attacker = $this->browser();
        $victim->token();
        $stolen = $attacker->token();
        $attacker->cookies[self::$name] = $victim->cookies[self::$name];

        $this->assertSame(403, $attacker->post($stolen));
    }

    // -- csrf-session-wins ---------------------------------------------------

    public function testAVisitorWithASessionGetsASessionBoundTokenAndNoCsrfCookie(): void
    {
        $visitor = $this->browser();
        $visitor->request('GET', '/csrf-cookie/login');
        $this->assertArrayHasKey('tina4_session', $visitor->cookies);
        $token = $visitor->token();

        $this->assertNull($visitor->csrfSetCookie(self::$name));
        $this->assertArrayNotHasKey(self::$name, $visitor->cookies);
        $claims = self::claims($token);
        $this->assertNotEmpty($claims['session_id'] ?? null);
        $this->assertArrayNotHasKey(self::$cookie['binding_claim'], $claims);
        $this->assertSame(200, $visitor->post($token));
    }

    // -- csrf-cookie-page-never-cached ---------------------------------------

    public function testAPageThatIssuesTheCsrfCookieIsMarkedNoStore(): void
    {
        $visitor = $this->browser();
        $visitor->token();
        $this->assertNotNull($visitor->csrfSetCookie(self::$name));
        $this->assertSame(self::$cookie['cache_control'], $visitor->headers['cache-control'] ?? null);

        // A Cache-Control the route set does not reopen the page to caches.
        $other = $this->browser();
        $other->token('/csrf-cookie/public-form');
        $this->assertNotNull($other->csrfSetCookie(self::$name));
        $this->assertSame(self::$cookie['cache_control'], $other->headers['cache-control'] ?? null);
    }

    public function testAPageThatReusesTheCsrfCookieIsStillMarkedNoStore(): void
    {
        $visitor = $this->browser();
        $visitor->token();
        $visitor->token();
        $this->assertNull($visitor->csrfSetCookie(self::$name));
        $this->assertSame(self::$cookie['cache_control'], $visitor->headers['cache-control'] ?? null);
    }

    public function testAPageThatIssuesTheCsrfCookieIsNeverStoredByTheResponseCache(): void
    {
        // The cache is live on this server: a plain page is stored and served again.
        $this->browser()->request('GET', '/csrf-cookie/cached-plain');
        $probe = $this->browser();
        $probe->request('GET', '/csrf-cookie/cached-plain');
        $this->assertSame('HIT', $probe->headers['x-cache'] ?? null);

        $first = $this->browser();
        $second = $this->browser();
        $firstToken = $first->token('/csrf-cookie/cached-form');
        // PHP stamps X-Cache: MISS on every uncached pass, stored or not, so
        // storage shows on the NEXT request: it must not be served from the cache.
        $this->assertNotSame('HIT', $first->headers['x-cache'] ?? null);
        $secondToken = $second->token('/csrf-cookie/cached-form');
        $this->assertNotSame('HIT', $second->headers['x-cache'] ?? null, 'the form page must not be stored');
        $this->assertNotNull($second->csrfSetCookie(self::$name), 'the second visitor gets its own render and cookie');
        $this->assertNotSame($firstToken, $secondToken);
        $this->assertSame(200, $first->post($firstToken));
        $this->assertSame(200, $second->post($secondToken));
    }
}

/** One cookie jar sent with every request over a real socket. */
final class CsrfCookieBrowser
{
    /** @var array<string, string> */
    public array $cookies = [];

    /** @var list<string> */
    public array $setCookies = [];

    /** @var array<string, string> */
    public array $headers = [];

    public function __construct(private readonly string $base)
    {
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string>     $extra
     * @return array{0: int, 1: string}
     */
    public function request(string $method, string $path, ?array $body = null, array $extra = []): array
    {
        $lines = ['Connection: close'];
        foreach ($extra as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }
        if ($this->cookies !== []) {
            $pairs = [];
            foreach ($this->cookies as $name => $value) {
                $pairs[] = "{$name}={$value}";
            }
            $lines[] = 'Cookie: ' . implode('; ', $pairs);
        }
        $content = '';
        if ($body !== null) {
            $content = (string)json_encode($body);
            $lines[] = 'Content-Type: application/json';
        }
        $context = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $lines), 'content' => $content,
            'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 15,
        ]]);
        $text = (string)@file_get_contents($this->base . $path, false, $context);
        $status = 0;
        $this->setCookies = [];
        $this->headers = [];
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int)$m[1];
            } elseif (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                if (strcasecmp(trim($name), 'Set-Cookie') === 0) {
                    $this->setCookies[] = trim($value);
                } else {
                    $this->headers[strtolower(trim($name))] = trim($value);
                }
            }
        }
        foreach ($this->setCookies as $line) {
            [$name, $rest] = explode('=', $line, 2);
            $this->cookies[$name] = explode(';', $rest, 2)[0];
        }
        return [$status, $text];
    }

    /** @param array<string, string> $extra */
    public function token(string $path = '/csrf-cookie/form', array $extra = []): string
    {
        [$status, $text] = $this->request('GET', $path, null, $extra);
        if ($status !== 200) {
            throw new \RuntimeException("GET {$path} answered {$status}: {$text}");
        }
        $token = trim($text);
        if (preg_match('/^[\w-]+\.[\w-]+\.[\w-]+$/', $token) !== 1) {
            throw new \RuntimeException("not a token: {$token}");
        }
        return $token;
    }

    public function csrfSetCookie(string $name): ?string
    {
        foreach ($this->setCookies as $line) {
            if (str_starts_with($line, $name . '=')) {
                return $line;
            }
        }
        return null;
    }

    public function post(string $token): int
    {
        return $this->request('POST', '/csrf-cookie/contact', ['formToken' => $token])[0];
    }
}
