<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

namespace Tina4;

/**
 * A zero-argument Closure registered through ``addGlobal`` (ADR-0085).
 *
 * Node's Frond auto-calls any function reached by a bare reference and uses the
 * return value. PHP stored the Closure instead, so ``{% if admin_only %}`` with
 * ``addGlobal('admin_only', fn() => ...)`` was always truthy. Wrapping a
 * zero-parameter Closure in this marker at registration lets ``resolveVariable``
 * invoke it once for a bare reference, while ``admin_only()`` still calls it
 * through the ordinary function-call path (``__invoke`` forwards). A Closure
 * that declares parameters is left unwrapped and behaves exactly as before.
 */
final class FrondAutoGlobal
{
    public function __construct(private \Closure $fn)
    {
    }

    public function __invoke(mixed ...$args): mixed
    {
        return ($this->fn)(...$args);
    }
}

/**
 * Frond - Zero-dependency Twig-like template engine for Tina4.
 *
 * Supports: variables, filters, control structures (if/for/set/include/extends/block/macro/cache),
 * expression evaluation, template inheritance, auto-escaping, sandboxing, whitespace control, and comments.
 *
 * @method static void addFilter(string $name, callable $fn) Register a custom Twig filter (usable as {{ value | name }}).
 * @method static void addGlobal(string $name, mixed $value) Register a global value available in every template.
 * @method static void addTest(string $name, callable $fn) Register a custom test (usable as {% if x is name %}).
 */
class Frond
{
    private string $templateDir;
    /** @var array<string, mixed> Globals registered on THIS instance (instance-local, ADR-0052). */
    private array $globals = [];
    /** @var array<string, mixed> Built-in globals (formToken, dump, csp_nonce, ...). */
    private array $builtinGlobals = [];
    /** @var array<string, callable> Effective filters: built-in < class < instance (see syncRegistries). */
    private array $filters = [];
    /** @var array<string, callable> Effective tests: class < instance (see syncRegistries). */
    private array $tests = [];
    /** @var array<string, callable> Built-in filters, captured once at construction. */
    private array $builtinFilters = [];
    /** @var array<string, callable> Filters registered on THIS instance (instance-local, ADR-0052). */
    private array $localFilters = [];
    /** @var array<string, callable> Tests registered on THIS instance (instance-local, ADR-0052). */
    private array $localTests = [];
    /** The class-registry version $filters/$tests were last merged at. */
    private int $registryVersion = -1;
    /**
     * @var array<string, array{content: string, time: int, ttl: int}>
     *   Runtime store for {% cache %} fragments. Bounded at TEMPLATE_CACHE_MAX
     *   (capMemoCache) and swept of TTL-expired entries on every access
     *   (sweepExpiredCache) -- ADR-0004.
     */
    private array $cache = [];
    private bool $sandboxed = false;

    /**
     * Class-level registry for filters registered before any instance exists.
     *
     * Mirrors Python's ``Frond._class_filters`` — when a module calls
     * ``Frond::addFilter("money", $fn)`` statically at app-startup, the filter
     * is stored here and merged into every Frond at render time (ADR-0107). This
     * lets app.php register filters once, and have every later request's
     * Frond pick them up automatically without manual wiring.
     *
     * @var array<string, callable>
     */
    private static array $classFilters = [];

    /** @var array<string, mixed> Class-level registry for globals (see $classFilters). */
    private static array $classGlobals = [];

    /** @var array<string, callable> Class-level registry for tests (see $classFilters). */
    private static array $classTests = [];

    /** Bumped on every class-level filter/test change (see syncRegistries). */
    private static int $classRegistryVersion = 0;

    /** @var array<string, array> Live blocks: name -> parsed body AST (re-executed by renderLive). */
    private static array $liveFragments = [];
    /** @var array<string, callable> Live block name -> data provider (registered via liveSource()). */
    private static array $liveSources = [];
    /** @var array<string, string> Live block name -> declared ws path (data-ws). */
    private static array $liveWsPaths = [];
    /** Guards against nested {% live %} during parse. */
    private bool $parsingLive = false;
    private ?array $sandboxFilters = null;
    private ?array $sandboxTags = null;
    private ?array $sandboxVars = null;
    private array $macros = [];
    /** @var array<string, array{tokens: array, ast: array, mtime: float}> Token pre-compilation cache for file templates */
    private array $compiled = [];
    /** @var array<string, array{tokens: array, ast: array}> Token pre-compilation cache for string templates */
    private array $compiledStrings = [];

    /**
     * AOT-compiled render closures (ADR-0001 / ADR-0003), keyed exactly like the
     * token caches: template name in production, 'dev:'+md5(source) in dev (so an
     * edit recompiles), md5(source) for renderString(). The value is the compiled
     * `function ($engine, $data): string` closure, or null when the template used
     * a construct the compiler falls back on (cached so an unsupported template is
     * not re-analysed every render). Never populated in sandbox mode. Produced by
     * FrondCompiler::compile(); FrondCompiler never throws (returns null on any
     * unsupported construct or codegen error), so a render is never broken by it.
     *
     * @var array<string, \Closure|null>
     */
    private array $compiledFn = [];

    /**
     * Session ID used by formToken() for CSRF session binding.
     * Set this before rendering templates to bind tokens to the current session.
     */
    public static string $formTokenSessionId = '';

    /**
     * Set the session ID used for CSRF form token binding.
     * Parity with Python/Ruby/Node: Frond::setFormTokenSessionId($id)
     *
     * @param string $sessionId The session ID to bind form tokens to
     */
    public static function setFormTokenSessionId(string $sessionId): void
    {
        self::$formTokenSessionId = $sessionId;
    }

    /**
     * The Tina4 Session of the request being dispatched. Router::dispatch
     * publishes it for the length of the dispatch, so form_token() binds each
     * token to the session that rendered it, the session CsrfMiddleware
     * compares with (parity with Python, Ruby and Node).
     */
    private static ?Session $requestSession = null;

    /**
     * Publish the current request's session to form_token(). Returns the
     * session it replaces, which the caller hands back when its dispatch ends,
     * so a dispatch nested inside another restores the outer one.
     *
     * @internal Called by Router::dispatch.
     */
    public static function setRequestSession(?Session $session): ?Session
    {
        $previous = self::$requestSession;
        self::$requestSession = $session;
        return $previous;
    }

    /**
     * The id of the current request's session when the visitor has one, else ''.
     *
     * A fresh session (only an id, nothing stored) is not the visitor's session:
     * it is sent no cookie, so the form's own POST would arrive under another id.
     * Such a visitor's token is bound to the signed CSRF cookie instead, and
     * nothing is written to the session store (ADR-0119).
     */
    private static function requestSessionId(): string
    {
        $session = self::$requestSession;
        $sessionId = $session?->getSessionId() ?? '';
        if ($sessionId !== '' && $session->isFresh()) {
            return '';
        }
        return $sessionId;
    }

    // Sentinel for "raw" (no auto-escape)
    private const RAW_MARKER = "\x00FROND_RAW\x00";

    // Pre-compiled regex patterns
    private const RE_RAW_BLOCK = '/\{%-?\s*raw\s*-?%\}(.*?)\{%-?\s*endraw\s*-?%\}/s';
    private const RE_WHITESPACE_SPLIT = '/\s+/';
    private const RE_ELSEIF_PREFIX = '/^(elseif|elif)\s+/';
    private const RE_FOR_EXPR = '/^(.+?)\s+in\s+(.+)$/s';
    private const RE_SET_EXPR = '/^(\w+)\s*=\s*(.+)$/s';
    private const RE_IGNORE_MISSING = '/\s+ignore\s+missing\s*$/';
    private const RE_WITH_DATA = '/\s+with\s+(.+)$/s';
    private const RE_MACRO_SIG = '/^(\w+)\s*\(([^)]*)\)/';
    private const RE_FROM_IMPORT = '/^["\'](.+?)["\']\s+import\s+(.+)/';
    private const RE_IMPORT_AS = '/^["\'](.+?)["\']\s+as\s+(\w+)/';
    private const RE_SPACELESS = '/>\s+</';
    private const RE_NOT_PREFIX = '/^not\s+(.+)$/s';
    private const RE_IS_NOT_TEST = '/^(.+?)\s+is\s+not\s+(.+)$/s';
    private const RE_IS_TEST = '/^(.+?)\s+is\s+(.+)$/s';
    private const RE_FUNC_CALL = '/^([\w.]+)\s*\((.*)?\)$/s';
    private const RE_METHOD_CALL = '/^(\w+)\((.*)?\)$/s';
    private const RE_FILTER_WITH_ARGS = '/^(\w+)\s*\((.+)\)$/s';
    private const RE_FILTER_COMPARISON = '/^(\w+)\s*(!=|==|>=|<=|>|<)\s*(.+)$/';
    private const RE_DIVISIBLE_BY = '/^divisible\s*by\s*\(?\s*(.+?)\s*\)?$/';
    private const RE_DICT_PAIR = '/^(?:(["\'])(.+?)\1|(\w+)|\((.+?)\))\s*:\s*(.+)$/s';
    private const RE_SLUG_STRIP = '/[^a-z0-9]+/';

    /**
     * Hard cap on every per-expression memo cache in this engine (ADR-0004).
     *
     * Mirrors the Python master's `@lru_cache(maxsize=1024)` on
     * `_expr_descriptor` / `_split_dotted`. A template that builds expression
     * strings dynamically would otherwise grow a plain instance array without
     * limit for the lifetime of the engine, which is a memory footgun on a
     * long-lived worker.
     */
    private const MEMO_CACHE_MAX = 1024;

    /**
     * Hard cap on the TEMPLATE caches — $compiled, $compiledStrings and
     * $compiledFn (ADR-0004).
     *
     * Deliberately lower than MEMO_CACHE_MAX: an entry here is a token list
     * plus an AST plus an eval'd render closure, orders of magnitude bigger
     * than one expression descriptor, so the same 1024 would permit a far
     * larger resident footprint.
     *
     * 256 sits far above any real application's template count, so a normal
     * app never evicts. The cap exists for the two workloads that genuinely
     * grow without limit for the life of a worker: renderString() keys on
     * md5(source), so dynamically-built template strings add an entry each;
     * and in dev the compiled-fn key is 'dev:' . md5($source), so every edit
     * to a template file adds one.
     */
    private const TEMPLATE_CACHE_MAX = 256;

    /**
     * @var array<string, array> Structural descriptor per expression string --
     *   which top-level operator the expression splits on and where. Holds no
     *   context value; see exprScan().
     */
    private array $exprScanCache = [];

    /** @var array<string, string[]> Cache for simple dotted path splits (no brackets/parens) */
    private array $dottedSplitCache = [];

    public function __construct(string $templateDir = 'src/templates')
    {
        $this->templateDir = rtrim($templateDir, '/');
        $this->registerBuiltinFilters();
        $this->registerBuiltinTests();
        $this->registerBuiltinGlobals();

        // Class registrations are never copied in for good: withGlobals()
        // reads self::$classGlobals at render time, and syncRegistries()
        // re-merges the class filters/tests whenever they change. So a
        // Frond::addGlobal/addFilter/addTest made after this engine exists
        // (after the first $response->render(), say) still reaches it
        // (ADR-0106, ADR-0107).
        $this->builtinFilters = $this->filters;
        $this->syncRegistries();
    }

    /**
     * Rebuild the effective filter/test maps when the class registry changed.
     *
     * Same layering as globals -- built-ins < class < this instance. Filter
     * lookup is on the hot path, so the merge is a plain array rebuilt only
     * when the class-registry version moves, never a per-lookup chain.
     */
    private function syncRegistries(): void
    {
        if ($this->registryVersion === self::$classRegistryVersion) {
            return;
        }
        $this->filters = array_merge($this->builtinFilters, self::$classFilters, $this->localFilters);
        $this->tests = array_merge(self::$classTests, $this->localTests);
        $this->registryVersion = self::$classRegistryVersion;
    }

    /* ───────────────────── public API ───────────────────── */

    public function render(string $template, array $data = []): string
    {
        $this->syncRegistries();
        $file = $this->templateDir . '/' . $template;
        if (!is_file($file)) {
            throw new \RuntimeException("Template not found: $file");
        }

        $debugMode = strtolower(getenv('TINA4_DEBUG') ?: '') === 'true';

        // TINA4_TEMPLATE_CACHE_TTL: 0 (default) means cache forever in
        // production; >0 means re-read after N seconds. Lets operators tune
        // freshness without redeploying. Ignored in debug mode (always fresh).
        $cacheTtl = (int) (DotEnv::getEnv('TINA4_TEMPLATE_CACHE_TTL', '0') ?? '0');

        if (!$debugMode) {
            // Production: use permanent cache (no filesystem checks)
            $cached = $this->compiled[$template] ?? null;
            $stale = false;
            if ($cached !== null && $cacheTtl > 0) {
                $cachedAt = $cached['cachedAt'] ?? 0;
                if ((time() - $cachedAt) >= $cacheTtl) {
                    $stale = true;
                }
            }
            if ($cached !== null && !$stale) {
                $data = $this->withGlobals($data);
                return $this->renderAst($template, $cached['ast'], $data, $template);
            }
        }
        // Dev mode: skip cache entirely — always re-read and re-tokenize
        // so edits to partials and extended base templates are detected

        // Cache miss — load, tokenize, parse, cache
        $source = file_get_contents($file);
        $mtime = filemtime($file);
        $tokens = $this->tokenize($source);
        $ast = $this->parse($tokens);
        $this->capMemoCache($this->compiled, self::TEMPLATE_CACHE_MAX);
        $this->compiled[$template] = [
            'tokens' => $tokens,
            'ast' => $ast,
            'mtime' => $mtime,
            'cachedAt' => time(),
        ];

        $data = $this->withGlobals($data);
        // Prod keys the compiled fn by template name (files are stable under a
        // running prod worker); dev keys it by a hash of THIS source so an edit
        // produces a new key and recompiles, keeping hot-reload visibility while
        // still exercising the compiled path.
        $compileKey = $debugMode ? ('dev:' . md5($source)) : $template;
        return $this->renderAst($compileKey, $ast, $data, $template);
    }

    /**
     * Layer the globals under the render data: built-ins < class globals
     * (read live, so registration order never matters) < this instance's own
     * globals < the data passed to render().
     */
    private function withGlobals(array $data): array
    {
        return array_merge($this->builtinGlobals, self::$classGlobals, $this->globals, $data);
    }

    public function renderString(string $source, array $data = [], ?string $templateName = null): string
    {
        $this->syncRegistries();
        $key = md5($source);
        $cached = $this->compiledStrings[$key] ?? null;

        if ($cached !== null) {
            $data = $this->withGlobals($data);
            return $this->renderAst($key, $cached['ast'], $data, $templateName);
        }

        $data = $this->withGlobals($data);
        $tokens = $this->tokenize($source);
        $ast = $this->parse($tokens);
        $this->capMemoCache($this->compiledStrings, self::TEMPLATE_CACHE_MAX);
        $this->compiledStrings[$key] = ['tokens' => $tokens, 'ast' => $ast];

        return $this->renderAst($key, $ast, $data, $templateName);
    }

    /**
     * Render a parsed AST via the AOT-compiled closure when available, else the
     * interpreter. The compiled fast path is used only for a non-sandboxed engine
     * with a cache key and a template the compiler accepts (it rejects extends/
     * block/macro/include/cache/live/etc.); everything else - including every
     * template that uses inheritance - falls through to the interpreter, which
     * runs `resolveInheritance()` (a no-op for non-extends ASTs) then `execute()`.
     *
     * @param string|null $compileKey Cache key for the compiled closure (null skips compilation).
     * @param array<int, array<string, mixed>> $ast Parsed AST to render.
     * @param array<string, mixed> $data Render context (by ref, so interpreter set()s persist).
     * @param string|null $templateName Template name for inheritance resolution.
     * @return string The rendered output.
     */
    private function renderAst(?string $compileKey, array $ast, array &$data, ?string $templateName): string
    {
        if (!$this->sandboxed && $compileKey !== null) {
            $compiled = $this->getCompiled($compileKey, $ast);
            if ($compiled !== null) {
                return $compiled($this, $data);
            }
        }
        $ast = $this->resolveInheritance($ast, $data, $templateName);
        return $this->execute($ast, $data);
    }

    /**
     * Return the AOT-compiled render closure for a cache key, compiling once and
     * memoising the result (including a null "unsupported, use the interpreter"
     * outcome, so a template is not re-analysed every render).
     *
     * @param string $compileKey Cache key (template name / source hash).
     * @param array<int, array<string, mixed>> $ast Parsed AST to compile.
     * @return \Closure|null The compiled closure, or null to use the interpreter.
     */
    private function getCompiled(string $compileKey, array $ast): ?\Closure
    {
        if (array_key_exists($compileKey, $this->compiledFn)) {
            return $this->compiledFn[$compileKey];
        }
        $fn = FrondCompiler::compile($ast);
        $this->capMemoCache($this->compiledFn, self::TEMPLATE_CACHE_MAX);
        $this->compiledFn[$compileKey] = $fn;
        return $fn;
    }

    /**
     * Clear all compiled template caches.
     */
    public function clearCache(): void
    {
        $this->compiled = [];
        $this->compiledStrings = [];
        $this->compiledFn = [];
        $this->exprScanCache = [];
        $this->dottedSplitCache = [];
    }

    /**
     * Keep a memo cache bounded (ADR-0004). Call immediately before inserting
     * a new entry.
     *
     * Eviction is insertion-ordered (oldest first), not true LRU: PHP arrays
     * preserve insertion order, so dropping from the front is O(1) per key,
     * whereas refreshing recency on every cache HIT would add two hash writes
     * to the hottest path in a render and cost more than it saves. Half the
     * cache is dropped at once so the unset sweep amortises to O(1) per insert.
     *
     * Evicting can never change what a render produces: every read site treats
     * a miss as "recompute", so a swept entry is rebuilt on next use.
     *
     * @param array<string, mixed> $cache Memo cache to bound, by reference.
     * @param int $max Cap for this cache — MEMO_CACHE_MAX for per-expression
     *   memos, TEMPLATE_CACHE_MAX for the heavier template caches.
     */
    private function capMemoCache(array &$cache, int $max = self::MEMO_CACHE_MAX): void
    {
        if (count($cache) < $max) {
            return;
        }
        $drop = intdiv($max, 2);
        foreach ($cache as $key => $_) {
            unset($cache[$key]);
            if (--$drop <= 0) {
                break;
            }
        }
    }

