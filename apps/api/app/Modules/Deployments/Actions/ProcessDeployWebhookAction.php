<?php

declare(strict_types=1);

namespace App\Modules\Deployments\Actions;

use App\Modules\Deployments\DTOs\TriggerDeploymentDTO;
use App\Modules\Deployments\DTOs\WebhookPayload;
use App\Modules\Deployments\Enums\TriggerType;
use App\Modules\Deployments\Exceptions\ConcurrentDeploymentException;
use App\Modules\Deployments\Exceptions\DeploymentQueuedException;
use App\Modules\Deployments\Exceptions\NoBuildRunnerAvailableException;
use App\Modules\Deployments\Exceptions\WebhookIgnoredException;
use App\Modules\Deployments\Models\Deployment;
use App\Modules\Deployments\Services\QueuedDeploymentDispatcher;
use App\Modules\Sites\Enums\SiteStatus;
use App\Modules\Sites\Models\Site;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

final class ProcessDeployWebhookAction
{
    public function __construct(
        private readonly TriggerDeploymentAction $triggerDeploymentAction,
        private readonly QueuedDeploymentDispatcher $queuedDeploymentDispatcher,
    ) {
    }

    public function execute(Site $site, WebhookPayload $payload): Deployment
    {
        if (! (bool) $site->auto_deploy_enabled) {
            throw new WebhookIgnoredException('Auto deploy is disabled for this site.');
        }

        if (! $site->canAutoDeploy()) {
            throw new WebhookIgnoredException('Site is not eligible for auto deploy.');
        }

        if (! $payload->isPushEvent()) {
            throw new WebhookIgnoredException('Webhook event is not a push.');
        }

        if ($payload->branch === null || $payload->branch !== $site->deploy_branch) {
            throw new WebhookIgnoredException('Push branch does not match deploy branch.');
        }

        if ($site->status !== SiteStatus::ACTIVE) {
            Log::warning('Deploy webhook ignored for inactive site.', ['siteId' => $site->getKey()]);

            throw new WebhookIgnoredException('Site is not active.');
        }

        $server = $site->server;

        if ($server === null || ! $server->isManaged()) {
            Log::warning('Deploy webhook ignored for unmanaged server.', ['siteId' => $site->getKey()]);

            throw new WebhookIgnoredException('Site server is not managed.');
        }

        try {
            return $this->triggerDeploymentAction->execute(
                site: $site,
                actor: null,
                dto: new TriggerDeploymentDTO(
                    branch: $payload->branch,
                    triggerType: TriggerType::WEBHOOK,
                    commitHash: $payload->commitHash,
                    commitMessage: $payload->commitMessage,
                ),
            );
        } catch (ConcurrentDeploymentException) {
            if ($this->isAlreadyDeploying($site, $payload)) {
                throw new WebhookIgnoredException('This commit is already being deployed.');
            }

            $this->queuedDeploymentDispatcher->queue($site, $payload);

            throw new DeploymentQueuedException(
                'A deployment is in progress; this push will be deployed when it finishes.',
            );
        } catch (NoBuildRunnerAvailableException $exception) {
            throw $exception;
        } catch (InvalidArgumentException $exception) {
            throw new WebhookIgnoredException($exception->getMessage(), previous: $exception);
        }
    }

    /**
     * A redelivered webhook for the commit that is already deploying needs no follow-up.
     */
    private function isAlreadyDeploying(Site $site, WebhookPayload $payload): bool
    {
        if ($payload->commitHash === null || $payload->commitHash === '') {
            return false;
        }

        return Deployment::query()
            ->withoutGlobalScope('owned_by_organization')
            ->where('site_id', (string) $site->getKey())
            ->whereIn('status', Deployment::activeStatuses())
            ->where('commit_hash', $payload->commitHash)
            ->exists();
    }
}
