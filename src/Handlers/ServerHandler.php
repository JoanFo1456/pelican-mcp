<?php

namespace JoanFo\Mcp\Handlers;

use App\Enums\SubuserPermission;
use App\Facades\Activity;
use App\Models\ActivityLog;
use App\Models\Server;
use App\Models\User;
use App\Repositories\Daemon\DaemonServerRepository;
use App\Services\Servers\ReinstallServerService;
use App\Services\Servers\StartupCommandService;
use Exception;
use Illuminate\Database\Eloquent\Collection;
use JoanFo\Mcp\Mcp\McpContext;
use JoanFo\Mcp\Mcp\McpTool;
use JoanFo\Mcp\Mcp\McpToolException;

class ServerHandler extends Handler
{
    public function __construct(
        private readonly DaemonServerRepository $daemonRepository,
        private readonly ReinstallServerService $reinstallService,
        private readonly StartupCommandService $startupCommandService,
    ) {}

    /** @return McpTool[] */
    public function tools(): array
    {
        return [
            new McpTool(
                name: 'server_get_details',
                title: 'Get server details',
                description: 'Returns the identity, limits, allocations and current state of the server this key is bound to. Call this first when you need context about the server.',
                inputSchema: $this->schema(),
                permission: null,
                handler: fn (array $arguments, McpContext $context) => $this->details($context),
                readOnly: true,
            ),

            new McpTool(
                name: 'server_get_resources',
                title: 'Get resource usage',
                description: 'Returns live CPU, memory, disk, network usage and uptime for the server, plus its current power state.',
                inputSchema: $this->schema(),
                permission: null,
                handler: fn (array $arguments, McpContext $context) => $this->resources($context),
                readOnly: true,
            ),

            new McpTool(
                name: 'server_send_command',
                title: 'Send console command',
                description: 'Sends a single command to the running server console, exactly as if it was typed there. The server must be online. Console output is not returned.',
                inputSchema: $this->schema([
                    'command' => $this->string('The command to send, without a leading slash unless the game expects one.'),
                ], ['command']),
                permission: SubuserPermission::ControlConsole,
                handler: fn (array $arguments, McpContext $context) => $this->command($arguments, $context),
            ),

            new McpTool(
                name: 'server_start',
                title: 'Start server',
                description: 'Starts the server.',
                inputSchema: $this->schema(),
                permission: SubuserPermission::ControlStart,
                handler: fn (array $arguments, McpContext $context) => $this->power('start', $context),
            ),

            new McpTool(
                name: 'server_stop',
                title: 'Stop server',
                description: 'Gracefully stops the server.',
                inputSchema: $this->schema(),
                permission: SubuserPermission::ControlStop,
                handler: fn (array $arguments, McpContext $context) => $this->power('stop', $context),
            ),

            new McpTool(
                name: 'server_restart',
                title: 'Restart server',
                description: 'Restarts the server.',
                inputSchema: $this->schema(),
                permission: SubuserPermission::ControlRestart,
                handler: fn (array $arguments, McpContext $context) => $this->power('restart', $context),
            ),

            new McpTool(
                name: 'server_kill',
                title: 'Kill server',
                description: 'Force kills the server process. Data written after the last save may be lost, so prefer server_stop.',
                inputSchema: $this->schema(),
                permission: SubuserPermission::ControlStop,
                handler: fn (array $arguments, McpContext $context) => $this->power('kill', $context),
                destructive: true,
            ),

            new McpTool(
                name: 'server_rename',
                title: 'Rename server',
                description: 'Changes the display name of the server.',
                inputSchema: $this->schema([
                    'name' => $this->string('The new server name.'),
                ], ['name']),
                permission: SubuserPermission::SettingsRename,
                handler: fn (array $arguments, McpContext $context) => $this->renameServer($arguments, $context),
            ),

            new McpTool(
                name: 'server_set_description',
                title: 'Set server description',
                description: 'Changes the description of the server.',
                inputSchema: $this->schema([
                    'description' => $this->string('The new description. Pass an empty string to clear it.'),
                ], ['description']),
                permission: SubuserPermission::SettingsDescription,
                handler: fn (array $arguments, McpContext $context) => $this->describe($arguments, $context),
            ),

            new McpTool(
                name: 'server_reinstall',
                title: 'Reinstall server',
                description: 'Runs the egg install script again. Depending on the egg this can wipe server files. Only call this when the user explicitly asked for a reinstall.',
                inputSchema: $this->schema([
                    'confirm' => $this->boolean('Must be true. Guards against accidental reinstalls.'),
                ], ['confirm']),
                permission: SubuserPermission::SettingsReinstall,
                handler: fn (array $arguments, McpContext $context) => $this->reinstall($arguments, $context),
                destructive: true,
            ),

            new McpTool(
                name: 'server_get_activity',
                title: 'Get activity log',
                description: 'Returns recent activity log entries for this server, newest first.',
                inputSchema: $this->schema([
                    'limit' => $this->integer('How many entries to return (1-100, default 25).'),
                    'event' => $this->string('Optional filter, matches part of the event name, e.g. "power" or "file".'),
                ]),
                permission: SubuserPermission::ActivityRead,
                handler: fn (array $arguments, McpContext $context) => $this->activity($arguments, $context),
                readOnly: true,
            ),
        ];
    }

