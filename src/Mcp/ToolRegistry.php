<?php

namespace JoanFo\Mcp\Mcp;

use JoanFo\Mcp\Handlers\BackupHandler;
use JoanFo\Mcp\Handlers\DatabaseHandler;
use JoanFo\Mcp\Handlers\FileHandler;
use JoanFo\Mcp\Handlers\Handler;
use JoanFo\Mcp\Handlers\NetworkHandler;
use JoanFo\Mcp\Handlers\ScheduleHandler;
use JoanFo\Mcp\Handlers\ServerHandler;
use JoanFo\Mcp\Handlers\StartupHandler;

class ToolRegistry
{
    /** @var class-string<Handler>[] */
    private const Handlers = [
        ServerHandler::class,
        FileHandler::class,
        BackupHandler::class,
        StartupHandler::class,
        DatabaseHandler::class,
        ScheduleHandler::class,
        NetworkHandler::class,
    ];

    /** @var array<string, McpTool>|null */
    private ?array $tools = null;

    /**
     * Every tool the plugin knows about, keyed by name.
     *
     * @return array<string, McpTool>
     */
    public function all(): array
    {
        if ($this->tools !== null) {
            return $this->tools;
        }

        $tools = [];

        foreach (self::Handlers as $handler) {
            /** @var Handler $instance */
            $instance = app($handler); // @phpstan-ignore myCustomRules.forbiddenGlobalFunctions

            foreach ($instance->tools() as $tool) {
                $tools[$tool->name] = $tool;
            }
        }

        return $this->tools = $tools;
    }

    /**
     * The tools this key may actually use right now.
     *
     * @return array<string, McpTool>
     */
    public function availableTo(McpContext $context): array
    {
        return array_filter($this->all(), fn (McpTool $tool) => $context->allows($tool->permission));
    }

    public function find(string $name): ?McpTool
    {
        return $this->all()[$name] ?? null;
    }

    /**
     * Every scope a key can be granted, in the order they should be shown.
     *
     * @return string[]
     */
    public function scopes(): array
    {
        $scopes = [];

        foreach ($this->all() as $tool) {
            $permission = $tool->permission;

            if ($permission === null) {
                continue;
            }

            $scopes[] = is_string($permission) ? $permission : $permission->value;
        }

        return array_values(array_unique($scopes));
    }

    /**
     * Scopes that unlock at least one destructive tool.
     *
     * @return string[]
     */
    public function destructiveScopes(): array
    {
        $scopes = [];

        foreach ($this->all() as $tool) {
            if ($tool->destructive && $tool->permission !== null) {
                $scopes[] = is_string($tool->permission) ? $tool->permission : $tool->permission->value;
            }
        }

        return array_values(array_unique($scopes));
    }
}
