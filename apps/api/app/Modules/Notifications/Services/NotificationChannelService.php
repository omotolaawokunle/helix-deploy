<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Services;

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Notifications\DTOs\NotificationChannelDTO;
use App\Modules\Notifications\Models\NotificationChannel;
use App\Modules\Organizations\Models\Organization;
use Illuminate\Support\Facades\DB;

final class NotificationChannelService
{
    public function create(Organization $org, User $actor, NotificationChannelDTO $dto): NotificationChannel
    {
        return DB::transaction(function () use ($org, $actor, $dto): NotificationChannel {
            $channel = NotificationChannel::query()->create([
                'organization_id' => (string) $org->getKey(),
                'created_by' => (string) $actor->getKey(),
                ...$this->attributes($dto),
            ]);

            AuditLog::record(
                operation: 'notification_channel.created',
                resource: $channel,
                afterState: self::auditState($channel),
            );

            return $channel;
        });
    }

    public function update(NotificationChannel $channel, NotificationChannelDTO $dto): NotificationChannel
    {
        return DB::transaction(function () use ($channel, $dto): NotificationChannel {
            $before = self::auditState($channel);
            $channel->fill($this->attributes($dto))->save();

            AuditLog::record(
                operation: 'notification_channel.updated',
                resource: $channel,
                beforeState: $before,
                afterState: self::auditState($channel),
            );

            return $channel;
        });
    }

    public function delete(NotificationChannel $channel): void
    {
        DB::transaction(function () use ($channel): void {
            AuditLog::record(
                operation: 'notification_channel.deleted',
                resource: $channel,
                beforeState: self::auditState($channel),
            );

            $channel->delete();
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(NotificationChannelDTO $dto): array
    {
        return [
            'name' => $dto->name,
            'type' => $dto->type,
            'config' => ['recipients' => $dto->recipients],
            'events' => $dto->events,
            'enabled' => $dto->enabled,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function auditState(NotificationChannel $channel): array
    {
        return [
            'name' => $channel->name,
            'type' => $channel->type->value,
            'recipients' => $channel->recipients(),
            'events' => $channel->events,
            'enabled' => $channel->enabled,
        ];
    }
}