    /** @return array<string, mixed> */
    private function details(McpContext $context): array
    {
        $server = $context->server;

        return [
            'name' => $server->name,
            'uuid' => $server->uuid,
            'uuid_short' => $server->uuid_short,
            'description' => $server->description,
            'status' => $server->status?->value,
            'state' => $this->safeState($server),
            'is_suspended' => $server->isSuspended(),
            'is_installed' => $server->isInstalled(),
            'node' => $server->node->name,
            'egg' => $server->egg->name,
            'docker_image' => $server->image,
            'startup_command' => $this->startupCommandService->handle($server),
            'limits' => [
                'memory_mb' => $server->memory,
                'swap_mb' => $server->swap,
                'disk_mb' => $server->disk,
                'io' => $server->io,
                'cpu_percent' => $server->cpu,
                'threads' => $server->threads,
                'oom_killer' => $server->oom_killer,
            ],
            'feature_limits' => [
                'databases' => $server->database_limit,
                'allocations' => $server->allocation_limit,
                'backups' => $server->backup_limit,
            ],
            'primary_allocation' => $server->allocation ? [
                'ip' => $server->allocation->ip,
                'alias' => $server->allocation->ip_alias,
                'port' => $server->allocation->port,
            ] : null,
        ];
    }

    /** @return array<string, mixed> */
    private function resources(McpContext $context): array
    {
        $server = $context->server;

        try {
            $details = $this->daemonRepository->setServer($server)->getDetails();
        } catch (Exception $exception) {
            throw new McpToolException('Could not reach the node this server runs on: ' . $exception->getMessage());
        }

        $utilization = $details['utilization'] ?? [];

        return [
            'state' => $details['state'] ?? 'unknown',
            'is_suspended' => $server->isSuspended(),
            'cpu_absolute' => $utilization['cpu_absolute'] ?? null,
            'memory_bytes' => $utilization['memory_bytes'] ?? null,
            'memory_limit_bytes' => $utilization['memory_limit_bytes'] ?? null,
            'disk_bytes' => $utilization['disk_bytes'] ?? null,
            'network' => $utilization['network'] ?? null,
            'uptime_ms' => $utilization['uptime'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function command(array $arguments, McpContext $context): array
    {
        $command = $this->requiredString($arguments, 'command');

        try {
            $context->server->send($command);
        } catch (Exception $exception) {
            throw new McpToolException('Could not send the command. The server is most likely offline. (' . $exception->getMessage() . ')');
        }

        Activity::event('server:console.command')
            ->property('command', $command)
            ->log();

        return ['sent' => true, 'command' => $command];
    }

    /** @return array<string, mixed> */
    private function power(string $signal, McpContext $context): array
    {
        $server = $context->server;

        if ($server->isSuspended()) {
            throw new McpToolException('This server is suspended and cannot be controlled.');
        }

        if (!$server->isInstalled()) {
            throw new McpToolException('This server is still installing and cannot be controlled yet.');
        }

        try {
            $this->daemonRepository->setServer($server)->power($signal);
        } catch (Exception $exception) {
            throw new McpToolException('The power action failed: ' . $exception->getMessage());
        }

        Activity::event("server:power.$signal")->log();

        return ['signal' => $signal, 'sent' => true];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function renameServer(array $arguments, McpContext $context): array
    {
        $name = trim($this->requiredString($arguments, 'name'));
        $this->validate(['name' => $name], ['name' => Server::$validationRules['name']]);

        $original = $context->server->name;
        $context->server->forceFill(['name' => $name])->saveOrFail();

        if ($original !== $name) {
            Activity::event('server:settings.rename')
                ->property(['old' => $original, 'new' => $name])
                ->log();
        }

        return ['name' => $name];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function describe(array $arguments, McpContext $context): array
    {
        if (!config('panel.editable_server_descriptions')) {
            throw new McpToolException('Server descriptions cannot be edited on this panel.');
        }

        $description = $this->optionalString($arguments, 'description', '') ?? '';
        $this->validate(['description' => $description], ['description' => Server::$validationRules['description']]);

        $original = $context->server->description;
        $context->server->forceFill(['description' => $description])->saveOrFail();

        if ($original !== $description) {
            Activity::event('server:settings.description')
                ->property(['old' => $original, 'new' => $description])
                ->log();
        }

        return ['description' => $description];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function reinstall(array $arguments, McpContext $context): array
    {
        if (!$this->boolArgument($arguments, 'confirm')) {
            throw new McpToolException('Reinstalling is destructive. Ask the user to confirm, then call again with confirm set to true.');
        }

        $server = $context->server;

        if ($server->isSuspended()) {
            throw new McpToolException('This server is suspended and cannot be reinstalled.');
        }

        $this->reinstallService->handle($server);

        Activity::event('server:settings.reinstall')->log();

        return ['reinstalling' => true];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function activity(array $arguments, McpContext $context): array
    {
        $limit = min(max($this->intArgument($arguments, 'limit', 25) ?? 25, 1), 100);
        $event = $this->optionalString($arguments, 'event');

        $query = $context->server->activity()
            ->with('actor')
            ->whereNotIn('activity_logs.event', ActivityLog::DISABLED_EVENTS)
            ->orderByDesc('timestamp')
            ->limit($limit);

        if ($event) {
            $query->where('activity_logs.event', 'like', '%' . addcslashes($event, '%_\\') . '%');
        }

        /** @var Collection<int, ActivityLog> $logs */
        $logs = $query->get();

        $entries = $logs->map(fn (ActivityLog $log) => [
            'event' => $log->event,
            'timestamp' => $log->timestamp?->toIso8601String(),
            'actor' => $log->actor instanceof User ? $log->actor->username : 'system',
            // Same rule as the panel: IPs only for users allowed to see them.
            'ip' => $log->getIp(),
            'properties' => $log->properties,
        ])->all();

        return ['entries' => $entries, 'count' => count($entries)];
    }

    private function safeState(Server $server): ?string
    {
        try {
            return $server->retrieveStatus()->value;
        } catch (Exception) {
            return null;
        }
    }
}
