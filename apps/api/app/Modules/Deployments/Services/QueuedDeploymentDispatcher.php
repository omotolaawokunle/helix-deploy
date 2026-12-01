<?php

declare(strict_types=1);

namespace App\Modules\Deployments\Services;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Deployments\Actions\TriggerDeploymentAction;
use App\Modules\Deployments\DTOs\TriggerDeploymentDTO;
use App\Modules\Deployments\DTOs\WebhookPayload;
use App\Modules\Deployments\Enums\TriggerType;
use App\Modules\Deployments\Exceptions\ConcurrentDeploymentException;
use App\Modules\Deployments\Exceptions\NoBuildRunnerAvailableException;
use App\Modules\Deployments\Models\Deployment;
use App\Modules\Pipelines\Enums\PipelineRunStatus;
use App\Modules\Pipelines\Jobs\RunPipelineJob;
use App\Modules\Pipelines\Models\PipelineRun;
use App\Modules\Sites\Models\Site;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Holds at most one pending push per site while a deployment is in progress, and
 * deploys it once the site is idle. Without this, a push that lands mid-deploy gets a
 * 409, the git host does not redeliver it, and the newest commit never ships.
 */
final class QueuedDeploymentDispatcher
{
    private const LOCK_SECONDS = 30;

    public function __construct(
        private readonly TriggerDeploymentAction $triggerDeploymentAction,
    ) {
    }

    /**
     * Remembers the push; a newer push replaces an older one, since deploying the
     * branch head covers both.
     */
    public function queue(Site $site, WebhookPayload $payload): void
    {
        $this->withLock($site, function () use ($site, $payload): void {
            $previous = $site->fresh()?->queued_deploy;

            $site->forceFill([
                'queued_deploy' => [
                    'branch' => $payload->branch,
                    'commitHash' => $payload->commitHash,
                    'commitMessage' => $payload->commitMessage,
                    'queuedAt' => now()->toIso8601String(),
                ],
            ])->save();

            AuditLog::record(
                operation: 'deployment.push_queued',
                resource: $site,
                beforeState: $previous !== null ? ['queuedDeploy' => $previous] : null,
                afterState: ['queuedDeploy' => $site->queued_deploy],
            );
        });
    }

    /**
     * Starts the queued push if there is one and nothing else is deploying the site.
     */
    public function dispatchIfIdle(Site $site): ?Deployment
    {
        return $this->withLock($site, function () use ($site): ?Deployment {
            $site = Site::query()
                ->withoutGlobalScope('owned_by_organization')
                ->whereKey($site->getKey())
                ->first();

            $queued = $site?->queued_deploy;

            if ($site === null || ! is_array($queued) || $this->isBusy($site)) {
                return null;
            }

            $site->forceFill(['queued_deploy' => null])->save();

            $branch = is_string($queued['branch'] ?? null) ? $queued['branch'] : null;

            if (! $site->auto_deploy_enabled || $branch === null || $branch !== $site->deploy_branch) {
                $this->recordDropped($site, $queued, 'Auto deploy was disabled or the deploy branch changed while the push was queued.');

                return null;
            }

            try {
                $deployment = $this->triggerDeploymentAction->execute(
                    site: $site,
                    actor: null,
                    dto: new TriggerDeploymentDTO(
                        branch: $branch,
                        triggerType: TriggerType::WEBHOOK,
                        commitHash: is_string($queued['commitHash'] ?? null) ? $queued['commitHash'] : null,
                        commitMessage: is_string($queued['commitMessage'] ?? null) ? $queued['commitMessage'] : null,
                    ),
                );
            } catch (ConcurrentDeploymentException|NoBuildRunnerAvailableException) {
                // Still busy, or no runner free: keep it for the next completion or watchdog pass.
                $site->forceFill(['queued_deploy' => $queued])->save();

                return null;
            } catch (InvalidArgumentException|ValidationException $exception) {
                $this->recordDropped($site, $queued, $exception->getMessage());

                return null;
            }

            AuditLog::record(
                operation: 'deployment.queued_push_started',
                resource: $deployment,
                afterState: ['siteId' => $site->getKey(), 'queuedDeploy' => $queued],
            );

            return $deployment;
        });
    }

    private function isBusy(Site $site): bool
    {
        $activeDeployment = Deployment::query()
            ->withoutGlobalScope('owned_by_organization')
            ->where('site_id', (string) $site->getKey())
            ->whereIn('status', Deployment::activeStatuses())
            ->exists();

        if ($activeDeployment) {
            return true;
        }

        // A pipeline keeps running stages after its deploy stage succeeds. Only runs
        // young enough to still be executing count: runs stranded before module
        // listeners were registered stay non-terminal forever and must not block.
        $pipelineTimeout = (int) (new \ReflectionProperty(RunPipelineJob::class, 'timeout'))->getDefaultValue();

        return PipelineRun::query()
            ->withoutGlobalScope('owned_by_organization')
            ->where('site_id', (string) $site->getKey())
            ->whereNotIn('status', [
                PipelineRunStatus::SUCCESS->value,
                PipelineRunStatus::FAILED->value,
                PipelineRunStatus::CANCELLED->value,
            ])
            ->where('created_at', '>', now()->subSeconds($pipelineTimeout + 300))
            ->exists();
    }

    /**
     * @param array<string, mixed> $queued
     */
    private function recordDropped(Site $site, array $queued, string $reason): void
    {
        Log::warning('Queued deploy dropped.', ['siteId' => $site->getKey(), 'reason' => $reason]);

        AuditLog::record(
            operation: 'deployment.queued_push_dropped',
            resource: $site,
            beforeState: ['queuedDeploy' => $queued],
            afterState: ['reason' => $reason],
        );
    }

    /**
     * @template T
     *
     * @param callable(): T $callback
     * @return T|null
     */
    private function withLock(Site $site, callable $callback): mixed
    {
        return Cache::lock('site:'.$site->getKey().':queued-deploy', self::LOCK_SECONDS)
            ->block(10, $callback);
    }
}
