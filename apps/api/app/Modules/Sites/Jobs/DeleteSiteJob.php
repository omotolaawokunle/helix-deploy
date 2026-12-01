<?php

declare(strict_types=1);

namespace App\Modules\Sites\Jobs;

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Sites\Actions\DeleteSiteAction;
use App\Modules\Sites\Enums\SiteStatus;
use App\Modules\Sites\Models\Site;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Tears a site down on the server (workers, cron, DNS, SSL, nginx, files) off the
 * HTTP request: it is several SSH round-trips and can take a while.
 */
class DeleteSiteJob implements ShouldQueue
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

    public function handle(DeleteSiteAction $deleteSiteAction): void
    {
        $site = Site::query()
            ->withoutGlobalScope('owned_by_organization')
            ->whereKey($this->siteId)
            ->first();

        if ($site === null || $site->status !== SiteStatus::DELETING) {
            return;
        }

        $actor = User::query()->find($this->actorId);

        if ($actor === null) {
            return;
        }

        Auth::login($actor);

        $deleteSiteAction->execute($site, $actor);
    }

    /**
     * Leaves the site in place, marked failed, so the user sees it and can delete again.
     */
    public function failed(Throwable $exception): void
    {
        $site = Site::query()
            ->withoutGlobalScope('owned_by_organization')
            ->whereKey($this->siteId)
            ->first();

        if ($site === null) {
            return;
        }

        $site->forceFill(['status' => SiteStatus::FAILED->value])->save();

        AuditLog::record(
            operation: 'site.delete_failed',
            resource: $site,
            afterState: ['error' => $exception->getMessage()],
        );
    }
}
