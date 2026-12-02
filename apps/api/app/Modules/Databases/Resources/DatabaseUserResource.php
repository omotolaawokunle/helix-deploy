<?php

declare(strict_types=1);

namespace App\Modules\Databases\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Modules\Databases\Models\DatabaseUser
 */
class DatabaseUserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            'engine' => $this->engine->value,
            'username' => $this->username,
            'database' => $this->database,
            'createdAt' => $this->created_at?->toIso8601String(),
        ];
    }
}
