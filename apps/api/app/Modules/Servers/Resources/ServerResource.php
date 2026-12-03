<?php

declare(strict_types=1);

namespace App\Modules\Servers\Resources;

use App\Modules\Servers\Services\ServerSslOverviewBuilder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Modules\Servers\Models\Server
 */
class ServerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            'hostname' => $this->hostname,
            'ipAddress' => $this->ip_address,
            'connectionType' => $this->connection_type->value,
            'hasSshKey' => $this->credential_id !== null,
            'agent' => $this->whenLoaded('agent', fn (): ?array => $this->agent?->isEnrolled() !== true ? null : [
                'version' => $this->agent->version,
                'hostname' => $this->agent->hostname,
                'arch' => $this->agent->arch,
                'enrolledAt' => $this->agent->enrolled_at?->toIso8601String(),
            ]),
            'sshPort' => $this->ssh_port,
            'sshUser' => $this->ssh_user,
            'provider' => $this->provider?->value,
            'providerInstanceId' => $this->provider_instance_id,
            'region' => $this->region,
            'serverType' => $this->server_type,
            'os' => $this->os,
            'phpVersion' => $this->php_version,
            'nodeVersion' => $this->node_version,
            'status' => $this->status?->value,
            'managementMode' => $this->management_mode?->value,
            'environment' => $this->whenLoaded('environment', fn () => $this->environment === null ? null : EnvironmentResource::make($this->environment)),
            'project' => $this->whenLoaded('project', fn () => $this->project === null ? null : ProjectResource::make($this->project)),
            'tags' => $this->tags ?? [],
            'installedServices' => $this->installed_services ?? [],
            'healthStatus' => $this->health_status,
            'sslSummary' => $this->when(
                array_key_exists('active_ssl_count', $this->resource->getAttributes()),
                fn (): ?array => app(ServerSslOverviewBuilder::class)->buildListSummary($this->resource),
            ),
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
        ];
    }
}
