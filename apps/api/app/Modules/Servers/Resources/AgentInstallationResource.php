<?php

declare(strict_types=1);

namespace App\Modules\Servers\Resources;

use App\Modules\Servers\DTOs\AgentInstallation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AgentInstallation
 */
class AgentInstallationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'command' => $this->command,
            'expiresAt' => $this->expiresAt->toIso8601String(),
        ];
    }
}
