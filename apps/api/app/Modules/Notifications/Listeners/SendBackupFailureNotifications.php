<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Listeners;

use App\Modules\Databases\Events\DatabaseBackupFailed;
use App\Modules\Notifications\Contracts\NotificationDispatcherInterface;
use App\Modules\Notifications\DTOs\NotificationMessage;
use App\Modules\Notifications\Enums\NotificationEvent;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SendBackupFailureNotifications
{
    public function __construct(
        private readonly NotificationDispatcherInterface $dispatcher,
    ) {
    }

    public function handle(DatabaseBackupFailed $event): void
    {
        $backup = $event->backup;

        try {
            $this->dispatcher->dispatchEvent(
                (string) $backup->organization_id,
                NotificationEvent::DATABASE_BACKUP_FAILED,
                new NotificationMessage(
                    title: "Database backup failed: {$backup->database}",
                    summary: (string) $backup->error,
                    details: [
                        'Database' => $backup->database,
                        'Server' => $backup->server_name,
                        'Started by' => $backup->schedule_id !== null ? 'Schedule' : 'A person',
                    ],
                    url: $backup->server_id !== null
                        ? rtrim((string) config('helixdeploy.spa_url'), '/')."/servers/{$backup->server_id}?tab=databases"
                        : null,
                    urlLabel: 'View backups',
                ),
            );
        } catch (Throwable $exception) {
            Log::error('Failed to queue a backup notification.', [
                'backupId' => $backup->getKey(),
                'message' => $exception->getMessage(),
            ]);
        }
    }
}