    /**
     * Drop every TTL-expired entry from the {% cache %} fragment store ($cache).
     *
     * capMemoCache() bounds a cache by SIZE (insertion order, oldest first) but
     * says nothing about STALENESS: a key that expired and is never read again
     * would otherwise sit in the array, still counted against the cap, until
     * something else finally evicts it. An app keying fragments on a dynamic
     * value (a page id, a user id) can churn through many such keys, so
     * staleness has to be swept on its own schedule, not just bounded by count.
     *
     * `elapsed >= ttl` also correctly sweeps a ttl<=0 entry (elapsed since
     * insertion is always >= 0): renderCache() never treats ttl<=0 as a hit
     * in the first place (see the "0 means NOT cached" comment there), so
     * there is no reason to keep it in memory either.
     *
     * Called on every {% cache %} render (cheap: bounded by TEMPLATE_CACHE_MAX
     * entries, so at most 256 comparisons) rather than only for the key being
     * read, so an unrelated key's expiry is cleaned up as a side effect of ANY
     * fragment-cache render, not just a future hit on that same key.
     *
     * @param array<string, array{content: string, time: int, ttl: int}> $cache
     *   Fragment cache to sweep, by reference.
     */
    private function sweepExpiredCache(array &$cache): void
    {
        $now = time();
        foreach ($cache as $key => $entry) {
            if (($now - $entry['time']) >= $entry['ttl']) {
                unset($cache[$key]);
            }
        }
    }

    /**
     * Get all registered filters (built-in + custom).
     *
     * @return array<string, callable>
     */
    public function getFilters(): array
    {
        $this->syncRegistries();
        return $this->filters;
    }

    /**
     * Get only the filters registered on this instance (its own addFilter calls).
     *
     * @return array<string, callable>
     */
    public function getInstanceFilters(): array
    {
        return $this->localFilters;
    }

    /**
     * Get every global this engine renders with (built-in + class + instance).
     *
     * @return array<string, mixed>
     */
    public function getGlobals(): array
    {
        return array_merge($this->builtinGlobals, self::$classGlobals, $this->globals);
    }

    /**
     * Get only the globals registered on this instance (its own addGlobal calls).
     *
     * @return array<string, mixed>
     */
    public function getInstanceGlobals(): array
    {
        return $this->globals;
    }

    /**
     * Clear the class-level filter/global/test registries.
     *
     * Useful in test fixtures to prevent leaking state between tests. Does
     * NOT affect built-in filters/globals/tests on existing or future
     * instances — only the user-registered class-level entries are cleared.
     * Mirrors Python's ``Frond.clear_registry()``.
     */
    public static function clearRegistry(): void
    {
        self::$classFilters = [];
        self::$classGlobals = [];
        self::$classTests = [];
        self::$classRegistryVersion++;
        self::$liveFragments = [];
        self::$liveSources = [];
        self::$liveWsPaths = [];
    }

    /**
     * Instance dispatch for ``addFilter`` / ``addGlobal`` / ``addTest``.
     *
     * PHP cannot declare a static and an instance method with the same name,
     * so we use ``__call`` (instance side) + ``__callStatic`` (class side)
     * to implement Python's ``_ClassOrInstanceMethod`` pattern:
     *
     *   ``Frond::addFilter("money", $fn)``  → ``__callStatic`` → class registry
     *   ``$frond->addFilter("money", $fn)`` → ``__call``       → instance map only
     *
     * Class globals, filters and tests are read at render time, so they reach
     * every instance, existing ones included. Instance calls remain local.
     * tina4: ADR-0052, ADR-0106, ADR-0107.
     */
    public function __call(string $method, array $args): mixed
    {
        switch ($method) {
            case 'addFilter':
                [$name, $fn] = $args;
                $this->localFilters[$name] = $fn;
                $this->filters[$name] = $fn;
                return null;
            case 'addGlobal':
                [$name, $value] = $args;
                $this->globals[$name] = self::wrapGlobal($value);
                return null;
            case 'addTest':
                [$name, $fn] = $args;
                $this->localTests[$name] = $fn;
                $this->tests[$name] = $fn;
                return null;
        }
        throw new \BadMethodCallException(sprintf('Frond::%s does not exist', $method));
    }

    /**
     * Static dispatch for ``Frond::addFilter`` / ``addGlobal`` / ``addTest``.
     *
     * See ``__call`` for the dual static/instance call semantics. Static
     * calls only touch the class registry; every engine reads it at render
     * time (ADR-0106, ADR-0107).
     */
    public static function __callStatic(string $method, array $args): mixed
    {
        switch ($method) {
            case 'addFilter':
                [$name, $fn] = $args;
                self::$classFilters[$name] = $fn;
                self::$classRegistryVersion++;
                return null;
            case 'addGlobal':
                [$name, $value] = $args;
                self::$classGlobals[$name] = self::wrapGlobal($value);
                return null;
            case 'addTest':
                [$name, $fn] = $args;
                self::$classTests[$name] = $fn;
                self::$classRegistryVersion++;
                return null;
        }
        throw new \BadMethodCallException(sprintf('Frond::%s does not exist', $method));
    }

    public function sandbox(?array $filters = null, ?array $tags = null, ?array $vars = null): self
    {
        $this->sandboxed = true;
        $this->sandboxFilters = $filters;
        $this->sandboxTags = $tags;
        $this->sandboxVars = $vars;
        return $this;
    }

    public function unsandbox(): self
    {
        $this->sandboxed = false;
        $this->sandboxFilters = null;
        $this->sandboxTags = null;
        $this->sandboxVars = null;
        return $this;
    }

    /* ───────────────────── tokenizer ───────────────────── */

    private function tokenize(string $source): array
    {
        // 1. Extract {% raw %}...{% endraw %} blocks before tokenizing
        $rawBlocks = [];
        $source = preg_replace_callback(
            self::RE_RAW_BLOCK,
            function ($m) use (&$rawBlocks) {
                $idx = count($rawBlocks);
                $rawBlocks[] = $m[1];
                return "\x00RAW_{$idx}\x00";
            },
            $source
        );

        $tokens = [];
        $pos = 0;
        $len = strlen($source);

        while ($pos < $len) {
            // Find the next opening tag
            $nextComment = strpos($source, '{#', $pos);
            $nextVar = strpos($source, '{{', $pos);
            $nextBlock = strpos($source, '{%', $pos);

            $candidates = [];
            if ($nextComment !== false) $candidates[$nextComment] = 'comment';
            if ($nextVar !== false) $candidates[$nextVar] = 'var';
            if ($nextBlock !== false) $candidates[$nextBlock] = 'block';

            if (empty($candidates)) {
                // Rest is text
                $tokens[] = ['type' => 'TEXT', 'value' => substr($source, $pos)];
                break;
            }

            ksort($candidates);
            $nextPos = array_key_first($candidates);
            $type = $candidates[$nextPos];

            // Text before tag
            if ($nextPos > $pos) {
                $tokens[] = ['type' => 'TEXT', 'value' => substr($source, $pos, $nextPos - $pos)];
            }

            if ($type === 'comment') {
                $end = strpos($source, '#}', $nextPos + 2);
                if ($end === false) {
                    $tokens[] = ['type' => 'TEXT', 'value' => substr($source, $nextPos)];
                    break;
                }
                // Check whitespace control
                $inner = substr($source, $nextPos + 2, $end - $nextPos - 2);
                $lstripComment = str_starts_with($inner, '-');
                $rstripComment = str_ends_with($inner, '-');
                $tokens[] = [
                    'type' => 'COMMENT',
                    'value' => $inner,
                    'lstrip' => $lstripComment,
                    'rstrip' => $rstripComment,
                ];
                $pos = $end + 2;
            } elseif ($type === 'var') {
                $end = strpos($source, '}}', $nextPos + 2);
                if ($end === false) {
                    $tokens[] = ['type' => 'TEXT', 'value' => substr($source, $nextPos)];
                    break;
                }
                $inner = substr($source, $nextPos + 2, $end - $nextPos - 2);
                $lstrip = str_starts_with($inner, '-');
                $rstrip = str_ends_with(rtrim($inner), '-');
                if ($lstrip) $inner = substr($inner, 1);
                if ($rstrip) $inner = substr(rtrim($inner), 0, -1);
                $tokens[] = [
                    'type' => 'VAR',
                    'value' => trim($inner),
                    'lstrip' => $lstrip,
                    'rstrip' => $rstrip,
                ];
                $pos = $end + 2;
            } elseif ($type === 'block') {
                $end = strpos($source, '%}', $nextPos + 2);
                if ($end === false) {
                    $tokens[] = ['type' => 'TEXT', 'value' => substr($source, $nextPos)];
                    break;
                }
                $inner = substr($source, $nextPos + 2, $end - $nextPos - 2);
                $lstrip = str_starts_with($inner, '-');
                $rstrip = str_ends_with(rtrim($inner), '-');
                if ($lstrip) $inner = substr($inner, 1);
                if ($rstrip) $inner = substr(rtrim($inner), 0, -1);
                $tokens[] = [
                    'type' => 'BLOCK',
                    'value' => trim($inner),
                    'lstrip' => $lstrip,
                    'rstrip' => $rstrip,
                ];
                $pos = $end + 2;
            }
        }

        // Restore raw block placeholders as literal TEXT
        if (!empty($rawBlocks)) {
            foreach ($tokens as &$token) {
                if ($token['type'] === 'TEXT' && str_contains($token['value'], "\x00RAW_")) {
                    foreach ($rawBlocks as $idx => $content) {
                        $token['value'] = str_replace("\x00RAW_{$idx}\x00", $content, $token['value']);
                    }
                }
            }
            unset($token);
        }

        // Apply whitespace control
        $this->applyWhitespaceControl($tokens);

        return $tokens;
    }

    private function applyWhitespaceControl(array &$tokens): void
    {
        for ($i = 0; $i < count($tokens); $i++) {
            $t = $tokens[$i];
            if ($t['type'] === 'TEXT') continue;

            // lstrip: remove trailing whitespace from previous TEXT token
            if (!empty($t['lstrip']) && $i > 0 && $tokens[$i - 1]['type'] === 'TEXT') {
                $tokens[$i - 1]['value'] = rtrim($tokens[$i - 1]['value']);
            }
            // rstrip: remove leading whitespace from next TEXT token
            if (!empty($t['rstrip']) && $i + 1 < count($tokens) && $tokens[$i + 1]['type'] === 'TEXT') {
                $tokens[$i + 1]['value'] = ltrim($tokens[$i + 1]['value']);
            }
        }
    }

    /* ───────────────────── parser ───────────────────── */

    private function parse(array $tokens, int &$pos = 0, ?string $until = null, ?array $untilAny = null): array
    {
        $nodes = [];
        $count = count($tokens);

        while ($pos < $count) {
            $token = $tokens[$pos];

            if ($token['type'] === 'TEXT') {
                if ($token['value'] !== '') {
                    $nodes[] = ['type' => 'text', 'value' => $token['value']];
                }
                $pos++;
            } elseif ($token['type'] === 'COMMENT') {
                $pos++;
            } elseif ($token['type'] === 'VAR') {
                $nodes[] = ['type' => 'output', 'expr' => $token['value']];
                $pos++;
            } elseif ($token['type'] === 'BLOCK') {
                $tag = $token['value'];

                // Check if this is an end/else tag we're looking for
                if ($until !== null && $this->tagMatches($tag, $until)) {
                    return $nodes;
                }
                if ($untilAny !== null) {
                    foreach ($untilAny as $u) {
                        if ($this->tagMatches($tag, $u)) {
                            return $nodes;
                        }
                    }
                }

                $node = $this->parseBlock($tag, $tokens, $pos);
                if ($node !== null) {
                    $nodes[] = $node;
                }
            }
        }

        return $nodes;
    }

    private function tagMatches(string $tag, string $expected): bool
    {
        $tag = trim($tag);
        if ($tag === $expected) return true;
        // Also match tag names that start with expected keyword
        return str_starts_with($tag, $expected . ' ') || str_starts_with($tag, $expected . '(');
    }

    /**
     * Every tag that OPENS a construct.
     *
     * An unknown tag is a typo, and 3.13.89 makes it throw rather than render
     * its body: a mistyped guard -- {% iff is_admin %} instead of
     * {% if is_admin %} -- used to render the gated content UNCONDITIONALLY, so
     * a reviewer saw a guard that was not there. Twig and Jinja2 both raise on
     * an unknown tag; Frond now does too. There is no user-extension point for
     * tags in any of the four frameworks, so an unknown name is always a
     * mistake, never a plugin.
     */
    private const KNOWN_TAGS = [
        'autoescape', 'block', 'cache', 'extends', 'for', 'from', 'if', 'import',
        'include', 'live', 'macro', 'raw', 'set', 'spaceless',
    ];

    /**
     * Terminators and branch keywords. These reach parseBlock() only when stray
     * (their own collector consumes them in the normal case), and a stray one
     * keeps the old render-nothing behaviour -- see the comment at the throw.
     */
    private const TERMINATOR_TAGS = [
        'elif', 'else', 'elseif', 'endautoescape', 'endblock', 'endcache',
        'endfor', 'endif', 'endlive', 'endmacro', 'endraw', 'endset',
        'endspaceless',
    ];

    private function parseBlock(string $tag, array &$tokens, int &$pos): ?array
    {
        $tagParts = preg_split(self::RE_WHITESPACE_SPLIT, trim($tag), 2);
        $keyword = $tagParts[0];
        $rest = $tagParts[1] ?? '';

        switch ($keyword) {
            case 'if':
                return $this->parseIf($rest, $tokens, $pos);
            case 'for':
                return $this->parseFor($rest, $tokens, $pos);
            case 'set':
                // An assignment has an '='; without one this is the BLOCK form,
                // {% set name %}...{% endset %}, which captures its rendered body.
                // A bare str_contains is exact here, not a shortcut: the block
                // form's tag content is only ever "set <name>", so an '=' anywhere
                // -- even inside a quoted value like {% set m = "a = b" %} --
                // means assignment.
                if (!str_contains($rest, '=')) {
                    $pos++;
                    $body = $this->parse($tokens, $pos, 'endset');
                    $pos++;
                    return ['type' => 'set_block', 'name' => trim($rest), 'body' => $body];
                }
                $pos++;
                return $this->parseSet($rest);
            case 'include':
                $pos++;
                return $this->parseInclude($rest);
            case 'extends':
                $pos++;
                return $this->parseExtends($rest);
            case 'block':
                return $this->parseBlockDef($rest, $tokens, $pos);
            case 'macro':
                return $this->parseMacro($rest, $tokens, $pos);
            case 'from':
                $pos++;
                return $this->parseFromImport($rest);
            case 'import':
                $pos++;
                return $this->parseImportAs($rest);
            case 'cache':
                return $this->handleCache($rest, $tokens, $pos);
            case 'live':
                return $this->handleLive($rest, $tokens, $pos);
            case 'spaceless':
                return $this->parseSpaceless($tokens, $pos);
            case 'autoescape':
                return $this->parseAutoescape($rest, $tokens, $pos);
            default:
                $pos++;
                if ($keyword === '' || in_array($keyword, self::TERMINATOR_TAGS, true)) {
                    // An empty tag ({%  %}, or a bare whitespace-control
                    // {%- -%}) and a stray terminator (an {% endif %} with no {% if %}):
                    // no output. Malformed, but it has always rendered nothing,
                    // and nothing is the safe answer -- unlike an unknown tag it
                    // cannot expose content that was meant to be gated.
                    return null;
                }
                throw new \InvalidArgumentException(
                    'Frond: unknown tag "' . $keyword . '" -- known tags are: '
                    . implode(', ', self::KNOWN_TAGS)
                );
        }
    }

    private function parseIf(string $condition, array &$tokens, int &$pos): array
    {
        $pos++; // skip {% if %}
        $branches = [];

        // Parse the if body until elseif/elif/else/endif
        $body = $this->parse($tokens, $pos, null, ['elseif', 'elif', 'else', 'endif']);

        $branches[] = ['condition' => $condition, 'body' => $body];

        while ($pos < count($tokens)) {
            $tag = trim($tokens[$pos]['value'] ?? '');
            if ($this->tagMatches($tag, 'endif')) {
                $pos++;
                break;
            } elseif ($this->tagMatches($tag, 'elseif') || $this->tagMatches($tag, 'elif')) {
                $cond = preg_replace(self::RE_ELSEIF_PREFIX, '', $tag);
                $pos++;
                $body = $this->parse($tokens, $pos, null, ['elseif', 'elif', 'else', 'endif']);
                $branches[] = ['condition' => $cond, 'body' => $body];
            } elseif ($this->tagMatches($tag, 'else')) {
                $pos++;
                $body = $this->parse($tokens, $pos, 'endif');
                $branches[] = ['condition' => 'true', 'body' => $body];
                $pos++; // skip endif
                break;
            } else {
                $pos++;
                break;
            }
        }

        return ['type' => 'if', 'branches' => $branches];
    }

    private function parseFor(string $expr, array &$tokens, int &$pos): array
    {
        $pos++; // skip {% for %}

        // Parse "key, value in iterable" or "value in iterable"
        if (!preg_match(self::RE_FOR_EXPR, $expr, $m)) {
            // fallback
            $body = $this->parse($tokens, $pos, 'endfor');
            $pos++;
            return ['type' => 'text', 'value' => ''];
        }

        $varPart = trim($m[1]);
        $iterExpr = trim($m[2]);
        $keyVar = null;
        $valueVar = $varPart;

        if (str_contains($varPart, ',')) {
            $parts = array_map('trim', explode(',', $varPart, 2));
            $keyVar = $parts[0];
            $valueVar = $parts[1];
        }

        // Parse body, looking for else or endfor
        $body = $this->parse($tokens, $pos, null, ['else', 'endfor']);
        $elseBody = null;

        if ($pos < count($tokens)) {
            $tag = trim($tokens[$pos]['value'] ?? '');
            if ($this->tagMatches($tag, 'else')) {
                $pos++;
                $elseBody = $this->parse($tokens, $pos, 'endfor');
            }
            // skip endfor
            $pos++;
        }

        return [
            'type' => 'for',
            'keyVar' => $keyVar,
            'valueVar' => $valueVar,
            'iterExpr' => $iterExpr,
            'body' => $body,
            'elseBody' => $elseBody,
        ];
    }

    private function parseSet(string $expr): array
    {
        // set name = expression
        if (preg_match(self::RE_SET_EXPR, $expr, $m)) {
            return ['type' => 'set', 'name' => $m[1], 'expr' => trim($m[2])];
        }
        return ['type' => 'text', 'value' => ''];
    }

