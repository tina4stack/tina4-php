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
 */

namespace Tina4;

use Tina4\Database\DatabaseAdapter;

/**
 * Auto-CRUD — discovers ORM models and auto-generates REST endpoints.
 *
 * Generated endpoints:
 *   GET    /api/{table}        — list with pagination, filtering, sorting
 *   GET    /api/{table}/{id}   — get single record
 *   POST   /api/{table}        — create record
 *   PUT    /api/{table}/{id}   — update record
 *   DELETE /api/{table}/{id}   — delete record
 *
 * Writes are secure by default ($public opens them). Reads are public by
 * default (ADR-0094); $secureReads makes the list and get-by-id routes require
 * a token, as ->secure() does, and route lists and Swagger show them secured.
 */
class AutoCrud
{
    /**
     * PAGE-DEC-01: the maximum per-page size the list handler will honour, no
     * matter what a caller asks for via ?limit=/?per_page=. 100 is not an
     * arbitrary pick - it is the SAME row cap ORM::all()/db->fetch() already
     * default to, and the number Node's AutoCrud shares via its own
     * DEFAULT_ROW_CAP constant. Without this a client could request the whole
     * table in one query (?limit=1000000).
     */
    private const MAX_PER_PAGE = 100;

    /**
     * The offset ceiling, 2^53-1: the largest integer every runtime in the
     * family (JavaScript's Number included) holds exactly, inside PostgreSQL's
     * bigint. A bigger offset is clamped to it rather than reaching the driver.
     */
    private const MAX_OFFSET = 9007199254740991;

    /** @var array<string, class-string<ORM>> Registered model classes indexed by table name */
    private array $models = [];
    /** @var array<string, bool> tableName -> public-writes flag (default secure) */
    private array $public = [];
    /** @var array<string, bool> tableName -> secure-reads flag (default public reads) */
    private array $secureReads = [];

    /**
     * @param DatabaseAdapter|null $db The adapter to use. NULL (the default) means
     *     "resolve lazily": the DB is fetched from ORM::database() the first time a
     *     request actually needs it (see {@see db()}), NOT at construction. This is
     *     what lets a generated crud route file LOAD during route discovery without
     *     a database configured - parity with Python/Ruby's register(), whose crud
     *     routes also register without touching the DB until a request arrives.
     */
    public function __construct(
        private ?DatabaseAdapter $db = null,
        private readonly string $prefix = '/api',
    ) {
    }

    /**
     * The DB adapter, resolved lazily. An explicit adapter passed to the
     * constructor wins; otherwise ORM::database() is resolved (and memoised) on
     * first use - which is request time for the handlers, when a DB is bound.
     */
    private function db(): DatabaseAdapter
    {
        return $this->db ??= ORM::database();
    }

    /**
     * Register a model class for auto-CRUD.
     *
     * @param class-string<ORM> $modelClass Fully qualified class name
     * @param bool $public If true, write routes (POST/PUT/DELETE) are OPEN (->noAuth()).
     *                     Default false keeps them secure-by-default (token required).
     * @param bool $secureReads If true, the read routes (GET list and GET by id)
     *                     require a token too, as ->secure() does. Default false
     *                     keeps reads public (ADR-0094).
     * @return $this
     */
    public function register(string $modelClass, bool $public = false, bool $secureReads = false): self
    {
        // Read tableName WITHOUT a DB (the ORM constructor accepts a null adapter),
        // so registration never forces ORM::database() at route-discovery time.
        $instance = new $modelClass();
        $tableName = $instance->tableName;

        if ($tableName === '') {
            throw new \InvalidArgumentException("AutoCrud: Model {$modelClass} has no tableName set.");
        }

        $this->models[$tableName] = $modelClass;
        $this->public[$tableName] = $public;
        $this->secureReads[$tableName] = $secureReads;
        return $this;
    }

