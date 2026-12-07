<?php

namespace JoanFo\Mcp\Handlers;

use App\Enums\SubuserPermission;
use App\Facades\Activity;
use App\Models\Database;
use App\Services\Databases\DatabaseManagementService;
use App\Services\Databases\DeployServerDatabaseService;
use Exception;
use Illuminate\Database\Eloquent\Collection;
use JoanFo\Mcp\Mcp\McpContext;
use JoanFo\Mcp\Mcp\McpTool;
use JoanFo\Mcp\Mcp\McpToolException;

class DatabaseHandler extends Handler
{
    public function __construct(
        private readonly DeployServerDatabaseService $deployService,
        private readonly DatabaseManagementService $managementService,
    ) {}

    /** @return McpTool[] */
    public function tools(): array
    {
        return [
            new McpTool(
                name: 'databases_list',
                title: 'List databases',
                description: 'Lists the databases of this server with their host, username and connection details.',
                inputSchema: $this->schema([
                    'include_passwords' => $this->boolean('Include the database passwords. Requires the database.view-password scope.'),
                ]),
                permission: SubuserPermission::DatabaseRead,
                handler: fn (array $arguments, McpContext $context) => $this->list($arguments, $context),
                readOnly: true,
            ),

            new McpTool(
                name: 'databases_create',
                title: 'Create database',
                description: 'Creates a new database on one of the hosts available to this server.',
                inputSchema: $this->schema([
                    'name' => $this->string('Database name. Letters, numbers, dashes and underscores, 3-48 characters.'),
                    'remote' => $this->string('Which hosts may connect, e.g. "%" for anywhere or a specific IP. Defaults to "%".'),
                ], ['name']),
                permission: SubuserPermission::DatabaseCreate,
                handler: fn (array $arguments, McpContext $context) => $this->create($arguments, $context),
            ),

            new McpTool(
                name: 'databases_rotate_password',
                title: 'Rotate database password',
                description: 'Generates a new password for a database and returns it.',
                inputSchema: $this->schema([
                    'name' => $this->string('The database name, from databases_list.'),
                ], ['name']),
                permission: SubuserPermission::DatabaseUpdate,
                handler: fn (array $arguments, McpContext $context) => $this->rotate($arguments, $context),
            ),

            new McpTool(
                name: 'databases_delete',
                title: 'Delete database',
                description: 'Permanently deletes a database and all data in it.',
                inputSchema: $this->schema([
                    'name' => $this->string('The database name, from databases_list.'),
                    'confirm' => $this->boolean('Must be true. Guards against accidental deletion.'),
                ], ['name', 'confirm']),
                permission: SubuserPermission::DatabaseDelete,
                handler: fn (array $arguments, McpContext $context) => $this->delete($arguments, $context),
                destructive: true,
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function list(array $arguments, McpContext $context): array
    {
        $withPasswords = $this->boolArgument($arguments, 'include_passwords')
            && $context->allows(SubuserPermission::DatabaseViewPassword);

        /** @var Collection<int, Database> $databases */
        $databases = $context->server->databases()->with('host')->get();
        $databases = $databases->map(fn (Database $database) => $this->present($database, $withPasswords))->all();

        return [
            'databases' => $databases,
            'limit' => $context->server->database_limit,
            'used' => count($databases),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function create(array $arguments, McpContext $context): array
    {
        $name = $this->requiredString($arguments, 'name');
        $remote = $this->optionalString($arguments, 'remote', '%') ?: '%';
        $server = $context->server;

        if (!preg_match('/^[\w-]{3,48}$/', $name)) {
            throw new McpToolException('The database name must be 3-48 characters and may only contain letters, numbers, dashes and underscores.');
        }

        if ($server->database_limit !== null && $server->databases()->count() >= $server->database_limit) {
            throw new McpToolException('This server already reached its database limit of ' . $server->database_limit . '.');
        }

        try {
            $database = Activity::event('server:database.create')->transaction(function ($log) use ($server, $name, $remote) {
                $server->databases()->lockForUpdate()->count();

                $database = $this->deployService->handle($server, ['database' => $name, 'remote' => $remote]);

                $log->subject($database)->property('name', $database->database);

                return $database;
            });
        } catch (Exception $exception) {
            throw new McpToolException('The database could not be created: ' . $exception->getMessage());
        }

        return $this->present($database->refresh()->load('host'), $context->allows(SubuserPermission::DatabaseViewPassword));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function rotate(array $arguments, McpContext $context): array
    {
        $database = $this->findDatabase($arguments, $context);

        try {
            Activity::event('server:database.rotate-password')
                ->subject($database)
                ->property('name', $database->database)
                ->transaction(fn () => $this->managementService->rotatePassword($database));
        } catch (Exception $exception) {
            throw new McpToolException('The password could not be rotated: ' . $exception->getMessage());
        }

        return $this->present($database->refresh()->load('host'), true);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function delete(array $arguments, McpContext $context): array
    {
        if (!$this->boolArgument($arguments, 'confirm')) {
            throw new McpToolException('Deleting a database destroys its data. Ask the user to confirm, then call again with confirm set to true.');
        }

        $database = $this->findDatabase($arguments, $context);
        $name = $database->database;

        try {
            $this->managementService->delete($database);
        } catch (Exception $exception) {
            throw new McpToolException('The database could not be deleted: ' . $exception->getMessage());
        }

        Activity::event('server:database.delete')
            ->subject($database)
            ->property('name', $name)
            ->log();

        return ['name' => $name, 'deleted' => true];
    }

    /** @param  array<string, mixed>  $arguments */
    private function findDatabase(array $arguments, McpContext $context): Database
    {
        $name = $this->requiredString($arguments, 'name');

        // Exact names only: either the full name or the part after the panel's
        // "s<server id>_" prefix.
        /** @var Database|null $database */
        $database = $context->server->databases()
            ->whereIn('database', [$name, 's' . $context->server->id . '_' . $name])
            ->first();

        if (!$database) {
            throw new McpToolException("No database called \"$name\" exists on this server.");
        }

        return $database;
    }

    /** @return array<string, mixed> */
    private function present(Database $database, bool $withPassword): array
    {
        $data = [
            'name' => $database->database,
            'username' => $database->username,
            'remote' => $database->remote,
            'host' => $database->host?->host,
            'port' => $database->host?->port,
            'created_at' => $database->created_at?->toIso8601String(),
        ];

        if ($withPassword) {
            $data['password'] = $database->password;
        }

        return $data;
    }
}
