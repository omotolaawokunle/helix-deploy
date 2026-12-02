<?php

declare(strict_types=1);

namespace App\Modules\Databases\Enums;

enum DatabaseTaskStatus: string
{
    case PENDING = 'pending';
    case RUNNING = 'running';
    case SUCCEEDED = 'succeeded';
    case FAILED = 'failed';

    /**
     * @return list<string>
     */
    public static function active(): array
    {
        return [self::PENDING->value, self::RUNNING->value];
    }
}
