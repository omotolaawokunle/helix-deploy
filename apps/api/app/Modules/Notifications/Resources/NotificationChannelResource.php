<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Modules\Notifications\Models\NotificationChannel
 */
class NotificationChannelResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            'organizationId' => (string) $this->organization_id,
            'name' => $this->name,
            'type' => $this->type->value,
            'recipients' => $this->recipients(),
            'events' => $this->events,
            'enabled' => $this->enabled,
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
        ];
    }
}