    private function parseInclude(string $expr): array
    {
        // include "file.html" [with {data}] [ignore missing]
        $ignoreMissing = false;
        if (preg_match(self::RE_IGNORE_MISSING, $expr)) {
            $ignoreMissing = true;
            $expr = preg_replace(self::RE_IGNORE_MISSING, '', $expr);
        }

        $withData = null;
        if (preg_match(self::RE_WITH_DATA, $expr, $m)) {
            $withData = trim($m[1]);
            $expr = preg_replace(self::RE_WITH_DATA, '', $expr);
        }

        $file = trim($expr, " \t\n\r\"'");
        return [
            'type' => 'include',
            'file' => $file,
            'withData' => $withData,
            'ignoreMissing' => $ignoreMissing,
        ];
    }

    private function parseExtends(string $expr): array
    {
        $file = trim($expr, " \t\n\r\"'");
        return ['type' => 'extends', 'file' => $file];
    }

    private function parseBlockDef(string $name, array &$tokens, int &$pos): array
    {
        $name = trim($name);
        $pos++; // skip {% block name %}
        $body = $this->parse($tokens, $pos, 'endblock');
        // parse() stops either on the endblock token or at end-of-input. If the
        // endblock is absent (unclosed block), or cut short to `{% endblock %`
        // so the tokenizer never produced the tag, fail loud (tina4#286/#290)
        // rather than silently dropping the body.
        if ($pos >= count($tokens) || !$this->tagMatches($tokens[$pos]['value'] ?? '', 'endblock')) {
            throw new FrondSyntaxError(
                "{% block {$name} %} is never closed (missing or malformed {% endblock %})"
            );
        }
        $pos++; // skip endblock
        return ['type' => 'block', 'name' => $name, 'body' => $body];
    }

    private function parseMacro(string $sig, array &$tokens, int &$pos): array
    {
        $pos++; // skip {% macro %}
        // Parse "name(arg1, arg2)"
        if (!preg_match(self::RE_MACRO_SIG, $sig, $m)) {
            $body = $this->parse($tokens, $pos, 'endmacro');
            $pos++;
            return ['type' => 'text', 'value' => ''];
        }
        $name = $m[1];
        $args = array_map('trim', $m[2] !== '' ? explode(',', $m[2]) : []);
        $body = $this->parse($tokens, $pos, 'endmacro');
        $pos++;
        return ['type' => 'macro', 'name' => $name, 'args' => $args, 'body' => $body];
    }

    private function parseFromImport(string $rest): array
    {
        // Parse: "file" import name1, name2
        if (!preg_match(self::RE_FROM_IMPORT, $rest, $m)) {
            return ['type' => 'text', 'value' => ''];
        }
        $file = $m[1];
        $names = array_map('trim', explode(',', $m[2]));
        return ['type' => 'from_import', 'file' => $file, 'names' => $names];
    }

    /**
     * Parses the {% import "file" as alias %} tag into an import_as node.
     *
     * A header the regex rejects produces an empty text node, matching how
     * parseFromImport treats a malformed {% from %}.
     *
     * @param string $rest The tag body after the "import" keyword.
     * @return array The import_as AST node, or an empty text node when malformed.
     */
    private function parseImportAs(string $rest): array
    {
        // Parse: "file" as alias
        if (!preg_match(self::RE_IMPORT_AS, $rest, $m)) {
            return ['type' => 'text', 'value' => ''];
        }
        return ['type' => 'import_as', 'file' => $m[1], 'alias' => $m[2]];
    }

    private function handleCache(string $params, array &$tokens, int &$pos): array
    {
        $pos++;
        // Parse "key" ttl
        $parts = preg_split(self::RE_WHITESPACE_SPLIT, trim($params), 2);
        $key = trim($parts[0], "\"'");
        // Default 60s when no TTL is given, matching Python/Ruby/Node. PHP
        // defaulted to 0, and 0 meant "cache forever" here, so
        // {% cache "k" %} never re-rendered for the life of the process.
        $ttl = isset($parts[1]) ? (int)$parts[1] : 60;
        $body = $this->parse($tokens, $pos, 'endcache');
        $pos++;
        return ['type' => 'cache', 'key' => $key, 'ttl' => $ttl, 'body' => $body];
    }

    /**
     * Parse {% live "name" poll N | sse | ws "path" [src "url"] %}...{% endlive %}.
     * Mirrors Python's _handle_live (parse half). Guards: unknown transport,
     * poll-without-seconds, cross-origin src, nested live.
     */
    private function handleLive(string $params, array &$tokens, int &$pos): array
    {
        if ($this->parsingLive) {
            throw new \RuntimeException('live: nested live blocks are not supported');
        }
        if (!preg_match('/^["\']([^"\']+)["\']\s*(.*)$/s', trim($params), $m)) {
            throw new \RuntimeException('live: expected {% live "name" poll N | sse | ws "path" %}');
        }
        $name = $m[1];
        $rest = trim($m[2]);

        $src = null;
        if (preg_match('/\bsrc\s+["\']([^"\']+)["\']/', $rest, $sm)) {
            $src = $sm[1];
        }
        if ($src !== null && preg_match('#^(?:https?:)?//#', $src)) {
            throw new \RuntimeException('live: src must be a same-origin path, not an absolute URL');
        }

        $parts = preg_split(self::RE_WHITESPACE_SPLIT, $rest);
        $mode = $parts[0] ?? '';
        $interval = null;
        $wsPath = null;
        if ($mode === 'poll') {
            if (!isset($parts[1]) || !ctype_digit($parts[1])) {
                throw new \RuntimeException('live: poll requires seconds, e.g. {% live "x" poll 5 %}');
            }
            $interval = (int)$parts[1];
        } elseif ($mode === 'sse') {
            // no extra params
        } elseif ($mode === 'ws') {
            if (!preg_match('/\bws\s+["\']([^"\']+)["\']/', $rest, $wm)) {
                throw new \RuntimeException('live: ws requires a path, e.g. {% live "x" ws "/ws/x" %}');
            }
            $wsPath = $wm[1];
        } else {
            throw new \RuntimeException('live: unknown transport "' . $mode . '" (use poll N, sse, or ws "path")');
        }

        $pos++;
        $this->parsingLive = true;
        try {
            $body = $this->parse($tokens, $pos, 'endlive');
        } finally {
            $this->parsingLive = false;
        }
        $pos++;

        return [
            'type' => 'live', 'name' => $name, 'mode' => $mode,
            'interval' => $interval, 'wsPath' => $wsPath, 'src' => $src, 'body' => $body,
        ];
    }

    private function parseSpaceless(array &$tokens, int &$pos): array
    {
        $pos++;
        $body = $this->parse($tokens, $pos, 'endspaceless');
        $pos++;
        return ['type' => 'spaceless', 'body' => $body];
    }

    private function parseAutoescape(string $params, array &$tokens, int &$pos): array
    {
        $pos++;
        $mode = trim($params) === 'false' ? false : true;
        $body = $this->parse($tokens, $pos, 'endautoescape');
        $pos++;
        return ['type' => 'autoescape', 'mode' => $mode, 'body' => $body];
    }

    /* ───────────────────── template inheritance ───────────────────── */

    private function resolveInheritance(array $ast, array &$data, ?string $templateName): array
    {
        // Find extends node(s) -- a template may extend at most one parent.
        // Before 3.13.100 a SECOND {% extends %} tag was silently invisible:
        // this loop broke on the first match and never looked further, so the
        // rest -- including the second extends target -- was discarded with
        // no signal, almost always hiding a copy-paste or a bad merge. Raise
        // clearly instead, the same policy 3.13.89 applied to an unknown tag.
        $extendsNodes = array_values(array_filter(
            $ast,
            static fn(array $node): bool => $node['type'] === 'extends',
        ));
        if (count($extendsNodes) > 1) {
            throw new \RuntimeException(
                'Frond: template has ' . count($extendsNodes) . ' "{% extends %}" tags -- '
                . 'a template can extend only one parent'
            );
        }

        $extendsNode = $extendsNodes[0] ?? null;
        if ($extendsNode === null) return $ast;

        // Collect child blocks
        $childBlocks = $this->collectBlocks($ast);

        // Load parent (confined under the templates dir -- TAG-DEC-01).
        $parentFile = $this->resolveTemplatePath($extendsNode['file']);
        if ($parentFile === null) {
            throw new \RuntimeException("Parent template not found: {$extendsNode['file']}");
        }
        $parentSource = file_get_contents($parentFile);
        $parentTokens = $this->tokenize($parentSource);
        $parentPos = 0;
        $parentAst = $this->parse($parentTokens, $parentPos);

        // Recursively resolve parent inheritance
        $parentAst = $this->resolveInheritance($parentAst, $data, $extendsNode['file']);

        // Replace parent blocks with child blocks
        return $this->replaceBlocks($parentAst, $childBlocks);
    }

    private function collectBlocks(array $ast): array
    {
        $blocks = [];
        foreach ($ast as $node) {
            if ($node['type'] === 'block') {
                $blocks[$node['name']] = $node['body'];
            }
        }
        return $blocks;
    }

    private function replaceBlocks(array $ast, array $childBlocks): array
    {
        $result = [];
        foreach ($ast as $node) {
            if ($node['type'] === 'block') {
                if (isset($childBlocks[$node['name']])) {
                    // Wrap the current body as a block node that preserves the
                    // parentBody chain so parent()/super() resolves at every
                    // level in multi-level inheritance (A extends B extends C).
                    $parentBlock = [
                        'type' => 'block',
                        'name' => $node['name'],
                        'body' => $node['body'],
                    ];
                    if (!empty($node['parentBody'])) {
                        $parentBlock['parentBody'] = $node['parentBody'];
                    }
                    $node['parentBody'] = [$parentBlock];
                    $node['body'] = $this->replaceBlocks($childBlocks[$node['name']], $childBlocks);
                } else {
                    $node['body'] = $this->replaceBlocks($node['body'], $childBlocks);
                }
            }
            // Also recurse into the tags that hold a body
            if ($node['type'] === 'if') {
                foreach ($node['branches'] as &$branch) {
                    $branch['body'] = $this->replaceBlocks($branch['body'], $childBlocks);
                }
                unset($branch);
            }
            if ($node['type'] === 'for') {
                $node['body'] = $this->replaceBlocks($node['body'], $childBlocks);
                if (!empty($node['elseBody'])) {
                    $node['elseBody'] = $this->replaceBlocks($node['elseBody'], $childBlocks);
                }
            }
            if (in_array($node['type'], ['live', 'spaceless', 'autoescape', 'cache', 'set_block'], true)) {
                $node['body'] = $this->replaceBlocks($node['body'], $childBlocks);
            }
            $result[] = $node;
        }
        return $result;
    }

    /* ───────────────────── executor ───────────────────── */

    private function execute(array $ast, array &$data): string
    {
        $out = '';
        foreach ($ast as $node) {
            $out .= $this->executeNode($node, $data);
        }
        return $out;
    }

    /**
     * Node types that are TAGS a template author writes, mapped to the name typed.
     *
     * Types absent from this map are structure ('text', 'output', 'block',
     * 'extends') and are NEVER gated: blocking those would stop the template
     * rendering at all rather than restrict what it may do.
     *
     * @var array<string, string>
     */
    private const GATEABLE_TAGS = [
        'if' => 'if',
        'for' => 'for',
        'set' => 'set',
        'set_block' => 'set',
        'include' => 'include',
        'macro' => 'macro',
        'from_import' => 'from',
        'import_as' => 'import',
        'cache' => 'cache',
        'spaceless' => 'spaceless',
        'autoescape' => 'autoescape',
        'live' => 'live',
    ];

    /**
     * Determine whether a tag may run under the current sandbox.
     *
     * One gate for the whole tag vocabulary, so the allow-list governs every tag
     * rather than whichever names happened to be checked individually.
     *
     * @param string $type Node type from the parsed AST
     * @return bool True when the tag is permitted (or is not a gateable tag)
     */
    private function tagPermitted(string $type): bool
    {
        if (!$this->sandboxed || $this->sandboxTags === null) {
            return true;
        }
        $tag = self::GATEABLE_TAGS[$type] ?? null;
        if ($tag === null) {
            return true; // structural node, not an author-written tag
        }
        return in_array($tag, $this->sandboxTags, true);
    }

    private function executeNode(array $node, array &$data): string
    {
        // Sandbox: ONE tag gate, here at dispatch. Every body handler
        // (executeFor/executeIf/executeAutoescape/renderCache/executeSpaceless)
        // renders through execute(), which loops back into this method, so a
        // NESTED tag is gated too. This replaced per-name conditionals that
        // covered if/for/set only, which let {% autoescape false %} turn
        // escaping OFF from inside a sandbox that had not allowed it
        // (audit feature 38, P1b).
        if (!$this->tagPermitted($node['type'])) {
            return '';
        }

        switch ($node['type']) {
            case 'text':
                return $node['value'];

            case 'output':
                return $this->executeOutput($node['expr'], $data);

            case 'if':
                return $this->executeIf($node, $data);

            case 'for':
                return $this->executeFor($node, $data);

            case 'set':
                return $this->executeSet($node, $data);

            case 'set_block':
                return $this->executeSetBlock($node, $data);

            case 'include':
                return $this->executeInclude($node, $data);

            case 'block':
                if (!empty($node['parentBody'])) {
                    // Inject parent()/super() callables for block inheritance
                    $parentBody = $node['parentBody'];
                    $engine = $this;
                    $renderedParent = null;
                    $getParent = function () use ($engine, $parentBody, &$data, &$renderedParent) {
                        if ($renderedParent === null) {
                            $renderedParent = new SafeString($engine->execute($parentBody, $data));
                        }
                        return $renderedParent;
                    };
                    $blockData = $data;
                    $blockData['parent'] = $getParent;
                    $blockData['super'] = $getParent;
                    return $this->execute($node['body'], $blockData);
                }
                return $this->execute($node['body'], $data);

            case 'macro':
                $this->macros[$node['name']] = $node;
                return '';

            case 'from_import':
                $this->executeFromImport($node, $data);
                return '';

            case 'import_as':
                $this->executeImportAs($node, $data);
                return '';

            case 'cache':
                return $this->renderCache($node, $data);

            case 'live':
                return $this->renderLiveNode($node, $data);

            case 'spaceless':
                return $this->executeSpaceless($node, $data);

            case 'autoescape':
                return $this->executeAutoescape($node, $data);

            default:
                return '';
        }
    }

    private function executeOutput(string $expr, array &$data): string
    {

        $value = $this->evaluateExpression($expr, $data);

        // Trusted output is marked ONLY by the SafeString type (F1/ADR-0077).
        // There is no in-band marker string any more, so user data can never
        // forge a "raw" flag by containing a magic byte sequence.
        if ($value instanceof SafeString) {
            return (string)$value;
        }

        return htmlspecialchars($this->valueToString($value), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function valueToString(mixed $value): string
    {
        if ($value === null) return '';
        // Booleans render lowercase true/false -- THE cross-framework output
        // contract. Breaking in 3.13.87: this used to emit Twig's '1' and, worse,
        // an EMPTY STRING for false, so a template printing a boolean silently
        // showed nothing. The four frameworks had drifted to four different
        // answers; all four now agree, and a 72-expression corpus locks it.
        // Lowercase is the form usable directly in HTML/JS:
        // data-active="{{ flag }}" -> data-active="true", testable from JS.
        if ($value === true) return 'true';
        if ($value === false) return 'false';
        // jsonText(), never a bare json_encode(): json_encode() returns FALSE on an
        // INF/NAN value or malformed UTF-8, and a false coerced into this string
        // return type is an EMPTY STRING -- the array silently vanishes from the page.
        if (is_array($value)) return $this->jsonText($value);
        return (string)$value;
    }

    /**
     * Serializes a value to compact JSON text that is always valid JSON.
     *
     * Shared by valueToString() and jsonSafe(). Never returns false and never
     * returns an empty string: a non-finite float becomes null (the JSON spec has
     * no Infinity or NaN) and malformed UTF-8 is substituted, so a payload always
     * arrives, in the worst case as null.
     *
     * @param mixed $value Any value to serialize.
     * @return string Compact JSON text.
     */
    private function jsonText(mixed $value): string
    {
        // UNESCAPED_SLASHES and UNESCAPED_UNICODE bring PHP in line with the other
        // three: PHP alone writes "a\/b" and keeps unicode raw only when told to.
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
        try {
            return json_encode($value, $flags | JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            // Only reached when the happy path threw, so a well-formed payload
            // never pays for the walk.
            $text = json_encode($this->jsonSanitize($value), $flags);
            return $text === false ? 'null' : $text;
        }
    }

    /**
     * Replaces anything json_encode() refuses with a JSON-representable stand-in.
     *
     * @param mixed $value Value to sanitize, walked recursively.
     * @return mixed The value with every non-finite float replaced by null.
     */
    private function jsonSanitize(mixed $value): mixed
    {
        if (is_float($value)) return is_finite($value) ? $value : null;
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $this->jsonSanitize($item);
            }
            return $value;
        }
        return $value;
    }

    /**
     * Serializes to JSON that is valid JSON, valid JavaScript, and safe in HTML.
     *
     * THE cross-framework contract for json_encode / to_json / tojson. Keep the
     * four implementations byte-identical; frond_expression_corpus.txt locks it.
     *
     * Three things this must never do, each of which was a real bug:
     *
     * 1. Never emit a non-finite literal. Reported as tina4-php#184 by
     *    justin-k-bruce, who hit it in production: json_encode() returns FALSE on
     *    INF, so a grid's whole payload rendered as nothing.
     * 2. Never emit nothing. A serializer that fails must not collapse to an empty
     *    string, and must never produce something that still parses and means
     *    something else. "var ROWS = ;" is at least a loud SyntaxError;
     *    "var ROWS = false;" is valid JavaScript carrying wrong data.
     * 3. Never HTML-escape it. Entity-encoding JSON produces {&quot;a&quot;:1},
     *    which is a SyntaxError inside <script> and breaks the filter's primary
     *    use. Escape only the characters that are dangerous in HTML, as JSON
     *    \uXXXX escapes: the result stays valid JSON AND valid JavaScript,
     *    </script> cannot terminate the block, and it is safe inside a
     *    single-quoted attribute. This is what Jinja2's tojson does, and it is why
     *    the result carries the raw marker.
     *
     * U+2028 and U+2029 join that escape set. Both are legal inside a JSON string
     * and both were illegal inside a JavaScript string literal before ES2019.
     *
     * @param mixed $value Any value to serialize.
     * @return SafeString JSON, safe to drop into HTML or a script block.
     */
    private function jsonSafe(mixed $value): SafeString
    {
        return new SafeString(str_replace(
            ['<', '>', '&', "'", "\u{2028}", "\u{2029}"],
            ['\\u003c', '\\u003e', '\\u0026', '\\u0027', '\\u2028', '\\u2029'],
            $this->jsonText($value)
        ));
    }

    /**
     * Escape strategies shared by ``js_escape`` and ``e(strategy)`` (F5/F7,
     * ADR-0077), byte-identical to the Python master. Twig-compatible.
     */
    /** @return list<string> UTF-8 characters; mbstring is optional. */
    private static function unicodeChars(string $value): array
    {
        $chars = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false) {
            throw new \InvalidArgumentException('Frond: escape input must be valid UTF-8');
        }
        return $chars;
    }