    /**
     * Discover model classes from a directory and register them.
     *
     * @param string $modelsDir Directory to scan (e.g., src/models)
     * @param bool $public Open the write routes of every discovered model (see register()).
     * @param bool $secureReads Require a token on the read routes of every discovered model (see register()).
     * @return array<string> List of discovered model class names
     */
    public function discover(string $modelsDir, bool $public = false, bool $secureReads = false): array
    {
        $discovered = [];

        if (!is_dir($modelsDir)) {
            return $discovered;
        }

        $files = glob($modelsDir . '/*.php');
        if ($files === false) {
            return $discovered;
        }

        foreach ($files as $file) {
            require_once $file;

            $className = pathinfo($file, PATHINFO_FILENAME);

            // Check common namespaces
            foreach ([$className, "\\{$className}", "App\\{$className}"] as $fqcn) {
                if (class_exists($fqcn) && is_subclass_of($fqcn, ORM::class)) {
                    $this->register($fqcn, $public, $secureReads);
                    $discovered[] = $fqcn;
                    break;
                }
            }
        }

        return $discovered;
    }

    /**
     * Generate and register all CRUD routes for registered models.
     *
     * @return array<int, array{method: string, path: string, table: string}>
     */
    public function generateRoutes(): array
    {
        $generated = [];

        foreach ($this->models as $tableName => $modelClass) {
            $basePath = $this->prefix . '/' . $tableName;
            $prettyName = str_replace('_', ' ', ucwords($tableName, '_'));
            $example = $this->buildExample($modelClass);
            $isPublic = $this->public[$tableName] ?? false;
            $readsSecure = $this->secureReads[$tableName] ?? false;

            // GET /api/{table} — list. 'model' tags the route so Swagger builds a
            // components.schema from the ORM fields and $refs it (modelList -> array).
            $listRoute = Router::get($basePath, $this->createListHandler($modelClass));
            if ($readsSecure) { $listRoute->secure(); }
            $listRoute->swagger(['summary' => "List all {$prettyName}", 'tags' => [$tableName], 'model' => $modelClass, 'modelList' => true]);
            $generated[] = ['method' => 'GET', 'path' => $basePath, 'table' => $tableName];

            // GET /api/{table}/{id} — get one
            $getRoute = Router::get($basePath . '/{id}', $this->createGetHandler($modelClass));
            if ($readsSecure) { $getRoute->secure(); }
            $getRoute->swagger(['summary' => "Get {$prettyName} by ID", 'tags' => [$tableName], 'model' => $modelClass]);
            $generated[] = ['method' => 'GET', 'path' => $basePath . '/{id}', 'table' => $tableName];

            // POST /api/{table} — create (secure-by-default; ->noAuth() only when opted public)
            $postRoute = Router::post($basePath, $this->createCreateHandler($modelClass));
            if ($isPublic) { $postRoute->noAuth(); }
            $postRoute->swagger(['summary' => "Create {$prettyName}", 'tags' => [$tableName], 'example' => $example, 'model' => $modelClass]);
            $generated[] = ['method' => 'POST', 'path' => $basePath, 'table' => $tableName];

            // PUT /api/{table}/{id} — update
            $putRoute = Router::put($basePath . '/{id}', $this->createUpdateHandler($modelClass));
            if ($isPublic) { $putRoute->noAuth(); }
            $putRoute->swagger(['summary' => "Update {$prettyName}", 'tags' => [$tableName], 'example' => $example, 'model' => $modelClass]);
            $generated[] = ['method' => 'PUT', 'path' => $basePath . '/{id}', 'table' => $tableName];

            // DELETE /api/{table}/{id} — delete
            $deleteRoute = Router::delete($basePath . '/{id}', $this->createDeleteHandler($modelClass));
            if ($isPublic) { $deleteRoute->noAuth(); }
            $deleteRoute->swagger(['summary' => "Delete {$prettyName}", 'tags' => [$tableName]]);
            $generated[] = ['method' => 'DELETE', 'path' => $basePath . '/{id}', 'table' => $tableName];
        }

        return $generated;
    }

    /**
     * Get all registered model classes.
     *
     * @return array<string, class-string<ORM>>
     */
    public function models(): array
    {
        return $this->models;
    }

    /**
     * Clear all registered models (useful for testing).
     */
    public function clear(): void
    {
        $this->models = [];
        $this->secureReads = [];
    }

