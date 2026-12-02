<?php

declare(strict_types=1);

namespace App\Modules\Databases\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Modules\Databases\Models\DatabaseBackup
 */
class DatabaseBackupResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            'serverId' => $this->server_id,
            'serverName' => $this->server_name,
            'engine' => $this->engine->value,
            'database' => $this->database,
            'destinationName' => $this->whenLoaded('destination', fn () => $this->destination?->name),
            'scheduled' => $this->schedule_id !== null,
            'status' => $this->status->value,
            'sizeBytes' => $this->size_bytes,
            'error' => $this->error,
            'finishedAt' => $this->finished_at?->toIso8601String(),
            'createdAt' => $this->created_at?->toIso8601String(),
        ];
    }
}
