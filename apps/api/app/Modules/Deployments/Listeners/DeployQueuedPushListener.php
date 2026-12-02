<?php

declare(strict_types=1);

namespace App\Modules\Deployments\Listeners;

use App\Modules\Deployments\Events\DeploymentCompleted;
use App\Modules\Deployments\Events\DeploymentRolledBack;
use App\Modules\Deployments\Services\QueuedDeploymentDispatcher;
use App\Modules\Sites\Models\Site;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * When a deployment finishes (any outcome), deploy the push that arrived meanwhile.
 * For pipeline deployments the dispatcher waits until the pipeline run itself ends.
 */
final class DeployQueuedPushListener
{
    public function __construct(
        private readonly QueuedDeploymentDispatcher $dispatcher,
    ) {
    }

    public function handle(DeploymentCompleted|DeploymentRolledBack $event): void
    {
        if (! $event->deployment->status->isTerminal()) {
            return;
        }

        $site = Site::query()
            ->withoutGlobalScope('owned_by_organization')
            ->whereKey($event->deployment->site_id)
            ->whereNotNull('queued_deploy')
            ->first();

        if ($site === null) {
            return;
        }

        try {
            $this->dispatcher->dispatchIfIdle($site);
        } catch (Throwable $exception) {
            // Never let the follow-up break the job that finished the deployment; the
            // watchdog retries queued pushes on its next pass.
            Log::error('Failed to start queued deploy.', [
                'siteId' => $site->getKey(),
                'message' => $exception->getMessage(),
            ]);
        }
    }
}
