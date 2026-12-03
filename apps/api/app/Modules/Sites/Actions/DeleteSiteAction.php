<?php

declare(strict_types=1);

namespace App\Modules\Sites\Actions;

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\CronJobs\Actions\DeleteCronJobAction;
use App\Modules\CronJobs\Models\CronJob;
use App\Modules\Daemons\Actions\DeleteDaemonAction;
use App\Modules\Daemons\Models\SupervisorProcess;
use App\Modules\Deployments\Models\Deployment;
use App\Modules\Deployments\Models\Release;
use App\Modules\Integrations\Contracts\SiteDnsProvisionerInterface;
use App\Modules\Pipelines\Models\PipelineRun;
use App\Modules\Sites\Contracts\SiteSslProvisionerInterface;
use App\Modules\Sites\Enums\SiteStatus;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Services\SiteNginxProvisioner;
use App\Modules\Sites\Services\SiteProcessRemover;
use Illuminate\Support\Facades\DB;

class DeleteSiteAction
{
    public function __construct(
        private readonly SiteNginxProvisioner $siteNginxProvisioner,
        private readonly SiteDnsProvisionerInterface $siteDnsProvisioner,
        private readonly SiteSslProvisionerInterface $siteSslProvisioner,
        private readonly DeleteDaemonAction $deleteDaemonAction,
        private readonly DeleteCronJobAction $deleteCronJobAction,
        private readonly SiteProcessRemover $siteProcessRemover,
    ) {
    }

    public function execute(Site $site, User $actor): void
    {
        $server = $site->server;
        abort_if($server === null, 404);

        $beforeState = [
            'domain' => $site->domain,
            'runtime' => $site->runtime->value,
            'serverId' => $site->server_id,
            'dnsRecordIds' => $site->dns_record_ids ?? [],
            'sslStatus' => $site->ssl_status instanceof \App\Modules\Sites\Enums\SslStatus
                ? $site->ssl_status->value
                : $site->ssl_status,
        ];

        // Workers and cron lines first, while their code is still on disk. The FKs are
        // nullOnDelete, so deleting only the site row used to leave them running on the
        // server against a directory that no longer exists.
        $beforeState['removedDaemons'] = $this->removeDaemons($site);
        $beforeState['removedCronJobs'] = $this->removeCronJobs($site);
        $this->siteProcessRemover->remove($server, $site);

        $this->siteDnsProvisioner->deleteRecords($site);
        $this->siteSslProvisioner->revoke($site);
        $this->siteNginxProvisioner->remove($server, $site);
        $this->siteNginxProvisioner->removeWebroot($server, $site->systemName());

        $siteId = (string) $site->getKey();
        $this->deleteRecords($site);

        AuditLog::record(
            operation: 'site.deleted',
            resource: null,
            beforeState: $beforeState,
            afterState: ['id' => $siteId],
        );
    }

    /**
     * For a site that was only found on the server: HelixDeploy did not set it up, so nothing
     * there changes. False if someone has claimed it in the meantime.
     */
    public function forget(Site $site): bool
    {
        $forgotten = DB::transaction(function () use ($site): bool {
            $stillDiscovered = Site::query()
                ->withoutGlobalScope('owned_by_organization')
                ->whereKey($site->getKey())
                ->where('status', SiteStatus::DISCOVERED->value)
                ->lockForUpdate()
                ->exists();

            if ($stillDiscovered) {
                $this->deleteRecords($site);
            }

            return $stillDiscovered;
        });

        if ($forgotten) {
            AuditLog::record(
                operation: 'site.forgotten',
                resource: null,
                beforeState: ['id' => (string) $site->getKey(), 'domain' => $site->domain, 'serverId' => $site->server_id],
            );
        }

        return $forgotten;
    }

    /**
     * The deployments belong to the site and would stop the database from deleting it.
     * The audit log still says who deployed what.
     */
    private function deleteRecords(Site $site): void
    {
        $siteId = (string) $site->getKey();

        DB::transaction(function () use ($site, $siteId): void {
            foreach ([PipelineRun::class, Release::class, Deployment::class] as $model) {
                $model::query()->withoutGlobalScopes()->where('site_id', $siteId)->delete();
            }

            // Variables and their secrets. Nothing else would ever delete them.
            $site->credentials()->withoutGlobalScopes()->delete();
            $site->delete();
        });
    }

    /**
     * @return list<string> names of the supervisor programs removed
     */
    private function removeDaemons(Site $site): array
    {
        $daemons = SupervisorProcess::query()
            ->withoutGlobalScope('owned_by_organization')
            ->where('site_id', (string) $site->getKey())
            ->get();

        foreach ($daemons as $daemon) {
            $this->deleteDaemonAction->execute((string) $daemon->getKey());
        }

        return $daemons->pluck('name')->values()->all();
    }

    /**
     * @return list<string> the cron commands removed
     */
    private function removeCronJobs(Site $site): array
    {
        $cronJobs = CronJob::query()
            ->withoutGlobalScope('owned_by_organization')
            ->where('site_id', (string) $site->getKey())
            ->get();

        foreach ($cronJobs as $cronJob) {
            $this->deleteCronJobAction->execute($cronJob);
        }

        return $cronJobs->pluck('command')->values()->all();
    }
}
