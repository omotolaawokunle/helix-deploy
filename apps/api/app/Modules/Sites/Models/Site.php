<?php

declare(strict_types=1);

namespace App\Modules\Sites\Models;

use App\Modules\Credentials\Models\Credential;
use App\Modules\BuildRunners\Enums\BuildStrategy;
use App\Modules\BuildRunners\Models\BuildRunner;
use App\Modules\Deployments\Models\Deployment;
use App\Modules\Deployments\Models\Release;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Pipelines\Models\Pipeline;
use App\Modules\Projects\Models\Environment;
use App\Modules\Projects\Models\Project;
use App\Modules\Servers\Models\Server;
use App\Modules\Shared\Concerns\OwnedByOrganization;
use App\Modules\Integrations\Enums\DnsStatus;
use App\Modules\Integrations\Models\ProjectDnsZone;
use App\Modules\Sites\Enums\DeployMode;
use App\Modules\Sites\Enums\DockerBuildMode;
use App\Modules\Sites\Enums\NodePM;
use App\Modules\Sites\Enums\PythonWSGI;
use App\Modules\Sites\Enums\Runtime;
use App\Modules\Sites\Enums\SiteStatus;
use App\Modules\Sites\Enums\SslChallenge;
use App\Modules\Sites\Enums\SslProvider;
use App\Modules\Sites\Enums\SslStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Str;

class Site extends Model
{
    use HasUuids;
    use OwnedByOrganization;

