<?php

declare(strict_types=1);

namespace App\Modules\Deployments\Actions;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Deployments\Enums\DeploymentStatus;
use App\Modules\Deployments\Enums\DeploymentType;
use App\Modules\Deployments\Enums\TriggerType;
use App\Modules\Deployments\Jobs\RunRollbackJob;
use App\Modules\Deployments\Models\Deployment;
use Illuminate\Support\Str;

/**
 * Queues a rollback to the release that was live before an unhealthy one, as an ordinary
 * rollback deployment so it has its own log, audit trail and notification.
 */
class AutoRollbackDeploymentAction
{
    private const MAX_LOOKBACK = 20;

    /**
     * @return Deployment|null The queued rollback, or null when there is nothing to roll back to.
     */
    public function execute(Deployment $unhealthy): ?Deployment
    {
        $target = $this->lastGoodDeployment($unhealthy);

        if ($target === null) {
            return null;
        }

        $rollback = Deployment::query()->create([
            'id' => (string) Str::uuid(),
            'site_id' => (string) $unhealthy->site_id,
            'organization_id' => (string) $unhealthy->organization_id,
            'type' => DeploymentType::ROLLBACK,
            'status' => DeploymentStatus::PENDING,
            'triggered_by' => null,
            'trigger_type' => TriggerType::AUTOMATIC,
            'branch' => $target->branch,
            'commit_hash' => $target->commit_hash,
            'commit_message' => $target->commit_message,
            'release_path' => $target->release_path,
            'rollback_target_id' => (string) $target->getKey(),
            'rollback_reason' => 'Automatic rollback: the health check failed after a deploy.',
            'metadata' => ['rolledBackDeploymentId' => (string) $unhealthy->getKey()],
        ]);

        // Does not save: the caller records the failure in the same write.
        $unhealthy->metadata = array_merge($unhealthy->metadata ?? [], [
            'autoRollbackDeploymentId' => (string) $rollback->getKey(),
        ]);

        AuditLog::record(
            operation: 'deployment.rollback_triggered',
            resource: $rollback,
            beforeState: ['activeDeploymentId' => (string) $unhealthy->getKey()],
            afterState: [
                'originalDeploymentId' => (string) $target->getKey(),
                'releasePath' => $target->release_path,
                'reason' => $rollback->rollback_reason,
                'automatic' => true,
            ],
        );

        RunRollbackJob::dispatch(
            deploymentId: (string) $rollback->getKey(),
            actorId: null,
        )->afterCommit();

        return $rollback;
    }

    /**
     * Follows what was actually live rather than taking the newest successful deployment:
     * after a manual rollback from v2 to v1, an unhealthy v3 must return to v1, not v2.
     */
    private function lastGoodDeployment(Deployment $unhealthy): ?Deployment
    {
        $current = $unhealthy;

        for ($step = 0; $step < self::MAX_LOOKBACK; $step++) {
            $previousId = $current->metadata['previousDeploymentId'] ?? null;

            if (! is_string($previousId) || $previousId === (string) $unhealthy->getKey()) {
                return null;
            }

            $previous = Deployment::query()
                ->withoutGlobalScope('owned_by_organization')
                ->where('site_id', (string) $unhealthy->site_id)
                ->whereKey($previousId)
                ->first();

            if ($previous === null) {
                return null;
            }

            if ($previous->isRollbackable() && $previous->release_path !== null && $previous->release_path !== '') {
                return $previous;
            }

            $current = $previous;
        }

        return null;
    }
}
