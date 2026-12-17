<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Resources;

use App\Modules\Notifications\Models\UserNotification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin UserNotification
 */
class UserNotificationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            'organizationId' => (string) $this->organization_id,
            'event' => $this->event->value,
            'title' => $this->title,
            'summary' => $this->summary,
            'path' => $this->path,
            'pathLabel' => $this->path_label,
            'readAt' => $this->read_at?->toIso8601String(),
            'createdAt' => $this->created_at?->toIso8601String(),
        ];
    }
}
