<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Events;

use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Notifications\Resources\UserNotificationResource;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** Puts a new notification in the recipient's open tabs without a reload. */
class UserNotificationCreated implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(
        public readonly UserNotification $notification,
    ) {
    }

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('App.Models.User.'.$this->notification->user_id),
        ];
    }

    public function broadcastAs(): string
    {
        return 'notification.created';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return (new UserNotificationResource($this->notification))->resolve();
    }
}
