<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Listeners;

use App\Modules\Deployments\Events\DeploymentCompleted;
use App\Modules\Deployments\Events\DeploymentRolledBack;
use App\Modules\Notifications\Contracts\NotificationDispatcherInterface;
use App\Modules\Notifications\Services\DeploymentMessageFactory;
use App\Modules\Sites\Models\Site;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SendDeploymentNotifications
{
    public function __construct(
        private readonly NotificationDispatcherInterface $dispatcher,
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

            $this->dispatcher->dispatchEvent(
                (string) $deployment->organization_id,
                $notificationEvent,
                $this->messages->make($deployment, $site, $notificationEvent),
            );
        } catch (Throwable $exception) {
            // Never let a notification break the job that finished the deployment.
            Log::error('Failed to queue deployment notifications.', [
                'deploymentId' => $deployment->getKey(),
                'message' => $exception->getMessage(),
            ]);
        }
    }
}
