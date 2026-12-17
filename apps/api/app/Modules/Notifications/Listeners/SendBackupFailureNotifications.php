<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Listeners;

use App\Modules\Databases\Events\DatabaseBackupFailed;
use App\Modules\Notifications\Contracts\NotificationDispatcherInterface;
use App\Modules\Notifications\Enums\NotificationEvent;
use App\Modules\Notifications\Services\BackupMessageFactory;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SendBackupFailureNotifications
{
    public function __construct(
        private readonly NotificationDispatcherInterface $dispatcher,
        private readonly BackupMessageFactory $messages,
    ) {
    }

    public function handle(DatabaseBackupFailed $event): void
    {
        $backup = $event->backup;

        try {
            $this->dispatcher->dispatchEvent(
                (string) $backup->organization_id,
                NotificationEvent::DATABASE_BACKUP_FAILED,
                $this->messages->failed($backup),
            );
        } catch (Throwable $exception) {
            Log::error('Failed to queue a backup notification.', [
                'backupId' => $backup->getKey(),
                'message' => $exception->getMessage(),
            ]);
        }
    }
}
