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
 *
 * MCP (Model Context Protocol) server for AI tool integration.
 *
 * Built-in MCP server for dev tools + developer API for custom MCP servers.
 *
 * Usage (developer):
 *
 *     use Tina4\McpServer;
 *
 *     $mcp = new McpServer("/my-mcp", "My App Tools");
 *
 *     $mcp->registerTool("lookup_invoice", function(string $invoiceNo): array {
 *         return $db->fetchOne("SELECT * FROM invoices WHERE invoice_no = ?", [$invoiceNo]);
 *     }, "Find invoice by number");
 *
 *     $mcp->registerResource("app://schema", function() use ($db) {
 *         return $db->getTables();
 *     }, "Database schema");
 *
 * Built-in dev tools auto-register when TINA4_DEBUG=true and running on localhost.
 */

namespace Tina4;

// ── PHP 8.1+ Attributes ──────────────────────────────────────────

/**
 * Mark a method as an MCP tool.
 *
 * Usage:
 *     #[McpTool("lookup_invoice", "Find invoice by number")]
 *     public function lookupInvoice(string $invoiceNo): array { ... }
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_FUNCTION)]
class McpTool
{
    public function __construct(
        public string $name = '',
        public string $description = ''
    ) {
    }
}

/**
 * Mark a method as an MCP resource.
 *
 * Usage:
 *     #[McpResource("app://tables", "Database tables")]
 *     public function getTables(): array { ... }
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_FUNCTION)]
class McpResource
{
    public function __construct(
        public string $uri = '',
        public string $description = '',
        public string $mimeType = 'application/json'
    ) {
    }
}

// ── JSON-RPC 2.0 Codec ──────────────────────────────────────────

/**
 * Static methods for JSON-RPC 2.0 encode/decode. Zero dependencies.
 */
class McpProtocol
{
    // Standard JSON-RPC 2.0 error codes
    public const PARSE_ERROR = -32700;
    public const INVALID_REQUEST = -32600;
    public const METHOD_NOT_FOUND = -32601;
    public const INVALID_PARAMS = -32602;
    public const INTERNAL_ERROR = -32603;

    /**
     * Encode a successful JSON-RPC 2.0 response. An MCP result is always an
     * object, so an empty one is `{}`, never the `[]` an empty PHP array encodes as.
     *
     * @param mixed $requestId The request's id
     * @param mixed $result    The method's result
     * @return string The JSON-RPC response
     */
    public static function encodeResponse(mixed $requestId, mixed $result): string
    {
        return json_encode([
            'jsonrpc' => '2.0',
            'id' => $requestId,
            'result' => self::objectWhenEmpty($result),
        ], JSON_UNESCAPED_SLASHES);
    }

    /**
     * Turns an empty PHP array into an empty object, for a position the
     * protocol defines as a JSON object; any other value passes through.
     *
     * @param mixed $value The value bound for an object position
     * @return mixed A `\stdClass` for `[]`, else the value unchanged
     */
    public static function objectWhenEmpty(mixed $value): mixed
    {
        return $value === [] ? new \stdClass() : $value;
    }

    /**
     * Encode a JSON-RPC 2.0 error response.
     */
    public static function encodeError(mixed $requestId, int $code, string $message, mixed $data = null): string
    {
        $error = ['code' => $code, 'message' => $message];
        if ($data !== null) {
            $error['data'] = $data;
        }
        return json_encode([
            'jsonrpc' => '2.0',
            'id' => $requestId,
            'error' => $error,
        ], JSON_UNESCAPED_SLASHES);
    }

    /**
     * Encode a JSON-RPC 2.0 notification (no id).
     */
    public static function encodeNotification(string $method, mixed $params = null): string
    {
        $msg = ['jsonrpc' => '2.0', 'method' => $method];
        if ($params !== null) {
            $msg['params'] = self::objectWhenEmpty($params);
        }
        return json_encode($msg, JSON_UNESCAPED_SLASHES);
    }

    /**
     * Decode a JSON-RPC 2.0 request.
     *
     * @param string|array $data Raw JSON string or pre-parsed array
     * @return array{0: string, 1: array, 2: mixed} [method, params, requestId]
     * @throws \ValueError If the message is malformed
     */
    public static function decodeRequest(string|array $data): array
    {
        if (is_string($data)) {
            $msg = json_decode($data, true);
            if ($msg === null && json_last_error() !== JSON_ERROR_NONE) {
                throw new \ValueError('Invalid JSON: ' . json_last_error_msg());
            }
        } else {
            $msg = $data;
        }

        if (!is_array($msg)) {
            throw new \ValueError('Message must be a JSON object');
        }

        if (($msg['jsonrpc'] ?? null) !== '2.0') {
            throw new \ValueError('Missing or invalid jsonrpc version');
        }

        $method = $msg['method'] ?? null;
        if (!$method || !is_string($method)) {
            throw new \ValueError('Missing or invalid method');
        }

        $params = $msg['params'] ?? [];
        $requestId = $msg['id'] ?? null; // null for notifications

        return [$method, $params, $requestId];
    }
}

// ── Schema Extraction ────────────────────────────────────────────

/**
 * Extract JSON Schema from PHP type hints using Reflection.
 */
class McpSchema
{
    /** PHP type name -> JSON Schema type */
    private const TYPE_MAP = [
        'string' => 'string',
        'int' => 'integer',
        'float' => 'number',
        'bool' => 'boolean',
        'array' => 'array',
        'object' => 'object',
    ];

    /**
     * Extract JSON Schema inputSchema from a callable's type hints.
     */
    public static function fromCallable(callable $callable): array
    {
        if ($callable instanceof \Closure) {
            $ref = new \ReflectionFunction($callable);
        } elseif (is_array($callable)) {
            $ref = new \ReflectionMethod($callable[0], $callable[1]);
        } elseif (is_string($callable) && strpos($callable, '::') !== false) {
            $ref = new \ReflectionMethod($callable);
        } elseif (is_string($callable)) {
            $ref = new \ReflectionFunction($callable);
        } else {
            // Invokable object
            $ref = new \ReflectionMethod($callable, '__invoke');
        }

        return self::fromReflection($ref);
    }

    /**
     * Extract JSON Schema from a ReflectionFunctionAbstract.
     */
    public static function fromReflection(\ReflectionFunctionAbstract $ref): array
    {
        $properties = [];
        $required = [];

        foreach ($ref->getParameters() as $param) {
            $name = $param->getName();

            // Skip $this for bound closures (shouldn't appear) and self/static
            if ($name === 'self' || $name === 'this') {
                continue;
            }

            $type = $param->getType();
            $jsonType = 'string'; // default

            if ($type instanceof \ReflectionNamedType) {
                $typeName = $type->getName();
                $jsonType = self::TYPE_MAP[$typeName] ?? 'string';
            }

            $prop = ['type' => $jsonType];

            if ($param->isDefaultValueAvailable()) {
                $prop['default'] = $param->getDefaultValue();
            } else {
                $required[] = $name;
            }

            $properties[$name] = $prop;
        }

        $schema = ['type' => 'object', 'properties' => $properties];
        if (!empty($required)) {
            $schema['required'] = $required;
        }
        return $schema;
    }

    /**
     * The schema as it goes on the wire. A JSON Schema `properties` is always
     * an object, so an empty one (a tool with no parameters) is `{}`, and an
     * empty property schema (any value) is `{}` too; real lists such as
     * `required`, `enum` or an array default stay lists. The stored schema
     * keeps plain arrays, which argument validation reads.
     *
     * @param array $schema A JSON Schema built from arrays
     * @return array The schema with every `properties` map an object
     */
    public static function forWire(array $schema): array
    {
        if (isset($schema['properties']) && is_array($schema['properties'])) {
            $properties = array_map(
                static fn ($property) => is_array($property) ? McpProtocol::objectWhenEmpty(self::forWire($property)) : $property,
                $schema['properties']
            );
            $schema['properties'] = McpProtocol::objectWhenEmpty($properties);
        }
        if (isset($schema['items']) && is_array($schema['items']) && !array_is_list($schema['items'])) {
            $schema['items'] = self::forWire($schema['items']);
        }
        return $schema;
    }
}

// ── MCP Server ───────────────────────────────────────────────────

/**
 * MCP server that registers tools and resources on a given HTTP path.
 */
class McpServer
{
    /** @var McpServer[] Class-level registry of all MCP server instances */
    private static array $instances = [];

    /** @var McpServer|null Default server for decorator helpers */
    private static ?McpServer $defaultServer = null;

    /**
     * Get (or create) the default server used by mcp_tool() / mcp_resource() helpers.
     *
     * First-call side effect: the 24-tool built-in dev toolkit
     * (McpDevTools) is registered on the server so the REST shim and
     * JSON-RPC endpoint both see a populated registry. Without this,
     * /__dev/api/mcp/tools would return an empty list. Registration is
     * idempotent — tool names are hash keys, so re-registering is a no-op.
     * Matches Python's `_get_default_server()`.
     */
    public static function getDefaultServer(): McpServer
    {
        if (self::$defaultServer === null) {
            // VERSION-DEC-01 (feature 130): the built-in dev server's serverInfo
            // must report the SAME version every other surface does, not the
            // constructor's generic '1.0.0' default -- App::$VERSION is the one
            // declared source of truth (health, banner, dashboard already read
            // it). A user's OWN custom `new McpServer($path, $name)` (no third
            // arg) is unaffected -- that default stays '1.0.0' for app authors
            // who have not set their own tool-server version.
            self::$defaultServer = new McpServer('/__dev/mcp', 'Tina4 Dev Tools', App::$VERSION);
            try {
                McpDevTools::register(self::$defaultServer);
            } catch (\Throwable $exc) {
                // Don't let a bad tool module prevent the server from existing —
                // the REST shim should still return an empty list rather than
                // crashing the request.
                error_log('[mcp] dev tool registration failed: ' . $exc->getMessage());
            }
        }
        return self::$defaultServer;
    }

    /**
     * Reset the default server (test helper — forces re-registration on next call).
     */
    public static function resetDefaultServer(): void
    {
        self::$defaultServer = null;
    }

    /**
     * Return the list of registered tools on this server (name + description + schema).
     * Used by the /__dev/api/mcp/tools REST shim.
     */
    public function getToolList(): array
    {
        $tools = [];
        foreach ($this->tools as $t) {
            $tools[] = [
                'name' => $t['name'],
                'description' => $t['description'],
                'schema' => $t['inputSchema'],
            ];
        }
        return $tools;
    }

    /**
     * Invoke a registered tool by name with positional arguments drawn
     * from the `$arguments` associative array (Python-parity). Returns
     * the raw handler result (not wrapped in MCP content).
     *
     * @throws \RuntimeException if the tool is unknown
     */
    public function callTool(string $name, array $arguments = []): mixed
    {
        $tool = $this->tools[$name] ?? null;
        if ($tool === null) {
            throw new \RuntimeException("Unknown tool: {$name}");
        }
        $argumentError = $this->validateArguments($name, $tool, $arguments);
        if ($argumentError !== null) {
            return ['error' => $argumentError];
        }
        $schema = $tool['inputSchema'] ?? ['properties' => []];
        $known = array_keys($schema['properties'] ?? []);
        // Named arguments: a gap in optional params can no longer shift later values.
        $named = array_intersect_key($arguments, array_flip($known));
        return ($tool['handler'])(...$named);
    }