    /** Decode one UTF-8 character already validated by unicodeChars(). */
    private static function unicodeOrd(string $char): int
    {
        $first = ord($char[0]);
        $length = strlen($char);
        $code = $first & [1 => 0x7F, 2 => 0x1F, 3 => 0x0F, 4 => 0x07][$length];
        for ($i = 1; $i < $length; $i++) {
            $code = ($code << 6) | (ord($char[$i]) & 0x3F);
        }
        return $code;
    }

    private static function jsEscape(mixed $value): string
    {
        $out = '';
        $s = (string)$value;
        foreach (self::unicodeChars($s) as $ch) {
            if (preg_match('/[A-Za-z0-9,._]/', $ch)) {
                $out .= $ch;
                continue;
            }
            $code = self::unicodeOrd($ch);
            if ($code < 0x80) {
                $out .= sprintf('\\x%02X', $code);
            } elseif ($code <= 0xFFFF) {
                $out .= sprintf('\\u%04X', $code);
            } else {
                $code -= 0x10000;
                $out .= sprintf('\\u%04X', 0xD800 + ($code >> 10));
                $out .= sprintf('\\u%04X', 0xDC00 + ($code & 0x3FF));
            }
        }
        return $out;
    }

    private static function cssEscape(mixed $value): string
    {
        $out = '';
        foreach (self::unicodeChars((string)$value) as $ch) {
            if (preg_match('/[A-Za-z0-9]/', $ch)) {
                $out .= $ch;
            } else {
                $out .= sprintf('\\%06X ', self::unicodeOrd($ch));
            }
        }
        return $out;
    }

    private static function htmlAttrEscape(mixed $value): string
    {
        $out = '';
        foreach (self::unicodeChars((string)$value) as $ch) {
            if (preg_match('/[A-Za-z0-9,.\-_]/', $ch)) {
                $out .= $ch;
            } else {
                $out .= sprintf('&#x%02X;', self::unicodeOrd($ch));
            }
        }
        return $out;
    }

