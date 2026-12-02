<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Enums;

enum NotificationChannelType: string
{
    case EMAIL = 'email';

    public function label(): string
    {
        return match ($this) {
            self::EMAIL => 'Email',
        };
    }
}
