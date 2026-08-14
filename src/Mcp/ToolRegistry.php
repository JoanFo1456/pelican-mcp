<?php

namespace Joanfo\Mcp\Mcp;

use Joanfo\Mcp\Handlers\BackupHandler;
use Joanfo\Mcp\Handlers\DatabaseHandler;
use Joanfo\Mcp\Handlers\FileHandler;
use Joanfo\Mcp\Handlers\Handler;
use Joanfo\Mcp\Handlers\NetworkHandler;
use Joanfo\Mcp\Handlers\ScheduleHandler;
use Joanfo\Mcp\Handlers\ServerHandler;
use Joanfo\Mcp\Handlers\StartupHandler;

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
}
