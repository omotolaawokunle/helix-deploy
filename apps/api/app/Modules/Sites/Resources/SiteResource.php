<?php

declare(strict_types=1);

namespace App\Modules\Sites\Resources;

use App\Modules\BuildRunners\Enums\BuildStrategy;
use App\Modules\Commands\Models\Command;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Sites\Actions\RequestSiteMaintenanceAction;
use App\Modules\Sites\Enums\GitProvider;
use App\Modules\Sites\Enums\SiteStatus;
use App\Modules\Sites\Enums\SslProvider;
use App\Modules\Sites\Enums\SslStatus;
use App\Modules\Sites\Services\GitProviderService;
use App\Modules\Sites\Services\NginxMaintenanceConfig;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Modules\Sites\Models\Site
 */
class SiteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            'organizationId' => $this->organization_id,
            'serverId' => $this->server_id,
            'projectId' => $this->project_id,
            'environmentId' => $this->environment_id,
            'isProduction' => $this->resource->isProduction(),
            // Evaluated by the policies the endpoints enforce, so the UI matches them.
            'can' => [
                'deploy' => (bool) $request->user()?->can('execute', $this->resource),
                'update' => (bool) $request->user()?->can('update', $this->resource),
                'delete' => (bool) $request->user()?->can('delete', $this->resource),
                'renewSsl' => (bool) $request->user()?->can('renewSsl', $this->resource),
                'runCommands' => $this->server !== null
                    && (bool) $request->user()?->can('create', [Command::class, $this->server]),
            ],
            'server' => $this->whenLoaded('server', fn () => $this->server === null ? null : [
                'id' => (string) $this->server->getKey(),
                'hostname' => $this->server->hostname,
            ]),
            'latestDeployment' => $this->whenLoaded('latestDeployment', fn () => $this->latestDeployment === null ? null : [
                'id' => (string) $this->latestDeployment->getKey(),
                'type' => $this->latestDeployment->type->value,
                'status' => $this->latestDeployment->status->value,
                'branch' => $this->latestDeployment->branch,
                'commitHash' => $this->latestDeployment->commit_hash,
                'commitMessage' => $this->latestDeployment->commit_message,
                'triggeredByName' => $this->latestDeployment->triggeredBy?->name,
                'createdAt' => $this->latestDeployment->created_at?->toIso8601String(),
                'finishedAt' => $this->latestDeployment->finished_at?->toIso8601String(),
            ]),
            'queuedDeploy' => is_array($this->queued_deploy) ? [
                'branch' => $this->queued_deploy['branch'] ?? null,
                'commitHash' => $this->queued_deploy['commitHash'] ?? null,
                'commitMessage' => $this->queued_deploy['commitMessage'] ?? null,
                'queuedAt' => $this->queued_deploy['queuedAt'] ?? null,
            ] : null,
            'domain' => $this->domain,
            'aliases' => $this->aliases ?? [],
            'redirectDomains' => $this->redirect_domains ?? [],
            'redirects' => $this->redirects ?? [],
            'domainUpdate' => is_array($this->domain_update) ? [
                'status' => $this->domain_update['status'],
                'error' => $this->domain_update['error'] ?? null,
                'code' => $this->domain_update['code'] ?? null,
                'domain' => $this->domain_update['domain'],
                'aliases' => $this->domain_update['aliases'],
                'redirectDomains' => $this->domain_update['redirectDomains'],
                'redirects' => $this->domain_update['redirects'],
            ] : null,
            'webroot' => $this->webroot,
            'runtime' => $this->runtime->value,
            'deploysFromRepository' => $this->resource->deploysFromRepository(),
            'deployMode' => $this->deploy_mode->value,
            'repositoryUrl' => $this->repository_url,
            'repositoryProvider' => $this->repository_provider,
            'gitCredentialConfigured' => $this->gitCredentialConfigured(),
            'deployBranch' => $this->deploy_branch,
            'autoDeployEnabled' => (bool) $this->auto_deploy_enabled,
            'webhookUrl' => $this->webhookUrl(),
            'hasWebhookSecret' => $this->hasWebhookCredentials(),
            'preDeployScript' => $this->pre_deploy_script,
            'postDeployScript' => $this->post_deploy_script,
            'preBuildScript' => $this->pre_build_script,
            'buildStrategy' => $this->build_strategy instanceof BuildStrategy
                ? $this->build_strategy->value
                : $this->build_strategy,
            'buildRunnerId' => $this->build_runner_id,
            'runMigrations' => $this->run_migrations,
            'buildAssets' => $this->build_assets,
            'healthCheckEnabled' => (bool) $this->health_check_enabled,
            'healthCheckPath' => $this->health_check_path ?? '/',
            'autoRollbackEnabled' => (bool) $this->auto_rollback_enabled,
            'dockerImage' => $this->docker_image,
            'dockerRegistry' => $this->docker_registry,
            'dockerComposePath' => $this->docker_compose_path,
            'dockerBuildMode' => $this->docker_build_mode?->value,
            'composeProjectName' => $this->compose_project_name,
            'resolvedComposeProjectName' => $this->resolvedComposeProjectName(),
            'phpVersion' => $this->php_version,
            'nodePm' => $this->node_pm?->value,
            'pythonWsgi' => $this->python_wsgi?->value,
            'goBinaryPath' => $this->go_binary_path,
            'goServiceName' => $this->go_service_name,
            'appPort' => $this->app_port,
            'pipelineId' => $this->pipeline_id,
            'status' => $this->status instanceof SiteStatus ? $this->status->value : $this->status,
            'maintenance' => $this->maintenanceState($request),
            'autoCreateDns' => $this->auto_create_dns,
            'isApex' => $this->is_apex,
            'projectDnsZoneId' => $this->project_dns_zone_id,
            'dnsZoneId' => $this->dns_zone_id,
            'dnsStatus' => $this->dns_status instanceof \App\Modules\Integrations\Enums\DnsStatus
                ? $this->dns_status->value
                : $this->dns_status,
            'dnsProvider' => $this->dns_provider,
            'dnsRecordIds' => $this->dns_record_ids ?? [],
            'dnsError' => $this->dns_error,
            'enableSsl' => $this->enable_ssl,
            'sslStatus' => $this->ssl_status instanceof SslStatus ? $this->ssl_status->value : $this->ssl_status,
            'sslProvider' => $this->ssl_provider instanceof SslProvider ? $this->ssl_provider->value : $this->ssl_provider,
            'sslError' => $this->ssl_error,
            'sslChallenge' => $this->ssl_challenge instanceof \App\Modules\Sites\Enums\SslChallenge
                ? $this->ssl_challenge->value
                : $this->ssl_challenge,
            'sslExpiresAt' => $this->ssl_expires_at?->toIso8601String(),
            'sslRenewal' => $this->resource->sslRenewalState(),
            'sslCheckedAt' => $this->ssl_checked_at?->toIso8601String(),
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function maintenanceState(Request $request): array
    {
        $settings = $this->maintenance ?? [];
        $next = RequestSiteMaintenanceAction::pendingChange($this->resource);
        $secret = $settings['secret'] ?? null;

        return [
            'enabled' => (bool) $this->maintenance_enabled,
            'message' => $settings['message'] ?? null,
            'startedAt' => $this->maintenance_enabled ? ($settings['startedAt'] ?? null) : null,
            'pending' => $next === null ? null : ($next['enabled'] ? 'on' : 'off'),
            'error' => $settings['error'] ?? ($next === null && isset($settings['next'])
                ? 'The change was not picked up. Check that the worker for the commands queue is running.'
                : null),
            // Opens the real site, so only for those who may deploy it.
            'previewUrl' => $this->maintenance_enabled && is_string($secret) && $request->user()?->can('execute', $this->resource)
                ? sprintf(
                    '%s://%s/?%s=%s',
                    $this->ssl_status === SslStatus::ACTIVE ? 'https' : 'http',
                    $this->domain,
                    NginxMaintenanceConfig::COOKIE,
                    $secret,
                )
                : null,
        ];
    }

    private function gitCredentialConfigured(): bool
    {
        $providerValue = $this->repository_provider;

        if ($providerValue === null || $providerValue === '') {
            return false;
        }

        $provider = GitProvider::tryFrom((string) $providerValue);

        if ($provider === null) {
            return false;
        }

        $organization = $this->organization;

        if (! $organization instanceof Organization && $this->organization_id !== null) {
            $organization = Organization::query()->find($this->organization_id);
        }

        if (! $organization instanceof Organization) {
            return false;
        }

        return app(GitProviderService::class)->hasProviderToken($organization, $provider);
    }

    private function webhookUrl(): ?string
    {
        if ($this->webhook_token === null || $this->webhook_token === '') {
            return null;
        }

        return rtrim((string) config('app.url'), '/').'/api/v1/hooks/sites/'.$this->webhook_token;
    }
}
