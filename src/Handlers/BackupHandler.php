<?php

namespace JoanFo\Mcp\Handlers;

use App\Enums\ServerState;
use App\Enums\SubuserPermission;
use App\Facades\Activity;
use App\Models\Backup;
use App\Repositories\Daemon\DaemonBackupRepository;
use App\Services\Backups\DeleteBackupService;
use App\Services\Backups\DownloadLinkService;
use App\Services\Backups\InitiateBackupService;
use Exception;
use JoanFo\Mcp\Mcp\McpContext;
use JoanFo\Mcp\Mcp\McpTool;
use JoanFo\Mcp\Mcp\McpToolException;

class BackupHandler extends Handler
{
    public function __construct(
        private readonly InitiateBackupService $initiateBackupService,
        private readonly DeleteBackupService $deleteBackupService,
        private readonly DownloadLinkService $downloadLinkService,
        private readonly DaemonBackupRepository $daemonRepository,
    ) {}

    /** @return McpTool[] */
    public function tools(): array
    {
        return [
            new McpTool(
                name: 'backups_list',
                title: 'List backups',
                description: 'Lists the backups of this server, newest first, with their status and size.',
                inputSchema: $this->schema([
                    'limit' => $this->integer('How many backups to return (1-100, default 25).'),
                ]),
                permission: SubuserPermission::BackupRead,
                handler: fn (array $arguments, McpContext $context) => $this->list($arguments, $context),
                readOnly: true,
            ),

            new McpTool(
                name: 'backups_create',
                title: 'Create backup',
                description: 'Starts a new backup. Backups run in the background, poll backups_list to see when one completes.',
                inputSchema: $this->schema([
                    'name' => $this->string('Optional backup name. A timestamped one is generated when omitted.'),
                    'ignored' => $this->stringArray('Optional list of glob patterns to exclude from the backup.'),
                    'locked' => $this->boolean('Lock the backup so it cannot be deleted or rotated away.'),
                ]),
                permission: SubuserPermission::BackupCreate,
                handler: fn (array $arguments, McpContext $context) => $this->create($arguments, $context),
            ),

            new McpTool(
                name: 'backups_toggle_lock',
                title: 'Lock or unlock a backup',
                description: 'Toggles the locked flag of a backup. Locked backups cannot be deleted.',
                inputSchema: $this->schema([
                    'uuid' => $this->string('UUID of the backup, from backups_list.'),
                ], ['uuid']),
                permission: SubuserPermission::BackupDelete,
                handler: fn (array $arguments, McpContext $context) => $this->toggleLock($arguments, $context),
            ),

            new McpTool(
                name: 'backups_get_download_url',
                title: 'Get backup download link',
                description: 'Returns a temporary download URL for a backup that you can hand to the user.',
                inputSchema: $this->schema([
                    'uuid' => $this->string('UUID of the backup, from backups_list.'),
                ], ['uuid']),
                permission: SubuserPermission::BackupDownload,
                handler: fn (array $arguments, McpContext $context) => $this->downloadUrl($arguments, $context),
                readOnly: true,
            ),

            new McpTool(
                name: 'backups_restore',
                title: 'Restore backup',
                description: 'Restores a backup over the current server files. The server must be offline and not busy. This overwrites current data, so always confirm with the user first.',
                inputSchema: $this->schema([
                    'uuid' => $this->string('UUID of the backup, from backups_list.'),
                    'truncate' => $this->boolean('Delete all existing files before restoring. Defaults to false.'),
                    'confirm' => $this->boolean('Must be true. Guards against accidental restores.'),
                ], ['uuid', 'confirm']),
                permission: SubuserPermission::BackupRestore,
                handler: fn (array $arguments, McpContext $context) => $this->restore($arguments, $context),
                destructive: true,
            ),

            new McpTool(
                name: 'backups_delete',
                title: 'Delete backup',
                description: 'Permanently deletes a backup from the panel and its storage.',
                inputSchema: $this->schema([
                    'uuid' => $this->string('UUID of the backup, from backups_list.'),
                ], ['uuid']),
                permission: SubuserPermission::BackupDelete,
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
        $limit = min(max($this->intArgument($arguments, 'limit', 25) ?? 25, 1), 100);

        $backups = $context->server->backups()
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get()
            ->map(fn (Backup $backup) => $this->present($backup))
            ->all();

        return [
            'backups' => $backups,
            'limit' => $context->server->backup_limit,
            'used' => $context->server->backups()->nonFailed()->count(),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function create(array $arguments, McpContext $context): array
    {
        $server = $context->server;

        if ($server->backup_limit > 0 && $server->backups()->nonFailed()->count() >= $server->backup_limit) {
            throw new McpToolException('This server already reached its backup limit of ' . $server->backup_limit . '. Delete an old backup first.');
        }

        $name = $this->optionalString($arguments, 'name');
        $ignored = isset($arguments['ignored']) ? $this->requiredStringArray($arguments, 'ignored') : [];
        $locked = $this->boolArgument($arguments, 'locked');

        $action = $this->initiateBackupService->setIgnoredFiles($ignored);

        if ($context->allows(SubuserPermission::BackupDelete)) {
            $action->setIsLocked($locked);
        }

        try {
            $backup = Activity::event('server:backup.start')->transaction(function ($log) use ($action, $server, $name, $locked) {
                $server->backups()->lockForUpdate()->count();

                $backup = $action->handle($server, $name);

                $log->subject($backup)->property(['name' => $backup->name, 'locked' => $locked]);

                return $backup;
            });
        } catch (McpToolException $exception) {
            throw $exception;
        } catch (Exception $exception) {
            throw new McpToolException('The backup could not be started: ' . $exception->getMessage());
        }

        return $this->present($backup);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function toggleLock(array $arguments, McpContext $context): array
    {
        $backup = $this->findBackup($arguments, $context);

        $event = $backup->is_locked ? 'server:backup.unlock' : 'server:backup.lock';
        $backup->update(['is_locked' => !$backup->is_locked]);

        Activity::event($event)->subject($backup)->property('name', $backup->name)->log();

        return $this->present($backup->refresh());
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function downloadUrl(array $arguments, McpContext $context): array
    {
        $backup = $this->findBackup($arguments, $context);

        try {
            $url = $this->downloadLinkService->handle($backup, $context->user);
        } catch (Exception $exception) {
            throw new McpToolException('Could not generate a download link: ' . $exception->getMessage());
        }

        Activity::event('server:backup.download')->subject($backup)->property('name', $backup->name)->log();

        return ['uuid' => $backup->uuid, 'name' => $backup->name, 'url' => $url];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function restore(array $arguments, McpContext $context): array
    {
        if (!$this->boolArgument($arguments, 'confirm')) {
            throw new McpToolException('Restoring overwrites the current server files. Ask the user to confirm, then call again with confirm set to true.');
        }

        $server = $context->server;
        $backup = $this->findBackup($arguments, $context);
        $truncate = $this->boolArgument($arguments, 'truncate');

        if (!is_null($server->status)) {
            throw new McpToolException('The server is busy (' . $server->status->value . ') and cannot restore a backup right now.');
        }

        if (!$backup->is_successful && is_null($backup->completed_at)) {
            throw new McpToolException('That backup is not complete or failed, so it cannot be restored.');
        }

        $log = Activity::event('server:backup.restore')
            ->subject($backup)
            ->property(['name' => $backup->name, 'truncate' => $truncate]);

        try {
            $log->transaction(function () use ($backup, $server, $truncate, $context) {
                $url = $this->downloadLinkService->handle($backup, $context->user);

                $server->update(['status' => ServerState::RestoringBackup]);

                $this->daemonRepository->setServer($server)->restore($backup, $url, $truncate);
            });
        } catch (Exception $exception) {
            throw new McpToolException('The restore could not be started: ' . $exception->getMessage());
        }

        return ['uuid' => $backup->uuid, 'restoring' => true, 'truncate' => $truncate];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function delete(array $arguments, McpContext $context): array
    {
        $backup = $this->findBackup($arguments, $context);

        if ($backup->is_locked) {
            throw new McpToolException('That backup is locked. Unlock it with backups_toggle_lock before deleting.');
        }

        try {
            $this->deleteBackupService->handle($backup);
        } catch (Exception $exception) {
            throw new McpToolException('The backup could not be deleted: ' . $exception->getMessage());
        }

        Activity::event('server:backup.delete')
            ->subject($backup)
            ->property(['name' => $backup->name, 'failed' => !$backup->is_successful])
            ->log();

        return ['uuid' => $backup->uuid, 'deleted' => true];
    }

    /** @param  array<string, mixed>  $arguments */
    private function findBackup(array $arguments, McpContext $context): Backup
    {
        $uuid = $this->requiredString($arguments, 'uuid');

        /** @var Backup|null $backup */
        $backup = $context->server->backups()->where('uuid', $uuid)->first();

        if (!$backup) {
            throw new McpToolException("No backup with uuid \"$uuid\" exists on this server.");
        }

        return $backup;
    }

    /** @return array<string, mixed> */
    private function present(Backup $backup): array
    {
        return [
            'uuid' => $backup->uuid,
            'name' => $backup->name,
            'status' => $backup->status->value,
            'bytes' => $backup->bytes,
            'is_locked' => $backup->is_locked,
            'is_successful' => $backup->is_successful,
            'created_at' => $backup->created_at?->toIso8601String(),
            'completed_at' => $backup->completed_at?->toIso8601String(),
        ];
    }
}
