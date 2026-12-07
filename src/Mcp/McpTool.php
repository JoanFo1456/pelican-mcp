<?php

namespace JoanFo\Mcp\Mcp;

use App\Enums\SubuserPermission;
use Closure;

class McpTool
{
    /**
     * @param  array<string, mixed>  $inputSchema  JSON Schema for the tool arguments.
     * @param  SubuserPermission|string|null  $permission  Scope required to see and call the tool. Null means always available.
     * @param  Closure(array<string, mixed>, McpContext): mixed  $handler
     */
    public function __construct(
        public readonly string $name,
        public readonly string $title,
        public readonly string $description,
        public readonly array $inputSchema,
        public readonly SubuserPermission|string|null $permission,
        public readonly Closure $handler,
        public readonly bool $readOnly = false,
        public readonly bool $destructive = false,
    ) {}

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => $this->name,
            'title' => $this->title,
            'description' => $this->description,
            'inputSchema' => $this->inputSchema ?: ['type' => 'object', 'properties' => (object) []],
            'annotations' => [
                'title' => $this->title,
                'readOnlyHint' => $this->readOnly,
                'destructiveHint' => $this->destructive,
                'openWorldHint' => false,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function call(array $arguments, McpContext $context): mixed
    {
        return ($this->handler)($arguments, $context);
    }
}
