<?php

declare(strict_types=1);

namespace App\Modules\Sites\Actions;

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\CronJobs\Actions\DeleteCronJobAction;
use App\Modules\CronJobs\Models\CronJob;
use App\Modules\Daemons\Actions\DeleteDaemonAction;
use App\Modules\Daemons\Models\SupervisorProcess;
use App\Modules\Integrations\Contracts\SiteDnsProvisionerInterface;
use App\Modules\Sites\Contracts\SiteSslProvisionerInterface;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Services\SiteNginxProvisioner;

class DeleteSiteAction
{
    public function __construct(
        private readonly SiteNginxProvisioner $siteNginxProvisioner,
        private readonly SiteDnsProvisionerInterface $siteDnsProvisioner,
        private readonly SiteSslProvisionerInterface $siteSslProvisioner,
        private readonly DeleteDaemonAction $deleteDaemonAction,
        private readonly DeleteCronJobAction $deleteCronJobAction,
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

        $this->siteDnsProvisioner->deleteRecords($site);
        $this->siteSslProvisioner->revoke($site);
        $this->siteNginxProvisioner->remove($server, $site);
        $this->siteNginxProvisioner->removeWebroot($server, $site->systemName());

        $siteId = (string) $site->getKey();
        $site->delete();

        AuditLog::record(
            operation: 'site.deleted',
            resource: null,
            beforeState: $beforeState,
            afterState: ['id' => $siteId],
        );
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
