<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Services;

use App\Modules\Notifications\Contracts\NotificationDispatcherInterface;
use App\Modules\Notifications\DTOs\NotificationMessage;
use App\Modules\Notifications\Enums\NotificationChannelType;
use App\Modules\Notifications\Enums\NotificationEvent;
use App\Modules\Notifications\Mail\NotificationMail;
use App\Modules\Notifications\Models\NotificationChannel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

final class NotificationDispatcher implements NotificationDispatcherInterface
{
    public function dispatchEvent(string $organizationId, NotificationEvent $event, NotificationMessage $message): int
    {
        $channels = $this->enabledChannels($organizationId)
            ->get()
            ->filter(static fn (NotificationChannel $channel): bool => in_array($event->value, $channel->events, true));

        $channels->each(fn (NotificationChannel $channel) => $this->send($channel, $message));

        return $channels->count();
    }

    public function dispatchMessage(string $organizationId, ?string $channelId, NotificationMessage $message): int
    {
        // Pipeline stages keep the id as free-form JSON; PostgreSQL rejects a malformed uuid.
        if ($channelId !== null && ! Str::isUuid($channelId)) {
            return 0;
        }

        $channels = $this->enabledChannels($organizationId)
            ->when($channelId !== null, static fn (Builder $query) => $query->whereKey($channelId))
            ->get();

        $channels->each(fn (NotificationChannel $channel) => $this->send($channel, $message));

        return $channels->count();
    }

    public function send(NotificationChannel $channel, NotificationMessage $message): void
    {
        match ($channel->type) {
            NotificationChannelType::EMAIL => $this->sendEmail($channel, $message),
        };
    }

    /**
     * One email per recipient: addresses stay private to each other, and a retry after
     * one bad address does not send the others a second copy.
     */
    private function sendEmail(NotificationChannel $channel, NotificationMessage $message): void
    {
        foreach ($channel->recipients() as $recipient) {
            Mail::to($recipient)->queue(new NotificationMail($message));
        }
    }

    /**
     * @return Builder<NotificationChannel>
     */
    private function enabledChannels(string $organizationId): Builder
    {
        return NotificationChannel::query()
            ->withoutGlobalScope('owned_by_organization')
            ->where('organization_id', $organizationId)
            ->where('enabled', true);
    }
}
