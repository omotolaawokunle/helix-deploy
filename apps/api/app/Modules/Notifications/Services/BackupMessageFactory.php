<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Services;

use App\Modules\Databases\Models\DatabaseBackup;
use App\Modules\Notifications\DTOs\NotificationMessage;

final class BackupMessageFactory
{
    public function failed(DatabaseBackup $backup): NotificationMessage
    {
        $path = $this->path($backup);

        return new NotificationMessage(
            title: "Database backup failed: {$backup->database}",
            summary: (string) $backup->error,
            details: [
                'Database' => $backup->database,
                'Server' => $backup->server_name,
                'Started by' => $backup->schedule_id !== null ? 'Schedule' : 'A person',
            ],
            url: $path !== null ? rtrim((string) config('helixdeploy.spa_url'), '/').$path : null,
            urlLabel: 'View backups',
        );
    }

    /** The app path to the backups, or null when the server is gone. */
    public function path(DatabaseBackup $backup): ?string
    {
        return $backup->server_id !== null ? "/servers/{$backup->server_id}?tab=databases" : null;
    }
}
