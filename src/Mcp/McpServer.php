<?php

namespace JoanFo\Mcp\Mcp;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Minimal MCP server over JSON-RPC 2.0, matching the Streamable HTTP transport.
 * One request in, one response out; no server initiated messages, so there is
 * nothing to keep open between calls.
 */
class McpServer
{
    public const LatestProtocolVersion = '2025-11-25';

    /** @var string[] */
    public const SupportedProtocolVersions = [
        '2025-11-25',
        '2025-06-18',
        '2025-03-26',
        '2024-11-05',
    ];

    // JSON-RPC error codes.
    public const ParseError = -32700;

    public const InvalidRequest = -32600;

    public const MethodNotFound = -32601;

    public const InvalidParams = -32602;

    public const InternalError = -32603;

    public function __construct(private readonly ToolRegistry $registry) {}

    /**
     * Handles a single JSON-RPC message. Returns null for notifications, which
     * must not get a response body.
     *
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>|null
     */
    public function handle(array $message, McpContext $context): ?array
    {
        $id = $message['id'] ?? null;
        $method = $message['method'] ?? null;
        $params = $message['params'] ?? [];

        if (!is_string($method)) {
            return $id === null ? null : $this->error($id, self::InvalidRequest, 'The "method" member is required and must be a string.');
        }

        if (!is_array($params)) {
            $params = [];
        }

        // Notifications carry no id and never get a reply.
        if ($id === null) {
            return null;
        }

        try {
            return match ($method) {
                'initialize' => $this->result($id, $this->initialize($params)),
                'ping' => $this->result($id, (object) []),
                'tools/list' => $this->result($id, $this->listTools($context)),
                'tools/call' => $this->result($id, $this->callTool($params, $context)),
                // Advertised as empty so clients that probe them do not error out.
                'resources/list' => $this->result($id, ['resources' => []]),
                'resources/templates/list' => $this->result($id, ['resourceTemplates' => []]),
                'prompts/list' => $this->result($id, ['prompts' => []]),
                default => $this->error($id, self::MethodNotFound, "Unknown method \"$method\"."),
            };
        } catch (McpToolException $exception) {
            return $this->error($id, self::InvalidParams, $exception->getMessage());
        } catch (Throwable $exception) {
            Log::error('MCP request failed', [
                'method' => $method,
                'server' => $context->server->uuid,
                'key' => $context->key->identifier,
                'exception' => $exception,
            ]);

            return $this->error($id, self::InternalError, 'The panel could not complete that request.');
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function initialize(array $params): array
    {
        $requested = $params['protocolVersion'] ?? null;
        $version = is_string($requested) && in_array($requested, self::SupportedProtocolVersions, true)
            ? $requested
            : self::LatestProtocolVersion;

        return [
            'protocolVersion' => $version,
            'capabilities' => [
                'tools' => ['listChanged' => false],
            ],
            'serverInfo' => [
                'name' => 'pelican-panel',
                'title' => 'Pelican Panel',
                'version' => (string) config('app.version', 'unknown'),
            ],
            'instructions' => implode(' ', [
                'This endpoint controls exactly one game server on a Pelican panel.',
                'Call server_get_details first for context.',
                'Only the tools listed are permitted; anything not listed was not granted to this key.',
                'Destructive tools (delete, restore, reinstall, kill) need explicit confirmation from the user.',
            ]),
        ];
    }

    /** @return array<string, mixed> */
    private function listTools(McpContext $context): array
    {
        $tools = array_map(
            fn (McpTool $tool) => $tool->definition(),
            array_values($this->registry->availableTo($context)),
        );

        return ['tools' => $tools];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function callTool(array $params, McpContext $context): array
    {
        $name = $params['name'] ?? null;

        if (!is_string($name) || $name === '') {
            throw new McpToolException('The "name" parameter is required.');
        }

        $tool = $this->registry->find($name);

        if (!$tool) {
            throw new McpToolException("There is no tool called \"$name\".");
        }

        if (!$context->allows($tool->permission)) {
            return $this->toolError("This MCP key is not allowed to use \"$name\" on this server.");
        }

        $arguments = $params['arguments'] ?? [];
        if (!is_array($arguments)) {
            throw new McpToolException('The "arguments" parameter must be an object.');
        }

        try {
            $output = $tool->call($arguments, $context);
        } catch (McpToolException $exception) {
            return $this->toolError($exception->getMessage());
        } catch (Throwable $exception) {
            Log::error('MCP tool call failed', [
                'tool' => $name,
                'server' => $context->server->uuid,
                'key' => $context->key->identifier,
                'exception' => $exception,
            ]);

            return $this->toolError('That action failed unexpectedly. Nothing was changed if the tool reported no result.');
        }

        $structured = is_array($output) ? $output : ['result' => $output];

        return [
            'content' => [[
                'type' => 'text',
                'text' => json_encode($structured, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
            ]],
            'structuredContent' => $structured,
            'isError' => false,
        ];
    }

    /** @return array<string, mixed> */
    private function toolError(string $message): array
    {
        return [
            'content' => [['type' => 'text', 'text' => $message]],
            'isError' => true,
        ];
    }

    /** @return array<string, mixed> */
    private function result(mixed $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** @return array<string, mixed> */
    public function error(mixed $id, int $code, string $message): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => $message],
        ];
    }
}
