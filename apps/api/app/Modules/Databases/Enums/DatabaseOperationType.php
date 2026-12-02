<?php

declare(strict_types=1);

namespace App\Modules\Databases\Enums;

enum DatabaseOperationType: string
{
    case CREATE_DATABASE = 'create_database';
    case DROP_DATABASE = 'drop_database';
    case CREATE_USER = 'create_user';
    case DROP_USER = 'drop_user';
    case RESTORE_NEW = 'restore_new';
    case RESTORE_OVER = 'restore_over';

    public function createsDatabase(): bool
    {
        return in_array($this, [self::CREATE_DATABASE, self::RESTORE_NEW], true);
    }

    public function isRestore(): bool
    {
        return in_array($this, [self::RESTORE_NEW, self::RESTORE_OVER], true);
    }
}
