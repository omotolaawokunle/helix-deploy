<?php

declare(strict_types=1);

namespace App\Modules\Databases\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Modules\Databases\Models\DatabaseBackupSchedule
 */
class BackupScheduleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            'engine' => $this->engine->value,
            'database' => $this->database,
            'destinationId' => (string) $this->backup_destination_id,
            'destinationName' => $this->whenLoaded('destination', fn () => $this->destination?->name),
            'cronExpression' => $this->cron_expression,
            'keepLast' => $this->keep_last,
            'enabled' => $this->enabled,
            'nextRunAt' => $this->enabled ? $this->next_run_at?->toIso8601String() : null,
            'createdAt' => $this->created_at?->toIso8601String(),
        ];
    }
}
