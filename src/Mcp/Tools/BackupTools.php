<?php

namespace Xolli\PelicanMcp\Mcp\Tools;

use App\Enums\BackupStatus;
use App\Enums\ServerState;
use App\Enums\SubuserPermission;
use App\Facades\Activity;
use App\Models\Backup;
use App\Models\Server;
use App\Repositories\Daemon\DaemonBackupRepository;
use App\Services\Backups\DeleteBackupService;
use App\Services\Backups\DownloadLinkService;
use App\Services\Backups\InitiateBackupService;
use App\Services\Backups\ServerRestoreService;
use Xolli\PelicanMcp\Mcp\ToolContext;
use Xolli\PelicanMcp\Mcp\ToolException;
use Xolli\PelicanMcp\Support\Scopes;

class BackupTools extends ToolGroup
{
    public function tools(): array
    {
        $backup = ['backup' => self::str('Backup uuid (from list_backups).')];

        return [
            $this->tool('list_backups', 'List backups', 'List the backups of a server with their status, size and lock state.',
                Scopes::BACKUPS, self::serverProp(), ['server'],
                fn (array $a, ToolContext $ctx) => $this->list($a, $ctx), ['readOnly' => true]),

            $this->tool('create_backup', 'Create backup', 'Start a new backup of a server. It runs in the background: check list_backups for completion.',
                Scopes::BACKUPS, self::serverProp() + ['name' => self::str('Optional name.'), 'ignored' => self::strings('Optional paths/patterns to exclude.'), 'locked' => self::bool('Lock it against deletion (needs the delete permission).')], ['server'],
                fn (array $a, ToolContext $ctx) => $this->create($a, $ctx)),

            $this->tool('restore_backup', 'Restore backup', 'Restore a backup over the server files. With truncate=true ALL current files are deleted first. Cannot be undone: confirm with the user.',
                Scopes::BACKUPS, self::serverProp() + $backup + ['truncate' => self::bool('Delete all files before restoring. Default false.')], ['server', 'backup'],
                fn (array $a, ToolContext $ctx) => $this->restore($a, $ctx), ['destructive' => true]),

            $this->tool('delete_backup', 'Delete backup', 'Permanently delete a backup. Cannot be undone.',
                Scopes::BACKUPS, self::serverProp() + $backup, ['server', 'backup'],
                fn (array $a, ToolContext $ctx) => $this->delete($a, $ctx), ['destructive' => true]),

            $this->tool('toggle_backup_lock', 'Lock / unlock backup', 'Toggle the lock that protects a backup from deletion.',
                Scopes::BACKUPS, self::serverProp() + $backup, ['server', 'backup'],
                fn (array $a, ToolContext $ctx) => $this->toggleLock($a, $ctx)),

            $this->tool('get_backup_download_url', 'Get backup download link', 'Create a temporary download link for a backup archive.',
                Scopes::BACKUPS, self::serverProp() + $backup, ['server', 'backup'],
                fn (array $a, ToolContext $ctx) => $this->download($a, $ctx), ['readOnly' => true]),
        ];
    }

    private function find(Server $server, mixed $uuid): Backup
    {
        $backup = $server->backups()->where('uuid', (string) $uuid)->first();
        if (!$backup) {
            throw new ToolException("Backup \"$uuid\" not found on this server. Use list_backups.");
        }

        return $backup;
    }

    private static function format(Backup $b): array
    {
        return [
            'uuid' => $b->uuid,
            'name' => $b->name,
            'status' => $b->status?->value ?? null,
            'is_successful' => (bool) $b->is_successful,
            'is_locked' => (bool) $b->is_locked,
            'size_mb' => $b->bytes ? round($b->bytes / 1048576, 1) : 0,
            'created_at' => $b->created_at?->toIso8601String(),
            'completed_at' => $b->completed_at?->toIso8601String(),
        ];
    }

