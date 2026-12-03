<?php

declare(strict_types=1);

namespace App\Modules\Sites\Services;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Credentials\Contracts\CredentialVaultInterface;
use App\Modules\Credentials\Enums\CredentialType;
use App\Modules\Credentials\Models\Credential;
use App\Modules\Credentials\RoutineCredentialUse;
use App\Modules\Deployments\Models\Deployment;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Sites\Models\Site;
use App\Packages\SSH\Contracts\SSHConnectionInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

class EnvFileManager
{
    public function __construct(
        private readonly CredentialVaultInterface $credentialVault,
        private readonly SiteDeployPathResolver $deployPathResolver,
        private readonly EnvVarValueResolver $envVarValueResolver,
    ) {}

    public function generate(Site $site, Organization $org): string
    {
        return $this->contents($this->variables($site, $org), $org);
    }

    /**
     * @param  Collection<int, Credential>  $variables
     */
    private function contents(Collection $variables, Organization $org): string
    {
        $lines = [];
        $byName = $variables->keyBy('name');

        foreach ($variables as $credential) {
            $value = $this->envVarValueResolver->resolveExpanded($credential, $byName, $org);
            $lines[] = $credential->name.'='.$this->quoteEnvValue($value);
            sodium_memzero($value);
        }

        if ($lines === []) {
            return '';
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * Writes one audit entry with the names of the variables, instead of one for each variable.
     * It is also written when something fails, because the values may have been read by then.
     */
    public function writeTo(
        Site $site,
        Organization $org,
        SSHConnectionInterface $ssh,
        string $remotePath,
        ?Deployment $deployment = null,
    ): void {
        $variables = $this->variables($site, $org);
        $written = false;

        try {
            $content = RoutineCredentialUse::recordedByCaller(fn (): string => $this->contents($variables, $org));
            $written = $ssh->upload($content, $remotePath);

            if (! $written) {
                throw new \RuntimeException('Failed to upload .env file to server.');
            }
        } finally {
            $this->recordUse($site, $variables, $written, $deployment);
        }
    }

    public function sync(
        Site $site,
        Organization $org,
        SSHConnectionInterface $ssh,
        ?Deployment $deployment = null,
    ): void {
        $remotePath = $this->cachedRemotePath($site) ?? $this->remotePath($site);

        $this->writeTo($site, $org, $ssh, $remotePath, $deployment);

        $owner = $this->webrootOwner($site);

        $ssh->run(sprintf('sudo chmod 640 %s', escapeshellarg($remotePath)))->throw();
        $ssh->run(sprintf('sudo chown %s %s', escapeshellarg($owner.':www-data'), escapeshellarg($remotePath)))->throw();
    }

    /**
     * @param  Collection<int, Credential>  $variables
     */
    private function recordUse(Site $site, Collection $variables, bool $written, ?Deployment $deployment): void
    {
        $names = $variables->pluck('name')->all();

        $state = [
            'site_id' => (string) $site->getKey(),
            'count' => count($names),
            'names' => $names,
            'written' => $written,
        ];

        if ($deployment !== null) {
            $state['deployment_id'] = (string) $deployment->getKey();

            if ($this->isRecorded($site, $state)) {
                return;
            }
        }

        AuditLog::record(operation: 'env_vars.synced', resource: $site, afterState: $state);
    }

    /**
     * A deployment with a build runner writes the same variables twice: for the build, and on
     * the server. The second time is only recorded when something is different.
     *
     * @param  array<string, mixed>  $state
     */
    private function isRecorded(Site $site, array $state): bool
    {
        return AuditLog::query()
            ->withoutGlobalScope('owned_by_organization')
            ->where('operation', 'env_vars.synced')
            ->where('resource_id', (string) $site->getKey())
            ->where('after_state->deployment_id', $state['deployment_id'])
            ->get()
            ->contains(static fn (AuditLog $entry): bool => $entry->after_state == $state);
    }

    /**
     * @return Collection<int, Credential>
     */
    private function variables(Site $site, Organization $org): Collection
    {
        return Credential::query()
            ->forOrganization($org)
            ->where('credentialable_type', $site->getMorphClass())
            ->where('credentialable_id', (string) $site->getKey())
            ->ofType(CredentialType::ENV_VAR)
            ->orderBy('name')
            ->get();
    }

    public function remotePath(Site $site): string
    {
        return $this->deployPathResolver->defaultEnvPath($site);
    }

    public function read(Site $site, SSHConnectionInterface $ssh): string
    {
        $remotePath = $this->resolveRemotePath($site, $ssh);

        if ($remotePath === null) {
            return '';
        }

        return $ssh->run(sprintf('cat %s', escapeshellarg($remotePath)))->stdout;
    }

    public function resolveRemotePath(Site $site, SSHConnectionInterface $ssh): ?string
    {
        $cached = $this->cachedRemotePath($site);

        if ($cached !== null && $this->remoteFileExists($ssh, $cached)) {
            return $cached;
        }

        foreach ($this->deployPathResolver->envFileCandidates($site) as $candidate) {
            if (! $this->remoteFileExists($ssh, $candidate)) {
                continue;
            }

            Cache::put($this->resolvedPathCacheKey($site), $candidate, now()->addDays(7));

            return $candidate;
        }

        Cache::forget($this->resolvedPathCacheKey($site));

        return null;
    }

    public static function resolvedPathCacheKey(Site $site): string
    {
        return 'env_file_remote_path:'.(string) $site->getKey();
    }

    private function cachedRemotePath(Site $site): ?string
    {
        $cached = Cache::get(self::resolvedPathCacheKey($site));

        return is_string($cached) && $cached !== '' ? $cached : null;
    }

    private function remoteFileExists(SSHConnectionInterface $ssh, string $remotePath): bool
    {
        return $ssh->run(sprintf('test -f %s', escapeshellarg($remotePath)))->successful();
    }

    private function webrootOwner(Site $site): string
    {
        $sshUser = trim((string) ($site->server?->ssh_user ?? ''));

        return $sshUser !== '' ? $sshUser : 'deploy';
    }

    private function quoteEnvValue(string $value): string
    {
        $escaped = addcslashes($value, "\\\"\n\r\t\$");

        return '"'.$escaped.'"';
    }
}
