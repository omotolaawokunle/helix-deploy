<?php

declare(strict_types=1);

namespace App\Modules\Notifications\DTOs;

use App\Modules\Notifications\Enums\NotificationChannelType;

final readonly class NotificationChannelDTO
{
    /**
     * @param list<string> $recipients
     * @param list<string> $events
     */
    public function __construct(
        public string $name,
        public NotificationChannelType $type,
        public array $recipients,
        public array $events,
        public bool $enabled = true,
    ) {
    }
}
