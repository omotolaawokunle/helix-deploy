<?php

declare(strict_types=1);

namespace App\Modules\Databases\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Modules\Databases\Models\DatabaseOperation
 */
class DatabaseOperationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            'engine' => $this->engine->value,
            'type' => $this->type->value,
            'database' => $this->database,
            'username' => $this->username,
            'keptAs' => $this->kept_as,
            'status' => $this->status->value,
            'error' => $this->error,
            'triggeredByName' => $this->whenLoaded('triggeredBy', fn () => $this->triggeredBy?->name),
            'finishedAt' => $this->finished_at?->toIso8601String(),
            'createdAt' => $this->created_at?->toIso8601String(),
        ];
    }
}
