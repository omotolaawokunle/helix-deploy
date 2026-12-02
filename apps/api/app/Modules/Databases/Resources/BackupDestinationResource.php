<?php

declare(strict_types=1);

namespace App\Modules\Databases\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Modules\Databases\Models\BackupDestination
 */
class BackupDestinationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            'name' => $this->name,
            'endpoint' => $this->endpoint,
            'region' => $this->region,
            'bucket' => $this->bucket,
            'prefix' => $this->prefix,
            'createdAt' => $this->created_at?->toIso8601String(),
        ];
    }
}