    /**
     * Dispatch e(strategy)/escape(strategy). An unknown strategy throws, so a
     * typo can never silently pass the value through unescaped.
     */
    private static function escapeStrategy(mixed $value, string $strategy = 'html'): SafeString
    {
        $s = trim($strategy, " '\"");
        switch ($s) {
            case '':
            case 'html':
                return new SafeString(htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
            case 'js':
                return new SafeString(self::jsEscape($value));
            case 'url':
                return new SafeString(rawurlencode((string)$value));
            case 'css':
                return new SafeString(self::cssEscape($value));
            case 'html_attr':
            case 'attr':
                return new SafeString(self::htmlAttrEscape($value));
            default:
                throw new \InvalidArgumentException("Unknown escape strategy: {$strategy}");
        }
    }

    /**
     * Confine a client-supplied media type to a strict ``type/subtype`` grammar
     * (F3/ADR-0077) so a ``data_uri`` value cannot break out of the attribute
     * it is placed in. Anything malformed falls back to a safe default.
     */
    private static function sanitiseMediaType(string $type): string
    {
        $type = trim($type);
        if (preg_match('~^[A-Za-z0-9][A-Za-z0-9!#$&^_.+-]*/[A-Za-z0-9][A-Za-z0-9!#$&^_.+-]*$~', $type)) {
            return $type;
        }
        return 'application/octet-stream';
    }

    private function executeIf(array $node, array &$data): string
    {
        foreach ($node['branches'] as $branch) {
            $condValue = $this->evaluateExpression($branch['condition'], $data);
            if ($this->isTruthy($condValue)) {
                return $this->execute($branch['body'], $data);
            }
        }
        return '';
    }

    private function executeFor(array $node, array &$data): string
    {

        $iterable = $this->evaluateExpression($node['iterExpr'], $data);

        if (!is_iterable($iterable) || (is_array($iterable) && empty($iterable))) {
            if ($node['elseBody'] !== null) {
                return $this->execute($node['elseBody'], $data);
            }
            return '';
        }

        // Convert to array for counting
        $items = is_array($iterable) ? $iterable : iterator_to_array($iterable);
        if (empty($items)) {
            if ($node['elseBody'] !== null) {
                return $this->execute($node['elseBody'], $data);
            }
            return '';
        }

        $out = '';
        $length = count($items);
        $idx = 0;

        // Save any keys we'll overwrite so we can restore after the loop
        $valueVar = $node['valueVar'];
        $keyVar = $node['keyVar'];
        $savedValue = array_key_exists($valueVar, $data) ? $data[$valueVar] : null;
        $hadValue = array_key_exists($valueVar, $data);
        $savedKey = ($keyVar !== null && array_key_exists($keyVar, $data)) ? $data[$keyVar] : null;
        $hadKey = $keyVar !== null && array_key_exists($keyVar, $data);
        $savedLoop = array_key_exists('loop', $data) ? $data['loop'] : null;
        $hadLoop = array_key_exists('loop', $data);

        foreach ($items as $key => $value) {
            // Overlay only the needed keys directly on $data instead of copying
            $data[$valueVar] = $value;
            if ($keyVar !== null) {
                $data[$keyVar] = $key;
            }
            $data['loop'] = [
                'index' => $idx + 1,
                'index0' => $idx,
                'first' => $idx === 0,
                'last' => $idx === $length - 1,
                'length' => $length,
                'revindex' => $length - $idx,
                'revindex0' => $length - $idx - 1,
                'even' => ($idx + 1) % 2 === 0,
                'odd' => ($idx + 1) % 2 === 1,
            ];
            $out .= $this->execute($node['body'], $data);
            $idx++;
        }

        // Restore original context — variables set in for don't leak out (standard Twig behavior)
        if ($hadValue) { $data[$valueVar] = $savedValue; } else { unset($data[$valueVar]); }
        if ($keyVar !== null) {
            if ($hadKey) { $data[$keyVar] = $savedKey; } else { unset($data[$keyVar]); }
        }
        if ($hadLoop) { $data['loop'] = $savedLoop; } else { unset($data['loop']); }

        return $out;
    }

    private function executeSet(array $node, array &$data): string
    {
        // A SafeString RHS stays safe; any other value is stored as-is and is
        // escaped when {{ name }} renders it. No in-band marker to strip.
        $data[$node['name']] = $this->evaluateExpression($node['expr'], $data);
        return '';
    }

    /**
     * Handles {% set name %}...{% endset %} -- render the body and bind it.
     *
     * Emits nothing itself. The captured value carries the raw marker because it
     * is template output that was already escaped on the way in; re-escaping it
     * at {{ name }} would double-encode every entity. Twig and Jinja2 both mark
     * the capture safe.
     *
     * @param array $node  The parsed set_block node ('name', 'body').
     * @param array $data  Template context, written in place.
     * @return string Always the empty string.
     */
    private function executeSetBlock(array $node, array &$data): string
    {
        if ($node['name'] === '') {
            return '';
        }
        $data[$node['name']] = new SafeString($this->execute($node['body'], $data));
        return '';
    }

    /**
     * Resolve a template file NAME to an absolute path CONFINED under the
     * templates directory. Every path-taking tag ({% include %}, {% extends %},
     * {% import %}, {% from ... import %}) funnels through this one resolver, so
     * this single guard confines them all (TAG-DEC-01): a name that is absolute,
     * climbs out with a `..` up-level segment, or resolves through a symlink to a
     * location OUTSIDE the templates root is REFUSED -- the outside file is never
     * read. Template-side analogue of the static-asset confinement (feature 41 /
     * ADR-0050).
     *
     * @param string $name Template name relative to the templates directory.
     * @return string|null The confined absolute path, or null when the file does
     *                     not exist under the templates dir (an optional
     *                     {% include ... ignore missing %} treats null as '').
     * @throws \RuntimeException When the name escapes the templates directory.
     */
    private function resolveTemplatePath(string $name): ?string
    {
        // Lexical belt: refuse an absolute path or a `..` up-level segment before
        // touching the filesystem (defense in depth in front of the realpath check).
        $isAbsolute = $name !== '' && ($name[0] === '/' || $name[0] === '\\'
            || preg_match('#^[A-Za-z]:#', $name) === 1);
        if ($isAbsolute || in_array('..', preg_split('#[\\\\/]#', $name), true)) {
            throw new \RuntimeException("Template path escapes the templates directory: $name");
        }
        $path = $this->templateDir . '/' . $name;
        if (!is_file($path)) {
            return null;
        }
        // Realpath containment: a symlink INSIDE the templates dir whose target
        // resolves OUTSIDE it is refused (the lexical belt cannot see a symlink).
        $root = realpath($this->templateDir);
        $real = realpath($path);
        if ($root === false || $real === false
            || !($real === $root || str_starts_with($real, $root . DIRECTORY_SEPARATOR))) {
            throw new \RuntimeException("Template path escapes the templates directory: $name");
        }
        return $real;
    }

    private function executeInclude(array $node, array &$data): string
    {
        // Confined under the templates dir (TAG-DEC-01). An escape THROWS (never
        // swallowed by ignore missing); a genuinely missing file returns null.
        $file = $this->resolveTemplatePath($node['file']);
        if ($file === null) {
            if ($node['ignoreMissing']) return '';
            throw new \RuntimeException("Include template not found: {$node['file']}");
        }

        $includeData = $data;
        if ($node['withData'] !== null) {
            $extra = $this->evaluateExpression($node['withData'], $data);
            if (is_array($extra)) {
                $includeData = array_merge($includeData, $extra);
            }
        }

        $source = file_get_contents($file);
        $tokens = $this->tokenize($source);
        $tpos = 0;
        $ast = $this->parse($tokens, $tpos);
        return $this->execute($ast, $includeData);
    }

    private function renderCache(array $node, array &$data): string
    {
        $this->sweepExpiredCache($this->cache);

        $key = $node['key'];
        if (isset($this->cache[$key])) {
            $entry = $this->cache[$key];
            // ttl 0 means NOT cached (Python/Ruby/Node all treat now+0 as
            // already expired). PHP read 0 as "cache forever" -- the exact
            // opposite -- so {% cache "k" 0 %} was permanent here.
            if ($entry['ttl'] > 0 && (time() - $entry['time']) < $entry['ttl']) {
                return $entry['content'];
            }
        }

        $content = $this->execute($node['body'], $data);
        $this->capMemoCache($this->cache, self::TEMPLATE_CACHE_MAX);
        $this->cache[$key] = [
            'content' => $content,
            'time' => time(),
            'ttl' => $node['ttl'],
        ];
        return $content;
    }

    /**
     * Render a {% live %} node: register its body for re-render, render the
     * first paint, wrap in the data-frond-live marker frond.js wires up.
     * Mirrors Python's _handle_live (render half).
     */
    private function renderLiveNode(array $node, array &$data): string
    {
        $name = $node['name'];
        self::$liveFragments[$name] = $node['body'];
        if ($node['mode'] === 'ws' && $node['wsPath'] !== null) {
            self::$liveWsPaths[$name] = $node['wsPath'];
        }
        $endpoint = $node['src'] ?? ('/__frond/live/' . $name);
        $attrs = [
            'data-frond-live="' . $this->liveAttr($name) . '"',
            'id="live-' . $this->liveAttr($name) . '"',
        ];
        if ($node['mode'] === 'poll') {
            $attrs[] = 'data-mode="poll"';
            $attrs[] = 'data-interval="' . (int)$node['interval'] . '"';
            $attrs[] = 'data-src="' . $this->liveAttr($endpoint) . '"';
        } elseif ($node['mode'] === 'sse') {
            $attrs[] = 'data-mode="sse"';
            $attrs[] = 'data-src="' . $this->liveAttr($endpoint) . '"';
        } else {
            $attrs[] = 'data-mode="ws"';
            $attrs[] = 'data-ws="' . $this->liveAttr($node['wsPath']) . '"';
        }
        $firstPaint = $this->execute($node['body'], $data);
        return '<div ' . implode(' ', $attrs) . '>' . $firstPaint . '</div>';
    }

    private function liveAttr($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }

    /**
     * Re-render a registered {% live %} fragment by name with fresh data.
     * Returns the HTML fragment, or null if no fragment is registered under
     * that name yet (its page has not rendered). The /__frond/live/{name}
     * endpoint calls this after resolving the provider. Mirrors Frond.render_live.
     */
    public static function renderLive(string $name, array $data = []): ?string
    {
        if (!isset(self::$liveFragments[$name])) {
            return null;
        }
        $frond = new self();
        $body = self::$liveFragments[$name];
        return $frond->execute($body, $data);
    }

    /** Register a data provider for a {% live %} block. Mirrors Python's @live_source. */
    public static function liveSource(string $name, callable $fn): void
    {
        self::$liveSources[$name] = $fn;
    }

    /**
     * Handle GET /__frond/live/{name}: resolve the provider, run it with the
     * live request (auth re-applies), re-render the fragment, return via the
     * response callable. 404 for unknown name / unrendered fragment. Mirrors
     * Python's live_endpoint. ($request/$response are the Tina4 objects.)
     */
    public static function respondLive($request, $response, string $name)
    {
        $provider = self::$liveSources[$name] ?? null;
        if (!isset(self::$liveFragments[$name]) && $provider === null) {
            return $response('live block not found: ' . $name, 404);
        }
        $context = [];
        if ($provider !== null) {
            $result = $provider($request);
            $context = is_array($result) ? $result : [];
        }
        $html = self::renderLive($name, $context);
        if ($html === null) {
            return $response('live fragment not registered yet: ' . $name, 404);
        }
        return $response->html($html);
    }

    /** @return callable|null The provider registered for a live block, or null. */
    public static function getLiveSource(string $name): ?callable
    {
        return self::$liveSources[$name] ?? null;
    }

    /** @return bool Whether a live fragment has been registered (its page rendered). */
    public static function hasLiveFragment(string $name): bool
    {
        return isset(self::$liveFragments[$name]);
    }

    /** @return string|null The ws path a live block declared (data-ws), or null. */
    public static function getLiveWsPath(string $name): ?string
    {
        return self::$liveWsPaths[$name] ?? null;
    }

    /**
     * Re-render the '<name>' live fragment and push it to connected clients.
     * Broadcasts a {type,name,html} envelope over WebSocket to the block's
     * declared data-ws path (else a room named <name>). Returns the rendered
     * HTML, or null if the fragment is not registered. Mirrors Python push_live.
     */
    public static function pushLive(string $name, array $data = []): ?string
    {
        $html = self::renderLive($name, $data);
        if ($html === null) {
            return null;
        }
        $envelope = json_encode(['type' => 'live', 'name' => $name, 'html' => $html]);
        if (class_exists('\\Tina4\\Server')) {
            $server = \Tina4\Server::getInstance();
            if ($server !== null) {
                try {
                    $wsPath = self::getLiveWsPath($name);
                    if ($wsPath !== null) {
                        $server->broadcastWebSocket($envelope, $wsPath);
                    } else {
                        $server->broadcastToRoom($name, $envelope);
                    }
                } catch (\Throwable $e) {
                    if (class_exists('\\Tina4\\Log')) {
                        \Tina4\Log::error('pushLive(' . $name . ') broadcast failed: ' . $e->getMessage());
                    }
                }
            }
        }
        return $html;
    }

    private function executeSpaceless(array $node, array &$data): string
    {
        $rendered = $this->execute($node['body'], $data);
        return preg_replace(self::RE_SPACELESS, '><', $rendered);
    }

    private function executeAutoescape(array $node, array &$data): string
    {
        if (!$node['mode']) {
            // Temporarily wrap executeOutput to skip escaping
            $rendered = $this->executeNoEscape($node['body'], $data);
        } else {
            $rendered = $this->execute($node['body'], $data);
        }
        return $rendered;
    }

    private function executeNoEscape(array $ast, array &$data): string
    {
        $out = '';
        foreach ($ast as $node) {
            if ($node['type'] === 'output') {
                // Evaluate without escaping
                $value = $this->evaluateExpression($node['expr'], $data);
                $out .= $this->valueToString($value);
            } else {
                $out .= $this->executeNode($node, $data);
            }
        }
        return $out;
    }

    /* ───────────────────── expression evaluator ───────────────────── */

    /** Sentinel returned by helpers when the expression doesn't match. */
    private const NOT_MATCHED = '__NOT_MATCHED__';

    private function evaluateExpression(string $expr, array &$data): mixed
    {
        $expr = trim($expr);
        if ($expr === '') return '';

        // Which top-level operator this expression splits on, and where, is a
        // pure function of the expression STRING -- it cannot change between
        // renders -- so it is derived once and memoised. Only the value
        // resolution below runs on every call. The branch order here is
        // IDENTICAL to the linear chain it replaced: same precedence, same
        // behaviour, same rendered bytes. See exprScan().
        $scan = $this->exprScan($expr);

        // 1. Literals (strings, numbers, booleans, null)
        if (isset($scan['lit'])) return $scan['lit'][0];

        // 2. Parenthesized sub-expression, or a whole collection literal
        if (isset($scan['paren'])) return $this->evaluateExpression($scan['paren'], $data);
        if (isset($scan['collection'])) return $this->evaluateCollectionLiteral($expr, $data);

        // 3. Ternary (? :) and inline-if
        $v = $this->evaluateTernary($data, $scan);
        if ($v !== self::NOT_MATCHED) return $v;

        // 4. Null coalescing (??)
        $v = $this->evaluateNullCoalesce($data, $scan);
        if ($v !== self::NOT_MATCHED) return $v;

        // 5. Logical operators (or, and, not)
        $v = $this->evaluateLogical($data, $scan);
        if ($v !== self::NOT_MATCHED) return $v;

        // 6. Comparisons (==, !=, <, >, <=, >=, in, not in, is, is not)
        $v = $this->evaluateComparison($data, $scan);
        if ($v !== self::NOT_MATCHED) return $v;

        // 7. String concatenation (~) — evaluated BEFORE the filter pipe because
        //    `~` binds looser than `|` in Twig (issue #171). Splitting on the
        //    lower-precedence `~` at the outer level makes
        //    `amount|number_format(2) ~ ' EUR'` group as
        //    `(amount|number_format(2)) ~ ' EUR'`; each side is then evaluated
        //    recursively, so the filter still resolves at its (tighter) depth.
        $v = $this->evaluateConcat($data, $scan);
        if ($v !== self::NOT_MATCHED) return $v;

        // 8. Filter pipes
        $v = $this->evaluateFilterPipe($data, $scan);
        if ($v !== self::NOT_MATCHED) return $v;

        // 9. Arithmetic (+, -, *, /, //, %, **)
        $v = $this->evaluateArithmetic($data, $scan);
        if ($v !== self::NOT_MATCHED) return $v;

        // 10. Collection literals ([...], {...}) and ranges
        $v = $this->evaluateCollectionLiteral($expr, $data);
        if ($v !== self::NOT_MATCHED) return $v;

        // 11. Function / macro calls
        $v = $this->evaluateFunctionCall($expr, $data);
        if ($v !== self::NOT_MATCHED) return $v;

        // 12. Variable resolution (fallback)
        return $this->resolveVariable($expr, $data);
    }

    /* ── helper: literal evaluation ── */

    private function evaluateLiteral(string $expr): mixed
    {
        if ($expr === 'true') return true;
        if ($expr === 'false') return false;
        if ($expr === 'none' || $expr === 'null') return null;

        // Simple quoted string (no embedded same-quote)
        if (strlen($expr) >= 2) {
            $q = $expr[0];
            if (($q === '"' || $q === "'") && str_ends_with($expr, $q)
                && !str_contains(substr($expr, 1, -1), $q)) {
                return $this->processEscapes(substr($expr, 1, -1));
            }
        }

        // Numeric literal
        if (is_numeric($expr)) {
            return str_contains($expr, '.') ? (float)$expr : (int)$expr;
        }

        // Quoted string with escaped embedded quotes (fallback)
        if ((str_starts_with($expr, '"') && str_ends_with($expr, '"'))
            || (str_starts_with($expr, "'") && str_ends_with($expr, "'"))) {
            $q = $expr[0];
            $inner = substr($expr, 1, -1);
            // Only treat as a string literal if the inner part has no
            // unescaped same-quote characters.  An unescaped quote means
            // this is actually an expression (e.g. "Hello" ~ " " ~ "World").
            if (!preg_match('/(?<!\\\\)' . preg_quote($q, '/') . '/', $inner)) {
                return $this->processEscapes($inner);
            }
        }

        return self::NOT_MATCHED;
    }

    /* ── expression structure cache ── */

    /**
     * Structural descriptor for an expression, memoised per expression string.
     *
     * Operator detection and the operand split that follows it depend ONLY on
     * the expression string, never on the render data -- yet the interpreter was
     * re-deriving them on every render. For a single 20-row loop template that
     * is roughly 1,230 full PHP character scans per render (findTernary +
     * findLogicalOp x4 + findMathOp x7 per evaluateExpression call, none of
     * which have the str_contains fast path findOutsideQuotes has), every one of
     * them recomputing an answer that cannot have changed. This caches the
     * answer, so a repeat render -- every loop iteration, every request -- is an
     * array read instead of a rescan.
     *
     * The descriptor holds NO context value. That render-independence is the
     * correctness invariant: value lookups and filter application still run on
     * every call, and only the string scanning collapses to a lookup. This is
     * the PHP twin of the Python master's `_expr_descriptor`.
     *
     * @return array<string, mixed> Descriptor keyed by branch tag; see computeExprScan().
     */
    private function exprScan(string $expr): array
    {
        if (isset($this->exprScanCache[$expr])) {
            return $this->exprScanCache[$expr];
        }
        $this->capMemoCache($this->exprScanCache);
        return $this->exprScanCache[$expr] = $this->computeExprScan($expr);
    }

    /**
     * Derive the structural descriptor for an expression.
     *
     * Mirrors the branch-detection order of evaluateExpression() EXACTLY and
     * stops at the first branch that matches, so a descriptor records only what
     * the interpreter can actually reach -- same precedence, same operand
     * boundaries, same rendered bytes.
     *
     * Two things are deliberately NOT baked in, because they are engine state or
     * render context rather than syntax:
     *  - an `is` test: whether the test NAME is registered can change at runtime
     *    (addTest), so the pure regex match is recorded but derivation CONTINUES
     *    past it -- evaluateComparison() still consults isKnownTest() live and
     *    falls through to the comparison operators when the test is unknown.
     *  - collection literals, function/macro calls and variable resolution
     *    (steps 10-12): these resolve against registered macros, globals and the
     *    render context, so they stay entirely live.
     *
     * @return array<string, mixed>
     */
    private function computeExprScan(string $expr): array
    {
        $scan = [];

        foreach ([$this->scanLiteralOrParen($expr), $this->scanConditional($expr)] as $match) {
            if ($match !== null) return $match;
        }
        $match = $this->scanLogical($expr);
        if ($match !== null) return $match;
        $match = $this->scanComparison($expr, $scan);
        if ($match !== null) return $match;
        $rangePos = $this->findRangeOp($expr);
        if ($rangePos !== false) {
            return $scan + ['range' => [trim(substr($expr, 0, $rangePos)), trim(substr($expr, $rangePos + 2))]];
        }
        $match = $this->scanConcatOrFilter($expr, $scan);
        if ($match !== null) return $match;
        return $this->scanArithmetic($expr, $scan);
    }

    private function scanLiteralOrParen(string $expr): ?array
    {

        $literal = $this->evaluateLiteral($expr);
        if ($literal !== self::NOT_MATCHED) {
            return ['lit' => [$literal]];
        }
        if (strlen($expr) >= 2 && $expr[0] === '(' && str_ends_with($expr, ')')
            && $this->matchedParens($expr)) {
            return ['paren' => substr($expr, 1, -1)];
        }
        // A whole [..] or {..} literal is one value: its members may hold
        // operators (`{a: "x" ~ name}`) that must not split the literal.
        if (strlen($expr) >= 2 && ($expr[0] === '[' || $expr[0] === '{')
            && $this->findMatchingParen($expr, 0) === strlen($expr) - 1) {
            return ['collection' => true];
        }
        return null;
    }

    private function scanConditional(string $expr): ?array
    {
        $ternaryPos = $this->findTernary($expr);
        if ($ternaryPos !== false) {
            $rest = substr($expr, $ternaryPos + 1);
            $colonPos = $this->findTernaryColon($rest);
            if ($colonPos !== false) {
                return ['ternary' => [
                    trim(substr($expr, 0, $ternaryPos)),
                    trim(substr($rest, 0, $colonPos)),
                    trim(substr($rest, $colonPos + 1)),
                ]];
            }
        }
        $ifPos = $this->findOutsideQuotes($expr, ' if ');
        if ($ifPos !== false) {
            $elsePos = $this->findOutsideQuotes($expr, ' else ');
            if ($elsePos !== false && $elsePos > $ifPos) {
                return ['inlineIf' => [
                    trim(substr($expr, 0, $ifPos)),
                    trim(substr($expr, $ifPos + 4, $elsePos - $ifPos - 4)),
                    trim(substr($expr, $elsePos + 6)),
                ]];
            }
        }
        $coalescePos = $this->findOutsideQuotes($expr, '??');
        if ($coalescePos !== false) {
            return ['coalesce' => [
                trim(substr($expr, 0, $coalescePos)),
                trim(substr($expr, $coalescePos + 2)),
            ]];
        }
        return null;
    }

    private function scanLogical(string $expr): ?array
    {
        $orPos = $this->findLogicalOp($expr, ' or ');
        if ($orPos !== false) {
            return ['or' => [trim(substr($expr, 0, $orPos)), trim(substr($expr, $orPos + 4))]];
        }
        $andPos = $this->findLogicalOp($expr, ' and ');
        if ($andPos !== false) {
            return ['and' => [trim(substr($expr, 0, $andPos)), trim(substr($expr, $andPos + 5))]];
        }
        if (preg_match(self::RE_NOT_PREFIX, $expr, $matches)) {
            return ['not' => $matches[1]];
        }
        return null;
    }

    private function scanComparison(string $expr, array &$scan): ?array
    {
        $notInPos = $this->findLogicalOp($expr, ' not in ');
        if ($notInPos !== false) {
            return ['notIn' => [trim(substr($expr, 0, $notInPos)), trim(substr($expr, $notInPos + 8))]];
        }
        $inPos = $this->findLogicalOp($expr, ' in ');
        if ($inPos !== false) {
            return ['in' => [trim(substr($expr, 0, $inPos)), trim(substr($expr, $inPos + 4))]];
        }
        if (preg_match(self::RE_IS_NOT_TEST, $expr, $matches)) {
            return ['isNotTest' => [trim($matches[1]), trim($matches[2])]];
        }
        // Recorded but NOT returned on: isKnownTest() is live engine state, so
        // the fall-through branches below must be derived too.
        if (preg_match(self::RE_IS_TEST, $expr, $matches)) {
            $scan['isTest'] = [trim($matches[1]), trim($matches[2])];
        }
        foreach (['!=', '==', '<=', '>=', '<', '>'] as $comparisonOperator) {
            if ($this->findOutsideQuotes($expr, $comparisonOperator) === false) continue;
            $operatorPos = $this->findComparisonOp($expr, $comparisonOperator);
            if ($operatorPos !== false) {
                $scan['compare'] = [
                    $comparisonOperator,
                    trim(substr($expr, 0, $operatorPos)),
                    trim(substr($expr, $operatorPos + strlen($comparisonOperator))),
                ];
                return $scan;
            }
        }
        return null;
    }

    private function scanConcatOrFilter(string $expr, array $scan): ?array
    {
        if ($this->findOutsideQuotes($expr, '~') !== false) {
            $scan['concat'] = array_map('trim', $this->splitOutsideQuotes($expr, '~'));
            return $scan;
        }
        $filterSplit = $this->splitFilters($expr);
        if (count($filterSplit) > 1) {
            $segments = [];
            for ($i = 1, $count = count($filterSplit); $i < $count; $i++) {
                $part = trim($filterSplit[$i]);
                $dotPos = $this->findDotOutsideParens($part);
                $segments[] = $dotPos !== false
                    ? [trim(substr($part, 0, $dotPos)), substr($part, $dotPos + 1)]
                    : [$part, null];
            }
            $scan['pipe'] = [$filterSplit[0], $segments];
            return $scan;
        }
        return null;
    }

    private function scanArithmetic(string $expr, array $scan): array
    {
        // Loosest level first; within a level the rightmost operator is the
        // split point, so `10 - 2 - 3` is `(10 - 2) - 3`.
        foreach ([['+', '-'], ['*', '//', '/', '%'], ['**']] as $operatorGroup) {
            $splitOperator = null;
            $splitPos = false;
            foreach ($operatorGroup as $mathOperator) {
                $operatorPos = $this->findMathOp($expr, $mathOperator);
                if ($operatorPos !== false && ($splitPos === false || $operatorPos > $splitPos)) {
                    $splitOperator = $mathOperator;
                    $splitPos = $operatorPos;
                }
            }
            if ($splitPos === false) continue;
            $scan['arithmetic'] = [
                $splitOperator,
                trim(substr($expr, 0, $splitPos)),
                trim(substr($expr, $splitPos + strlen($splitOperator))),
            ];
            return $scan;
        }
        if (str_starts_with($expr, '(')
            && $this->findMatchingParen($expr, 0) === strlen($expr) - 1) {
            $scan['arithmeticParen'] = substr($expr, 1, -1);
        }

        return $scan;
    }

    /**
     * Check whether the outer parentheses of $expr are a matched pair
     * that wraps the entire expression.
     */
    private function matchedParens(string $expr): bool
    {
        $depth = 0;
        for ($i = 0, $len = strlen($expr); $i < $len; $i++) {
            if ($expr[$i] === '(') $depth++;
            elseif ($expr[$i] === ')') $depth--;
            if ($depth === 0 && $i < $len - 1) return false;
        }
        return true;
    }

    /* ── helper: ternary and inline-if ── */

    /**
     * @param array<string, mixed> $scan Structural descriptor from exprScan().
     */
    private function evaluateTernary(array &$data, array $scan): mixed
    {
        // C-style ternary: condition ? trueVal : falseVal
        if (isset($scan['ternary'])) {
            [$condition, $trueVal, $falseVal] = $scan['ternary'];
            return $this->isTruthy($this->evaluateExpression($condition, $data))
                ? $this->evaluateExpression($trueVal, $data)
                : $this->evaluateExpression($falseVal, $data);
        }

        // Jinja2-style inline if: value if condition else other_value
        if (isset($scan['inlineIf'])) {
            [$valuePart, $condPart, $elsePart] = $scan['inlineIf'];
            return $this->isTruthy($this->evaluateExpression($condPart, $data))
                ? $this->evaluateExpression($valuePart, $data)
                : $this->evaluateExpression($elsePart, $data);
        }

        return self::NOT_MATCHED;
    }

    /* ── helper: null coalescing ── */

    /**
     * @param array<string, mixed> $scan Structural descriptor from exprScan().
     */
    private function evaluateNullCoalesce(array &$data, array $scan): mixed
    {
        if (!isset($scan['coalesce'])) return self::NOT_MATCHED;

        [$left, $right] = $scan['coalesce'];
        $leftVal = $this->evaluateExpressionSafe($left, $data);
        return $leftVal !== null ? $leftVal : $this->evaluateExpression($right, $data);
    }

    /* ── helper: logical operators (or, and, not) ── */

    /**
     * @param array<string, mixed> $scan Structural descriptor from exprScan().
     */
    private function evaluateLogical(array &$data, array $scan): mixed
    {
        // or
        if (isset($scan['or'])) {
            [$left, $right] = $scan['or'];
            return $this->isTruthy($this->evaluateExpression($left, $data))
                || $this->isTruthy($this->evaluateExpression($right, $data));
        }

        // and
        if (isset($scan['and'])) {
            [$left, $right] = $scan['and'];
            return $this->isTruthy($this->evaluateExpression($left, $data))
                && $this->isTruthy($this->evaluateExpression($right, $data));
        }

        // not prefix
        if (isset($scan['not'])) {
            return !$this->isTruthy($this->evaluateExpression($scan['not'], $data));
        }

        return self::NOT_MATCHED;
    }

    /* ── helper: comparisons ── */

    /**
     * @param array<string, mixed> $scan Structural descriptor from exprScan().
     */
    private function evaluateComparison(array &$data, array $scan): mixed
    {
        // "not in"
        if (isset($scan['notIn'])) {
            [$left, $right] = $scan['notIn'];
            return !$this->checkIn(
                $this->evaluateExpression($left, $data),
                $this->evaluateExpression($right, $data)
            );
        }

        // "in"
        if (isset($scan['in'])) {
            [$left, $right] = $scan['in'];
            return $this->checkIn(
                $this->evaluateExpression($left, $data),
                $this->evaluateExpression($right, $data)
            );
        }

        // "is not" tests
        if (isset($scan['isNotTest'])) {
            [$valueExpr, $testName] = $scan['isNotTest'];
            return !$this->evaluateTest($valueExpr, $testName, $data);
        }

        // "is" tests. Whether the test NAME is registered is live engine state,
        // so it is checked here rather than baked into the descriptor; an unknown
        // test falls through to the comparison operators exactly as before.
        if (isset($scan['isTest'])) {
            [$valueExpr, $testName] = $scan['isTest'];
            if ($this->isKnownTest($testName)) {
                return $this->evaluateTest($valueExpr, $testName, $data);
            }
        }

        // Comparison operators: !=, ==, <=, >=, <, >
        if (isset($scan['compare'])) {
            [$op, $left, $right] = $scan['compare'];
            $leftVal = $this->evaluateExpression($left, $data);
            $rightVal = $this->evaluateExpression($right, $data);
            return match($op) {
                '==' => $leftVal == $rightVal,
                '!=' => $leftVal != $rightVal,
                '<'  => $leftVal < $rightVal,
                '>'  => $leftVal > $rightVal,
                '<=' => $leftVal <= $rightVal,
                '>=' => $leftVal >= $rightVal,
            };
        }

        return self::NOT_MATCHED;
    }

    /* ── helper: filter pipes ── */

    /**
     * Apply a pre-split filter chain to its base value.
     *
     * The chain split itself -- where the top-level `|` boundaries are, and
     * whether a segment carries a property-access suffix -- is structural and
     * lives in the expression descriptor (see computeExprScan step 8). Only the
     * value resolution and filter application happen here, on every render.
     *
     * A filter segment can carry a property-access suffix:
     *   details|first.groupSummary    -> apply `first`, then `.groupSummary`
     *   invoice|format(2).toUpperCase -> apply `format(2)`, then `.toUpperCase`
     * The descriptor splits at the first `.` outside quotes + parens, so
     * `date("Y.m.d")` and `number_format(1.5)` are not split. Without that
     * split, applyFilter() was handed "first.groupSummary" as the whole filter
     * name, found no match, and silently returned the input unchanged.
     *
     * @param array<string, mixed> $scan Structural descriptor from exprScan().
     */
    private function evaluateFilterPipe(array &$data, array $scan): mixed
    {
        if (!isset($scan['pipe'])) return self::NOT_MATCHED;

        [$baseExpr, $segments] = $scan['pipe'];
        $value = $this->evaluateExpression($baseExpr, $data);
        foreach ($segments as [$filterCall, $propPath]) {
            $value = $this->applyFilter($filterCall, $value, $data);
            if ($propPath === null) continue;

            // Traverse the property path via resolveVariable by staging the
            // filter result under a synthetic key. Reuses existing dotted +
            // bracketed path resolution rather than writing a second traversal
            // loop we'd have to keep in sync with resolveVariable's bugfixes.
            $tmpKey  = '__frond_filter_chain_result';
            $tmpData = [$tmpKey => $value];
            $value   = $this->resolveVariable($tmpKey . '.' . $propPath, $tmpData);
        }
        return $value;
    }

    /**
     * Find the first `.` position that sits outside any quote / paren /
     * bracket / brace. Used to cleanly split a filter segment like
     * `first.groupSummary` into the filter call and the property path.
     *
     * Quote handling mirrors splitFilters — backslash-escaped same-quote
     * doesn't close the string. Depth tracking covers (), [], {} so
     * `format(1.5)`, `slice(0, 1.2)`, and `date("Y.m.d")` don't trip.
     *
     * Returns false when there's no structural `.` — caller should treat
     * the whole segment as a plain filter.
     */
    private function findDotOutsideParens(string $expr): int|false
    {
        $depth = 0;
        $inStr = false;
        $strCh = '';
        $len   = strlen($expr);
        for ($i = 0; $i < $len; $i++) {
            $ch = $expr[$i];
            if ($inStr) {
                if ($ch === $strCh && ($i === 0 || $expr[$i - 1] !== '\\')) {
                    $inStr = false;
                }
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $inStr = true;
                $strCh = $ch;
                continue;
            }
            if ($ch === '(' || $ch === '[' || $ch === '{') {
                $depth++;
                continue;
            }
            if ($ch === ')' || $ch === ']' || $ch === '}') {
                $depth--;
                continue;
            }
            if ($ch === '.' && $depth === 0) {
                return $i;
            }
        }
        return false;
    }

    /* ── helper: string concatenation (~) ── */

    /**
     * @param array<string, mixed> $scan Structural descriptor from exprScan().
     */
    private function evaluateConcat(array &$data, array $scan): mixed
    {
        if (!isset($scan['concat'])) {
            return self::NOT_MATCHED;
        }
        $result = '';
        foreach ($scan['concat'] as $part) {
            $val = $this->evaluateExpression($part, $data);
            $result .= $this->valueToString($val);
        }
        return $result;
    }

    /* ── helper: arithmetic ── */

    /**
     * @param array<string, mixed> $scan Structural descriptor from exprScan().
     */
    private function evaluateArithmetic(array &$data, array $scan): mixed
    {
        if (isset($scan['range'])) {
            return self::frondRange(
                $this->evaluateExpression($scan['range'][0], $data),
                $this->evaluateExpression($scan['range'][1], $data)
            );
        }

        if (isset($scan['arithmetic'])) {
            [$op, $left, $right] = $scan['arithmetic'];
            $leftVal = $this->evaluateExpression($left, $data);
            $rightVal = $this->evaluateExpression($right, $data);

            // Array merge for +
            if ($op === '+' && is_array($leftVal) && is_array($rightVal)) {
                return array_merge($leftVal, $rightVal);
            }

            return $this->applyMathOp(
                $op,
                is_numeric($leftVal) ? $leftVal : ($leftVal ?? 0),
                is_numeric($rightVal) ? $rightVal : ($rightVal ?? 0)
            );
        }

        // Fallback parenthesized expression (after operators)
        if (isset($scan['arithmeticParen'])) {
            return $this->evaluateExpression($scan['arithmeticParen'], $data);
        }

        return self::NOT_MATCHED;
    }

    /**
     * Integers from $start to $end inclusive, counting down when $start is
     * greater than $end. Backs both `range()` and `a..b`.
     *
     * @param mixed $start First value.
     * @param mixed $end Last value, included.
     * @param mixed $step Distance between values; its sign is ignored.
     * @return array<int, int> The values, or [] for a non-numeric bound or a zero step.
     */
    private static function frondRange(mixed $start, mixed $end, mixed $step = 1): array
    {
        if (!is_numeric($start) || !is_numeric($end) || !is_numeric($step) || (int)$step === 0) {
            return [];
        }
        $step = abs((int)$step);
        // PHP's range() throws when the step is wider than the span; the other frameworks yield [start].
        if ($step > abs((int)$end - (int)$start)) {
            return [(int)$start];
        }
        return range((int)$start, (int)$end, $step);
    }

    /**
     * Position of a top-level `..` (not part of `...`), outside quotes and brackets.
     *
     * @param string $expr Expression to scan.
     * @return int|false Byte offset of the operator, or false when absent.
     */
    private function findRangeOp(string $expr): int|false
    {
        $position = $this->findOutsideQuotes($expr, '..');
        while ($position !== false) {
            $partOfEllipsis = str_starts_with(substr($expr, $position), '...')
                || ($position > 0 && $expr[$position - 1] === '.');
            if ($position > 0 && !$partOfEllipsis) {
                // `1..4|join(",")` pipes the whole range, so leave it to the filter step.
                return count($this->splitFilters(substr($expr, $position + 2))) > 1 ? false : $position;
            }
            $next = $this->findOutsideQuotes(substr($expr, $position + 2), '..');
            $position = $next === false ? false : $position + 2 + $next;
        }
        return false;
    }

    /** Apply a single math operator to two numeric operands. */
    private function applyMathOp(string $op, mixed $l, mixed $r): int|float
    {
        return match($op) {
            '+'  => $l + $r,
            '-'  => $l - $r,
            '*'  => $l * $r,
            '/'  => $r != 0 ? $l / $r : 0,
            '//' => $r != 0 ? intdiv((int)$l, (int)$r) : 0,
            '%'  => $r != 0 ? $l % $r : 0,
            '**' => $l ** $r,
        };
    }

    /* ── helper: collection literals ── */

    private function evaluateCollectionLiteral(string $expr, array &$data): mixed
    {
        if (str_starts_with($expr, '[') && str_ends_with($expr, ']')) {
            return $this->parseArrayLiteral(substr($expr, 1, -1), $data);
        }
        if (str_starts_with($expr, '{') && str_ends_with($expr, '}')) {
            return $this->parseDictLiteral(substr($expr, 1, -1), $data);
        }
        return self::NOT_MATCHED;
    }

    /* ── helper: function / macro calls ── */

    private function evaluateFunctionCall(string $expr, array &$data): mixed
    {
        if (!preg_match(self::RE_FUNC_CALL, $expr, $m)) {
            return self::NOT_MATCHED;
        }

        $funcName = $m[1];
        $argsStr = $m[2] ?? '';

        // A macro wins over the dotted-object path. {% import "f" as m %} registers
        // its macros under the literal key "m.greet", so {{ m.greet(...) }} resolves
        // here instead of being sent off to look for an object named "m". Checked
        // before the dotted branch for that reason; a dotted name that is NOT a
        // registered macro still falls through to evaluateDottedCall unchanged.
        if (isset($this->macros[$funcName])) {
            return $this->callMacro($funcName, $argsStr, $data);
        }

        // Dotted function name: resolve object, then call method
        if (str_contains($funcName, '.')) {
            return $this->evaluateDottedCall($funcName, $argsStr, $data);
        }

        $callable = $this->contextFunction($funcName, $data);
        if ($callable !== null) {
            $args = trim($argsStr) !== '' ? $this->parseFilterArgs($argsStr, $data) : [];
            return $callable(...$args);
        }

        if ($funcName === 'range') {
            $args = $this->parseArgs($argsStr, $data);
            if (count($args) >= 2) {
                return self::frondRange($args[0], $args[1], $args[2] ?? 1);
            }
        }

        return self::NOT_MATCHED;
    }

    /** Resolve a dotted method call like user.t("key"). */
    private function evaluateDottedCall(string $funcName, string $argsStr, array &$data): mixed
    {
        $lastDot = strrpos($funcName, '.');
        $objPath = substr($funcName, 0, $lastDot);
        $methodName = substr($funcName, $lastDot + 1);
        $obj = $this->resolveVariable($objPath, $data);
        $args = trim($argsStr) !== '' ? $this->parseFilterArgs($argsStr, $data) : [];

        // Only invoke a value that is a real Closure placed in the context by
        // the application. A plain STRING from data must never be treated as a
        // callable function name (F6/ADR-0077): is_callable('shell_exec') is
        // true, so the old is_callable check let template data name any PHP
        // function to run. A Closure cannot be forged from request data.
        if (is_array($obj) && isset($obj[$methodName]) && $obj[$methodName] instanceof \Closure) {
            return ($obj[$methodName])(...$args);
        }
        if (is_object($obj) && method_exists($obj, $methodName)) {
            return $obj->$methodName(...$args);
        }
        return '';
    }

    private function evaluateExpressionSafe(string $expr, array &$data): mixed
    {
        try {
            $val = $this->evaluateExpression($expr, $data);
            // Check if the variable was actually defined
            $varName = trim($expr);
            if (!str_contains($varName, ' ') && !str_contains($varName, '"') && !str_contains($varName, "'")) {
                $parts = explode('.', $varName);
                $root = $parts[0];
                if (str_contains($root, '[')) {
                    $root = substr($root, 0, strpos($root, '['));
                }
                if (!array_key_exists($root, $data)) {
                    return null;
                }
            }
            return $val;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Whether a context value may be invoked as a template function.
     *
     * Only an object the application placed in the context qualifies: a
     * Closure, an addGlobal wrapper, or any other invokable object. A string
     * or an array never does, even when PHP's is_callable() accepts it
     * ('shell_exec', 'Class::method', ['Class', 'method']): render data is
     * often built from request input, and a query string can supply both
     * shapes, so treating them as callables let a visitor name any PHP
     * function or static method to run (same rule as evaluateDottedCall).
     */
    private static function isContextCallable(mixed $value): bool
    {
        return is_object($value) && is_callable($value);
    }

    /**
     * What `name(...)` calls: the callable the render data carries, else the one
     * registered with addGlobal, else null.
     *
     * A render-data value that cannot be called must not hide a helper of the same
     * name: request parameters merged into the data would switch the helper off.
     */
    private function contextFunction(string $name, array $data): ?callable
    {
        $value = $data[$name] ?? null;
        return self::isContextCallable($value) ? $value : $this->registeredGlobalCallable($name);
    }

    /**
     * The callable registered as a global under $name, looked up in the same
     * order withGlobals() layers them (this instance, then class, then
     * built-in), or null when that layer holds no callable object.
     */
    private function registeredGlobalCallable(string $name): ?callable
    {
        foreach ([$this->globals, self::$classGlobals, $this->builtinGlobals] as $layer) {
            if (array_key_exists($name, $layer)) {
                return self::isContextCallable($layer[$name]) ? $layer[$name] : null;
            }
        }
        return null;
    }

    /**
     * Wrap a bare zero-parameter Closure so a bare reference to it auto-calls
     * (ADR-0085). Anything else — a value, or a Closure that declares
     * parameters — is returned unchanged, matching Node, which only auto-calls
     * plain functions (never a callable string or an ``__invoke`` object).
     */
    private static function wrapGlobal(mixed $value): mixed
    {
        if ($value instanceof \Closure
            && (new \ReflectionFunction($value))->getNumberOfParameters() === 0) {
            return new FrondAutoGlobal($value);
        }
        return $value;
    }

    private function resolveVariable(string $expr, array &$data): mixed
    {
        $expr = trim($expr);

        // Sandbox check
        if ($this->sandboxed && $this->sandboxVars !== null) {
            $rootName = $expr;
            if (str_contains($rootName, '.')) $rootName = substr($rootName, 0, strpos($rootName, '.'));
            if (str_contains($rootName, '[')) $rootName = substr($rootName, 0, strpos($rootName, '['));
            if ($rootName !== 'loop' && !in_array($rootName, $this->sandboxVars)) {
                return '';
            }
        }

        // Handle dotted paths and bracket access
        // First tokenize the path: split on dots and brackets
        $segments = $this->parseVarPath($expr, $data);
        if (empty($segments)) return '';

        $current = $data;
        foreach ($segments as $seg) {
            // Slice marker from parseVarPath: ['__slice__', start, end]
            if (is_array($seg) && ($seg[0] ?? null) === '__slice__') {
                if (is_array($current)) {
                    $current = array_slice($current, $seg[1] ?? 0, $seg[2] !== null ? ($seg[2] - ($seg[1] ?? 0)) : null);
                } elseif (is_string($current)) {
                    $current = $seg[2] !== null
                        ? substr($current, $seg[1] ?? 0, $seg[2] - ($seg[1] ?? 0))
                        : substr($current, $seg[1] ?? 0);
                } else {
                    return '';
                }
                continue;
            }
            // Check if segment is a method call like name(args)
            if (is_string($seg) && preg_match(self::RE_METHOD_CALL, $seg, $mc)) {
                $methodName = $mc[1];
                $argsStr = $mc[2] ?? '';
                $args = trim($argsStr) !== '' ? $this->parseFilterArgs($argsStr, $data) : [];

                if (is_array($current) && isset($current[$methodName]) && self::isContextCallable($current[$methodName])) {
                    $current = ($current[$methodName])(...$args);
                } elseif (is_object($current) && method_exists($current, $methodName)) {
                    $current = $current->$methodName(...$args);
                } else {
                    return '';
                }
            } elseif (is_array($current)) {
                if (array_key_exists($seg, $current)) {
                    $current = $current[$seg];
                } else {
                    return '';
                }
            } elseif (is_object($current)) {
                if (property_exists($current, $seg)) {
                    $current = $current->$seg;
                } elseif (method_exists($current, $seg)) {
                    $current = $current->$seg();
                } else {
                    return '';
                }
            } else {
                return '';
            }
        }

        // ADR-0085: a bare reference to a zero-argument callable global uses its
        // return value. ``g()`` never reaches here as a wrapper — the
        // function-call path invokes it directly — so each global is called once.
        if ($current instanceof FrondAutoGlobal) {
            return ($current)();
        }
        return $current;
    }

    private function parseVarPath(string $expr, array &$data = []): array
    {
        // Fast path: simple dotted paths (no brackets or parens) can be cached
        if (!str_contains($expr, '[') && !str_contains($expr, '(')) {
            if (isset($this->dottedSplitCache[$expr])) {
                return $this->dottedSplitCache[$expr];
            }
            $this->capMemoCache($this->dottedSplitCache);
            return $this->dottedSplitCache[$expr] = explode('.', $expr);
        }

        $segments = [];
        $len = strlen($expr);
        $pos = 0;
        $current = '';

        while ($pos < $len) {
            $ch = $expr[$pos];

            if ($ch === '(') {
                // Consume everything up to and including the matching ')'
                // respecting quotes so that ')' or '.' inside strings are not
                // mistaken for structural characters.
                $depth = 1;
                $current .= $ch;
                $pos++;
                $inQuote = false;
                $quoteChar = '';
                while ($pos < $len && $depth > 0) {
                    $c = $expr[$pos];
                    if ($inQuote) {
                        if ($c === $quoteChar && ($pos === 0 || $expr[$pos - 1] !== '\\')) {
                            $inQuote = false;
                        }
                    } else {
                        if ($c === '"' || $c === "'") {
                            $inQuote = true;
                            $quoteChar = $c;
                        } elseif ($c === '(') {
                            $depth++;
                        } elseif ($c === ')') {
                            $depth--;
                        }
                    }
                    $current .= $c;
                    $pos++;
                }
            } elseif ($ch === '.') {
                if ($current !== '') {
                    $segments[] = $current;
                    $current = '';
                }
                $pos++;
            } elseif ($ch === '[') {
                if ($current !== '') {
                    $segments[] = $current;
                    $current = '';
                }
                $end = strpos($expr, ']', $pos + 1);
                if ($end === false) break;
                $idx = trim(substr($expr, $pos + 1, $end - $pos - 1));
                // Slice syntax: value[1:5], value[:10], value[start:end]
                $isQuoted = (str_starts_with($idx, '"') && str_ends_with($idx, '"')) ||
                            (str_starts_with($idx, "'") && str_ends_with($idx, "'"));
                if (str_contains($idx, ':') && !$isQuoted) {
                    $sliceParts = explode(':', $idx, 2);
                    $sStart = trim($sliceParts[0]) !== '' ? (int)$this->evaluateExpression(trim($sliceParts[0]), $data) : null;
                    $sEnd = trim($sliceParts[1]) !== '' ? (int)$this->evaluateExpression(trim($sliceParts[1]), $data) : null;
                    // Use a special marker so resolveVariable can apply slicing
                    $segments[] = ['__slice__', $sStart, $sEnd];
                    $pos = $end + 1;
                } elseif ($isQuoted) {
                    // Quoted string literal — strip quotes
                    $idx = substr($idx, 1, -1);
                    $segments[] = $idx;
                    $pos = $end + 1;
                } elseif (is_numeric($idx)) {
                    $idx = (int)$idx;
                    $segments[] = $idx;
                    $pos = $end + 1;
                } else {
                    // Evaluate as an expression (supports e.g. arr[i % 2])
                    $idx = $this->evaluateExpression($idx, $data);
                    $segments[] = $idx;
                    $pos = $end + 1;
                }
            } else {
                $current .= $ch;
                $pos++;
            }
        }

        if ($current !== '') {
            $segments[] = $current;
        }

        return $segments;
    }

    /* ─── operator finders (respect string boundaries) ─── */

    private function findTernary(string $expr): int|false
    {
        $depth = 0;
        $inStr = false;
        $strCh = '';
        $len = strlen($expr);
        for ($i = 0; $i < $len; $i++) {
            $ch = $expr[$i];
            if ($inStr) {
                if ($ch === $strCh && ($i === 0 || $expr[$i-1] !== '\\')) $inStr = false;
                continue;
            }
            if ($ch === '"' || $ch === "'") { $inStr = true; $strCh = $ch; continue; }
            if ($ch === '(' || $ch === '[' || $ch === '{') { $depth++; continue; }
            if ($ch === ')' || $ch === ']' || $ch === '}') { $depth--; continue; }
            if ($ch === '?' && $depth === 0 && $i + 1 < $len && $expr[$i + 1] !== '?') {
                // Make sure it's not ??
                if ($i > 0 && $expr[$i - 1] === '?') continue;
                return $i;
            }
        }
        return false;
    }

    private function findTernaryColon(string $expr): int|false
    {
        $depth = 0;
        $inStr = false;
        $strCh = '';
        $len = strlen($expr);
        for ($i = 0; $i < $len; $i++) {
            $ch = $expr[$i];
            if ($inStr) {
                if ($ch === $strCh && ($i === 0 || $expr[$i-1] !== '\\')) $inStr = false;
                continue;
            }
            if ($ch === '"' || $ch === "'") { $inStr = true; $strCh = $ch; continue; }
            if ($ch === '(' || $ch === '[' || $ch === '{') { $depth++; continue; }
            if ($ch === ')' || $ch === ']' || $ch === '}') { $depth--; continue; }
            if ($ch === ':' && $depth === 0) return $i;
        }
        return false;
    }

    /**
     * Find the first occurrence of $needle that is not inside quotes or parentheses.
     * Returns the index, or false if not found outside quotes.
     */
    private function findOutsideQuotes(string $expr, string $needle): int|false
    {
        // Fast path. This is the hottest function in a render -- profiling the
        // Python twin showed 415,200 calls and 53% of render time for a single
        // 20-row loop template, and the overwhelming majority return "not found"
        // because the needle simply is not in the expression. str_contains is a
        // C-level scan, so bailing here skips the whole PHP character loop.
        // Exact, not a heuristic: a needle absent from the string cannot be
        // present outside quotes either.
        if (!str_contains($expr, $needle)) {
            return false;
        }

        $inQ = null;
        $depth = 0;
        $bracketDepth = 0;
        $len = strlen($expr);
        $nLen = strlen($needle);
        for ($i = 0; $i <= $len - $nLen; $i++) {
            $ch = $expr[$i];
            if (($ch === '"' || $ch === "'") && $depth === 0 && $bracketDepth === 0) {
                if ($inQ === null) {
                    $inQ = $ch;
                } elseif ($ch === $inQ) {
                    $inQ = null;
                }
                continue;
            }
            if ($inQ !== null) continue;
            if ($ch === '(') { $depth++; }
            elseif ($ch === ')') { $depth--; }
            if ($ch === '[') { $bracketDepth++; }
            elseif ($ch === ']') { $bracketDepth--; }
            if ($depth === 0 && $bracketDepth === 0 && substr($expr, $i, $nLen) === $needle) return $i;
        }
        return false;
    }

    /**
     * Split $expr on $sep only when $sep is outside quotes and parentheses.
     */
    private function splitOutsideQuotes(string $expr, string $sep): array
    {
        $parts = [];
        // Fast path, same reasoning as findOutsideQuotes: no separator anywhere
        // means no split, and str_contains is a C-level scan.
        if (!str_contains($expr, $sep)) {
            return [$expr];
        }

        $currentStart = 0;
        $inQ = null;
        $depth = 0;
        $bracketDepth = 0;
        $len = strlen($expr);
        $sepLen = strlen($sep);
        for ($i = 0; $i <= $len - $sepLen; $i++) {
            $ch = $expr[$i];
            if (($ch === '"' || $ch === "'") && $depth === 0 && $bracketDepth === 0) {
                if ($inQ === null) {
                    $inQ = $ch;
                } elseif ($ch === $inQ) {
                    $inQ = null;
                }
                continue;
            }
            if ($inQ !== null) continue;
            if ($ch === '(') { $depth++; }
            elseif ($ch === ')') { $depth--; }
            if ($ch === '[') { $bracketDepth++; }
            elseif ($ch === ']') { $bracketDepth--; }
            if ($depth === 0 && $bracketDepth === 0 && substr($expr, $i, $sepLen) === $sep) {
                $parts[] = substr($expr, $currentStart, $i - $currentStart);
                $i += $sepLen;
                $currentStart = $i;
                $i--; // compensate for the for-loop increment
                continue;
            }
        }
        $parts[] = substr($expr, $currentStart);
        return $parts;
    }

    private function findLogicalOp(string $expr, string $op): int|false
    {
        // Find last occurrence for left-associativity
        $depth = 0;
        $inStr = false;
        $strCh = '';
        $len = strlen($expr);
        $opLen = strlen($op);
        $lastPos = false;
        for ($i = 0; $i <= $len - $opLen; $i++) {
            $ch = $expr[$i];
            if ($inStr) {
                if ($ch === $strCh && ($i === 0 || $expr[$i-1] !== '\\')) $inStr = false;
                continue;
            }
            if ($ch === '"' || $ch === "'") { $inStr = true; $strCh = $ch; continue; }
            if ($ch === '(' || $ch === '[' || $ch === '{') { $depth++; continue; }
            if ($ch === ')' || $ch === ']' || $ch === '}') { $depth--; continue; }
            if ($depth === 0 && substr($expr, $i, $opLen) === $op) {
                $lastPos = $i;
            }
        }
        return $lastPos;
    }

    private function findComparisonOp(string $expr, string $op): int|false
    {
        $depth = 0;
        $inStr = false;
        $strCh = '';
        $len = strlen($expr);
        $opLen = strlen($op);
        for ($i = 0; $i <= $len - $opLen; $i++) {
            $ch = $expr[$i];
            if ($inStr) {
                if ($ch === $strCh && ($i === 0 || $expr[$i-1] !== '\\')) $inStr = false;
                continue;
            }
            if ($ch === '"' || $ch === "'") { $inStr = true; $strCh = $ch; continue; }
            if ($ch === '(' || $ch === '[' || $ch === '{') { $depth++; continue; }
            if ($ch === ')' || $ch === ']' || $ch === '}') { $depth--; continue; }
            if ($depth === 0 && substr($expr, $i, $opLen) === $op) {
                // For < and >, make sure we don't match <= or >= or != already handled
                if ($op === '<' && $i + 1 < $len && $expr[$i + 1] === '=') continue;
                if ($op === '>' && $i + 1 < $len && $expr[$i + 1] === '=') continue;
                if ($op === '!' && $i + 1 < $len && $expr[$i + 1] === '=') continue;
                if (($op === '<' || $op === '>') && $i > 0 && ($expr[$i - 1] === '!' || $expr[$i - 1] === '<' || $expr[$i - 1] === '>')) continue;
                return $i;
            }
        }
        return false;
    }

    private function findMathOp(string $expr, string $op): int|false
    {
        // Every operator but `**` is left-associative, so its split point is the
        // LAST top-level occurrence; `**` is right-associative and takes the FIRST.
        // $additive selects which "is this a real operator" test the scan applies.
        $additive = ($op === '+' || $op === '-');
        return $this->scanTopLevelOp($expr, $op, $additive, $op === '**');
    }

    /**
     * Scan $expr for $op at bracket depth 0 and outside string literals.
     * Validates each candidate with the additive or multiplicative operator
     * test; returns the last valid match (the first when $firstMatch is set),
     * or false when none qualifies. No per-call closure is allocated — this
     * runs on a cache MISS in computeExprScan().
     *
     * @param string $expr Expression to scan.
     * @param string $op Operator to find.
     * @param bool $additive True for `+`/`-`, which may be a unary sign.
     * @param bool $firstMatch Return the first valid match instead of the last.
     * @return int|false Byte offset of the operator, or false when absent.
     */
    private function scanTopLevelOp(string $expr, string $op, bool $additive, bool $firstMatch = false): int|false
    {
        $depth = 0;
        $inStr = false;
        $strCh = '';
        $len = strlen($expr);
        $opLen = strlen($op);
        $found = false;

        for ($i = 0; $i <= $len - $opLen; $i++) {
            $ch = $expr[$i];
            if ($inStr) {
                if ($ch === $strCh && ($i === 0 || $expr[$i - 1] !== '\\')) $inStr = false;
                continue;
            }
            if ($ch === '"' || $ch === "'") { $inStr = true; $strCh = $ch; continue; }
            if ($ch === '(' || $ch === '[' || $ch === '{') { $depth++; continue; }
            if ($ch === ')' || $ch === ']' || $ch === '}') { $depth--; continue; }
            if ($depth !== 0 || substr($expr, $i, $opLen) !== $op) {
                continue;
            }
            $valid = $additive
                ? $this->isBinaryAdditiveOp($expr, $i)
                : $this->isSingleCharMultiplicativeOp($expr, $op, $i);
            if ($valid) {
                if ($firstMatch) {
                    return $i;
                }
                $found = $i;
            }
        }

        return $found;
    }

    /**
     * A +/- at $i is a binary operator only when the text before it ends in an
     * operand (a name, number, closing bracket or quote); otherwise it is a
     * sign, as in `-5`, `(-5)`, `f(a, -5)` or `n * -1`.
     *
     * @param string $expr Expression being scanned.
     * @param int $i Byte offset of the operator.
     * @return bool True when the operator is binary.
     */
    private function isBinaryAdditiveOp(string $expr, int $i): bool
    {
        $prev = rtrim(substr($expr, 0, $i));
        if ($prev === '') {
            return false;
        }
        $last = $prev[strlen($prev) - 1];
        return ctype_alnum($last) || str_contains('_)]\'"', $last);
    }

    /** A single-char `/` or `*` at $i is itself, not part of `//` (floor div) or `**` (power). */
    private function isSingleCharMultiplicativeOp(string $expr, string $op, int $i): bool
    {
        $len = strlen($expr);
        $twin = ($op === '/') ? '/' : (($op === '*') ? '*' : '');
        if ($twin === '') {
            return true;
        }
        if ($i + 1 < $len && $expr[$i + 1] === $twin) {
            return false;
        }
        if ($i > 0 && $expr[$i - 1] === $twin) {
            return false;
        }
        return true;
    }

    private function findMatchingParen(string $expr, int $start): int|false
    {
        $depth = 0;
        $len = strlen($expr);
        $open = $expr[$start];
        $close = match($open) { '(' => ')', '[' => ']', '{' => '}', default => ')' };
        for ($i = $start; $i < $len; $i++) {
            if ($expr[$i] === $open) $depth++;
            if ($expr[$i] === $close) {
                $depth--;
                if ($depth === 0) return $i;
            }
        }
        return false;
    }

    /* ─── filter splitting (respects strings, parens, brackets) ─── */

    private function splitFilters(string $expr): array
    {
        $parts = [];
        $current = '';
        $depth = 0;
        $inStr = false;
        $strCh = '';
        $len = strlen($expr);

        for ($i = 0; $i < $len; $i++) {
            $ch = $expr[$i];

            if ($inStr) {
                $current .= $ch;
                if ($ch === $strCh && ($i === 0 || $expr[$i-1] !== '\\')) $inStr = false;
                continue;
            }

            if ($ch === '"' || $ch === "'") {
                $inStr = true;
                $strCh = $ch;
                $current .= $ch;
                continue;
            }

            if ($ch === '(' || $ch === '[' || $ch === '{') { $depth++; $current .= $ch; continue; }
            if ($ch === ')' || $ch === ']' || $ch === '}') { $depth--; $current .= $ch; continue; }

            if ($ch === '|' && $depth === 0) {
                $parts[] = $current;
                $current = '';
                continue;
            }

            $current .= $ch;
        }

        if ($current !== '') $parts[] = $current;
        return $parts;
    }

    /* ─── filter application ─── */

    private function applyFilter(string $filterExpr, mixed $value, array &$data): mixed
    {
        // Parse filter name and args
        $filterExpr = trim($filterExpr);

        // Check for filter(args)
        $filterName = $filterExpr;
        $args = [];

        if (preg_match(self::RE_FILTER_WITH_ARGS, $filterExpr, $m)) {
            $filterName = $m[1];
            $args = $this->parseFilterArgs($m[2], $data);
        }

        // Sandbox check — a blocked filter is silently SKIPPED: the value passes
        // through unchanged (parity with the Python master + Ruby + Node). It used
        // to return '' (fail-closed); that diverged from the other three. Both are
        // secure (the blocked filter's code never runs); we converge on the master.
        if ($this->sandboxed && $this->sandboxFilters !== null && !in_array($filterName, $this->sandboxFilters)) {
            return $value;
        }

        // Inline common no-arg filters — avoid closure dispatch overhead
        if (empty($args)) {
            switch ($filterName) {
                case 'upper':      return strtoupper((string)$value);
                case 'lower':      return strtolower((string)$value);
                case 'length':     return is_array($value) ? count($value) : (is_string($value) ? Str::length($value) : 0);
                case 'trim':       return trim((string)$value);
                case 'ltrim':      return ltrim((string)$value);
                case 'rtrim':      return rtrim((string)$value);
                case 'capitalize': return ucfirst(strtolower((string)$value));
                case 'title':      return Str::titleCase((string)$value);
                case 'string':     return (string)$value;
                case 'int':        return (int)$value;
                case 'float':      return (float)$value;
                case 'abs':        return abs(is_numeric($value) ? $value : 0);
                case 'escape':
                case 'e':          return self::escapeStrategy($value, $args[0] ?? 'html');
                case 'striptags':  return strip_tags((string)$value);
                case 'nl2br':      return new SafeString(nl2br(htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')));
                case 'keys':       return is_array($value) ? array_keys($value) : [];
                case 'values':     return is_array($value) ? array_values($value) : [];
                case 'raw':
                case 'safe':       return new SafeString($this->valueToString($value));
                // Fall through to generic dispatch for other filters
            }
        }

        if (isset($this->filters[$filterName])) {
            $fn = $this->filters[$filterName];
            return $fn($value, ...$args);
        }

        // The filter name may include a trailing comparison operator,
        // e.g. "length != 1".  Extract the real filter name and the
        // comparison suffix, apply the filter, then evaluate the comparison.
        if (preg_match(self::RE_FILTER_COMPARISON, $filterName, $m2)) {
            $realFilter = $m2[1];
            $op = $m2[2];
            $rightExpr = trim($m2[3]);
            if (isset($this->filters[$realFilter])) {
                $value = ($this->filters[$realFilter])($value, ...$args);
            }
            $right = $this->evaluateExpression($rightExpr, $data);
            return match ($op) {
                '!=' => $value != $right,
                '==' => $value == $right,
                '>=' => $value >= $right,
                '<=' => $value <= $right,
                '>'  => $value > $right,
                '<'  => $value < $right,
                default => false,
            };
        }

        return $value;
    }

    private function parseFilterArgs(string $argsStr, array &$data): array
    {
        $args = [];
        $parts = $this->splitArgs($argsStr);
        foreach ($parts as $part) {
            $part = trim($part);
            $args[] = $this->evaluateExpression($part, $data);
        }
        return $args;
    }

    private function splitArgs(string $str): array
    {
        $parts = [];
        $current = '';
        $depth = 0;
        $inStr = false;
        $strCh = '';

        for ($i = 0; $i < strlen($str); $i++) {
            $ch = $str[$i];
            if ($inStr) {
                $current .= $ch;
                if ($ch === $strCh && ($i === 0 || $str[$i-1] !== '\\')) $inStr = false;
                continue;
            }
            if ($ch === '"' || $ch === "'") { $inStr = true; $strCh = $ch; $current .= $ch; continue; }
            if ($ch === '(' || $ch === '[' || $ch === '{') { $depth++; $current .= $ch; continue; }
            if ($ch === ')' || $ch === ']' || $ch === '}') { $depth--; $current .= $ch; continue; }
            if ($ch === ',' && $depth === 0) {
                $parts[] = $current;
                $current = '';
                continue;
            }
            $current .= $ch;
        }
        if ($current !== '') $parts[] = $current;
        return $parts;
    }

    private function parseArgs(string $argsStr, array &$data): array
    {
        return $this->parseFilterArgs($argsStr, $data);
    }

    /**
     * Process backslash escape sequences in a single pass so that
     * \\' does not collapse to ' (it should become \').
     */
    private function processEscapes(string $s): string
    {
        $out = '';
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            if ($s[$i] === '\\' && $i + 1 < $len) {
                $next = $s[$i + 1];
                switch ($next) {
                    case 'n':  $out .= "\n"; $i++; break;
                    case 't':  $out .= "\t"; $i++; break;
                    case '\\': $out .= "\\"; $i++; break;
                    case "'":  $out .= "'";  $i++; break;
                    case '"':  $out .= '"';  $i++; break;
                    default:   $out .= '\\'; break;
                }
            } else {
                $out .= $s[$i];
            }
        }
        return $out;
    }

    /* ─── tests ─── */

    private function isKnownTest(string $name): bool
    {
        // Remove argument parens
        $baseName = $name;
        if (str_contains($baseName, '(')) {
            $baseName = trim(substr($baseName, 0, strpos($baseName, '(')));
        }
        // Also handle "divisible by(n)" as "divisible by"
        if (str_starts_with($baseName, 'divisible')) {
            $baseName = 'divisible by';
        }

        $builtins = ['defined', 'empty', 'even', 'odd', 'divisible by', 'null', 'none',
            'iterable', 'string', 'number', 'boolean'];
        if (in_array($baseName, $builtins)) return true;
        return isset($this->tests[$baseName]);
    }

    private function evaluateTest(string $valueExpr, string $testExpr, array &$data): bool
    {
        // Handle "divisible by(n)" or "divisible by (n)"
        if (preg_match(self::RE_DIVISIBLE_BY, $testExpr, $m)) {
            $value = $this->evaluateExpression($valueExpr, $data);
            $divisor = $this->evaluateExpression(trim($m[1]), $data);
            if ($divisor == 0) return false;
            return ((int)$value % (int)$divisor) === 0;
        }

        $value = $this->evaluateExpression($valueExpr, $data);

        switch ($testExpr) {
            case 'defined':
                $parts = $this->parseVarPath(trim($valueExpr), $data);
                if (empty($parts)) return false;
                $current = $data;
                foreach ($parts as $seg) {
                    if (is_array($current) && array_key_exists($seg, $current)) {
                        $current = $current[$seg];
                    } else {
                        return false;
                    }
                }
                return true;
            case 'empty':
                return empty($value);
            case 'even':
                return ((int)$value) % 2 === 0;
            case 'odd':
                return ((int)$value) % 2 !== 0;
            case 'null':
            case 'none':
                return $value === null || $value === '';
            case 'iterable':
                return is_array($value) || is_iterable($value);
            case 'string':
                return is_string($value) || $value instanceof SafeString;
            case 'number':
                return is_int($value) || is_float($value);
            case 'boolean':
                return is_bool($value);
            default:
                if (isset($this->tests[$testExpr])) {
                    return (bool)($this->tests[$testExpr])($value);
                }
                return false;
        }
    }

    private function checkIn(mixed $needle, mixed $haystack): bool
    {
        if (is_array($haystack)) {
            return in_array($needle, $haystack);
        }
        if (is_string($haystack) && is_string($needle)) {
            return str_contains($haystack, $needle);
        }
        return false;
    }

    private function isTruthy(mixed $value): bool
    {
        if ($value === null || $value === '' || $value === false || $value === 0 || $value === 0.0 || $value === '0') return false;
        if (is_array($value) && empty($value)) return false;
        return true;
    }

    /* ─── array / dict literals ─── */

    private function parseArrayLiteral(string $content, array &$data): array
    {
        $content = trim($content);
        if ($content === '') return [];
        $items = $this->splitArgs($content);
        $result = [];
        foreach ($items as $item) {
            $result[] = $this->evaluateExpression(trim($item), $data);
        }
        return $result;
    }

    private function parseDictLiteral(string $content, array &$data): array
    {
        $content = trim($content);
        if ($content === '') return [];
        $pairs = $this->splitArgs($content);
        $result = [];
        foreach ($pairs as $pair) {
            $pair = trim($pair);
            if (preg_match(self::RE_DICT_PAIR, $pair, $m)) {
                // A bare key is a string; a parenthesised key is evaluated: {(name): 1}.
                $key = match (true) {
                    $m[1] !== '' => $m[2],
                    $m[3] !== '' => $m[3],
                    default => (string)$this->evaluateExpression($m[4], $data),
                };
                $val = $this->evaluateExpression(trim($m[5]), $data);
                $result[$key] = $val;
            }
        }
        return $result;
    }

    /* ─── macro calls ─── */

    private function callMacro(string $name, string $argsStr, array &$data): SafeString
    {
        $macro = $this->macros[$name];
        $argValues = $argsStr !== '' ? $this->parseFilterArgs($argsStr, $data) : [];
        $macroData = $data;
        foreach ($macro['args'] as $i => $argName) {
            // Handle default values
            $argName = trim($argName);
            $default = '';
            if (str_contains($argName, '=')) {
                $parts = explode('=', $argName, 2);
                $argName = trim($parts[0]);
                $default = trim($parts[1], " \"'");
            }
            $macroData[$argName] = $argValues[$i] ?? $default;
        }
        // Macro output is already-rendered HTML — mark as raw so auto-escape
        // doesn't double-encode it when the call is used in an expression.
        return new SafeString($this->execute($macro['body'], $macroData));
    }

    /* ─── from import ─── */

    private function executeFromImport(array $node, array &$data): void
    {
        // Confined under the templates dir (TAG-DEC-01): an escape THROWS.
        $file = $this->resolveTemplatePath($node['file']);
        if ($file === null) {
            throw new \RuntimeException("Template not found: {$node['file']}");
        }
        $source = file_get_contents($file);
        $tokens = $this->tokenize($source);
        $pos = 0;
        $ast = $this->parse($tokens, $pos);

        $names = $node['names'];

        // Walk AST for macro definitions
        foreach ($ast as $astNode) {
            if ($astNode['type'] === 'macro' && in_array($astNode['name'], $names)) {
                $this->macros[$astNode['name']] = $astNode;
            }
        }
    }

    /**
     * Loads every macro in a file under an alias namespace: {% import "f" as m %}.
     *
     * Macros are registered in the SAME registry as {% from %} import, but under the
     * dotted key "alias.name", so {{ m.greet("Andre") }} resolves through the normal
     * macro path (evaluateFunctionCall checks the registry before the dotted-object
     * branch) and reuses callMacro -- identical argument binding, default handling and
     * raw-output marking as every other macro call. The two import forms therefore
     * render identically, which is the contract Python locks too.
     *
     * @param array $node The import_as AST node (file + alias).
     * @param array $data The render context (unused; macros live in the registry).
     * @return void
     * @throws \RuntimeException When the imported template file does not exist.
     */
    private function executeImportAs(array $node, array &$data): void
    {
        // Confined under the templates dir (TAG-DEC-01): an escape THROWS.
        $file = $this->resolveTemplatePath($node['file']);
        if ($file === null) {
            throw new \RuntimeException("Template not found: {$node['file']}");
        }
        $source = file_get_contents($file);
        $tokens = $this->tokenize($source);
        $pos = 0;
        $ast = $this->parse($tokens, $pos);

        $alias = $node['alias'];
        foreach ($ast as $astNode) {
            if ($astNode['type'] === 'macro') {
                $this->macros[$alias . '.' . $astNode['name']] = $astNode;
            }
        }
    }

    /* ───────────────────── built-in filters ───────────────────── */

    /**
     * Translate a strftime format into a PHP date() format string (ADR-0103).
     *
     * The `date` filter is Twig-compatible and natively takes PHP date() letters
     * (`Y-m-d`). This lets a strftime-style format (`%Y-%m-%d`), the spelling the
     * other three Tina4 frameworks grew up on, keep working too: each `%X` code
     * becomes its date() equivalent and every literal alphabetic character is
     * backslash-escaped so date() does not reinterpret it. An unknown `%X` code
     * degrades to the literal letter.
     *
     * @param string $fmt A strftime-style format (one containing `%`).
     * @return string The equivalent PHP date() format.
     */
    public static function strftimeToPhpDate(string $fmt): string
    {
        $map = [
            'Y' => 'Y', 'y' => 'y', 'm' => 'm', 'd' => 'd', 'H' => 'H',
            'M' => 'i', 'S' => 's', 'I' => 'h', 'p' => 'A',
            'B' => 'F', 'b' => 'M', 'A' => 'l', 'a' => 'D',
        ];
        $out = '';
        $n = strlen($fmt);
        for ($i = 0; $i < $n; $i++) {
            $c = $fmt[$i];
            if ($c === '%' && $i + 1 < $n) {
                $code = $fmt[++$i];
                if ($code === '%') {
                    $out .= '%';
                } elseif (isset($map[$code])) {
                    $out .= $map[$code];
                } else {
                    $out .= '\\' . $code;
                }
            } elseif (ctype_alpha($c)) {
                $out .= '\\' . $c;   // literal letter — never a date() code
            } else {
                $out .= $c;
            }
        }
        return $out;
    }

    private function registerBuiltinFilters(): void
    {
        // Text filters
        $this->filters['upper'] = fn($v) => strtoupper((string)$v);
        $this->filters['lower'] = fn($v) => strtolower((string)$v);
        $this->filters['capitalize'] = fn($v) => ucfirst(strtolower((string)$v));
        $this->filters['title'] = fn($v) => Str::titleCase((string)$v);
        $this->filters['trim'] = fn($v) => trim((string)$v);
        $this->filters['ltrim'] = fn($v) => ltrim((string)$v);
        $this->filters['rtrim'] = fn($v) => rtrim((string)$v);
        $this->filters['replace'] = function($v, $from, $to = null) {
            // Twig-style: replace({"old": "new"}) — dict as first arg
            if (is_array($from)) {
                return str_replace(array_keys($from), array_values($from), (string)$v);
            }
            // Positional: replace("old", "new")
            return str_replace($from, $to ?? '', (string)$v);
        };
        $this->filters['striptags'] = fn($v) => strip_tags((string)$v);

        // Encoding
        $this->filters['escape'] = fn($v, ...$a) => self::escapeStrategy($v, $a[0] ?? 'html');
        $this->filters['e'] = $this->filters['escape'];
        $this->filters['raw'] = fn($v) => new SafeString($this->valueToString($v));
        $this->filters['safe'] = $this->filters['raw'];
        // See jsonSafe(): raw-marked on purpose. HTML-escaping JSON produces
        // {&quot;a&quot;:1}, a SyntaxError inside <script>, which is the filter's
        // whole point. jsonSafe() escapes the dangerous characters as \uXXXX
        // instead, so the output is valid JSON, valid JavaScript, and safe in an
        // attribute -- no |raw needed and nothing to escape around.
        $this->filters['json_encode'] = fn($v) => $this->jsonSafe($v);
        $this->filters['json_decode'] = fn($v) => json_decode((string)$v, true);
        $this->filters['base64_encode'] = fn($v) => base64_encode(is_string($v) ? $v : (string)$v);
        $this->filters['base64encode'] = &$this->filters['base64_encode'];
        $this->filters['base64_decode'] = fn($v) => base64_decode((string)$v);
        $this->filters['base64decode'] = &$this->filters['base64_decode'];
        $this->filters['data_uri'] = fn($v) => is_array($v) ? new SafeString('data:' . self::sanitiseMediaType($v['type'] ?? 'application/octet-stream') . ';base64,' . base64_encode($v['content'] ?? '')) : (string)$v;
        $this->filters['url_encode'] = fn($v) => rawurlencode((string)$v);

        // Hashing
        $this->filters['md5'] = fn($v) => md5((string)$v);
        $this->filters['sha256'] = fn($v) => hash('sha256', (string)$v);

        // Numbers
        $this->filters['abs'] = fn($v) => abs(is_numeric($v) ? $v : 0);
        $this->filters['round'] = fn($v, $d = 0) => round((float)$v, (int)$d);
        $this->filters['int'] = fn($v) => (int)$v;
        $this->filters['float'] = fn($v) => (float)$v;
        // Twig signature: number_format(decimals=0, decimalPoint='.', thousandsSep=',')
        // Defaults keep the current output ('1,234.50'); passing the 3rd/4th args
        // enables localized formats, e.g. number_format(2, ',', '.') -> '1.234,50'.
        $this->filters['number_format'] = fn($v, $d = 0, $decimalPoint = '.', $thousandsSep = ',')
            => number_format((float)$v, (int)$d, (string)$decimalPoint, (string)$thousandsSep);

        // Date
        $this->filters['date'] = function($v, $format = 'Y-m-d') {
            // A strftime-style format (any with %) is translated to PHP date()
            // letters so it matches the Python/Ruby/Node spelling (ADR-0103).
            if (strpos((string)$format, '%') !== false) {
                $format = self::strftimeToPhpDate((string)$format);
            }
            if ($v instanceof \DateTimeInterface) {
                return $v->format($format);
            }
            $ts = is_numeric($v) ? (int)$v : strtotime((string)$v);
            if ($ts === false) return (string)$v;
            return date($format, $ts);
        };

        // Arrays
        $this->filters['length'] = fn($v) => is_array($v) ? count($v) : (is_string($v) ? Str::length($v) : 0);
        $this->filters['first'] = function($v) {
            if (is_array($v)) return !empty($v) ? reset($v) : '';
            if (is_string($v)) return $v !== '' ? $v[0] : '';
            return '';
        };
        $this->filters['last'] = function($v) {
            if (is_array($v)) return !empty($v) ? end($v) : '';
            if (is_string($v)) return $v !== '' ? $v[strlen($v) - 1] : '';
            return '';
        };
        $this->filters['reverse'] = function($v) {
            if (is_array($v)) return array_reverse($v);
            if (is_string($v)) return strrev($v);
            return $v;
        };
        $this->filters['sort'] = function($v) {
            if (!is_array($v)) return $v;
            $sorted = array_values($v);
            sort($sorted);
            return $sorted;
        };
        $this->filters['shuffle'] = function($v) {
            if (!is_array($v)) return $v;
            $shuffled = $v;
            shuffle($shuffled);
            return $shuffled;
        };
        $this->filters['unique'] = fn($v) => is_array($v) ? array_values(array_unique($v)) : $v;
        $this->filters['join'] = fn($v, $sep = '') => is_array($v) ? implode($sep, $v) : (string)$v;
        $this->filters['split'] = fn($v, $sep = '') => $sep !== '' ? explode($sep, (string)$v) : str_split((string)$v);
        $this->filters['slice'] = function($v, $start = 0, $end = null) {
            if (is_array($v)) {
                $length = $end === null ? null : $end - $start;
                return array_slice($v, $start, $length);
            }
            if (is_string($v)) {
                $length = $end === null ? null : $end - $start;
                return substr($v, $start, $length ?? (strlen($v) - $start));
            }
            return $v;
        };
        $this->filters['batch'] = function($v, $size) {
            if (!is_array($v)) return $v;
            return array_chunk($v, max(1, (int)$size));
        };
        $this->filters['map'] = function($v, $key) {
            if (!is_array($v)) return $v;
            return array_map(fn($item) => is_array($item) && isset($item[$key]) ? $item[$key] : (is_object($item) && isset($item->$key) ? $item->$key : ''), $v);
        };
        $this->filters['filter'] = function($v) {
            if (!is_array($v)) return $v;
            return array_values(array_filter($v));
        };
        $this->filters['column'] = function($v, $key) {
            if (!is_array($v)) return $v;
            return array_column($v, $key);
        };

        // Dict
        $this->filters['keys'] = fn($v) => is_array($v) ? array_keys($v) : [];
        $this->filters['values'] = fn($v) => is_array($v) ? array_values($v) : [];
        $this->filters['merge'] = fn($v, $other) => is_array($v) && is_array($other) ? array_merge($v, $other) : $v;

        // Utility
        $this->filters['default'] = fn($v, $fallback = '') => ($v === null || $v === '' || $v === false) ? $fallback : $v;
        // dump filter — gated on TINA4_DEBUG=true. Delegates to the shared
        // renderDump() helper so the |dump filter and the dump() global
        // function produce identical output and obey the same gating.
        $this->filters['dump'] = fn($v) => self::renderDump($v);
        $this->filters['string'] = fn($v) => (string)$v;
        $this->filters['truncate'] = function($v, $length = 255) {
            $s = (string)$v;
            if (Str::length($s) <= $length) return $s;
            return Str::substr($s, 0, $length) . '...';
        };
        $this->filters['wordwrap'] = fn($v, $width = 75) => wordwrap((string)$v, (int)$width, "\n", true);
        $this->filters['slug'] = function($v) {
            $s = strtolower((string)$v);
            $s = preg_replace(self::RE_SLUG_STRIP, '-', $s);
            return trim($s, '-');
        };
        $this->filters['nl2br'] = fn($v) => new SafeString(nl2br(htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')));
        $this->filters['format'] = function($v, ...$args) {
            return vsprintf((string)$v, $args);
        };
    }

    /* ───────────────────── built-in tests ───────────────────── */

    private function registerBuiltinTests(): void
    {
        // Tests are handled inline in evaluateTest()
    }

    /* ───────────────────── built-in globals ───────────────────── */

    /**
     * Render a value as a pre-formatted var_dump wrapped in <pre> tags.
     *
     * Gated on TINA4_DEBUG=true. In production (TINA4_DEBUG unset or false)
     * dump output is suppressed entirely to avoid leaking internal state,
     * object shapes, or sensitive values into rendered HTML.
     *
     * Shared by the {{ value|dump }} filter and the {{ dump(value) }} global
     * function so both produce identical output and obey the same gating.
     *
     * Debug output carries the SafeString type so the template engine keeps
     * the escaped HTML markup intact.
     *
     * @param mixed $v Value to dump
     * @return string  <pre>...</pre> in debug mode, empty string in production
     */
    public static function renderDump(mixed $v): SafeString|string
    {
        $debugMode = strtolower(getenv('TINA4_DEBUG') ?: '') === 'true';
        if (!$debugMode) {
            return '';
        }
        ob_start();
        var_dump($v);
        return new SafeString('<pre>' . htmlspecialchars((string)ob_get_clean(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>');
    }

    private function registerBuiltinGlobals(): void
    {
        // Shared JWT generation logic used by both formToken and formTokenValue
        $generateFormJwt = static function (string $descriptor = ''): string {
            $payload = ['type' => 'form', 'nonce' => bin2hex(random_bytes(8))];
            if ($descriptor !== '') {
                if (str_contains($descriptor, '|')) {
                    $parts = explode('|', $descriptor, 2);
                    $payload['context'] = $parts[0];
                    $payload['ref'] = $parts[1];
                } else {
                    $payload['context'] = $descriptor;
                }
            }

            // Bind the token (CSRF-DEC-02, ADR-0119): to the visitor's Tina4
            // session when it has one; otherwise, during a request, to the signed
            // tina4_csrf cookie, so an anonymous form page stores no session;
            // outside a request, to an id the app set, then PHP's native session.
            $sessionId = self::requestSessionId();
            if ($sessionId === '') {
                $secret = Auth::resolveSecret();
                $cookieValue = CsrfCookie::bindValue($secret);
                if ($cookieValue !== null) {
                    $payload[CsrfCookie::BINDING_CLAIM] = CsrfCookie::binding($cookieValue, $secret);
                    return Auth::getToken($payload, null, Auth::tokenLifetimeMinutes());
                }
                $sessionId = self::$formTokenSessionId;
            }
            if ($sessionId === '' && session_status() === PHP_SESSION_ACTIVE) {
                $sessionId = session_id();
                // The token is now bound to this native session, so the session
                // must outlive the request even when $_SESSION stays empty, or
                // the form's post arrives under a different id and is refused.
                Router::keepNativeSession();
            }
            if ($sessionId !== '') {
                $payload['session_id'] = $sessionId;
            }

            // Sign via Auth's own fail-closed secret resolution: a null secret
            // makes Auth resolve TINA4_SECRET (blank when unset — NO built-in
            // default, and never a mutation of the process env). The lifetime is
            // the one rule every token uses: TINA4_TOKEN_EXPIRES_IN, then
            // TINA4_TOKEN_LIMIT, then 60 minutes (a bad value falls back to 60).
            return Auth::getToken($payload, null, Auth::tokenLifetimeMinutes());
        };

        // formToken / form_token — returns full <input> element
        $formTokenFn = static function (string $descriptor = '') use ($generateFormJwt): SafeString {
            $token = $generateFormJwt($descriptor);
            return new SafeString('<input type="hidden" name="formToken" value="' . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '">');
        };

        // formTokenValue / form_token_value — returns just the raw JWT string
        $formTokenValueFn = static function (string $descriptor = '') use ($generateFormJwt): string {
            return $generateFormJwt($descriptor);
        };

        $this->builtinGlobals['formToken'] = $formTokenFn;
        $this->builtinGlobals['form_token'] = $formTokenFn;
        $this->builtinGlobals['formTokenValue'] = $formTokenValueFn;
        $this->builtinGlobals['form_token_value'] = $formTokenValueFn;

        // Debug helper: {{ dump(x) }} — gated on TINA4_DEBUG=true.
        // Both this global and the |dump filter call self::renderDump()
        // which returns an empty string in production.
        $this->builtinGlobals['dump'] = static fn($v = null) => self::renderDump($v);

        // CSP nonce (ADR-0088): {{ csp_nonce() }} returns the current response's
        // nonce so a template can serve an inline <style>/<script> under the
        // strict default Content-Security-Policy — <style nonce="{{ csp_nonce() }}">.
        // The value matches the 'nonce-X' the security middleware puts in the
        // Content-Security-Policy header (both read the request-scoped Tina4\Csp).
        $this->builtinGlobals['csp_nonce'] = static fn(): string => Csp::currentCspNonce();

        // Also register as filters so {{ "" | formToken }} and {{ "" | form_token }} work
        $this->filters['formToken'] = fn($v) => $formTokenFn((string)($v ?: ''));
        $this->filters['form_token'] = fn($v) => $formTokenFn((string)($v ?: ''));
        $this->filters['formTokenValue'] = fn($v) => $formTokenValueFn((string)($v ?: ''));
        $this->filters['form_token_value'] = fn($v) => $formTokenValueFn((string)($v ?: ''));

        // Same serializer as json_encode -- the three names are one behaviour.
        $this->filters['to_json'] = fn($v) => $this->jsonSafe($v);
        $this->filters['tojson'] = &$this->filters['to_json'];

        // Escape for safe embedding in JavaScript strings (marked raw to bypass auto-escaping)
        $this->filters['js_escape'] = fn($v) => new SafeString(self::jsEscape($v));
    }
}
