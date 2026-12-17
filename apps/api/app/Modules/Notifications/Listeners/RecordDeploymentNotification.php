<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Listeners;

use App\Modules\Deployments\Events\DeploymentCompleted;
use App\Modules\Deployments\Events\DeploymentRolledBack;
use App\Modules\Notifications\Services\DeploymentMessageFactory;
use App\Modules\Notifications\Services\InAppNotificationService;
use App\Modules\Sites\Models\Site;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Puts failed and rolled-back deploys in the bell of everyone who can see the site. */
final class RecordDeploymentNotification
{
    public function __construct(
        private readonly InAppNotificationService $notifications,
        private readonly DeploymentMessageFactory $messages,
    ) {
    }

    public function handle(DeploymentCompleted|DeploymentRolledBack $event): void
    {
        $deployment = $event->deployment;

        try {
            $notificationEvent = $this->messages->eventFor($deployment);

            if ($notificationEvent === null) {
                return;
            }

            $site = Site::query()
                ->withoutGlobalScope('owned_by_organization')
                ->whereKey($deployment->site_id)
                ->first();

            if ($site === null) {
                return;
            }

            $this->notifications->notify(
                (string) $deployment->organization_id,
                $notificationEvent,
                $this->messages->make($deployment, $site, $notificationEvent),
                '/deployments/'.$deployment->getKey(),
                $site->project_id !== null ? (string) $site->project_id : null,
            );
        } catch (Throwable $exception) {
            // Never let a notification break the job that finished the deployment.
            Log::error('Failed to record a deployment notification.', [
                'deploymentId' => $deployment->getKey(),
                'message' => $exception->getMessage(),
            ]);
        }
    }
}
