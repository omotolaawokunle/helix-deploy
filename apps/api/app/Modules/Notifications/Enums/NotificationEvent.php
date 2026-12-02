<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Enums;

enum NotificationEvent: string
{
    case DEPLOYMENT_SUCCEEDED = 'deployment.succeeded';
    case DEPLOYMENT_FAILED = 'deployment.failed';
    case DEPLOYMENT_ROLLED_BACK = 'deployment.rolled_back';
    case DATABASE_BACKUP_FAILED = 'database.backup_failed';

    public function label(): string
    {
        return match ($this) {
            self::DEPLOYMENT_SUCCEEDED => 'Deploy succeeded',
            self::DEPLOYMENT_FAILED => 'Deploy or rollback failed',
            self::DEPLOYMENT_ROLLED_BACK => 'Site rolled back',
            self::DATABASE_BACKUP_FAILED => 'Database backup failed',
        };
    }
}