    /**
     * Create a list handler with pagination, filtering, and sorting.
     */
    private function createListHandler(string $modelClass): \Closure
    {
        return function (Request $request, Response $response) use ($modelClass): Response {
            $db = $this->db(); // lazy: resolved at REQUEST time, not at route discovery
            $model = new $modelClass($db);

            [$limit, $offset] = $this->listPageBounds($request);

            // ADR-0069: filter keys and sort fields resolve against the model's
            // fields; anything else is a 400 before any SQL runs.
            [$filter, $filterError] = $this->listFilter($model, $request, $response);
            if ($filterError !== null) {
                return $filterError;
            }

            [$orderBy, $sortError] = $this->listOrderBy($model, $request, $response);
            if ($sortError !== null) {
                return $sortError;
            }

            [$conditions, $params] = $this->listWhere($model, $filter, $request);

            // Both branches query through $model, which carries the connection
            // this AutoCrud was constructed with - the static find() would
            // resolve the GLOBAL default instead. Only resolved columns and
            // placeholders reach the WHERE.
            if ($conditions !== []) {
                $models = $model->where(implode(' AND ', $conditions), $params, $limit, $offset, null, $orderBy);
            } else {
                $models = $model->all($limit, $offset, null, $orderBy);
            }

            // Dogfood ADR-0064: find()/all() return a ModelCollection that
            // already carries the TRUE total for the filter (the fetch COUNT
            // probe, ignoring limit/offset, respecting soft-delete) and emits the
            // exact seven-key envelope of DatabaseResult::toPaginate() (ADR-0043)
            // - records, total, page, per_page, total_pages, limit, offset. No
            // second COUNT query, no hand-built envelope, no page-2 mismatch.
            return $response->json($models->toPaginate());
        };
    }

    /**
     * Resolve the list route's page window from the query string: the capped
     * per-page size and the derived offset (PAGE-DEC-01).
     *
     * @return array{0: int, 1: int} [limit, offset]
     */
    private function listPageBounds(Request $request): array
    {
        // Accept limit/offset (canonical) or per_page/page (aliases). Cap an
        // oversized ?limit=/?per_page= BEFORE it derives $offset, so the offset
        // lines up with the size actually used (a client can no longer request
        // the whole table in one query).
        // PAGE-DEC-01 completed (3.13.171): the same clamp at the other end.
        // limit/per_page is clamped to [1, MAX_PER_PAGE], so ?limit=0 can no
        // longer bypass the cap (it read the whole table); a non-numeric value
        // falls back to the default 10, as in Python; offset is clamped to
        // [0, MAX_OFFSET], so a negative offset never reaches SQL and a huge one
        // (or one derived from a huge ?page=) is clamped instead of a 500.
        $query = $request->query;
        $limit = max(1, min(self::queryInt($query['limit'] ?? $query['per_page'] ?? null, 10), self::MAX_PER_PAGE));
        if (isset($query['offset'])) {
            $offset = self::queryInt($query['offset'], 0);
        } else {
            // A page <= 1 forces offset 0 - the reference behaviour Python/Ruby/Node match.
            // min() before the cast: a huge page overflows the multiply into a float.
            $page = self::queryInt($query['page'] ?? null, 1);
            $offset = $page > 1 ? (int) min(($page - 1) * $limit, self::MAX_OFFSET) : 0;
        }

        return [$limit, min(max(0, $offset), self::MAX_OFFSET)];
    }

