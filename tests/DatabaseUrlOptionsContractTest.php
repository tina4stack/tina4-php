<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

/**
 * Database URL query options - ADR-0113, shared contract
 * plan/v3/fixtures/database_url_options_contract.json (tina4-nodejs#229).
 *
 * A URL's query string is connection options: parsed once by the one URL rule,
 * handed to the driver or refused before connecting, never part of the
 * database name and never silently dropped. Before this, PHP parsed the query
 * and threw it away, so `?sslmode=require` connected in plain text.
 *
 * NO MOCKS. The pure cases construct the real DatabaseUrl / the real factory
 * against an unreachable port, which proves a refusal happens BEFORE any
 * connection attempt (a connect attempt would fail differently). The live cases
 * use the lab / CI services: TINA4_TEST_PG_URL, TINA4_TEST_MYSQL_URL,
 * TINA4_TEST_MSSQL_URL, TINA4_TEST_FIREBIRD_URL.
 */

use PHPUnit\Framework\TestCase;
use Tina4\Database\Database;
use Tina4\Database\PdoPostgresAdapter;
use Tina4\Database\PostgresAdapter;
use Tina4\DatabaseUrl;

class DatabaseUrlOptionsContractTest extends TestCase
{
    /** A sentinel that must never appear in a refusal message. */
    private const SECRET = 'S3cretOptionValue';

    // ── helpers ─────────────────────────────────────────────────────────────

    /** The URL with one more query option appended. */
    private static function withOption(string $url, string $option): string
    {
        return $url . (str_contains(substr($url, (int) strrpos($url, '@')), '?') ? '&' : '?') . $option;
    }

    private static function reachable(string $url): bool
    {
        $parts = DatabaseUrl::tryParseParts($url);
        if ($parts === null || !isset($parts['host'])) {
            return false;
        }
        $fp = @fsockopen((string) $parts['host'], (int) ($parts['port'] ?? 0), $errno, $errstr, 2.0);
        if ($fp === false) {
            return false;
        }
        fclose($fp);
        return true;
    }

    private function serviceUrlOrSkip(string $env, string $tag): string
    {
        $url = getenv($env);
        if ($url === false || trim($url) === '') {
            $this->markTestSkipped("[needs:{$tag}] {$env} is not set");
        }
        if (!self::reachable($url)) {
            $this->markTestSkipped("[needs:{$tag}] {$env} is not reachable");
        }
        return trim($url);
    }

