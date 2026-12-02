<?php

declare(strict_types=1);

namespace App\Modules\Sites\Jobs;

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Integrations\Contracts\SiteDnsProvisionerInterface;
use App\Modules\Integrations\Enums\DnsStatus;
use App\Modules\Sites\Contracts\NginxConfigGeneratorInterface;
use App\Modules\Sites\Contracts\SiteSslProvisionerInterface;
use App\Modules\Sites\Exceptions\NginxConfigInvalidException;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Services\SiteNginxProvisioner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Makes nginx answer for the requested domains, and only then records them. DNS records
 * and the certificate follow, because both need the new names to be served already.
 */
class UpdateSiteDomainsJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    public function __construct(
        public readonly string $siteId,
        public readonly string $actorId,
    ) {
        $this->onQueue('provisioning');
    }

    public function handle(
        NginxConfigGeneratorInterface $generator,
        SiteNginxProvisioner $nginx,
        SiteDnsProvisionerInterface $dns,
        SiteSslProvisionerInterface $ssl,
    ): void {
        $site = $this->site();
        $update = $site?->domain_update;
        $server = $site?->server;

        if ($site === null || $server === null || ! is_array($update) || $update['status'] !== 'applying') {
            return;
        }

        $actor = User::query()->find($this->actorId);
        $actor !== null ? Auth::setUser($actor) : Auth::forgetUser();

        try {
            $installed = $nginx->readInstalledConfig($server, $site);
        } catch (Throwable $exception) {
            $this->markFailed($site, 'The nginx config of this site could not be read, so nothing was changed. '.$exception->getMessage());

            return;
        }

        if (! $update['replaceNginxConfig'] && ! $this->isSameConfig($installed, $generator->generate($site))) {
            $this->markFailed(
                $site,
                'The nginx config on the server was edited by hand, and changing domains would overwrite those edits. Nothing was changed.',
                'nginx_edited',
            );

            return;
        }

        $before = self::auditState($site);
        $hostnamesBefore = $site->hostnames();
        $recordsBefore = $site->dns_record_ids ?? [];
        $changed = [
            'system_name' => $site->systemName(),
            'domain' => $update['domain'],
            'aliases' => $update['aliases'],
            'redirect_domains' => $update['redirectDomains'],
            'redirects' => $update['redirects'],
        ];

        $candidate = (clone $site)->forceFill($changed);

        try {
            $nginx->apply($server, $candidate, $generator->generate($candidate));
        } catch (NginxConfigInvalidException $exception) {
            $this->markFailed($site, 'nginx rejected the new config, so the old one was put back. '.$exception->nginxTestOutput);

            return;
        } catch (Throwable $exception) {
            $this->markFailed($site, $exception->getMessage());

            return;
        }

        $zone = $site->projectDnsZone;
        $site->forceFill([
            ...$changed,
            'is_apex' => $zone !== null && strcasecmp($zone->base_domain, $update['domain']) === 0,
            'domain_update' => null,
        ])->save();
        Cache::forget(FetchSiteNginxConfigJob::cacheKey($this->siteId));

        AuditLog::record(
            operation: 'site.domains_updated',
            resource: $site,
            beforeState: $before,
            afterState: self::auditState($site),
        );

        $hostnamesAfter = $site->hostnames();

        if (array_diff($hostnamesAfter, $hostnamesBefore) === [] && array_diff($hostnamesBefore, $hostnamesAfter) === []) {
            return;
        }

        if ($site->auto_create_dns) {
            $dns->provision($site->refresh());
        }

        if ($site->enable_ssl) {
            $ssl->issue($site->refresh());
        }

        $this->removeUnusedRecords($site->refresh(), $recordsBefore, $dns);
    }

    /**
     * The site itself is fine at this point, so a failure here is reported on its own.
     */
    public function failed(Throwable $exception): void
    {
        $site = $this->site();

        if ($site !== null && is_array($site->domain_update) && $site->domain_update['status'] === 'applying') {
            $this->markFailed($site, 'The change stopped unexpectedly: '.$exception->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function auditState(Site $site): array
    {
        return [
            'domain' => $site->domain,
            'aliases' => $site->aliases ?? [],
            'redirectDomains' => $site->redirect_domains ?? [],
            'redirects' => $site->redirects ?? [],
        ];
    }

    /**
     * @param list<string> $recordsBefore
     */
    private function removeUnusedRecords(Site $site, array $recordsBefore, SiteDnsProvisionerInterface $dns): void
    {
        $unused = array_values(array_diff($recordsBefore, $site->dns_record_ids ?? []));

        if ($unused === [] || $site->dns_status !== DnsStatus::ACTIVE) {
            return;
        }

        try {
            $dns->deleteRecords($site, $unused);
        } catch (Throwable $exception) {
            Log::warning('Could not delete DNS records a site no longer uses.', [
                'siteId' => $this->siteId,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    private function isSameConfig(string $installed, string $generated): bool
    {
        $normalize = static fn (string $config): string => trim((string) preg_replace('/\s+/', ' ', $config));

        return $normalize($installed) === $normalize($generated);
    }

    private function markFailed(Site $site, string $error, ?string $code = null): void
    {
        $error = mb_substr(trim($error), 0, 2000);

        $site->forceFill(['domain_update' => [
            ...$site->domain_update,
            'status' => 'failed',
            'error' => $error,
            'code' => $code,
        ]])->save();

        AuditLog::record(
            operation: 'site.domains_update_failed',
            resource: $site,
            afterState: ['domain' => $site->domain_update['domain'], 'error' => $error],
        );
    }

    private function site(): ?Site
    {
        return Site::query()
            ->withoutGlobalScope('owned_by_organization')
            ->with(['server', 'projectDnsZone'])
            ->whereKey($this->siteId)
            ->first();
    }
}
