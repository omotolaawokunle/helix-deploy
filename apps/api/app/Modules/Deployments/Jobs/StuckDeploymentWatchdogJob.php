<?php

declare(strict_types=1);

namespace App\Modules\Deployments\Jobs;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Deployments\Enums\DeploymentStatus;
use App\Modules\Deployments\Enums\DeploymentStepStatus;
use App\Modules\Deployments\Events\DeploymentCompleted;
use App\Modules\Deployments\Models\Deployment;
use App\Modules\Deployments\Models\DeploymentStep;
use App\Modules\Deployments\Services\QueuedDeploymentDispatcher;
use App\Modules\Pipelines\Jobs\RunPipelineJob;
use App\Modules\Sites\Models\Site;
use Illuminate\Support\Facades\Log;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class StuckDeploymentWatchdogJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        $thresholdMinutes = (int) config('helixdeploy.stuck_job_threshold_minutes', 35);
        $cutoff = now()->subMinutes($thresholdMinutes);
        $pipelineTimeout = (int) (new \ReflectionProperty(RunPipelineJob::class, 'timeout'))->getDefaultValue();
        $pipelineCutoff = now()->subSeconds(max($pipelineTimeout, $thresholdMinutes * 60) + 300);

        // RUNNING: the job died or hung mid-deploy.
        // PENDING / BUILT: the job was lost, or failed before it could start. Without
        // this, the deployment holds the site's deploy lock forever.
        $stuckDeployments = Deployment::query()
            ->withoutGlobalScope('owned_by_organization')
            ->where(function ($query) use ($cutoff, $pipelineCutoff): void {
                $query
                    ->where(fn ($q) => $q
                        ->where('status', DeploymentStatus::RUNNING->value)
                        ->where('started_at', '<', $cutoff))
                    ->orWhere(fn ($q) => $q
                        ->where('status', DeploymentStatus::PENDING->value)
                        ->whereNull('pipeline_run_id')
                        ->where('created_at', '<', $cutoff))
                    // A pipeline deployment stays PENDING through its earlier stages,
                    // so only reap it once the pipeline job itself must have died.
                    ->orWhere(fn ($q) => $q
                        ->where('status', DeploymentStatus::PENDING->value)
                        ->whereNotNull('pipeline_run_id')
                        ->where('created_at', '<', $pipelineCutoff))
                    ->orWhere(fn ($q) => $q
                        ->where('status', DeploymentStatus::BUILT->value)
                        ->where('updated_at', '<', $cutoff));
            })
            ->get();

        foreach ($stuckDeployments as $deployment) {
            $previousStatus = $deployment->status;

            $beforeState = [
                'deploymentId' => (string) $deployment->getKey(),
                'status' => $previousStatus->value,
                'startedAt' => $deployment->started_at?->toIso8601String(),
            ];

            $reason = $previousStatus === DeploymentStatus::RUNNING
                ? "Deployment timed out after {$thresholdMinutes} minutes."
                : "Deployment never started: it stayed {$previousStatus->value} for over {$thresholdMinutes} minutes. Check that the queue workers are running.";

            $metadata = $deployment->recordFailureReason($reason)->metadata;

            // Conditional on the status we read, so a job that starts in the meantime wins.
            $updated = Deployment::query()
                ->withoutGlobalScope('owned_by_organization')
                ->whereKey($deployment->getKey())
                ->where('status', $previousStatus->value)
                ->update([
                    'status' => DeploymentStatus::FAILED->value,
                    'finished_at' => now(),
                    'metadata' => json_encode($metadata),
                ]);

            if ($updated === 0) {
                continue;
            }

            DeploymentStep::query()
                ->where('deployment_id', (string) $deployment->getKey())
                ->where('status', DeploymentStepStatus::RUNNING->value)
                ->update([
                    'status' => DeploymentStepStatus::FAILED->value,
                    'finished_at' => now(),
                    'output' => 'Deployment timed out',
                ]);

            AuditLog::record(
                operation: 'deployment.timed_out',
                resource: $deployment->refresh(),
                beforeState: $beforeState,
                afterState: [
                    'status' => DeploymentStatus::FAILED->value,
                    'thresholdMinutes' => $thresholdMinutes,
                    'reason' => $reason,
                ],
            );

            event(new DeploymentCompleted($deployment));
        }

        $this->releaseQueuedDeploys();
    }

    /**
     * Safety net for queued pushes whose completion hook was missed (worker crash,
     * no runner free at the time, a pipeline that ended without an event).
     */
    private function releaseQueuedDeploys(): void
    {
        $dispatcher = app(QueuedDeploymentDispatcher::class);

        Site::query()
            ->withoutGlobalScope('owned_by_organization')
            ->whereNotNull('queued_deploy')
            ->each(function (Site $site) use ($dispatcher): void {
                try {
                    $dispatcher->dispatchIfIdle($site);
                } catch (\Throwable $exception) {
                    Log::error('Watchdog failed to start queued deploy.', [
                        'siteId' => $site->getKey(),
                        'message' => $exception->getMessage(),
                    ]);
                }
            });
    }
}