    /** The message of what $fn throws, or fail the test. */
    private function refusal(callable $fn): string
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
        $this->fail('expected the URL to be refused');
    }

    private static function mssqlDriverInstalled(): bool
    {
        return function_exists('sqlsrv_connect') || in_array('dblib', \PDO::getAvailableDrivers(), true);
    }

    private static function mssqlDriverIsSqlsrv(): bool
    {
        return function_exists('sqlsrv_connect');
    }

    // ── query-is-options-not-database ───────────────────────────────────────

    public function testQueryStringNeverReachesTheDatabaseName(): void
    {
        foreach (['postgres', 'mysql', 'mssql', 'firebird'] as $scheme) {
            $url = new DatabaseUrl("{$scheme}://u:p@db.example:1433/sales?encrypt=true&readOnlyIntent=true");
            $this->assertSame('sales', $url->database, "{$scheme}: the query leaked into the database name");
            $this->assertSame(['encrypt' => ['true'], 'readOnlyIntent' => ['true']], $url->options, $scheme);
        }

        // The documented absolute Firebird path keeps its slash and loses the query.
        $fb = new DatabaseUrl('firebird://u:p@h:3050//var/lib/db.fdb?charset=NONE');
        $this->assertSame('/var/lib/db.fdb', $fb->database);
        $this->assertSame(['charset' => ['NONE']], $fb->options);

        // A '?' inside the password is the password, never the query.
        $pw = new DatabaseUrl('postgres://u:pa%3Fss@h/sales');
        $this->assertSame('pa?ss', $pw->password);
        $this->assertSame([], $pw->options);
        $this->assertSame('sales', $pw->database);

        // MSSQL and MySQL adapters connect to the name before the '?', not
        // "sales?encrypt=true" (the Node bug, held for PHP by the shared parser).
        $this->assertSame('h:1433/sales', (new DatabaseUrl('mssql://u:p@h/sales?encrypt=false'))->getDsn());
    }

    public function testQueryOptionsArePercentDecodedInOrder(): void
    {
        $url = new DatabaseUrl('postgres://u:p@h/db?b=2&a=x%20y%26z&&b=3&c=1+1&flag&k%3Dey=v');
        $this->assertSame(
            ['b' => ['2', '3'], 'a' => ['x y&z'], 'c' => ['1+1'], 'flag' => [''], 'k=ey' => ['v']],
            $url->options,
            'options must keep order and repeats, decode %XX once, keep +, skip empty segments'
        );
        $this->assertSame(['b', 'a', 'c', 'flag', 'k=ey'], array_keys($url->options));

        // sqlite has no options: its text after the scheme is a path.
        $this->assertSame([], (new DatabaseUrl('sqlite:///data/app.db'))->options);

        $message = $this->refusal(fn() => new DatabaseUrl('postgres://u:' . self::SECRET . '@h/db?a=%zz' . self::SECRET));
        $this->assertSame('DatabaseUrl: malformed percent-encoding in the query', $message);
        $this->assertStringNotContainsString(self::SECRET, $message);
    }

    // ── unknown-option-refused ──────────────────────────────────────────────

    public function testUnsupportedOptionIsRefusedWithoutEchoingItsValue(): void
    {
        // Port 1 on loopback: nothing listens there, so a refusal that came from
        // a connect attempt would read differently. These are refused first.
        $cases = [
            'mysql://u:p@127.0.0.1:1/db?bogus=' . self::SECRET
                => "DatabaseUrl: unsupported option 'bogus' for mysql (supported: charset)",
        ];
        // The MSSQL adapter picks its driver first, so these need one installed
        // (CI's main job has pdo_dblib; the php-compat jobs have neither).
        if (self::mssqlDriverInstalled()) {
            $cases += [
                'mssql://u:p@127.0.0.1:1/db?readOnlyIntent=' . self::SECRET
                    => "DatabaseUrl: unsupported option 'readOnlyIntent' for mssql (supported: encrypt, trustServerCertificate)",
                'mssql://u:p@127.0.0.1:1/db?encrypt=' . self::SECRET
                    => "DatabaseUrl: invalid value for option 'encrypt' for mssql (expected: true, false)",
            ];
        }
        foreach ($cases as $url => $expected) {
            $message = $this->refusal(fn() => Database::create($url));
            $this->assertSame($expected, $message);
            $this->assertStringNotContainsString(self::SECRET, $message);
        }
    }

    public function testRepeatedOptionIsRefused(): void
    {
        $cases = [
            'mysql://u:p@127.0.0.1:1/db?charset=utf8mb4&charset=latin1' => 'charset',
            'postgres://u:p@127.0.0.1:1/db?sslmode=require&sslmode=disable' => 'sslmode',
        ];
        if (self::mssqlDriverInstalled()) {
            $cases['mssql://u:p@127.0.0.1:1/db?encrypt=false&encrypt=false'] = 'encrypt';
        }
        foreach ($cases as $url => $key) {
            $this->assertSame(
                "DatabaseUrl: option '{$key}' is given more than once",
                $this->refusal(fn() => Database::create($url))
            );
        }
    }

    // ── postgres-options-reach-the-server ───────────────────────────────────

    /** @return list<array{string, callable(string): object}> */
    private function postgresDrivers(): array
    {
        $drivers = [];
        if (function_exists('pg_connect')) {
            $drivers[] = ['ext-pgsql', fn(string $url) => new PostgresAdapter($url)];
        }
        if (in_array('pgsql', \PDO::getAvailableDrivers(), true)) {
            $drivers[] = ['pdo_pgsql', fn(string $url) => new PdoPostgresAdapter($url)];
        }
        if ($drivers === []) {
            $this->markTestSkipped('[needs:postgres] neither ext-pgsql nor pdo_pgsql is installed');
        }
        return $drivers;
    }

    public function testPostgresApplicationNameReachesTheServer(): void
    {
        $base = $this->serviceUrlOrSkip('TINA4_TEST_PG_URL', 'postgres');
        foreach ($this->postgresDrivers() as [$driver, $make]) {
            $marker = 'a2php_' . str_replace('_', '', $driver) . '_' . bin2hex(random_bytes(3));
            $db = $make(self::withOption($base, 'application_name=' . $marker));
            try {
                $row = $db->fetchOne("SELECT current_setting('application_name') AS app");
                $this->assertSame($marker, $row['app'], "{$driver}: application_name never reached the server");
            } finally {
                $db->close();
            }
        }

        // Through the public factory too.
        $marker = 'a2php_factory_' . bin2hex(random_bytes(3));
        $db = Database::create(self::withOption($base, 'application_name=' . $marker));
        $this->assertSame($marker, $db->fetchOne("SELECT current_setting('application_name') AS app")['app']);
        $db->close();
    }

    public function testPostgresSslmodeRequireRefusesAPlaintextServer(): void
    {
        $base = $this->serviceUrlOrSkip('TINA4_TEST_PG_URL', 'postgres');
        foreach ($this->postgresDrivers() as [$driver, $make]) {
            $plain = $make(self::withOption($base, 'sslmode=disable'));
            try {
                $this->assertSame(
                    'off',
                    $plain->fetchOne('SHOW ssl')['ssl'],
                    'this case needs the lab/CI PostgreSQL with TLS off'
                );
            } finally {
                $plain->close();
            }

            // Before ADR-0113 the query was dropped and this CONNECTED in plain text.
            $message = $this->refusal(function () use ($make, $base) {
                $db = $make(self::withOption($base, 'sslmode=require'));
                $db->fetchOne('SELECT 1 AS one');
            });
            $this->assertMatchesRegularExpression('/SSL/i', $message, "{$driver}: sslmode=require did not reach libpq");
        }
    }

    public function testPostgresEndpointKeysInQueryAreRefused(): void
    {
        foreach (['host', 'hostaddr', 'port', 'dbname', 'user', 'password', 'passfile', 'service'] as $key) {
            $message = $this->refusal(
                fn() => Database::create("postgres://u:p@127.0.0.1:1/db?{$key}=" . self::SECRET)
            );
            $this->assertSame(
                "DatabaseUrl: option '{$key}' is not allowed in the query for postgres (set it in the URL itself)",
                $message
            );
            $this->assertStringNotContainsString(self::SECRET, $message);
        }
    }

    // ── mysql-charset-reaches-the-server ────────────────────────────────────

    public function testMysqlCharsetOptionSetsTheConnectionCharset(): void
    {
        $base = $this->serviceUrlOrSkip('TINA4_TEST_MYSQL_URL', 'mysql');
        if (!class_exists(\mysqli::class)) {
            $this->markTestSkipped('[needs:mysql] ext-mysqli is not installed');
        }

        $db = Database::create(self::withOption($base, 'charset=latin1'));
        $this->assertSame('latin1', $db->fetchOne('SELECT @@character_set_client AS cs')['cs']);
        $db->close();

        // Absent means the adapter default, unchanged.
        $db = Database::create($base);
        $this->assertSame('utf8mb4', $db->fetchOne('SELECT @@character_set_client AS cs')['cs']);
        $db->close();
    }

    // ── mssql-encrypt-honoured-or-refused ───────────────────────────────────

    private function mssqlUrlOrSkip(): string
    {
        if (!self::mssqlDriverInstalled()) {
            $this->markTestSkipped('[needs:mssql] neither ext-sqlsrv nor pdo_dblib is installed');
        }
        // These cases set the TLS options themselves, so they start from the
        // coordinate WITHOUT its own query (the lab's carries the explicit
        // trustServerCertificate=true opt-in, and a repeated option is refused).
        return (string) preg_replace('/\?.*$/', '', $this->serviceUrlOrSkip('TINA4_TEST_MSSQL_URL', 'mssql'));
    }

    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testMssqlDatabaseNameExcludesTheQuery(): void
    {
        $base = $this->mssqlUrlOrSkip();
        $expected = (new DatabaseUrl($base))->database;

        // trustServerCertificate is accepted by both drivers (ext-sqlsrv needs it
        // to reach a server with a self-signed certificate at all).
        $db = Database::create(self::withOption($base, 'trustServerCertificate=true'));
        $this->assertSame($expected, $db->fetchOne('SELECT DB_NAME() AS name')['name']);
        $db->close();
    }

    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testMssqlEncryptIsHonouredOrRefusedNeverIgnored(): void
    {
        $base = $this->mssqlUrlOrSkip();
        $sessionEncryption = 'SELECT encrypt_option AS enc FROM sys.dm_exec_connections WHERE session_id = @@SPID';

        if (self::mssqlDriverIsSqlsrv()) {
            $db = Database::create(self::withOption($base, 'encrypt=true&trustServerCertificate=true'));
            $this->assertSame('TRUE', $db->fetchOne($sessionEncryption)['enc'], 'encrypt=true did not encrypt the session');
            $db->close();

            $db = Database::create(self::withOption($base, 'encrypt=false&trustServerCertificate=true'));
            $this->assertSame('FALSE', $db->fetchOne($sessionEncryption)['enc'], 'encrypt=false still encrypted');
            $db->close();

            // Verification on (trustServerCertificate absent = false): the lab
            // and CI servers use a self-signed certificate, so no connection.
            $message = $this->refusal(fn() => Database::create(self::withOption($base, 'encrypt=true')));
            $this->assertMatchesRegularExpression('/certificate/i', $message);
            return;
        }

        // pdo_dblib (FreeTDS) cannot require TLS per connection: refused, not ignored.
        $message = $this->refusal(
            fn() => Database::create(self::withOption($base, 'encrypt=true&trustServerCertificate=true'))
        );
        $this->assertSame(
            "DatabaseUrl: option 'encrypt=true' is not supported by the pdo_dblib driver: it cannot require TLS per connection",
            $message
        );

        $db = Database::create(self::withOption($base, 'encrypt=false&trustServerCertificate=true'));
        $this->assertSame('FALSE', $db->fetchOne($sessionEncryption)['enc']);
        $db->close();
    }

    // ── firebird-unknown-option-refused ─────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Group('needs_services')]
    public function testFirebirdUnknownOptionIsRefused(): void
    {
        if (!function_exists('ibase_connect') && !in_array('firebird', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('[needs:firebird] neither ext-interbase nor pdo_firebird is installed');
        }

        $message = $this->refusal(
            fn() => Database::create('firebird://u:p@127.0.0.1:1//data/x.fdb?charset=UTF8&role=' . self::SECRET)
        );
        $this->assertSame(
            "DatabaseUrl: unsupported option 'role' for firebird (supported: charset, driver)",
            $message
        );
        $this->assertStringNotContainsString(self::SECRET, $message);

        $base = $this->serviceUrlOrSkip('TINA4_TEST_FIREBIRD_URL', 'firebird');
        $db = Database::create(self::withOption($base, 'charset=UTF8'));
        $row = array_change_key_case((array) $db->fetchOne('SELECT 1 AS N FROM RDB$DATABASE'));
        $this->assertSame(1, (int) $row['n']);
        $db->close();
    }

    // ── secret-valued-url-options-are-redacted ──────────────────────────────

    /**
     * The secret-valued option names the redaction rule must cover: the fixed
     * names, any name containing password / secret / token, any letter case.
     *
     * @return list<string>
     */
    private static function secretOptionKeys(): array
    {
        return ['sslpassword', 'password', 'pass', 'pwd', 'passwd', 'api_token', 'client_secret', 'Client_Secret', 'PASSWORD'];
    }

    /**
     * secret_valued_url_options_are_redacted_everywhere
     *
     * A URL whose query carries a secret-valued option shows `key=***` wherever
     * Tina4 renders it - redact(), toSafeString(), the dumps of a DatabaseUrl,
     * a driver message scrubbed against the URL, an error that quotes the URL,
     * the dev MCP env listing, the real connect error and the real startup log
     * line - while a plain option (sslmode=require) stays readable.
     */
    public function testSecretValuedUrlOptionsAreRedactedEverywhere(): void
    {
        // The rule itself: these names are secret-valued, plain options are not.
        foreach (self::secretOptionKeys() as $key) {
            $this->assertTrue(\Tina4\SecretUrlOptions::isSecret($key), "{$key} must be secret-valued");
        }
        foreach (['sslmode', 'application_name', 'charset', 'passfile', 'sslrootcert', 'encrypt'] as $plain) {
            $this->assertFalse(\Tina4\SecretUrlOptions::isSecret($plain), "{$plain} is not secret-valued");
        }

        $pg = $this->serviceUrlOrSkip('TINA4_TEST_PG_URL', 'postgres');

        foreach (self::secretOptionKeys() as $i => $key) {
            $sentinel = 'Opt5ecret' . $i . 'Value';
            $url = "postgres://u:pw@db.example:5432/sales?sslmode=require&{$key}={$sentinel}&application_name=a2php";

            // The one string rule, for URLs and for keyword=value DSNs.
            $redacted = DatabaseUrl::redact($url);
            $this->assertStringNotContainsString($sentinel, $redacted, "redact() kept {$key}");
            $this->assertStringContainsString("{$key}=***", $redacted, $key);
            $this->assertStringContainsString('sslmode=require', $redacted, "redact() lost the plain option beside {$key}");
            $this->assertStringContainsString('application_name=a2php', $redacted, $key);
            $dsn = DatabaseUrl::redact("host=db.example {$key}={$sentinel} sslmode=require");
            $this->assertStringNotContainsString($sentinel, $dsn, "keyword DSN kept {$key}");
            $this->assertStringContainsString('sslmode=require', $dsn, $key);

            // The value object, rendered every way it can be shown.
            $value = new DatabaseUrl($url);
            ob_start();
            var_dump($value);
            $dumped = (string) ob_get_clean();
            foreach ([
                'toSafeString' => $value->toSafeString(),
                'var_dump' => $dumped,
                'print_r' => print_r($value, true),
                'json_encode' => (string) json_encode($value),
            ] as $how => $shown) {
                $this->assertStringNotContainsString($sentinel, $shown, "{$how} showed {$key}");
            }
            $this->assertStringContainsString('"sslmode":["require"]', (string) json_encode($value), $key);

            // A driver message that quotes the URL or the value itself.
            $scrubbed = DatabaseUrl::scrubMessage("driver: could not use '{$url}' ({$sentinel})", $url);
            $this->assertStringNotContainsString($sentinel, $scrubbed, "scrubMessage kept {$key}");

            // A framework error that quotes the URL it refused.
            $mqtt = $this->refusal(fn() => \Tina4\Mqtt::parseUrl(str_replace('postgres://', 'redis://', $url)));
            $this->assertStringContainsString('unsupported MQTT url scheme', $mqtt);
            $this->assertStringNotContainsString($sentinel, $mqtt, "the MQTT error quoted {$key}");

            // The dev MCP env listing, with the URL as TINA4_DATABASE_URL.
            $listed = $this->mcpEnvListValue('TINA4_DATABASE_URL', $url);
            $this->assertStringNotContainsString($sentinel, $listed, "env_list showed {$key}");
            $this->assertStringContainsString('sslmode=require', $listed, $key);

            // The real connect error against the lab PostgreSQL (TLS off, so
            // sslmode=require fails; an unknown keyword is refused by libpq).
            $error = $this->refusal(function () use ($pg, $key, $sentinel) {
                $db = Database::create(self::withOption($pg, "sslmode=require&{$key}={$sentinel}"));
                $db->fetchOne('SELECT 1 AS one');
            });
            $this->assertStringNotContainsString($sentinel, $error, "the connect error showed {$key}");
        }

        // The real startup log line: App's auto-migration logs the connect
        // failure of a TINA4_DATABASE_URL carrying a secret-valued option.
        $sentinel = 'Opt5ecretLogValue';
        $log = $this->startupMigrationLog(self::withOption($pg, "sslmode=require&sslpassword={$sentinel}"));
        $this->assertStringContainsString('Startup auto-migration failed', $log, 'the startup failure was not logged');
        $this->assertStringNotContainsString($sentinel, $log, 'the startup log showed sslpassword');
    }

    /** The dev MCP env_list value of $key while it is set to $value. */
    private function mcpEnvListValue(string $key, string $value): string
    {
        $prior = getenv($key);
        putenv("{$key}={$value}");
        try {
            $server = new \Tina4\McpServer('/__a2php_mcp', 'redaction probe');
            \Tina4\McpDevTools::register($server);
            $listed = $server->callTool('env_list', []);
            $this->assertIsArray($listed);
            $this->assertArrayHasKey($key, $listed);
            return (string) $listed[$key];
        } finally {
            putenv($prior === false ? $key : "{$key}={$prior}");
        }
    }

    /**
     * Run App's real startup auto-migration in a child PHP process against
     * $url, with the file log in a temp dir, and return what was logged.
     */
    private function startupMigrationLog(string $url): string
    {
        $dir = sys_get_temp_dir() . '/a2php-redact-' . bin2hex(random_bytes(4));
        mkdir($dir . '/migrations', 0777, true);
        mkdir($dir . '/logs');
        file_put_contents($dir . '/migrations/000001_probe.sql', "CREATE TABLE a2php_probe (id INTEGER);\n");
        $script = $dir . '/boot.php';
        file_put_contents($script, "<?php\n"
            . 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ";\n"
            . "\\Tina4\\Log::configure(logDir: __DIR__ . '/logs', output: 'file', fileLevel: 'DEBUG');\n"
            . "\$app = new \\Tina4\\App(basePath: __DIR__);\n"
            . "\$m = new \\ReflectionMethod(\\Tina4\\App::class, 'autoMigrateOnStartup');\n"
            . "\$m->invoke(\$app);\n");
        $env = array_merge(getenv(), [
            'TINA4_DATABASE_URL' => $url,
            'TINA4_AUTO_MIGRATE' => 'true',
            'TINA4_NO_BROWSER' => 'true',
            'TINA4_DEBUG' => 'false',
        ]);
        $proc = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir, $env);
        $this->assertIsResource($proc);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        $log = $out;
        foreach (glob($dir . '/logs/*') ?: [] as $file) {
            $log .= (string) file_get_contents($file);
        }
        foreach (array_merge(glob($dir . '/logs/*') ?: [], glob($dir . '/migrations/*') ?: [], [$script]) as $file) {
            @unlink($file);
        }
        @rmdir($dir . '/logs');
        @rmdir($dir . '/migrations');
        @rmdir($dir);
        return $log;
    }
}