    /**
     * Check `$arguments` against the tool's input schema BEFORE the handler runs,
     * so a wrong call becomes an actionable message instead of a PHP
     * ArgumentCountError / 500. Missing required first, then unknown keys.
     *
     * @return string|null the error message, or null when the call is valid
     */
    private function validateArguments(string $name, array $tool, array $arguments): ?string
    {
        $schema = $tool['inputSchema'] ?? [];
        $takes = implode(', ', array_keys($schema['properties'] ?? []));
        foreach ($schema['required'] ?? [] as $requiredName) {
            if (!array_key_exists($requiredName, $arguments)) {
                return "missing required argument '{$requiredName}' ({$name} takes {$takes})";
            }
        }
        foreach (array_keys($arguments) as $givenName) {
            if (!array_key_exists($givenName, $schema['properties'] ?? [])) {
                return "unknown argument '{$givenName}' ({$name} takes {$takes})";
            }
        }
        return null;
    }

    private string $path;
    private string $name;
    private string $version;
    private array $tools = [];
    private array $resources = [];
    private bool $initialized = false;

    /** Streamable HTTP session ids issued at initialize time -> creation ts. */
    private array $sessions = [];

    /**
     * MCP protocol versions this server speaks, newest first. The 2025-* versions
     * are the Streamable HTTP era; 2024-11-05 is the legacy HTTP+SSE transport.
     */
    public const SUPPORTED_PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];
    public const LATEST_PROTOCOL_VERSION = '2025-06-18';

    public function __construct(string $path, string $name = 'Tina4 MCP', string $version = '1.0.0')
    {
        $this->path = rtrim($path, '/');
        $this->name = $name;
        $this->version = $version;
        self::$instances[] = $this;
    }

    /**
     * Get the server path.
     */
    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * Get the server name.
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Register a tool callable.
     */
    public function registerTool(string $name, callable $handler, string $description = '', ?array $schema = null): void
    {
        if ($schema === null) {
            $schema = McpSchema::fromCallable($handler);
        }

        $this->tools[$name] = [
            'name' => $name,
            'description' => $description,
            'inputSchema' => $schema,
            'handler' => $handler,
        ];
    }

    /**
     * Register a resource URI.
     */
    public function registerResource(string $uri, callable $handler, string $description = '', string $mimeType = 'application/json'): void
    {
        $this->resources[$uri] = [
            'uri' => $uri,
            'name' => $description ?: $uri,
            'description' => $description,
            'mimeType' => $mimeType,
            'handler' => $handler,
        ];
    }

    /**
     * Register tools and resources from an object using PHP 8.1+ attributes.
     *
     * Scans all public methods of $object for #[McpTool] and #[McpResource] attributes.
     */
    public function registerFromAttributes(object $object): void
    {
        $ref = new \ReflectionObject($object);

        foreach ($ref->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            // Check for McpTool attribute
            $toolAttrs = $method->getAttributes(McpTool::class);
            foreach ($toolAttrs as $attr) {
                /** @var McpTool $tool */
                $tool = $attr->newInstance();
                $toolName = $tool->name ?: $method->getName();
                $description = $tool->description;
                $callable = [$object, $method->getName()];
                $this->registerTool($toolName, $callable, $description);
            }

            // Check for McpResource attribute
            $resAttrs = $method->getAttributes(McpResource::class);
            foreach ($resAttrs as $attr) {
                /** @var McpResource $res */
                $res = $attr->newInstance();
                $callable = [$object, $method->getName()];
                $this->registerResource($res->uri, $callable, $res->description, $res->mimeType);
            }
        }
    }

    /**
     * Process an incoming JSON-RPC message and return the response.
     */
    public function handleMessage(string|array $rawData): string
    {
        try {
            [$method, $params, $requestId] = McpProtocol::decodeRequest($rawData);
        } catch (\ValueError $e) {
            return McpProtocol::encodeError(null, McpProtocol::PARSE_ERROR, $e->getMessage());
        }

        $handlers = [
            'initialize' => [$this, 'handleInitialize'],
            'notifications/initialized' => [$this, 'handleInitialized'],
            'tools/list' => [$this, 'handleToolsList'],
            'tools/call' => [$this, 'handleToolsCall'],
            'resources/list' => [$this, 'handleResourcesList'],
            'resources/read' => [$this, 'handleResourcesRead'],
            'ping' => [$this, 'handlePing'],
        ];

        $handler = $handlers[$method] ?? null;

        if ($handler === null) {
            return McpProtocol::encodeError(
                $requestId,
                McpProtocol::METHOD_NOT_FOUND,
                "Method not found: $method"
            );
        }

        try {
            $result = $handler($params);
            if ($requestId === null) {
                return ''; // Notification - no response
            }
            return McpProtocol::encodeResponse($requestId, $result);
        } catch (\Throwable $e) {
            return McpProtocol::encodeError($requestId, McpProtocol::INTERNAL_ERROR, $e->getMessage());
        }
    }

    // ── Session lifecycle + protocol negotiation ──────────────────

    /** Mint a new session id and remember it. Called on `initialize`. */
    public function openSession(): string
    {
        $sid = bin2hex(random_bytes(16));
        $this->sessions[$sid] = time();
        return $sid;
    }

    /** True when `$sessionId` was issued by this server and is still open. */
    public function isValidSession(string $sessionId): bool
    {
        return $sessionId !== '' && isset($this->sessions[$sessionId]);
    }

    /** Forget a session (client DELETE). Returns true when one was removed. */
    public function closeSession(string $sessionId): bool
    {
        if ($sessionId !== '' && isset($this->sessions[$sessionId])) {
            unset($this->sessions[$sessionId]);
            return true;
        }
        return false;
    }

    /**
     * Pick the protocol version to run on. Echo the client's requested version
     * when we support it (proper negotiation), else the newest we speak so an
     * unversioned/old client still connects.
     */
    public function negotiateProtocolVersion(?string $requested): string
    {
        return ($requested !== null && in_array($requested, self::SUPPORTED_PROTOCOL_VERSIONS, true))
            ? $requested
            : self::LATEST_PROTOCOL_VERSION;
    }

    /** Read the JSON-RPC `method` from a raw request without dispatching. */
    private function peekMethod(string|array $rawData): ?string
    {
        $obj = is_array($rawData) ? $rawData : json_decode((string)$rawData, true);
        return is_array($obj) && isset($obj['method']) ? (string)$obj['method'] : null;
    }

    /**
     * Streamable HTTP POST handler (the current transport) — fully synchronous,
     * so it needs no long-lived connection or stream_select loop and works under
     * any PHP SAPI. `initialize` mints a session id (returned in the
     * Mcp-Session-Id response header); a non-initialize request bearing an
     * unknown session id is a 404 (the client re-initializes, per the MCP spec);
     * a notification is 202; else 200 with the JSON-RPC response as
     * application/json (which the spec permits for a POST resolving to a single
     * response).
     *
     * @return array{status:int, headers:array<string,string>, body:string}
     */
    public function dispatchHttp(string|array $rawData, string $sessionId = ''): array
    {
        $isInit = $this->peekMethod($rawData) === 'initialize';
        if (!$isInit && $sessionId !== '' && !$this->isValidSession($sessionId)) {
            return [
                'status' => 404,
                'headers' => [],
                'body' => McpProtocol::encodeError(null, McpProtocol::INVALID_REQUEST, 'session not found'),
            ];
        }
        $body = $this->handleMessage($rawData);
        $headers = [];
        if ($isInit) {
            $headers['Mcp-Session-Id'] = $this->openSession();
        }
        if ($body === '') {
            return ['status' => 202, 'headers' => $headers, 'body' => ''];
        }
        return ['status' => 200, 'headers' => $headers, 'body' => $body];
    }

    /**
     * Put a dispatchHttp() outcome on the response: its headers, its status,
     * and the JSON-RPC text exactly as the server encoded it, as
     * application/json. Never decoded and re-sent: decoding turns an empty
     * object `{}` into a PHP array, which encodes back as `[]`, and a client's
     * "id" beyond 2^53-1 must come back byte for byte under strict JSON (ADR-0050).
     *
     * @param Response $response The request's response
     * @param array{status:int, headers:array<string,string>, body:string} $outcome From dispatchHttp()
     * @return Response The response carrying the reply
     */
    public static function applyHttpOutcome(Response $response, array $outcome): Response
    {
        foreach ($outcome['headers'] as $name => $value) {
            $response->header($name, $value);
        }
        if ($outcome['body'] === '') {
            return $response('', $outcome['status']);
        }
        return $response->binary($outcome['body'], $outcome['status'], 'application/json');
    }

    /**
     * Handle initialize request - negotiate the protocol version and return
     * server capabilities. Echoes the client's requested version when supported,
     * else offers our newest, so a current Streamable HTTP client and a legacy
     * 2024-11-05 client both connect.
     */
    private function handleInitialize(array $params): array
    {
        $this->initialized = true;
        return [
            'protocolVersion' => $this->negotiateProtocolVersion($params['protocolVersion'] ?? null),
            'capabilities' => [
                'tools' => ['listChanged' => false],
                'resources' => ['subscribe' => false, 'listChanged' => false],
            ],
            'serverInfo' => [
                'name' => $this->name,
                'version' => $this->version,
            ],
        ];
    }

    /**
     * Handle initialized notification.
     */
    private function handleInitialized(array $params): array
    {
        return [];
    }

    /**
     * Handle ping.
     */
    private function handlePing(array $params): array
    {
        return [];
    }

    /**
     * Return list of registered tools.
     */
    private function handleToolsList(array $params): array
    {
        $tools = [];
        foreach ($this->tools as $t) {
            $tools[] = [
                'name' => $t['name'],
                'description' => $t['description'],
                'inputSchema' => McpProtocol::objectWhenEmpty(McpSchema::forWire($t['inputSchema'])),
            ];
        }
        return ['tools' => $tools];
    }

    /**
     * Invoke a tool by name.
     */
    private function handleToolsCall(array $params): array
    {
        $toolName = $params['name'] ?? null;
        if (!$toolName) {
            throw new \RuntimeException('Missing tool name');
        }

        $tool = $this->tools[$toolName] ?? null;
        if (!$tool) {
            throw new \RuntimeException("Unknown tool: $toolName");
        }

        $arguments = $params['arguments'] ?? [];
        $argumentError = $this->validateArguments($toolName, $tool, $arguments);
        if ($argumentError !== null) {
            return [
                'content' => [['type' => 'text', 'text' => json_encode(['error' => $argumentError])]],
            ];
        }

        // Call the handler with named arguments
        $result = ($tool['handler'])(...$arguments);

        // Format result as MCP content
        if (is_string($result)) {
            $content = [['type' => 'text', 'text' => $result]];
        } elseif (is_array($result) || is_object($result)) {
            $content = [['type' => 'text', 'text' => json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)]];
        } else {
            $content = [['type' => 'text', 'text' => (string)$result]];
        }

        return ['content' => $content];
    }

    /**
     * Return list of registered resources.
     */
    private function handleResourcesList(array $params): array
    {
        $resources = [];
        foreach ($this->resources as $r) {
            $resources[] = [
                'uri' => $r['uri'],
                'name' => $r['name'],
                'description' => $r['description'],
                'mimeType' => $r['mimeType'],
            ];
        }
        return ['resources' => $resources];
    }

    /**
     * Read a resource by URI.
     */
    private function handleResourcesRead(array $params): array
    {
        $uri = $params['uri'] ?? null;
        if (!$uri) {
            throw new \RuntimeException('Missing resource URI');
        }

        $resource = $this->resources[$uri] ?? null;
        if (!$resource) {
            throw new \RuntimeException("Unknown resource: $uri");
        }

        $result = ($resource['handler'])();

        if (is_string($result)) {
            $text = $result;
        } elseif (is_array($result) || is_object($result)) {
            $text = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        } else {
            $text = (string)$result;
        }

        return [
            'contents' => [[
                'uri' => $uri,
                'mimeType' => $resource['mimeType'],
                'text' => $text,
            ]],
        ];
    }

    /**
     * Register HTTP routes for this MCP server on the Tina4 router.
     *
     * Registers:
     *     POST {path}/message - JSON-RPC message endpoint
     *     GET  {path}/sse     - SSE endpoint for streaming
     */
    public function registerRoutes($router = null): void
    {
        $server = $this;

        $normalize = static fn ($body) => (is_string($body) || is_array($body)) ? $body : (string)$body;
        $session = static fn (Request $request): string => (string)(($request->headers['mcp-session-id'] ?? ''));
        $apply = [self::class, 'applyHttpOutcome'];

        // Streamable HTTP endpoint (current transport) — plain synchronous
        // request/response, no long-lived connection or stream_select needed.
        Router::post($this->path, function (Request $request, Response $response) use ($server, $normalize, $session, $apply) {
            return $apply($response, $server->dispatchHttp($normalize($request->body), $session($request)));
        })->noAuth();

        // Legacy HTTP+SSE message sink — answers JSON-RPC inline (session-lenient;
        // the current transport is POST {path} above). No cross-request push.
        Router::post($this->path . '/message', function (Request $request, Response $response) use ($server, $normalize, $apply) {
            return $apply($response, $server->dispatchHttp($normalize($request->body), ''));
        })->noAuth();

        // Legacy HTTP+SSE handshake — announces the message endpoint. One-shot
        // (no held-open stream), so it works under any SAPI.
        Router::get($this->path . '/sse', function (Request $request, Response $response) use ($server) {
            $basePath = preg_replace('#/sse$#', '', rtrim($request->url ?? ($server->getPath() . '/sse'), '/'));
            // Through the response, never echo (ADR-0050): an echo bypassed
            // the socket under `tina4 serve`, and the null return is a 204.
            return $response->binary("event: endpoint\ndata: {$basePath}/message\n\n", 200, 'text/event-stream')
                ->header('Cache-Control', 'no-cache');
        })->noAuth();
    }

    /**
     * Write/update .claude/settings.json with this MCP server config.
     */
    public function writeClaudeConfig(int $port = 7145): void
    {
        $configDir = '.claude';
        if (!is_dir($configDir)) {
            mkdir($configDir, 0755, true);
        }
        $configFile = $configDir . '/settings.json';

        $config = [];
        if (file_exists($configFile)) {
            $contents = file_get_contents($configFile);
            $decoded = json_decode($contents, true);
            if (is_array($decoded)) {
                $config = $decoded;
            }
        }

        if (!isset($config['mcpServers'])) {
            $config['mcpServers'] = [];
        }

        $serverKey = strtolower(str_replace(' ', '-', $this->name));
        $config['mcpServers'][$serverKey] = [
            'type' => 'http',
            'url' => "http://localhost:{$port}{$this->path}",
        ];

        file_put_contents($configFile, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    /**
     * Informational only — whether the CONFIGURED host looks local.
     *
     * NOT the security gate. This reads TINA4_HOST_NAME (the configured bind
     * address), which on a 0.0.0.0 bind looks "local" while still accepting
     * remote clients. Trust decisions use {@see isRequestAllowed()} with the
     * RAW socket peer instead. Kept for diagnostics / back-compat.
     */
    public static function isLocalhost(): bool
    {
        $host = DotEnv::getEnv('TINA4_HOST_NAME', 'localhost:7145') ?? 'localhost:7145';
        $hostPart = explode(':', $host)[0];
        return in_array($hostPart, ['localhost', '127.0.0.1', '0.0.0.0', '::1', ''], true);
    }

    /**
     * Whether an address is a loopback (in-process / same-host) peer.
     *
     * Operates on the RAW socket peer, never X-Forwarded-For. An empty peer is
     * UNKNOWN and is NOT loopback: a runtime path that failed to pass its peer
     * must fail closed, never open (ADR-0079 s4). The `::ffff:` IPv4-mapped
     * prefix is stripped. NOTE: 0.0.0.0 is a BIND
     * address, never a client address, so it is deliberately NOT loopback.
     *
     * Python master parity: tina4_python.mcp.is_loopback.
     */
    public static function isLoopback(string $ip): bool
    {
        if ($ip === '') {
            return false;
        }
        $ip = strtolower(trim($ip));
        if (str_starts_with($ip, '::ffff:')) {
            $ip = substr($ip, 7);
        }
        return $ip === '::1' || $ip === 'localhost' || str_starts_with($ip, '127.');
    }

    /**
     * Capability gate — whether the MCP subsystem may run at all.
     *
     * Pure capability, host-INDEPENDENT (Python master parity):
     *   - An explicit, non-empty TINA4_MCP wins: truthy → on, falsy → off.
     *   - Otherwise MCP is a capability of any TINA4_DEBUG deployment.
     *
     * This NO LONGER consults the host. A debug box bound to 0.0.0.0 still
     * "has" the capability, but {@see isRequestAllowed()} is what decides
     * whether a given CALLER may use it — loopback always, remote only with
     * an explicit opt-in plus a valid token. Splitting capability from
     * per-request authorisation closes the hole where a 0.0.0.0 bind
     * auto-exposed DB/file tools to remote unauthenticated callers.
     */
    public static function isEnabled(): bool
    {
        $explicit = DotEnv::getEnv('TINA4_MCP');
        if ($explicit !== null && $explicit !== '') {
            return DotEnv::isTruthy($explicit);
        }
        return DotEnv::isTruthy(DotEnv::getEnv('TINA4_DEBUG', 'false'));
    }

    /**
     * Per-request authorisation — whether THIS caller may use MCP.
     *
     * @param string $remoteIp       Raw socket peer (Request::$remoteIp), never X-Forwarded-For.
     * @param bool   $hasValidToken  True when the request carried a token matching TINA4_MCP_TOKEN.
     *
     * Rules (Python master parity, tina4_python.mcp.is_request_allowed):
     *   - Capability off ({@see isEnabled()} false)        → deny.
     *   - Loopback peer                                    → allow.
     *   - Remote peer → only when TINA4_MCP_REMOTE is truthy AND a valid
     *     token was presented. No configured token ⇒ remote can never pass.
     */
    public static function isRequestAllowed(string $remoteIp, bool $hasValidToken = false): bool
    {
        if (!self::isEnabled()) {
            return false;
        }
        if (self::isLoopback($remoteIp)) {
            return true;
        }
        return DotEnv::isTruthy(DotEnv::getEnv('TINA4_MCP_REMOTE')) && $hasValidToken;
    }

    /**
     * Resolve the MCP port from TINA4_MCP_PORT — defaults to base + 2000.
     *
     * @param int $basePort The Tina4 HTTP port (typically 7145)
     */
    public static function resolvePort(int $basePort = 7145): int
    {
        $explicit = DotEnv::getEnv('TINA4_MCP_PORT');
        if ($explicit !== null && $explicit !== '') {
            return (int) $explicit;
        }
        return $basePort + 2000;
    }

    /**
     * Get all registered MCP server instances.
     *
     * @return McpServer[]
     */
    public static function getInstances(): array
    {
        return self::$instances;
    }

    /**
     * Clear the instance registry (for testing).
     */
    public static function clearInstances(): void
    {
        self::$instances = [];
    }
}

// ── Built-in Dev Tools ───────────────────────────────────────────

/**
 * Register all 49 built-in dev tools on an McpServer instance.
 *
 * Security:
 *     - Only active when TINA4_DEBUG=true AND running on localhost
 *     - File operations sandboxed to project directory
 *     - database_execute available on localhost only
 *     - TINA4_MCP_REMOTE=true to enable on remote servers (opt-in)
 */
class McpDevTools
{
    /**
     * Human-readable name for one attached route middleware: a class-name string,
     * `Class::method`, or `Closure@file:line` for an anonymous function.
     */
    public static function describeMiddleware(mixed $middleware): string
    {
        if (is_string($middleware)) {
            return $middleware;
        }
        if (is_array($middleware) && count($middleware) === 2) {
            $owner = is_object($middleware[0]) ? get_class($middleware[0]) : (string) $middleware[0];
            return $owner . '::' . $middleware[1];
        }
        if ($middleware instanceof \Closure) {
            $reflection = new \ReflectionFunction($middleware);
            return 'Closure@' . basename((string) $reflection->getFileName()) . ':' . $reflection->getStartLine();
        }
        return is_object($middleware) ? get_class($middleware) : gettype($middleware);
    }

    /**
     * $path relative to $projectRoot, always with forward slashes.
     *
     * The sandbox joins paths with DIRECTORY_SEPARATOR, so on Windows the
     * relative path came back as `src\routes\x.php`. Every consumer compares it
     * with `/` (the post-write `php -l` check gates on `src/`), so the syntax
     * check silently never ran on Windows and the audit log mixed separators.
     */
    private static function projectRelative(string $projectRoot, string $path): string
    {
        $relative = str_replace($projectRoot . DIRECTORY_SEPARATOR, '', $path);

        return str_replace('\\', '/', $relative);
    }

    /**
     * Does $path, once its symlinks are followed, land outside $projectRoot?
     * The trailing separator on both sides defeats the `/proj` vs `/proj-evil`
     * prefix-match pitfall.
     */
    private static function landsOutside(string $path, string $projectRoot): bool
    {
        $rootReal = realpath($projectRoot);
        if ($rootReal === false) {
            return false; // a root that no longer exists holds nothing to link through
        }
        $real = self::realPathOf($path);
        $rootPrefix = rtrim($rootReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        return $real === false || !str_starts_with($real . DIRECTORY_SEPARATOR, $rootPrefix);
    }

    /**
     * Where $path will land once every symlink in it is followed, including the
     * parts that do not exist yet: a NEW file is created through its deepest
     * existing parent, and a dangling symlink through the place it names. False
     * when that cannot be worked out (a link loop, an unreadable link).
     */
    private static function realPathOf(string $path, int $hops = 0): string|false
    {
        $probe = $path;
        while (!file_exists($probe) && !is_link($probe) && dirname($probe) !== $probe) {
            $probe = dirname($probe);
        }
        $real = realpath($probe);
        if ($real !== false || $hops >= 40) {
            return $real;
        }
        // A dangling symlink. Its target is joined as text, not normalised, so a
        // ".." after a linked component is resolved the way the OS will follow it.
        $target = @readlink($probe);
        if ($target === false) {
            return false;
        }
        $base = str_starts_with($target, DIRECTORY_SEPARATOR) ? $target : dirname($probe) . DIRECTORY_SEPARATOR . $target;
        return self::realPathOf($base . substr($path, strlen($probe)), $hops + 1);
    }

    /**
     * Register all built-in dev tools on the given McpServer.
     */
    public static function register(McpServer $server): void
    {
        $projectRoot = realpath(getcwd()) ?: getcwd();

        // ── Helpers ───────────────────────────────────────────

        // Normalise a relative path safely without requiring intermediate
        // directories to exist. Old impl used realpath() of the parent
        // dir, which returns false when both the file AND its parent
        // are new (e.g. `tests/foo.php` when `tests/` doesn't exist
        // yet). The agent then sees "Path escapes project directory"
        // for a perfectly innocent path. Walk the segments manually,
        // resolve `..` against the segment stack, and reject only if
        // the path actually tries to climb above the project root.
        $safePath = function (string $relPath) use ($projectRoot): string {
            // Strip leading slashes so absolute-looking paths can't
            // escape; the LLM occasionally emits "/src/foo.php" by
            // habit and we want to treat it as project-relative.
            $clean = ltrim($relPath, "/\\");
            $parts = preg_split('#[/\\\\]+#', $clean) ?: [];
            $stack = [];
            foreach ($parts as $part) {
                if ($part === '' || $part === '.') {
                    continue;
                }
                if ($part === '..') {
                    if (empty($stack)) {
                        throw new \RuntimeException("Path escapes project directory: $relPath");
                    }
                    array_pop($stack);
                    continue;
                }
                $stack[] = $part;
            }
            $full = $projectRoot . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $stack);
            // Belt-and-braces against symlink escapes: canonicalise the deepest
            // part of the path that already exists and confirm it is still
            // inside the project root. A symlink in the tree pointing outside
            // would otherwise let a read/write escape the sandbox even though
            // the `..` segment guard above is clean, and a NEW file is created
            // through its existing parent, so that parent is what gets checked.
            // A dangling symlink is judged by where it points.
            if (self::landsOutside($full, $projectRoot)) {
                throw new \RuntimeException("Path escapes project directory: $relPath");
            }
            return $full;
        };

        $redactEnv = function (string $key, string $value): string {
            $sensitive = ['secret', 'password', 'token', 'key', 'credential', 'api_key'];
            foreach ($sensitive as $s) {
                if (stripos($key, $s) !== false) {
                    return '***REDACTED***';
                }
            }
            // A connection URL (TINA4_DATABASE_URL, a cache or queue URL) or a
            // keyword DSN carries its secrets inside the value: userinfo
            // passwords and secret-valued options go through the one rule.
            if (str_contains($value, '://')
                || preg_match('/(?:^|[;&?\s])[A-Za-z0-9_.\-]*(?:password|secret|token|pwd|pass)[A-Za-z0-9_.\-]*\s*=/i', $value)
            ) {
                return \Tina4\DatabaseUrl::redact($value);
            }
            return $value;
        };

        // ── Defensive write helpers (parity with tina4-python) ────────
        //
        // The supervisor occasionally feeds prose ("The plan requires…")
        // as a path, drops bare `routes/foo.php` outside of `src/`, or
        // overwrites a 5KB controller with a 50-byte stub. The four
        // helpers below are the same defensive wrappers used in the
        // Python build: log every action, refuse prose, canonicalise
        // bare top-level dirs into `src/<dir>/`, and back up the prior
        // content before any overwrite. Mirrors:
        //   tina4_python/mcp/tools.py — _agent_log, _looks_like_prose,
        //   _normalize_coder_path, _agent_backup.

        $agentLog = function (string $category, string $message) use ($projectRoot): void {
            try {
                $logDir = $projectRoot . DIRECTORY_SEPARATOR . '.tina4';
                if (!is_dir($logDir)) {
                    @mkdir($logDir, 0755, true);
                }
                $logPath = $logDir . DIRECTORY_SEPARATOR . 'agent.log';
                $ts = gmdate('Y-m-d\TH:i:s\Z');
                @file_put_contents($logPath, "{$ts} [{$category}] {$message}\n", FILE_APPEND);
            } catch (\Throwable $e) {
                // logging must never fail the actual call
            }
            // Mirror to stderr so the supervisor can see it in the live log.
            // v3.13.14 (#119, same class): STDERR isn't defined under cli-server
            // — and a bare `STDERR` in `namespace Tina4` fatals with "Undefined
            // constant Tina4\STDERR" (the `@` does NOT suppress that fatal in
            // PHP 8). Use the php://stderr stream, available in every SAPI.
            $stderr = defined('STDERR') ? \STDERR : @fopen('php://stderr', 'wb');
            if ($stderr) {
                @fwrite($stderr, "  [agent {$category}] {$message}\n");
            }
        };

        // Returns an error string if the path looks like prose rather
        // than a filesystem path, or null when the path is well-formed.
        // PHP closures can return nullable strings via the `?string`
        // return type — no boxing needed.
        $looksLikeProse = function (string $relPath): ?string {
            if ($relPath === '' || trim($relPath) === '') {
                return 'path is empty';
            }
            if (strlen($relPath) > 300) {
                return 'path too long (' . strlen($relPath) . ' chars); use a real filename';
            }
            $badSubstrings = ['`', "\n", "\t", '  ', ' — ', ' (', ' [', '?', '*', '<', '>', '|'];
            foreach ($badSubstrings as $bad) {
                if (strpos($relPath, $bad) !== false) {
                    $rendered = json_encode($bad);
                    return "path contains illegal character sequence {$rendered} — looks like prose, not a filename";
                }
            }
            $segments = explode('/', $relPath);
            foreach ($segments as $seg) {
                if ($seg === '' || $seg === '.' || $seg === '..') {
                    continue;
                }
                if (strlen($seg) > 80) {
                    $preview = substr($seg, 0, 60);
                    return "path segment too long: '{$preview}'… — use a short filename";
                }
                if (!preg_match('/^[A-Za-z0-9._\-]+$/', $seg)) {
                    return "path segment '{$seg}' contains disallowed characters — stick to [A-Za-z0-9._-]";
                }
            }
            return null;
        };

        // Rewrite bare top-level Tina4-conventional directories into
        // their `src/<dir>/` canonical form. Tina4 only auto-discovers
        // under `src/`, so a file at `templates/foo.twig` is dead
        // weight. Logs every rewrite to `.tina4/agent.log` under
        // `write.path_normalized`.
        $normalizeCoderPath = function (string $relPath) use ($agentLog): string {
            $passthroughPrefixes = ['src/', 'migrations/', 'plan/', 'tests/', 'test/', '.tina4/'];
            $passthroughFiles = [
                'app.py', 'app.ts', 'app.rb', 'index.php',
                'composer.json', 'package.json', 'Gemfile',
                'pyproject.toml', 'requirements.txt',
                '.env', '.env.example',
            ];
            foreach ($passthroughPrefixes as $p) {
                if (str_starts_with($relPath, $p)) {
                    return $relPath;
                }
            }
            if (in_array($relPath, $passthroughFiles, true)) {
                return $relPath;
            }
            foreach (['routes', 'orm', 'templates', 'seeds', 'controllers', 'models', 'middleware'] as $d) {
                if (str_starts_with($relPath, $d . '/')) {
                    $rewritten = 'src/' . $relPath;
                    $agentLog('write.path_normalized', "{$relPath} → {$rewritten}");
                    return $rewritten;
                }
            }
            return $relPath;
        };

        // Copy `target` into `.tina4/backups/` with a timestamped name.
        // Returns the relative backup path on success, null on failure.
        $agentBackup = function (string $target) use ($projectRoot, $agentLog): ?string {
            try {
                if (!is_file($target)) {
                    return null;
                }
                $backupDir = $projectRoot . DIRECTORY_SEPARATOR . '.tina4' . DIRECTORY_SEPARATOR . 'backups';
                if (!is_dir($backupDir)) {
                    @mkdir($backupDir, 0755, true);
                }
                $rel = $target;
                $prefix = $projectRoot . DIRECTORY_SEPARATOR;
                if (str_starts_with($target, $prefix)) {
                    $rel = substr($target, strlen($prefix));
                }
                $safe = str_replace(['/', '\\'], '__', $rel);
                $ts = gmdate('Y-m-d\TH-i-s\Z');
                $backupName = "{$safe}.{$ts}.bak";
                $backupPath = $backupDir . DIRECTORY_SEPARATOR . $backupName;
                $bytes = @file_get_contents($target);
                if ($bytes === false) {
                    return null;
                }
                if (@file_put_contents($backupPath, $bytes) === false) {
                    return null;
                }
                return '.tina4/backups/' . $backupName;
            } catch (\Throwable $e) {
                $agentLog('write.backup_failed', "{$target}: " . $e->getMessage());
                return null;
            }
        };

        // Verify a freshly-written PHP file actually parses. Mirrors the
        // Python build's `_verify_python_import()` — catches hallucinated
        // syntax (unclosed braces, missing semicolons in function bodies,
        // bogus `use` statements) BEFORE the next request hits a broken
        // file and the server fataled.  Returns null on success, or the
        // captured "Parse error: …" line on failure.
        //
        // Only checks files under `src/` that end in `.php`. Skips:
        //   - bootstrap.php, index.php, app.php  (framework entry points
        //     that load the whole world — `php -l` of a bootstrap can
        //     succeed even when the file does nothing useful, and they
        //     reference autoload classes that aren't visible to a
        //     standalone lint).
        //   - PHPUnit test files matching `*Test.php` (their parse path
        //     pulls in TestCase which isn't autoloaded in a plain lint).
        // Uses proc_open with a 5s timeout so we capture stdout (where
        // PHP writes the "Parse error: …" line — yes, stdout not stderr).
        $verifyPhpSyntax = function (string $relPath) use ($projectRoot): ?string {
            if (!str_ends_with($relPath, '.php')) {
                return null;
            }
            if (!str_starts_with($relPath, 'src/')) {
                return null;
            }
            $name = basename($relPath);
            // Framework-init files have their own loading patterns —
            // skip them the way Python skips __init__.py / conftest.py.
            if (in_array($name, ['bootstrap.php', 'index.php', 'app.php'], true)) {
                return null;
            }
            if (str_ends_with($name, 'Test.php')) {
                return null;
            }
            $absPath = $projectRoot . DIRECTORY_SEPARATOR . $relPath;
            if (!is_file($absPath)) {
                return null;
            }
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $cmd = ['php', '-l', $absPath];
            $proc = @proc_open($cmd, $descriptors, $pipes, $projectRoot);
            if (!is_resource($proc)) {
                return null; // can't verify — skip silently
            }
            fclose($pipes[0]);
            // Non-blocking reads with a 5s wall clock.
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $stdout = '';
            $stderr = '';
            $deadline = microtime(true) + 5.0;
            while (true) {
                $status = proc_get_status($proc);
                $stdout .= (string) stream_get_contents($pipes[1]);
                $stderr .= (string) stream_get_contents($pipes[2]);
                if (!$status['running']) {
                    break;
                }
                if (microtime(true) > $deadline) {
                    @proc_terminate($proc, 9);
                    fclose($pipes[1]);
                    fclose($pipes[2]);
                    @proc_close($proc);
                    return 'verification subprocess timed out after 5s';
                }
                usleep(20000);
            }
            // Final drain.
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($proc);
            if ($exit === 0) {
                return null;
            }
            // PHP writes the human-readable "Parse error: …" line to
            // STDOUT (the "PHP Parse error: …" line goes to stderr).
            // Pull the first stdout line that starts with "Parse error:"
            // and strip the trailing "Errors parsing …" footer.
            $lines = preg_split('/\r\n|\n|\r/', trim($stdout)) ?: [];
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                if (str_starts_with($line, 'Parse error:') || str_starts_with($line, 'Fatal error:')) {
                    return $line;
                }
            }
            // Fallback to stderr if stdout was empty (older PHP, weird env).
            $errLines = preg_split('/\r\n|\n|\r/', trim($stderr)) ?: [];
            foreach ($errLines as $line) {
                $line = trim($line);
                if ($line !== '' && !str_starts_with($line, 'Errors parsing')) {
                    return $line;
                }
            }
            return "php -l failed (exit {$exit}, no diagnostic output)";
        };

        // ── Database Tools ────────────────────────────────────

        $server->registerTool('database_query', function (string $sql, string $params = '[]') {
            try {
                $db = \Tina4\Database\Database::fromEnv();
            } catch (\Throwable $e) {
                return ['error' => 'No database connection: ' . $e->getMessage()];
            }
            $paramList = json_decode($params, true);
            if (!is_array($paramList)) {
                $paramList = [];
            }
            // Defense-in-depth: this tool is read-only. Strip comments, reject
            // multiple statements, and require a leading SELECT/WITH so it can
            // never mutate data even if reached. (database_execute is the
            // write surface and is gated separately.) Mirrors Python master.
            $cleaned = preg_replace('/--[^\r\n]*/', ' ', $sql);
            $cleaned = preg_replace('#/\*.*?\*/#s', ' ', $cleaned);
            $cleaned = trim(rtrim((string) $cleaned, "; \t\n\r"));
            if (str_contains($cleaned, ';')) {
                return ['error' => 'database_query rejects multiple statements'];
            }
            if (!preg_match('/^(select|with)\b/i', $cleaned)) {
                return ['error' => 'database_query is read-only (SELECT/WITH only)'];
            }
            // BUGFIX: the old call passed `($sql, 10, 0)` — 10 landed in the
            // $params slot (wrong type) and the bound params were dropped.
            // Correct order is ($sql, $params, $limit, $offset).
            try {
                $result = $db->fetch($cleaned, $paramList, 100, 0);
            } catch (\Throwable $e) {
                return ['error' => $e->getMessage()];
            }
            return ['records' => $result ? $result->records : [], 'count' => $result ? $result->count : 0];
        }, 'Execute a read-only SQL query (SELECT)');

        $server->registerTool('database_execute', function (string $sql, string $params = '[]') {
            try {
                $db = \Tina4\Database\Database::fromEnv();
            } catch (\Throwable $e) {
                return ['error' => 'No database connection: ' . $e->getMessage()];
            }
            $paramList = json_decode($params, true) ?: [];
            // execute() now RAISES on a SQL error (FAIL LOUD contract); catch it
            // and return a clean {error} payload instead of letting it throw out
            // of the tool handler.
            try {
                $db->execute($sql, $paramList);
                $db->commit();
            } catch (\Throwable $e) {
                return ['error' => $e->getMessage()];
            }
            // Report the REAL affected-row count from the adapter (was hardcoded
            // 0). Mirrors the Python master returning result.count. The facade
            // exposes affectedRows() from the last write (0 for DDL / an engine
            // whose adapter does not report a count).
            return [
                'success' => true,
                'affected_rows' => method_exists($db, 'affectedRows') ? $db->affectedRows() : 0,
            ];
        }, 'Execute arbitrary SQL (INSERT/UPDATE/DELETE/DDL)');

        $server->registerTool('database_tables', function () {
            try {
                $db = \Tina4\Database\Database::fromEnv();
            } catch (\Throwable $e) {
                return ['error' => 'No database connection: ' . $e->getMessage()];
            }
            // BUGFIX (#164): getDatabase() is not defined on the base Database
            // (only on concrete adapters, where it returns the db-name string).
            // getTables() is the DatabaseAdapter contract that lists tables and
            // matches Python master (db.get_tables()) / Ruby (db.tables) / Node
            // (db.getTables()). The old call fataled on every invocation.
            return $db->getTables();
        }, 'List all database tables');

        $server->registerTool('database_columns', function (string $table) {
            try {
                $db = \Tina4\Database\Database::fromEnv();
            } catch (\Throwable $e) {
                return ['error' => 'No database connection: ' . $e->getMessage()];
            }
            // The table name is interpolated into the SQL — there is no bind
            // slot for an identifier — so constrain it to a safe identifier
            // (optionally schema-qualified) to keep it injection-proof.
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_$]*(\.[A-Za-z_][A-Za-z0-9_$]*)?$/', $table)) {
                return ['error' => 'Invalid table name'];
            }
            // Schema metadata, not the first row of SELECT *: an EMPTY table
            // still reports its columns (name, type, nullable).
            try {
                if (!$db->tableExists($table)) {
                    return ['error' => "table not found: {$table}"];
                }
                return $db->getColumns($table);
            } catch (\Throwable $e) {
                return ['error' => $e->getMessage()];
            }
        }, 'Get column definitions for a table');

        // ── Route Tools ───────────────────────────────────────

        $server->registerTool('route_list', function () {
            $routes = [];
            $reflection = new \ReflectionClass(Router::class);
            $prop = $reflection->getProperty('routes');
            // ReflectionProperty::setAccessible() is deprecated in PHP 8.5
            // (no-op since 8.1 — getValue() handles private properties
            // directly). Drop the call to silence the warning.
            $allRoutes = $prop->getValue();
            foreach ($allRoutes as $method => $methodRoutes) {
                foreach ($methodRoutes as $route) {
                    $routes[] = [
                        'method' => $method,
                        'path' => $route['pattern'] ?? '',
                        // The gate's own rule: reported !noAuth before, so every
                        // public GET read as protected to an AI agent.
                        'auth_required' => Router::routeNeedsToken($route, $method),
                        'middleware' => array_map([self::class, 'describeMiddleware'], $route['middleware'] ?? []),
                    ];
                }
            }
            return $routes;
        }, 'List all registered routes');

        $server->registerTool('route_test', function (string $method, string $path, string $body = '', string $headers = '{}') {
            // Drive the route through the real in-process TestClient (the same
            // client the framework's own tests use — it dispatches through the
            // real Router + auth gate) and return the real response. Mirrors the
            // Python master's route_test(method, path, body, headers) returning
            // {status, body, content_type}. The old stub returned an info string
            // and never dispatched.
            try {
                $client = new \Tina4\TestClient();
                $decoded = json_decode($headers, true);
                $headerDict = is_array($decoded) && $decoded !== [] ? $decoded : null;
                $bodyArg = $body !== '' ? $body : null;
                $method = strtoupper($method);
                $response = match ($method) {
                    'GET'    => $client->get($path, headers: $headerDict),
                    'POST'   => $client->post($path, body: $bodyArg, headers: $headerDict),
                    'PUT'    => $client->put($path, body: $bodyArg, headers: $headerDict),
                    'PATCH'  => $client->patch($path, body: $bodyArg, headers: $headerDict),
                    'DELETE' => $client->delete($path, headers: $headerDict),
                    default  => null,
                };
                if ($response === null) {
                    return ['error' => "Unsupported method: {$method}"];
                }
                return [
                    'status' => $response->status,
                    'body' => $response->text(),
                    'content_type' => $response->contentType,
                ];
            } catch (\Throwable $e) {
                return ['error' => $e->getMessage()];
            }
        }, 'Call a route and return the response');

        $server->registerTool('swagger_spec', function () {
            try {
                return Swagger::generate();
            } catch (\Throwable $e) {
                return ['error' => $e->getMessage()];
            }
        }, 'Return the OpenAPI 3.0.3 JSON spec');

        // ── Template Tools ────────────────────────────────────

        $server->registerTool('template_render', function (string $template, string $data = '{}') {
            try {
                $engine = new Frond('src/templates');
                $ctx = json_decode($data, true) ?: [];
                return $engine->renderString($template, $ctx);
            } catch (\Throwable $e) {
                return ['error' => $e->getMessage()];
            }
        }, 'Render a template string with data');

        // ── File Tools ────────────────────────────────────────

        $server->registerTool('file_read', function (string $path) use ($safePath) {
            $p = $safePath($path);
            if (!file_exists($p)) {
                return "File not found: $path";
            }
            if (!is_file($p)) {
                return "Not a file: $path";
            }
            return file_get_contents($p);
        }, 'Read a project file');

        $server->registerTool('file_write', function (string $path, string $content) use ($safePath, $projectRoot, $looksLikeProse, $normalizeCoderPath, $agentBackup, $agentLog, $verifyPhpSyntax) {
            // 1. Reject prose-as-path BEFORE any normalisation or
            //    resolution — the path-escape guard inside $safePath
            //    only catches `..` climbs, not sentence-as-filename.
            $proseErr = $looksLikeProse($path);
            if ($proseErr !== null) {
                $msg = "Invalid path '{$path}': {$proseErr}";
                $agentLog('write.refused', $msg);
                return ['error' => $msg, 'refused' => true];
            }
            // 2. Canonicalise `routes/foo.php` → `src/routes/foo.php`
            //    so the truncation guard and backup see the same path
            //    the file will actually land at.
            $path = $normalizeCoderPath($path);
            $p = $safePath($path);
            // 3. Compute old/new size + line counts for the truncation
            //    guard and audit log.
            $oldBytes = is_file($p) ? (@file_get_contents($p) ?: '') : '';
            $oldSize = strlen($oldBytes);
            $oldLines = substr_count($oldBytes, "\n");
            $newSize = strlen($content);
            $newLines = substr_count($content, "\n");
            $relPath = self::projectRelative($projectRoot, $p);

            // 4. Truncation guard — refuse suspicious shrinkage on
            //    non-trivial files. Mirrors Python's:
            //      old_size > 200 and (new_size*100) < (old_size*30)
            if ($oldSize > 200 && ($newSize * 100) < ($oldSize * 30)) {
                $msg = "REFUSED {$relPath} (would shrink {$oldSize} → {$newSize} bytes / " .
                    "{$oldLines} → {$newLines} lines, looks truncated)";
                $agentLog('write.refused', $msg);
                return [
                    'error' => $msg,
                    'refused' => true,
                    'old_bytes' => $oldSize,
                    'new_bytes' => $newSize,
                ];
            }

            // 5. Backup before overwrite — only if there's prior content.
            $backupRel = $oldSize > 0 ? $agentBackup($p) : null;

            $dir = dirname($p);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            if (file_put_contents($p, $content) === false) {
                $agentLog('write.failed', "{$relPath}: file_put_contents returned false");
                return ['error' => "Could not write {$relPath}"];
            }

            // 6. Audit log.
            $backupNote = $backupRel ?: '(no prior file)';
            $agentLog('write.ok', "{$relPath} ({$oldSize}B/{$oldLines}L → {$newSize}B/{$newLines}L, backup: {$backupNote})");

            $result = ['written' => $relPath, 'bytes' => $newSize];
            if ($backupRel) {
                $result['backup'] = $backupRel;
            }

            // 7. Post-write syntax check — only matters for .php files
            //    under src/. Surface the parse error in the tool result
            //    so the LLM sees it on its next turn, AND log to agent.log
            //    so the supervisor can trace broken writes.
            $importErr = $verifyPhpSyntax($relPath);
            if ($importErr !== null) {
                $result['import_error'] = $importErr;
                $agentLog('write.import_failed', "{$relPath}: {$importErr}");
            }
            return $result;
        }, 'Write or update a project file');

        // file_patch — targeted replace. The supervisor's system prompt
        // mandates this as the primary edit tool ("Never reach for
        // file_write when file_patch can do the job"), so any framework
        // that doesn't register it makes the LLM's first edit attempt
        // fail with "Unknown tool: file_patch". Mirrors the Python
        // implementation byte-for-byte, including the count guard that
        // rejects ambiguous matches before they corrupt the file.
        $server->registerTool('file_patch', function (string $path, string $old_string, string $new_string, int $count = 1) use ($safePath, $projectRoot, $looksLikeProse, $normalizeCoderPath, $agentBackup, $agentLog, $verifyPhpSyntax) {
            // Same defensive ordering as file_write: prose-check first
            // so the early failure mode is consistent across both tools.
            $proseErr = $looksLikeProse($path);
            if ($proseErr !== null) {
                $msg = "Invalid path '{$path}': {$proseErr}";
                $agentLog('patch.refused', $msg);
                return ['error' => $msg, 'refused' => true];
            }
            $path = $normalizeCoderPath($path);
            $p = $safePath($path);
            if (!file_exists($p) || !is_file($p)) {
                return ['error' => "File not found: $path"];
            }
            $original = file_get_contents($p);
            if ($original === false) {
                return ['error' => "Could not read $path"];
            }
            $occurrences = substr_count($original, $old_string);
            if ($occurrences === 0) {
                return ['error' => "old_string not found in $path"];
            }
            if ($occurrences !== $count) {
                return [
                    'error' => "old_string appears {$occurrences} times, expected {$count}. " .
                        'Expand old_string to make it unique, or set count explicitly.',
                ];
            }
            // PHP's str_replace replaces all matches; we already verified
            // the count matches, so a single bulk replace is correct.
            $updated = str_replace($old_string, $new_string, $original);

            // Backup before overwrite — same path as file_write so
            // recovery is uniform regardless of which tool touched the file.
            $backupRel = $agentBackup($p);

            if (file_put_contents($p, $updated) === false) {
                $agentLog('patch.failed', "{$path}: file_put_contents returned false");
                return ['error' => "Could not write $path"];
            }
            $relPath = self::projectRelative($projectRoot, $p);
            $oldSize = strlen($original);
            $newSize = strlen($updated);
            $backupNote = $backupRel ?: '(none)';
            $agentLog('patch.ok', "{$relPath} (replaced {$count}× old_string, {$oldSize}B → {$newSize}B, backup: {$backupNote})");
            $result = [
                'patched' => $relPath,
                'replacements' => $count,
                'bytes' => $newSize,
            ];
            if ($backupRel) {
                $result['backup'] = $backupRel;
            }

            // Post-patch syntax check — same defensive net as file_write.
            // A bad str_replace can leave a PHP file with a dangling
            // brace or unterminated string; surface it inline so the
            // LLM doesn't have to wait for a 500 to find out.
            $importErr = $verifyPhpSyntax($relPath);
            if ($importErr !== null) {
                $result['import_error'] = $importErr;
                $agentLog('patch.import_failed', "{$relPath}: {$importErr}");
            }
            return $result;
        }, 'Targeted edit: replace old_string with new_string in a file');

        $server->registerTool('file_list', function (string $path = '.') use ($safePath) {
            $p = $safePath($path);
            if (!file_exists($p)) {
                return ['error' => "Directory not found: $path"];
            }
            if (!is_dir($p)) {
                return ['error' => "Not a directory: $path"];
            }
            $entries = [];
            $items = scandir($p);
            sort($items);
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $fullPath = $p . DIRECTORY_SEPARATOR . $item;
                $entries[] = [
                    'name' => $item,
                    'type' => is_dir($fullPath) ? 'dir' : 'file',
                    'size' => is_file($fullPath) ? filesize($fullPath) : 0,
                ];
            }
            return $entries;
        }, 'List files in a directory');

        $server->registerTool('asset_upload', function (string $filename, string $content, string $encoding = 'utf-8') use ($safePath, $projectRoot) {
            $target = $safePath("src/public/$filename");
            $dir = dirname($target);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            if ($encoding === 'base64') {
                file_put_contents($target, base64_decode($content));
            } else {
                file_put_contents($target, $content);
            }
            $relPath = self::projectRelative($projectRoot, $target);
            return ['uploaded' => $relPath, 'bytes' => filesize($target)];
        }, 'Upload a file to src/public/');

        // ── Migration Tools ───────────────────────────────────
        //
        // migration_status is registered once, near the end of register()
        // (the real project-root scan) — the earlier duplicate stub that
        // constructed `new Migration()` (which throws ArgumentCountError,
        // the ctor needs a DatabaseAdapter) was dead and has been removed.

        $server->registerTool('migration_create', function (string $description) {
            // Delegates to the SAME resolution-aware handler the CLI uses so
            // the MCP tool and `tina4php migrate:create` produce byte-for-byte
            // identical output (filename shape + ADR-0063 generate_v1_1
            // envelope with edit_hints[]/next[]). Before 3.13.121 this tool
            // wrote the file inline with a sequential prefix (000001_x.sql,
            // NOT the CLI's YYYYMMDDHHMMSS_x.sql) and returned a bare
            // {created: filename} with no envelope — two scaffolding
            // conventions in the same project, and no edit hints for the
            // operator. Delegating to bin/tina4php via a subprocess is the
            // "thin core" choice: zero code duplication, one source of truth
            // for scaffolding (the CLI), and identical output by construction
            // rather than by careful parallel maintenance.
            //
            // Duplicate-slug guard is preserved and runs BEFORE the delegation.
            // Mirrors the Python master's create_migration(description): if a
            // migration for the same description slug already exists, point
            // the agent at that file so it edits the existing migration
            // instead of spawning a second one for the same schema change.
            try {
                $migrationPath = 'migrations';
                $slug = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($description)), '_');
                if ($slug === '') {
                    return [
                        'ok' => false,
                        'error' => 'Migration description cannot be empty.',
                    ];
                }
                if (is_dir($migrationPath)) {
                    $existingDup = [];
                    foreach (glob($migrationPath . '/*.sql') ?: [] as $path) {
                        $name = basename($path);
                        // Skip the sibling *.down.sql — the primary .sql
                        // already matched (or will), and dup-listing both
                        // pairs of the same migration would be noise.
                        if (str_ends_with($name, '.down.sql')) {
                            continue;
                        }
                        // Strip a leading numeric/timestamp prefix (NNNNNN_ or
                        // YYYYMMDDHHMMSS_) and the .sql / .down.sql suffix, then
                        // compare slugs (treat "x" and "x_table" as equivalent).
                        $after = preg_replace('/^\d+_/', '', $name);
                        $after = preg_replace('/\.(down\.)?sql$/i', '', (string) $after);
                        $existingSlug = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower((string) $after)), '_');
                        if ($existingSlug === $slug
                            || $existingSlug === $slug . '_table'
                            || $slug === $existingSlug . '_table') {
                            $existingDup[] = 'migrations/' . $name;
                        }
                    }
                    if ($existingDup !== []) {
                        return [
                            'ok' => false,
                            'error' => "Migration for '{$description}' already exists: {$existingDup[0]}. "
                                . 'Edit it with file_patch / file_write instead of creating a duplicate.',
                            'existing' => $existingDup,
                        ];
                    }
                }

                // Delegate to `tina4php migrate:create <slug> --json`. Same
                // envelope as the CLI (`command: generate`, `target: migration`,
                // `resolution.edit_hints`, `resolution.next`, timestamp
                // filename); no test file co-emitted (migrate:create's
                // emitMigrationTest=false semantic, preserved from the old MCP
                // "just a migration, no test" contract).
                $bin = realpath(__DIR__ . '/../../bin/tina4php');
                if ($bin === false || !is_file($bin)) {
                    return [
                        'ok' => false,
                        'error' => 'bin/tina4php not found — cannot delegate to CLI.',
                    ];
                }
                $cmd = [
                    PHP_BINARY,
                    '-d', 'display_errors=0',
                    '-d', 'display_startup_errors=0',
                    $bin, 'migrate:create', $slug, '--json',
                ];
                $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
                $proc = proc_open($cmd, $descriptors, $pipes, getcwd());
                if (!is_resource($proc)) {
                    return [
                        'ok' => false,
                        'error' => 'proc_open failed to launch tina4php migrate:create',
                    ];
                }
                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exit = proc_close($proc);
                if ($exit !== 0) {
                    return [
                        'ok' => false,
                        'error' => 'migrate:create failed (exit ' . $exit . '): ' . trim((string) $stderr),
                    ];
                }
                $envelope = json_decode((string) $stdout, true);
                if (!is_array($envelope) || !isset($envelope['resolution']['file_path'])) {
                    return [
                        'ok' => false,
                        'error' => 'migrate:create returned malformed envelope: '
                            . substr((string) $stdout, 0, 200),
                    ];
                }
                return [
                    'ok' => true,
                    // Preserve the historical {created: filename} contract so
                    // an existing caller that only reads $result['created']
                    // keeps working.
                    'created' => basename((string) $envelope['resolution']['file_path']),
                    'resolution' => $envelope['resolution'],
                ];
            } catch (\Throwable $e) {
                return ['ok' => false, 'error' => $e->getMessage()];
            }
        }, 'Create a new migration file');

        $server->registerTool('migration_run', function () {
            // Mirror the Python master's migration_run(): resolve the ORM/env
            // database, guard the null case, then run the migrator. The real
            // method is migrate() (not doMigration()), and Migration's ctor needs
            // a DatabaseAdapter — the old `new Migration()->doMigration()` failed
            // on BOTH counts (ArgumentCountError + undefined method).
            try {
                $db = \Tina4\Database\Database::fromEnv();
            } catch (\Throwable $e) {
                return ['error' => 'No database connection: ' . $e->getMessage()];
            }
            if ($db === null) {
                return ['error' => 'No database connection'];
            }
            try {
                return (new \Tina4\Migration($db))->migrate();
            } catch (\Throwable $e) {
                return ['error' => $e->getMessage()];
            }
        }, 'Run all pending migrations');

        // ── Queue Tools ───────────────────────────────────────

        $server->registerTool('queue_status', function (string $topic = 'default') {
            try {
                // BUGFIX: `new Queue($topic)` put the topic in the BACKEND slot
                // (ctor is __construct(string $backend='file', array $config=[],
                // string $topic='default')), so a non-'file' topic selected a
                // non-existent backend and the tool always returned {error}.
                // Name the arg. Mirrors Python master queue_status(topic).
                $queue = new Queue(topic: $topic);
                return [
                    'topic' => $topic,
                    'pending' => $queue->size('pending'),
                    'completed' => $queue->size('completed'),
                    'failed' => $queue->size('failed'),
                ];
            } catch (\Throwable $e) {
                return ['error' => $e->getMessage()];
            }
        }, 'Get queue size by status');

        // ── Session/Cache Tools ───────────────────────────────

        $server->registerTool('session_list', function () {
            $sessionDir = 'data/sessions';
            if (!is_dir($sessionDir)) {
                return [];
            }
            $sessions = [];
            foreach (glob($sessionDir . '/*.json') as $f) {
                $id = pathinfo($f, PATHINFO_FILENAME);
                $contents = file_get_contents($f);
                $data = json_decode($contents, true);
                if ($data !== null) {
                    $sessions[] = ['id' => $id, 'data' => $data];
                } else {
                    $sessions[] = ['id' => $id, 'error' => 'corrupt'];
                }
            }
            return $sessions;
        }, 'List active sessions');

        $server->registerTool('cache_stats', function () {
            try {
                return \Tina4\Middleware\ResponseCache::cacheStats();
            } catch (\Throwable $e) {
                return ['error' => $e->getMessage()];
            }
        }, 'Get response cache statistics');

        // ── ORM Tools ─────────────────────────────────────────

        $server->registerTool('orm_describe', function () {
            // Scan src/orm/ for ORM subclasses
            $models = [];
            $ormDir = 'src/orm';
            if (is_dir($ormDir)) {
                foreach (glob($ormDir . '/*.php') as $file) {
                    $className = pathinfo($file, PATHINFO_FILENAME);
                    if (class_exists($className) && is_subclass_of($className, ORM::class)) {
                        $instance = new $className();
                        $models[] = [
                            'class' => $className,
                            'table' => $instance->tableName ?? strtolower($className),
                            'primaryKey' => $instance->primaryKey ?? 'id',
                        ];
                    }
                }
            }
            return $models;
        }, 'List all ORM models with fields and types');

        // ── Debugging Tools ───────────────────────────────────

        $server->registerTool('log_tail', function (int $lines = 50) {
            $logFile = 'logs/debug.log';
            if (!file_exists($logFile)) {
                return [];
            }
            $allLines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            return array_slice($allLines, -$lines);
        }, 'Read recent log entries');

        $server->registerTool('error_log', function (int $limit = 20) {
            // Read the REAL tracked errors from ErrorTracker (the same store the
            // dev-admin error panel reads), newest-first, sliced to $limit.
            // Mirrors the Python master's error_log(limit) reading
            // DevAdmin.broken_tracker. The old stub returned [] unconditionally.
            // ErrorTracker is defined in DevAdmin.php (not its own PSR-4 file), so
            // reference DevAdmin first to make sure that file is loaded — parity
            // with Python's explicit `from ... import DevAdmin`.
            try {
                class_exists(\Tina4\DevAdmin::class);
                return array_slice(\Tina4\ErrorTracker::get(), 0, max(0, $limit));
            } catch (\Throwable $e) {
                return ['error' => $e->getMessage()];
            }
        }, 'Recent errors and exceptions');

        $server->registerTool('env_list', function () use ($redactEnv) {
            $envVars = getenv();
            if (!is_array($envVars)) {
                $envVars = [];
            }
            ksort($envVars);
            $result = [];
            foreach ($envVars as $k => $v) {
                $result[$k] = $redactEnv($k, (string)$v);
            }
            return $result;
        }, 'List environment variables (secrets redacted)');

        // ── Data Tools ────────────────────────────────────────

        $server->registerTool('seed_table', function (string $table, int $count = 10) {
            // Delegate to the REAL seeder (FakeData::seedTable) — the same code the
            // dev-admin POST /__dev/api/seed endpoint uses. Return the actual number
            // of rows inserted. Mirrors the Python master's seed_table(table, count)
            // returning {table, inserted}. The old stub inserted nothing.
            try {
                $db = \Tina4\Database\Database::fromEnv();
            } catch (\Throwable $e) {
                return ['error' => 'No database connection: ' . $e->getMessage()];
            }
            if ($db === null) {
                return ['error' => 'No database connection'];
            }
            try {
                // Introspect the table and build the field map the SAME way the
                // dev-admin /__dev/api/seed endpoint does (shared helper), so both
                // seed a table identically. FakeData::seedTable is a no-op without
                // a field map, which is why the old stub inserted nothing.
                $columns = $db->getColumns($table);
                if (empty($columns)) {
                    return ['error' => "Table '{$table}' not found or has no columns"];
                }
                class_exists(\Tina4\DevAdmin::class);
                // Thread the table name so a generic `name` column on a
                // product-ish table seeds product names, not person names.
                $fieldMap = \Tina4\DevAdmin::buildSeedFieldMapFromColumns($columns, new FakeData(), $table);
                $summary = FakeData::seedTable($db, $table, $count, $fieldMap);
                return ['table' => $table, 'inserted' => (int) $summary['seeded'], 'failed' => (int) $summary['failed']];
            } catch (\Throwable $e) {
                return ['error' => $e->getMessage()];
            }
        }, 'Seed a table with fake data');

        // ── System Tools ──────────────────────────────────────

        $server->registerTool('system_info', function () use ($projectRoot) {
            return [
                'framework' => 'tina4-php',
                'version' => App::$VERSION,
                'php' => PHP_VERSION,
                'platform' => PHP_OS,
                'cwd' => $projectRoot,
                'debug' => getenv('TINA4_DEBUG') ?: 'false',
            ];
        }, 'Framework version, PHP version, project info');

        // ── Plan management ──────────────────────────────────────
        //
        // 9 tools — Python-parity, shared storage format with
        // tina4_python.dev_admin.plan. The dev-admin UI "Plans" panel
        // calls these via MCP; without them the whole feature is dead.

        $server->registerTool('plan_current', function () {
            return Plan::current();
        }, 'Active plan: title, steps (done/not), next step, progress');

        $server->registerTool('plan_list', function () {
            return Plan::listPlans();
        }, 'All plans in plan/ with progress and which one is active');

        $server->registerTool('plan_create', function (string $title, string $goal = '', array $steps = [], bool $make_current = true) {
            return Plan::create($title, $goal, $steps, $make_current);
        }, 'Create a new markdown plan in plan/ and make it active');

        $server->registerTool('plan_switch_to', function (string $name) {
            return Plan::setCurrent($name);
        }, 'Make a different plan the active one');

        $server->registerTool('plan_complete_step', function (int $index) {
            return Plan::completeStep($index);
        }, 'Tick a step as done (call the moment the step finishes)');

        $server->registerTool('plan_add_step', function (string $text) {
            return Plan::addStep($text);
        }, 'Append a new unchecked step to the current plan');

        $server->registerTool('plan_note', function (string $text) {
            return Plan::appendNote($text);
        }, 'Append a timestamped note/breadcrumb to the current plan');

        $server->registerTool('plan_archive', function (string $name = '') {
            return Plan::archive($name);
        }, 'Move a finished plan to plan/done/ and clear the current pointer');

        $server->registerTool('plan_read', function (string $name) {
            return Plan::read($name);
        }, 'Full structured view of any plan by filename');

        $server->registerTool('plan_flesh', function (string $name = '', string $prompt = '') {
            return Plan::flesh($name, $prompt);
        }, 'Auto-generate concrete build steps via qwen and append them to an existing plan — use when a plan has a title/goal but no steps yet');

        // ── Framework docs (Tina4 knowledge base) ────────────────
        //
        // Let the AI look up first-party framework documentation on
        // demand instead of guessing from training data. Reads the
        // markdown bundled with the tina4-php repo — answers match the
        // exact framework version the project is using.

        $frameworkDocs = function (): array {
            // Framework docs live at the package root (composer vendor
            // dir or repo root when developing locally).
            $candidates = [];
            try {
                $ref = new \ReflectionClass(App::class);
                $pkgRoot = dirname((string) $ref->getFileName(), 2); // Tina4/App.php → repo root
                $candidates = [
                    $pkgRoot . '/CLAUDE.md',
                    $pkgRoot . '/AGENTS.md',
                    $pkgRoot . '/CONVENTIONS.md',
                    $pkgRoot . '/README.md',
                ];
            } catch (\Throwable) {
            }
            $out = [];
            foreach ($candidates as $c) {
                if (is_file($c)) {
                    $out[] = $c;
                }
            }
            return $out;
        };

        $server->registerTool('docs_list', function () use ($frameworkDocs) {
            $out = [];
            foreach ($frameworkDocs() as $p) {
                $out[] = ['name' => basename($p), 'bytes' => filesize($p) ?: 0];
            }
            return $out;
        }, 'List framework documentation files');

        $server->registerTool('docs_search', function (string $query, int $limit = 5, int $context_lines = 4) use ($frameworkDocs) {
            if (strlen($query) < 2) {
                return ['error' => 'query must be at least 2 characters'];
            }
            $needle = strtolower($query);
            $hits = [];
            foreach ($frameworkDocs() as $p) {
                $text = (string) @file_get_contents($p);
                $lines = preg_split("/\r\n|\n|\r/", $text) ?: [];
                foreach ($lines as $i => $line) {
                    if (str_contains(strtolower($line), $needle)) {
                        $start = max(0, $i - $context_lines);
                        $end = min(count($lines), $i + $context_lines + 1);
                        $snippet = implode("\n", array_slice($lines, $start, $end - $start));
                        $score = 1;
                        if (str_contains($line, $query)) $score++;
                        if (str_starts_with(ltrim($line), '#')) $score += 2;
                        $hits[] = [
                            'file' => basename($p),
                            'line' => $i + 1,
                            'score' => $score,
                            'snippet' => $snippet,
                        ];
                    }
                }
            }
            usort($hits, fn($a, $b) => $b['score'] - $a['score']);
            return array_slice($hits, 0, max(1, $limit));
        }, 'Search Tina4 framework docs for a query string (use before guessing)');

        $server->registerTool('docs_section', function (string $file, string $heading) use ($frameworkDocs) {
            $match = null;
            foreach ($frameworkDocs() as $p) {
                if (basename($p) === $file) {
                    $match = $p;
                    break;
                }
            }
            if ($match === null) {
                return ['error' => "Unknown doc file: {$file}. Try docs_list() first."];
            }
            $text = (string) file_get_contents($match);
            $lines = preg_split("/\r\n|\n|\r/", $text) ?: [];
            $headingLc = strtolower(trim($heading));
            $start = -1;
            $startLevel = 0;
            foreach ($lines as $i => $line) {
                $stripped = ltrim($line);
                if (str_starts_with($stripped, '#')) {
                    $level = strlen($stripped) - strlen(ltrim($stripped, '#'));
                    $title = strtolower(trim(substr($stripped, $level)));
                    if (str_contains($title, $headingLc)) {
                        $start = $i;
                        $startLevel = $level;
                        break;
                    }
                }
            }
            if ($start < 0) {
                return ['error' => "Heading '{$heading}' not found in {$file}"];
            }
            $end = count($lines);
            for ($j = $start + 1; $j < count($lines); $j++) {
                $stripped = ltrim($lines[$j]);
                if (str_starts_with($stripped, '#')) {
                    $level = strlen($stripped) - strlen(ltrim($stripped, '#'));
                    if ($level <= $startLevel) {
                        $end = $j;
                        break;
                    }
                }
            }
            return [
                'file' => $file,
                'heading' => trim($lines[$start]),
                'body' => implode("\n", array_slice($lines, $start, $end - $start)),
            ];
        }, 'Return a full markdown section from a framework doc file');

        // ── Live API RAG (per plan/v3/22-LIVE-API-RAG.md) ──
        // Distinct from docs_* (which searches prose markdown).
        // api_* tools query the live framework reflection — actual
        // class/method signatures, file/line locations, source
        // tagging (framework vs user). Use api_* for "what's the
        // signature of X?" and docs_* for "explain queues conceptually".
        $server->registerTool('api_search', function (string $query, int $k = 5, string $source = 'all', bool $include_private = false) use ($projectRoot) {
            $docs = new Docs($projectRoot);
            return $docs->search($query, $k, $source, $include_private);
        }, 'Live API search — finds framework + user classes/methods by name/summary. Use BEFORE guessing a method exists.');

        $server->registerTool('api_class', function (string $name) use ($projectRoot) {
            $docs = new Docs($projectRoot);
            $spec = $docs->classSpec($name);
            return $spec ?? ['error' => "class not found: {$name}"];
        }, 'Live class reflection — returns full method list + signatures for an FQN.');

        $server->registerTool('api_method', function (string $class, string $name) use ($projectRoot) {
            $docs = new Docs($projectRoot);
            $spec = $docs->methodSpec($class, $name);
            return $spec ?? ['error' => "method not found: {$class}::{$name}"];
        }, 'Live method reflection — returns signature, params, return type, file, line.');

        // ── Code/doc grounding (Tina4\Context) ───────────────────
        // Sibling of api_* but the DUAL of it: api_* is exact structural
        // reflection (class/method signatures); code_search is fuzzy/semantic
        // FTS over the project's own SOURCE + docs. Use code_search for
        // "where/how is X done in THIS codebase?" and api_* for "what's the
        // signature of X?". Backed by a zero-dependency SQLite FTS5 index at
        // .tina4/context.db, held as a PROCESS-WIDE shared Context so the dev
        // reload hook can keep the SAME index fresh on every file save.
        $codeRoot = static function () use ($projectRoot): string {
            return is_dir($projectRoot . DIRECTORY_SEPARATOR . 'src')
                ? $projectRoot . DIRECTORY_SEPARATOR . 'src'
                : $projectRoot;
        };
        $server->registerTool('code_search', function (string $query, int $k = 5, bool $rebuild = false) use ($projectRoot, $codeRoot) {
            $ctx = Context::defaultContext(
                $codeRoot(),
                $projectRoot . DIRECTORY_SEPARATOR . '.tina4' . DIRECTORY_SEPARATOR . 'context.db'
            );
            if (!$ctx->available) {
                return ['error' => 'SQLite FTS5 is not available in this PHP build; code_search is disabled.'];
            }
            if ($rebuild) {
                $ctx->reset();
                $ctx->indexRoot($codeRoot());
            }
            return $ctx->search($query, $k);
        }, "Fuzzy/semantic search over THIS project's source + docs (FTS5). Use for 'where/how is X done here?'; api_* for exact signatures.");

        // ── Project introspection ────────────────────────────────

        $server->registerTool('git_status', function () use ($projectRoot) {
            $cmd = function (array $args) use ($projectRoot): string {
                $full = Shell::inDirectory($projectRoot, 'git ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1');
                $out = shell_exec($full);
                return trim($out ?? '');
            };
            $inside = shell_exec(Shell::inDirectory($projectRoot, 'git rev-parse --is-inside-work-tree ' . Shell::discardStderr()));
            if (!$inside || trim($inside) !== 'true') {
                return ['error' => 'Not a git repository'];
            }
            $status = $cmd(['status', '--porcelain']);
            $lines = $status === '' ? [] : preg_split("/\r?\n/", $status);
            $commits = $cmd(['log', '--oneline', '-5']);
            return [
                'branch' => $cmd(['branch', '--show-current']),
                'status' => $lines,
                'recent_commits' => $commits === '' ? [] : preg_split("/\r?\n/", $commits),
            ];
        }, 'Show git branch, modified/untracked files, recent commits');

        $server->registerTool('deps_list', function () use ($projectRoot) {
            $composer = $projectRoot . '/composer.json';
            if (!is_file($composer)) {
                return ['error' => 'No composer.json at project root'];
            }
            $data = json_decode((string) file_get_contents($composer), true);
            if (!is_array($data)) {
                return ['error' => 'Failed to parse composer.json'];
            }
            return [
                'name' => $data['name'] ?? '',
                'version' => $data['version'] ?? '',
                'require' => $data['require'] ?? [],
                'require_dev' => $data['require-dev'] ?? [],
                'php' => $data['require']['php'] ?? '',
            ];
        }, "List this project's declared PHP dependencies");

        $server->registerTool('project_overview', function () use ($server) {
            // One-shot snapshot: system + deps + routes + models + tables +
            // errors + git. Calls other registered tools internally so
            // drift between /overview and individual tools is impossible.
            $out = [];
            $safe = function (string $tool) use ($server, &$out) {
                try {
                    $out[] = [$tool, $server->callTool($tool, [])];
                } catch (\Throwable $e) {
                    $out[] = [$tool, ['error' => $e->getMessage()]];
                }
            };
            $safe('system_info');
            $safe('deps_list');
            $safe('route_list');
            $safe('orm_describe');
            $safe('database_tables');
            $safe('git_status');
            $overview = [];
            foreach ($out as [$k, $v]) {
                $overview[$k] = $v;
            }
            return $overview;
        }, 'One-shot snapshot: system, deps, routes, models, tables, git');

        // ── Project index — "where is what" map ──────────────────
        //
        // 4 tools backed by ProjectIndex (.tina4/project_index.json).
        // Zero deps: PHP symbol extraction via token_get_all(), all other
        // languages via regex.

        $server->registerTool('index_rebuild', function () {
            return ProjectIndex::refresh();
        }, 'Refresh the persistent project index (lazy, mtime-based)');

        $server->registerTool('index_search', function (string $query, int $limit = 20) {
            return ProjectIndex::search($query, $limit);
        }, "Find files by path, symbol, route, or summary — use FIRST for 'where is X'");

        $server->registerTool('index_file', function (string $path) {
            return ProjectIndex::fileEntry($path);
        }, 'Full index entry for one file: symbols, routes, imports');

        $server->registerTool('index_overview', function () {
            return ProjectIndex::overview();
        }, 'Project shape: files by language, routes, models, recent edits');

        // ── Migration status (was stubbed) ───────────────────────
        // Replace the earlier `migration_status` stub with a real check.
        $server->registerTool('migration_status', function () use ($projectRoot) {
            $dir = $projectRoot . '/migrations';
            if (!is_dir($dir)) {
                return ['pending' => [], 'completed' => [], 'note' => 'no migrations/ dir'];
            }
            $files = glob($dir . '/*.sql') ?: [];
            sort($files);
            $names = array_map('basename', $files);
            return [
                'count' => count($names),
                'files' => $names,
                'note' => 'Run `php bin/tina4php migrate` to apply pending migrations.',
            ];
        }, 'List pending and completed migrations');
    }
}

