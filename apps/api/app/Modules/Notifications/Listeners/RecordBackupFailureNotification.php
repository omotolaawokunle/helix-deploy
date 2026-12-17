<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Listeners;

use App\Modules\Databases\Events\DatabaseBackupFailed;
use App\Modules\Notifications\Enums\NotificationEvent;
use App\Modules\Notifications\Services\BackupMessageFactory;
use App\Modules\Notifications\Services\InAppNotificationService;
use App\Modules\Servers\Models\Server;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Puts failed backups in the bell of everyone who can see the server. */
final class RecordBackupFailureNotification
{
    public function __construct(
        private readonly InAppNotificationService $notifications,
        private readonly BackupMessageFactory $messages,
    ) {
    }

    public function handle(DatabaseBackupFailed $event): void
    {
        $backup = $event->backup;

        try {
            $projectId = $backup->server_id !== null
                ? Server::query()
                    ->withoutGlobalScope('owned_by_organization')
                    ->whereKey($backup->server_id)
                    ->value('project_id')
                : null;

            $this->notifications->notify(
                (string) $backup->organization_id,
                NotificationEvent::DATABASE_BACKUP_FAILED,
                $this->messages->failed($backup),
                $this->messages->path($backup),
                $projectId !== null ? (string) $projectId : null,
            );
        } catch (Throwable $exception) {
            Log::error('Failed to record a backup notification.', [
                'backupId' => $backup->getKey(),
                'message' => $exception->getMessage(),
            ]);
        }
    }
}