    /**
     * A query-string value as an int: a whole number (optional sign, surrounding
     * spaces) or the default. A numeric string past PHP_INT_MAX saturates, so
     * the offset clamp still sees it as huge rather than as the default.
     */
    private static function queryInt(mixed $value, int $default): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (!is_string($value) || preg_match('/^\s*[+-]?\d+\s*$/', $value) !== 1) {
            return $default;
        }
        return (int) trim($value);
    }

    /**
     * Resolve the ?filter[field]=value map to a column=>value map (ADR-0069).
     * Every key resolves against the model's fields; an unknown field or a
     * non-scalar value yields a 400 Response (second slot) instead of a map.
     *
     * @return array{0: array<string, mixed>, 1: ?Response} [filter, error]
     */
    private function listFilter(ORM $model, Request $request, Response $response): array
    {
        $filter = [];
        if (isset($request->query['filter']) && is_array($request->query['filter'])) {
            foreach ($request->query['filter'] as $key => $value) {
                $column = $model->resolveFieldColumn((string)$key);
                if ($column === null) {
                    return [[], $response->error('UNKNOWN_FIELD', "Unknown filter field '{$key}'", 400)];
                }
                // filter[name][]=x / filter[name][x]=y arrive as arrays -
                // a filter value is one value, never a bound array.
                if (!is_scalar($value)) {
                    return [[], $response->error('INVALID_QUERY_PARAMETER', "Filter value for '{$key}' must be a single value", 400)];
                }
                $filter[$column] = $value;
            }
        }

        return [$filter, null];
    }

    /**
     * Resolve the ?sort= (and the grid's ?sort_dir=) query into an ORDER BY
     * clause (ADR-0069/ADR-0094). An unknown sort field or a non-string sort
     * yields a 400 Response (second slot); no sort yields [null, null].
     *
     * @return array{0: ?string, 1: ?Response} [orderBy, error]
     */
    private function listOrderBy(ORM $model, Request $request, Response $response): array
    {
        if (!isset($request->query['sort'])) {
            return [null, null];
        }
        if (!is_string($request->query['sort'])) {
            return [null, $response->error('INVALID_QUERY_PARAMETER', "Query parameter 'sort' must be a single comma-separated string", 400)];
        }

        [$orderBy, $unknownField] = $this->parseSortParam($model, $request->query['sort']);
        if ($unknownField !== null) {
            return [null, $response->error('UNKNOWN_FIELD', "Unknown sort field '{$unknownField}'", 400)];
        }

        // ADR-0094: honour an explicit ?sort_dir=asc|desc for a single bare
        // ?sort=column (the CRUD grid's spelling). The Mongo-style "-field,field"
        // sort keeps its own inline direction and ignores sort_dir.
        // parseSortParam() already rejected an unknown column above (ADR-0069);
        // this just adds the direction toggle the grid headers need.
        $sortParam = trim($request->query['sort']);
        if ($orderBy !== null && isset($request->query['sort_dir'])
            && $sortParam !== '' && !str_contains($sortParam, ',') && !str_starts_with($sortParam, '-')) {
            $direction = strtolower((string)$request->query['sort_dir']) === 'desc' ? 'DESC' : 'ASC';
            $orderBy = preg_replace('/\s+(?:ASC|DESC)\s*$/i', " {$direction}", $orderBy);
        }

        return [$orderBy, null];
    }

    /**
     * Build the WHERE from the resolved filter columns PLUS an ADR-0094 ?search=
     * clause, so the envelope total reflects both. ?search=term is a case-
     * insensitive LIKE %term% OR'd across the model's declared string columns; a
     * model with no string column simply matches nothing, it never errors.
     *
     * @param array<string, mixed> $filter
     * @return array{0: array<int, string>, 1: array<int, mixed>} [conditions, params]
     */
    private function listWhere(ORM $model, array $filter, Request $request): array
    {
        $conditions = [];
        $params = [];
        foreach ($filter as $column => $value) {
            $conditions[] = "{$column} = ?";
            $params[] = $value;
        }

        $searchTerm = isset($request->query['search']) ? trim((string)$request->query['search']) : '';
        if ($searchTerm !== '') {
            $searchColumns = [];
            foreach ($model->getFieldDefinitions() as $definition) {
                if ($definition['type'] === 'string') {
                    $searchColumns[] = $definition['column'];
                }
            }
            if ($searchColumns !== []) {
                $conditions[] = '(' . implode(' OR ', array_map(static fn (string $column): string => "{$column} LIKE ?", $searchColumns)) . ')';
                foreach ($searchColumns as $ignored) {
                    $params[] = "%{$searchTerm}%";
                }
            }
        }

        return [$conditions, $params];
    }

    /**
     * Create a get-one handler.
     */
    private function createGetHandler(string $modelClass): \Closure
    {
        return function (Request $request, Response $response) use ($modelClass): Response {
            $db = $this->db(); // lazy: resolved at REQUEST time, not at route discovery
            $model = new $modelClass($db);
            if (!$this->loadByRouteId($model, (string)$request->params['id'])) {
                return $response->json(['error' => 'Not Found'], 404);
            }

            return $response->json($model->toDict());
        };
    }

    /**
     * Create a create handler.
     */
    private function createCreateHandler(string $modelClass): \Closure
    {
        return function (Request $request, Response $response) use ($modelClass): Response {
            $db = $this->db(); // lazy: resolved at REQUEST time, not at route discovery
            $rawData = is_array($request->body) ? $request->body : [];
            // CRUD-MASS-ASSIGNMENT: allow-list before the body ever reaches
            // the model (guards is_deleted + strips the PK - see the helper).
            $probe = new $modelClass($db);
            $data = $this->allowListedData($probe, $rawData, true);

            $model = new $modelClass($db, $data);

            // CRUD-VALIDATION-STATUS (CRUD-DEC-01): a consistent 422 with the
            // FIELD errors on invalid input - checked BEFORE save() so an
            // invalid model never reaches the driver, and the error source
            // is the model's OWN validate(), never the adapter's bare
            // error() this handler used to read regardless of whether the
            // DB was ever touched.
            $errors = $model->validate();
            if (!empty($errors)) {
                return $response->json(['error' => 'Validation failed', 'detail' => $errors], 422);
            }

            if ($model->save()) {
                return $response->json($model->toDict(), 201);
            }

            // A genuine driver failure (NOT NULL, duplicate key, missing
            // table, ...) - validate() already proved the model itself is
            // valid, so this really is a save()/DB problem. getError() is
            // save()'s OWN recorded cause (it prefers the real adapter error
            // over a stale/unrelated one), not the bare adapter accessor.
            return $response->json(['error' => 'Failed to create record', 'detail' => $model->getError()], 500);
        };
    }

    /**
     * Create an update handler.
     */
    private function createUpdateHandler(string $modelClass): \Closure
    {
        return function (Request $request, Response $response) use ($modelClass): Response {
            $db = $this->db(); // lazy: resolved at REQUEST time, not at route discovery
            $model = new $modelClass($db);
            if (!$this->loadByRouteId($model, (string)$request->params['id'])) {
                return $response->json(['error' => 'Not Found'], 404);
            }

            $rawData = is_array($request->body) ? $request->body : [];
            // CRUD-MASS-ASSIGNMENT: allow-list - the row is addressed by the
            // URL {id}, never by the body (see the helper).
            $data = $this->allowListedData($model, $rawData, false);
            $model->fill($data);

            // CRUD-VALIDATION-STATUS / CRUD-PUT-NOVALIDATE: validated
            // explicitly (same as create) - 422 with field errors, never a
            // 500. Because load() ran first, an untouched required field
            // keeps the value already in the DB (it was valid when
            // written), so this is naturally a partial-update check: only
            // what the body actually changed is freshly validated.
            $errors = $model->validate();
            if (!empty($errors)) {
                return $response->json(['error' => 'Validation failed', 'detail' => $errors], 422);
            }

            if ($model->save()) {
                return $response->json($model->toDict());
            }

            return $response->json(['error' => 'Failed to update record', 'detail' => $model->getError()], 500);
        };
    }

    /**
     * Load the row a GET/PUT/DELETE /{table}/{id} route addresses.
     *
     * tina4: ADR-0069 - the {id} URL segment is a VALUE bound against the
     * primary-key column, never SQL. (load() takes its string argument as a
     * WHERE fragment, so passing the segment straight through made the path
     * part of the statement and addressed whichever row that fragment matched
     * first.) Same key rule as ORM::findById()/exists(): the first key column.
     */
    private function loadByRouteId(ORM $model, string $id): bool
    {
        $pkColumn = $model->getDbColumn($model->getPrimaryKeys()[0]);
        return $model->load("{$pkColumn} = ?", [$id]);
    }

    /**
     * Allow-list a write body before it reaches fill()/the constructor
     * (CRUD-MASS-ASSIGNMENT, ADR-0069 G1).
     *
     * A key is written only when it resolves to one of the model's fields
     * through ORM::resolveFieldColumn() - the same resolver the list route's
     * filter/sort use: a declared field (by property or by its column), or for
     * a model that declares no fields, one of the table's real columns. Every
     * other key is DROPPED (writes drop, reads 400 - CRUD-DEC-02).
     *
     * Two resolvable keys are still never client-writable: `is_deleted`
     * (soft-delete is mutated only by delete()/restore()), and the primary key
     * - insert() only drops a FALSY client PK (a truthy one can flip save()
     * onto its update() branch, silently overwriting an unrelated existing
     * row), and on a PUT a body PK would move update()'s own WHERE clause off
     * the URL-addressed row. So the PK is stripped on create AND update, except
     * a genuinely natural (single-column, non-auto-increment) key on CREATE,
     * where a caller-chosen key is the documented way to create a row
     * (buildExample() keeps such a key in the sample body).
     *
     * @param array<string, mixed> $data
     */
    private function allowListedData(ORM $probe, array $data, bool $isCreate): array
    {
        $pkProps = $probe->getPrimaryKeys();
        $defs = $probe->getFieldDefinitions();
        $pkColumns = array_map(static fn (string $pk): string => strtolower($probe->getDbColumn($pk)), $pkProps);

        $singlePk = count($pkProps) === 1 ? $pkProps[0] : null;
        $autoIncrement = $singlePk !== null && ($defs[$singlePk]['auto_increment'] ?? false);
        $stripPk = $isCreate ? !($singlePk !== null && !$autoIncrement) : true;

        $allowed = [];
        foreach ($data as $key => $value) {
            $column = $probe->resolveFieldColumn((string)$key);
            if ($column === null) {
                continue;
            }
            $column = strtolower($column);
            if ($column === 'is_deleted') {
                continue;
            }
            if ($stripPk && in_array($column, $pkColumns, true)) {
                continue;
            }
            $allowed[$key] = $value;
        }
        return $allowed;
    }

    /**
     * Create a delete handler.
     */
    private function createDeleteHandler(string $modelClass): \Closure
    {
        return function (Request $request, Response $response) use ($modelClass): Response {
            $db = $this->db(); // lazy: resolved at REQUEST time, not at route discovery
            $model = new $modelClass($db);
            if (!$this->loadByRouteId($model, (string)$request->params['id'])) {
                return $response->json(['error' => 'Not Found'], 404);
            }

            if ($model->delete()) {
                return $response->json(['message' => 'Deleted']);
            }

            return $response->json(['error' => 'Failed to delete record', 'detail' => $db->error()], 500);
        };
    }

    /**
     * Build a sample request body from the ORM model's database columns.
     *
     * Generates an associative array with column names as keys and example
     * values based on column types, suitable for Swagger request body examples.
     *
     * @param class-string<ORM> $modelClass
     * @return array<string, mixed>
     */
    private function buildExample(string $modelClass): array
    {
        $instance = new $modelClass();
        $tableName = $instance->tableName;
        $primaryKey = $instance->primaryKey ?? 'id';
        $example = [];

        try {
            // db() is lazy: during route discovery (no DB) this throws and the
            // catch below yields an empty example - the route still registers.
            $columns = $this->db()->getColumns($tableName);
            foreach ($columns as $col) {
                $name = $col['column_name'] ?? $col['name'] ?? '';
                if ($name === '' || strcasecmp($name, $primaryKey) === 0) {
                    continue; // Skip primary key
                }
                $type = strtolower($col['data_type'] ?? $col['type'] ?? 'text');
                if (str_contains($type, 'int')) {
                    $example[$name] = 0;
                } elseif (str_contains($type, 'float') || str_contains($type, 'double') ||
                          str_contains($type, 'decimal') || str_contains($type, 'numeric') ||
                          str_contains($type, 'real')) {
                    $example[$name] = 0.0;
                } elseif (str_contains($type, 'bool')) {
                    $example[$name] = true;
                } elseif (str_contains($type, 'date') || str_contains($type, 'time')) {
                    $example[$name] = '2024-01-01T00:00:00';
                } else {
                    $example[$name] = 'string';
                }
            }
        } catch (\Throwable $e) {
            // If column introspection fails, return an empty example
        }

        return $example;
    }

    /**
     * Parse a sort parameter into an ORDER BY clause built ONLY from resolved
     * model columns and the literal words ASC / DESC (ADR-0069).
     *
     * Format: "-name,created_at" means "name DESC, created_at ASC"; empty parts
     * are skipped.
     *
     * @return array{0: ?string, 1: ?string} [ORDER BY clause or null, the first field that did not resolve or null]
     */
    private function parseSortParam(ORM $model, string $sort): array
    {
        $clauses = [];

        foreach (explode(',', $sort) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            $direction = 'ASC';
            if (str_starts_with($part, '-')) {
                $direction = 'DESC';
                $part = substr($part, 1);
            }

            $column = $model->resolveFieldColumn($part);
            if ($column === null) {
                return [null, $part];
            }
            $clauses[] = "{$column} {$direction}";
        }

        return [$clauses === [] ? null : implode(', ', $clauses), null];
    }
}