    protected $table = 'sites';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'build_strategy' => 'on_server',
        'maintenance_enabled' => false,
        'health_check_enabled' => false,
        'health_check_path' => '/',
        'auto_rollback_enabled' => false,
    ];

    protected $fillable = [
        'server_id',
        'organization_id',
        'project_id',
        'environment_id',
        'domain',
        'system_name',
        'aliases',
        'redirect_domains',
        'redirects',
        'domain_update',
        'webroot',
        'runtime',
        'deploy_mode',
        'repository_url',
        'repository_provider',
        'deploy_branch',
        'auto_deploy_enabled',
        'webhook_token',
        'webhook_secret_encrypted',
        'webhook_secret_nonce',
        'build_strategy',
        'build_runner_id',
        'pre_build_script',
        'pre_deploy_script',
        'post_deploy_script',
        'run_migrations',
        'build_assets',
        'health_check_enabled',
        'health_check_path',
        'auto_rollback_enabled',
        'docker_image',
        'docker_registry',
        'docker_compose_path',
        'docker_build_mode',
        'compose_project_name',
        'php_version',
        'node_pm',
        'python_wsgi',
        'go_binary_path',
        'go_service_name',
        'app_port',
        'status',
        'maintenance_enabled',
        'maintenance',
        'pipeline_id',
        'auto_create_dns',
        'is_apex',
        'project_dns_zone_id',
        'dns_zone_id',
        'dns_status',
        'dns_provider',
        'dns_record_ids',
        'dns_error',
        'enable_ssl',
        'ssl_status',
        'ssl_provider',
        'ssl_error',
        'ssl_challenge',
        'ssl_expires_at',
        'ssl_checked_at',
        'ssl_renewal_requested_at',
    ];

    protected $hidden = [
        'webhook_secret_encrypted',
        'webhook_secret_nonce',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'runtime' => Runtime::class,
            'deploy_mode' => DeployMode::class,
            'docker_build_mode' => DockerBuildMode::class,
            'node_pm' => NodePM::class,
            'python_wsgi' => PythonWSGI::class,
            'status' => SiteStatus::class,
            'build_strategy' => BuildStrategy::class,
            'aliases' => 'array',
            'redirect_domains' => 'array',
            'redirects' => 'array',
            'domain_update' => 'array',
            'dns_record_ids' => 'array',
            'queued_deploy' => 'array',
            'maintenance_enabled' => 'boolean',
            'maintenance' => 'array',
            'run_migrations' => 'boolean',
            'build_assets' => 'boolean',
            'health_check_enabled' => 'boolean',
            'auto_rollback_enabled' => 'boolean',
            'auto_deploy_enabled' => 'boolean',
            'auto_create_dns' => 'boolean',
            'is_apex' => 'boolean',
            'enable_ssl' => 'boolean',
            'app_port' => 'integer',
            'dns_status' => DnsStatus::class,
            'ssl_status' => SslStatus::class,
            'ssl_challenge' => SslChallenge::class,
            'ssl_provider' => SslProvider::class,
            'ssl_expires_at' => 'datetime',
            'ssl_checked_at' => 'datetime',
            'ssl_renewal_requested_at' => 'datetime',
        ];
    }

    /**
     * The site's name on its server: directories, nginx file, services and certificate.
     * It never changes, so changing the domain moves nothing. Use `domain` only for what
     * visitors type.
     */
    public function systemName(): string
    {
        return (string) ($this->system_name ?? $this->domain);
    }

    /**
     * Maintenance settings nginx is using at this moment, or null when the site is open.
     * Read from the database: long jobs hold a copy of the site from before it changed.
     *
     * @return array{message: string, secret: string}|null
     */
    public function activeMaintenance(): ?array
    {
        $current = $this->exists
            ? self::query()->withoutGlobalScope('owned_by_organization')->find($this->getKey(), ['id', 'maintenance_enabled', 'maintenance'])
            : $this;

        return $current?->maintenance_enabled === true && is_string($current->maintenance['secret'] ?? null)
            ? ['message' => (string) $current->maintenance['message'], 'secret' => $current->maintenance['secret']]
            : null;
    }

    /**
     * Every hostname nginx answers for this site.
     *
     * @return list<string>
     */
    public function hostnames(): array
    {
        return array_values(array_unique(array_filter(
            [$this->domain, ...($this->aliases ?? []), ...($this->redirect_domains ?? [])],
            static fn (mixed $name): bool => is_string($name) && $name !== '',
        )));
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    /**
     * The most recent deployment (any status), for lists and the site overview.
     *
     * Do not use latestOfMany(): PostgreSQL has no MAX(uuid), and Laravel's ofMany
     * always aggregates the primary key as a tie-breaker. A correlated subquery is
     * portable (Postgres + SQLite) and still eager-loads in one query per parent set.
     */
    public function latestDeployment(): HasOne
    {
        // A site's deployments always share its organization; the user's-current-org
        // scope would hide them when viewing an organization that is not selected.
        return $this->hasOne(Deployment::class)
            ->withoutGlobalScope('owned_by_organization')
            ->whereRaw(
                'deployments.id = (
                    select d.id from deployments as d
                    where d.site_id = deployments.site_id
                    order by d.created_at desc, d.id desc
                    limit 1
                )',
            );
    }

    /**
     * The environment that governs this site: its own, or its server's when it has none.
     * Sites created from the UI usually carry no environment of their own, so every
     * production guard must go through this rather than reading `environment` directly.
     */
    public function effectiveEnvironment(): ?Environment
    {
        $this->loadMissing(['environment', 'server.environment']);

        return $this->environment ?? $this->server?->environment;
    }

    public function isProduction(): bool
    {
        return (bool) $this->effectiveEnvironment()?->is_production;
    }

    public function deployments(): HasMany
    {
        return $this->hasMany(Deployment::class);
    }

    public function releases(): HasMany
    {
        return $this->hasMany(Release::class);
    }

    public function credentials(): MorphMany
    {
        return $this->morphMany(Credential::class, 'credentialable');
    }

    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(Pipeline::class);
    }

    public function preferredRunner(): BelongsTo
    {
        return $this->belongsTo(BuildRunner::class, 'build_runner_id');
    }

    public function projectDnsZone(): BelongsTo
    {
        return $this->belongsTo(ProjectDnsZone::class, 'project_dns_zone_id');
    }

    /**
     * Null when no renewal is under way. "stalled" means the job never reported back, most
     * likely because the worker for the provisioning queue is not running.
     */
    public function sslRenewalState(): ?string
    {
        if ($this->ssl_renewal_requested_at === null) {
            return null;
        }

        return $this->ssl_renewal_requested_at->isBefore(now()->subMinutes(20)) ? 'stalled' : 'pending';
    }

    public function canAutoDeploy(): bool
    {
        if ($this->deploy_mode === DeployMode::GIT) {
            return true;
        }

        if ($this->deploy_mode !== DeployMode::DOCKER || $this->docker_build_mode !== DockerBuildMode::BUILD) {
            return false;
        }

        return ($this->repository_url !== null && $this->repository_url !== '')
            && ($this->deploy_branch !== null && $this->deploy_branch !== '');
    }

    /**
     * False for Docker sites that pull a prebuilt image: they never check out code.
     */
    public function deploysFromRepository(): bool
    {
        $usesDocker = $this->runtime === Runtime::DOCKER || $this->deploy_mode === DeployMode::DOCKER;

        return ! $usesDocker || $this->docker_build_mode === DockerBuildMode::BUILD;
    }

    /**
     * Docker sites are excluded: `compose up` from an older release directory starts the
     * newest image again, so a rollback would report success without changing anything.
     */
    public function supportsAutoRollback(): bool
    {
        return $this->deploy_mode === DeployMode::GIT && $this->runtime !== Runtime::DOCKER;
    }

    public function hasWebhookCredentials(): bool
    {
        return $this->webhook_token !== null
            && $this->webhook_secret_encrypted !== null
            && $this->webhook_secret_nonce !== null;
    }

    /**
     * Stable Docker Compose project name for in-place redeploys on a host.
     */
    public function resolvedComposeProjectName(): string
    {
        $configured = $this->compose_project_name;

        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        return self::defaultComposeProjectName($this->systemName());
    }

    public static function defaultComposeProjectName(string $domain): string
    {
        $slug = Str::slug(strtolower($domain), '-');
        $slug = preg_replace('/[^a-z0-9_-]/', '', $slug) ?? '';

        if ($slug === '' || ! preg_match('/^[a-z]/', $slug)) {
            $slug = 'site'.($slug !== '' ? '-'.$slug : '');
        }

        return substr($slug, 0, 63);
    }
}