    private function list(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], SubuserPermission::BackupRead, false);

        return [
            'backup_limit' => $server->backup_limit,
            'backups' => $server->backups()->latest()->limit(100)->get()->map(fn (Backup $b) => self::format($b))->values()->all(),
        ];
    }

    private function create(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], SubuserPermission::BackupCreate);
        $ignored = is_array($a['ignored'] ?? null) ? array_map('strval', $a['ignored']) : [];
        $locked = ($a['locked'] ?? false) && $ctx->user->can(SubuserPermission::BackupDelete, $server);

        $action = app(InitiateBackupService::class)->setIgnoredFiles($ignored)->setIncludeConfig(true)->setIsLocked($locked);

        $backup = Activity::event('server:backup.start')->transaction(function ($log) use ($action, $server, $a, $locked, $ctx) {
            $server->newQuery()->whereKey($server->getKey())->lockForUpdate()->value('id');
            $backup = $action->handle($server, isset($a['name']) ? (string) $a['name'] : null);
            $log->subject($backup)->property(['name' => $backup->name, 'locked' => $locked, 'via' => 'mcp', 'mcp_client' => $ctx->token->name]);

            return $backup;
        });

        return ['message' => 'Backup started.', 'backup' => self::format($backup)];
    }

    private function restore(array $a, ToolContext $ctx): string
    {
        $server = $ctx->server($a['server'], SubuserPermission::BackupRestore, false);
        $backup = $this->find($server, $a['backup']);
        $truncate = (bool) ($a['truncate'] ?? false);

        if (!is_null($server->status)) {
            throw new ToolException('This server is not in a state that allows a backup restore right now.');
        }
        if ($backup->status !== BackupStatus::Successful) {
            throw new ToolException('This backup cannot be restored: it is not completed or it failed.');
        }

        $restoreService = app(ServerRestoreService::class);
        $log = Activity::event('server:backup.restore')->subject($backup)->property(['name' => $backup->name, 'truncate' => $truncate, 'via' => 'mcp']);

        $restoreService->whileRestoring($backup, function () use ($restoreService, $log, $backup, $server, $truncate, $ctx) {
            if ($restoreService->isRestoringIntoNewServer($backup, $server->node_id)) {
                throw new ToolException(trans('admin/backup.restore.restoring_into_new_server'));
            }

            $log->transaction(function () use ($backup, $server, $truncate, $ctx) {
                $url = app(DownloadLinkService::class)->handle($backup, $ctx->user);
                $server->update(['status' => ServerState::RestoringBackup]);
                app(DaemonBackupRepository::class)->setServer($server)->restore($backup, $url, $truncate);
            });
        });

        return "Restore of \"{$backup->name}\" started on {$server->name}" . ($truncate ? ' (files were wiped first)' : '') . '.';
    }

    private function delete(array $a, ToolContext $ctx): string
    {
        $server = $ctx->server($a['server'], SubuserPermission::BackupDelete, false);
        $backup = $this->find($server, $a['backup']);

        if ($backup->is_locked && $backup->status !== BackupStatus::Failed) {
            throw new ToolException('This backup is locked. Unlock it with toggle_backup_lock first.');
        }

        app(DeleteBackupService::class)->handle($backup);
        $this->log($ctx, 'server:backup.delete', ['name' => $backup->name, 'failed' => !$backup->is_successful], $backup);

        return "Backup \"{$backup->name}\" deleted.";
    }

    private function toggleLock(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], SubuserPermission::BackupDelete, false);
        $backup = $this->find($server, $a['backup']);
        $event = $backup->is_locked ? 'server:backup.unlock' : 'server:backup.lock';

        $backup->update(['is_locked' => !$backup->is_locked]);
        $this->log($ctx, $event, ['name' => $backup->name], $backup);

        return self::format($backup->refresh());
    }

    private function download(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'], SubuserPermission::BackupDownload, false);
        $backup = $this->find($server, $a['backup']);

        $url = app(DownloadLinkService::class)->handle($backup, $ctx->user);
        $this->log($ctx, 'server:backup.download', ['name' => $backup->name], $backup);

        return ['url' => $url];
    }
}
