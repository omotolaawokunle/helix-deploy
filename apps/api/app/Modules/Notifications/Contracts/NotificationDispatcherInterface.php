<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Contracts;

use App\Modules\Notifications\DTOs\NotificationMessage;
use App\Modules\Notifications\Enums\NotificationEvent;
use App\Modules\Notifications\Models\NotificationChannel;

interface NotificationDispatcherInterface
{
    /**
     * Queues the message on every enabled channel subscribed to the event.
     *
     * @return int Number of channels it was queued on.
     */
    public function dispatchEvent(string $organizationId, NotificationEvent $event, NotificationMessage $message): int;

    /**
     * Queues the message on one enabled channel, or on all of them when no channel is
     * given, whatever events they subscribe to.
     *
     * @return int Number of channels it was queued on.
     */
    public function dispatchMessage(string $organizationId, ?string $channelId, NotificationMessage $message): int;

    public function send(NotificationChannel $channel, NotificationMessage $message): void;
}
