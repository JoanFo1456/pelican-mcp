<?php

namespace JoanFo\Mcp\Handlers;

use App\Enums\SubuserPermission;
use App\Facades\Activity;
use App\Models\Allocation;
use App\Models\Subuser;
use App\Models\User;
use JoanFo\Mcp\Mcp\McpContext;
use JoanFo\Mcp\Mcp\McpTool;
use JoanFo\Mcp\Mcp\McpToolException;

class NetworkHandler extends Handler
{
    /** @return McpTool[] */
    public function tools(): array
    {
        return [
            new McpTool(
                name: 'allocations_list',
                title: 'List allocations',
                description: 'Lists the IP and port allocations assigned to this server and marks the primary one.',
                inputSchema: $this->schema(),
                permission: SubuserPermission::AllocationRead,
                handler: fn (array $arguments, McpContext $context) => $this->list($context),
                readOnly: true,
            ),

            new McpTool(
                name: 'allocations_set_primary',
                title: 'Set primary allocation',
                description: 'Makes one of the assigned allocations the primary one the server binds to.',
                inputSchema: $this->schema([
                    'port' => $this->integer('Port of the allocation, from allocations_list.'),
                ], ['port']),
                permission: SubuserPermission::AllocationUpdate,
                handler: fn (array $arguments, McpContext $context) => $this->setPrimary($arguments, $context),
            ),

            new McpTool(
                name: 'allocations_set_note',
                title: 'Set allocation note',
                description: 'Sets the note shown next to an allocation.',
                inputSchema: $this->schema([
                    'port' => $this->integer('Port of the allocation, from allocations_list.'),
                    'notes' => $this->string('The note. Pass an empty string to clear it.'),
                ], ['port', 'notes']),
                permission: SubuserPermission::AllocationUpdate,
                handler: fn (array $arguments, McpContext $context) => $this->setNote($arguments, $context),
            ),

            new McpTool(
                name: 'subusers_list',
                title: 'List subusers',
                description: 'Lists the users who have access to this server and the permissions they hold.',
                inputSchema: $this->schema(),
                permission: SubuserPermission::UserRead,
                handler: fn (array $arguments, McpContext $context) => $this->subusers($context),
                readOnly: true,
            ),
        ];
    }

    /** @return array<string, mixed> */
    private function list(McpContext $context): array
    {
        $primaryId = $context->server->allocation_id;

        $allocations = $context->server->allocations()->get()
            ->map(fn (Allocation $allocation) => [
                'ip' => $allocation->ip,
                'alias' => $allocation->ip_alias,
                'port' => $allocation->port,
                'notes' => $allocation->notes,
                'is_primary' => $allocation->id === $primaryId,
            ])
            ->all();

        return [
            'allocations' => $allocations,
            'limit' => $context->server->allocation_limit,
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function setPrimary(array $arguments, McpContext $context): array
    {
        $allocation = $this->findAllocation($arguments, $context);

        $context->server->update(['allocation_id' => $allocation->id]);

        Activity::event('server:allocation.primary')
            ->subject($allocation)
            ->property('allocation', $allocation->address)
            ->log();

        return ['ip' => $allocation->ip, 'port' => $allocation->port, 'is_primary' => true];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function setNote(array $arguments, McpContext $context): array
    {
        $allocation = $this->findAllocation($arguments, $context);
        $notes = $this->optionalString($arguments, 'notes', '') ?? '';

        $allocation->update(['notes' => $notes !== '' ? $notes : null]);

        Activity::event('server:allocation.notes')
            ->subject($allocation)
            ->property(['allocation' => $allocation->address, 'notes' => $notes])
            ->log();

        return ['ip' => $allocation->ip, 'port' => $allocation->port, 'notes' => $notes];
    }

    /** @return array<string, mixed> */
    private function subusers(McpContext $context): array
    {
        $server = $context->server;

        $subusers = $server->subusers()->with('user')->get()
            ->map(fn (Subuser $subuser) => [
                'username' => $subuser->user?->username,
                'email' => $subuser->user?->email,
                'permissions' => $subuser->permissions,
            ])
            ->all();

        /** @var User|null $owner */
        $owner = $server->user;

        return [
            'owner' => $owner ? ['username' => $owner->username, 'email' => $owner->email] : null,
            'subusers' => $subusers,
        ];
    }

    /** @param  array<string, mixed>  $arguments */
    private function findAllocation(array $arguments, McpContext $context): Allocation
    {
        $port = $this->intArgument($arguments, 'port');

        if ($port === null) {
            throw new McpToolException('The "port" argument is required.');
        }

        /** @var Allocation|null $allocation */
        $allocation = $context->server->allocations()->where('port', $port)->first();

        if (!$allocation) {
            throw new McpToolException("This server has no allocation on port $port.");
        }

        return $allocation;
    }
}
