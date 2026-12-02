<?php

declare(strict_types=1);

namespace App\Modules\Notifications\DTOs;

/**
 * What to say, independent of how a channel delivers it. Plain values only: messages are
 * queued, and must describe what happened even if the records change or go away.
 */
final readonly class NotificationMessage
{
    /**
     * @param array<string, string> $details Label => value, in display order.
     */
    public function __construct(
        public string $title,
        public string $summary,
        public array $details = [],
        public ?string $output = null,
        public ?string $url = null,
        public ?string $urlLabel = null,
    ) {
    }
}