// ── Functional decorator helpers (parity with Python/Ruby/Node) ──

/**
 * Register a callable as an MCP tool on a server (or the default server).
 *
 * Usage:
 *     mcp_tool("lookup_invoice", "Find invoice by number")(function(string $invoiceNo): array {
 *         return $db->fetchOne("SELECT * FROM invoices WHERE invoice_no = ?", [$invoiceNo]);
 *     });
 *
 * @param string          $name        Tool name
 * @param string          $description Human-readable description
 * @param McpServer|null  $server      Target server (null = default)
 * @return callable Decorator that accepts the handler callable
 */
function mcp_tool(string $name = '', string $description = '', ?McpServer $server = null): callable
{
    return function (callable $handler) use ($name, $description, $server): callable {
        $toolName = $name ?: (is_array($handler) ? $handler[1] : 'tool');
        $target = $server ?? McpServer::getDefaultServer();
        $target->registerTool($toolName, $handler, $description);
        return $handler;
    };
}

/**
 * Register a callable as an MCP resource on a server (or the default server).
 *
 * Usage:
 *     mcp_resource("app://schema", "Database schema")(function() use ($db) {
 *         return $db->getTables();
 *     });
 *
 * @param string          $uri         Resource URI
 * @param string          $description Human-readable description
 * @param string          $mimeType    MIME type (default application/json)
 * @param McpServer|null  $server      Target server (null = default)
 * @return callable Decorator that accepts the handler callable
 */
function mcp_resource(string $uri, string $description = '', string $mimeType = 'application/json', ?McpServer $server = null): callable
{
    return function (callable $handler) use ($uri, $description, $mimeType, $server): callable {
        $target = $server ?? McpServer::getDefaultServer();
        $target->registerResource($uri, $handler, $description, $mimeType);
        return $handler;
    };
}
