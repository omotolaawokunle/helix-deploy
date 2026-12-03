<?php

declare(strict_types=1);

namespace App\Modules\Deployments\Jobs;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\BuildRunners\Models\BuildRunner;
use App\Modules\BuildRunners\Services\RunnerSlotManager;
use App\Modules\Credentials\CredentialVault;
use App\Modules\Deployments\Enums\DeploymentStatus;
use App\Modules\Deployments\Enums\DeploymentStepPhase;
use App\Modules\Deployments\Enums\DeploymentStepStatus;
use App\Modules\Deployments\Events\DeploymentCompleted;
use App\Modules\Deployments\Models\Deployment;
use App\Modules\Deployments\Models\DeploymentStep;
use App\Modules\Deployments\Services\DeploymentCancellationService;
use App\Modules\Sites\Services\Git\AuthenticatedGitCloneUrlResolver;
use App\Packages\Artifacts\Exceptions\ArtifactCorruptedException;
use App\Packages\Artifacts\Exceptions\ArtifactTransferFailedException;
use App\Packages\Connections\ServerConnectionManager;
use App\Packages\Execution\BuildContext;
use App\Packages\Execution\BuildStepRunner;
use App\Packages\Execution\Exceptions\DeploymentCancelledException;
use App\Packages\Execution\Exceptions\DeploymentStepFailedException;
use App\Packages\Execution\PipelineBuilder;
use App\Packages\SSH\BuildRunnerSSHManager;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Throwable;

class RunBuildJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $timeout;

    /**
     * Unlimited attempts, bounded by retryUntil(): when every runner slot is taken the
     * job release()s itself to wait, and with tries=1 that wait would fail the deploy.
     * A real exception still fails it on the first occurrence.
     */
    public int $tries = 0;

    public int $maxExceptions = 1;

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addMinutes((int) config('helixdeploy.stuck_job_threshold_minutes', 35));
    }

    public function __construct(
        public readonly string $deploymentId,
        public readonly ?string $actorId,
    ) {
        $this->onQueue('builds');
        $this->timeout = (int) config('helixdeploy.build_timeout_minutes', 30) * 60;
    }

    public function uniqueId(): string
    {
        $deployment = Deployment::query()
            ->withoutGlobalScope('owned_by_organization')
            ->whereKey($this->deploymentId)
            ->first();

        return $deployment !== null
            ? 'site_'.$deployment->site_id
            : 'deployment_'.$this->deploymentId;
    }

    public function handle(
        PipelineBuilder $pipelineBuilder,
        BuildStepRunner $buildStepRunner,
        BuildRunnerSSHManager $buildRunnerSshManager,
        ServerConnectionManager $connections,
        CredentialVault $credentialVault,
        AuthenticatedGitCloneUrlResolver $cloneUrlResolver,
        DeploymentCancellationService $cancellationService,
        RunnerSlotManager $slotManager,
    ): void {
        $deployment = Deployment::query()
            ->withoutGlobalScope('owned_by_organization')
            ->with(['site.server', 'site.organization', 'buildRunner'])
            ->whereKey($this->deploymentId)
            ->firstOrFail();

        if ($deployment->status !== DeploymentStatus::PENDING || ! $deployment->isRunnerBuild()) {
            return;
        }

        $runner = $deployment->buildRunner;
        abort_if($runner === null, 422, 'Build runner is required for runner strategy deployments.');
        abort_if($runner->credential_id === null, 422, 'Build runner SSH credential is required.');

        $site = $deployment->site;
        abort_if($site === null, 404, 'Deployment site not found.');

        $server = $site->server;
        abort_if($server === null, 404, 'Deployment server not found.');
        abort_unless($server->hasConnection(), 422, 'A server connection is required for artifact transfer.');

        $slot = $slotManager->acquire($runner, (string) $deployment->getKey());
        if ($slot === null) {
            $this->release(30);

            return;
        }

        if ($this->actorId !== null) {
            Auth::loginUsingId($this->actorId);
        }

        $beforeState = $this->deploymentAuditState($deployment);

        $deployment->forceFill([
            'status' => DeploymentStatus::BUILDING,
            'started_at' => now(),
        ])->save();

        AuditLog::record(
            operation: 'deployment.build_started',
            resource: $deployment->refresh(),
            beforeState: $beforeState,
            afterState: $this->deploymentAuditState($deployment),
        );

        $plan = $pipelineBuilder->buildPlan($site, $deployment);

        foreach ($plan->buildSteps as $order => $step) {
            DeploymentStep::query()->create([
                'id' => (string) Str::uuid(),
                'deployment_id' => (string) $deployment->getKey(),
                'name' => $step->name(),
                'phase' => DeploymentStepPhase::BUILD->value,
                'status' => DeploymentStepStatus::PENDING,
                'order' => $order,
            ]);
        }

        $runnerConnection = $buildRunnerSshManager->connect($runner, $credentialVault);
        $runnerConnection->connect();

        $targetConnection = $connections->connect($server);
        $targetConnection->connect();

        try {
            $organization = $site->organization;
            abort_if($organization === null, 404, 'Deployment organization not found.');

            $ctx = BuildContext::forDeployment(
                deployment: $deployment,
                site: $site,
                runner: $runner,
                ssh: $runnerConnection,
                repositoryCloneUrl: $cloneUrlResolver->resolve($site, $organization),
            );
            $ctx->cancellation = $cancellationService;
            $ctx->targetSsh = $targetConnection;
            $ctx->targetServer = $server;

            $buildStepRunner->run($ctx, $plan->buildSteps);

            // A cancel that lands during the last step must not be overwritten by BUILT.
            if ($cancellationService->isRequested((string) $deployment->getKey())) {
                throw new DeploymentCancelledException();
            }

            $deployment->forceFill([
                'status' => DeploymentStatus::BUILT,
                'build_artifact_id' => $ctx->artifact !== null ? (string) $ctx->artifact->getKey() : $deployment->build_artifact_id,
            ])->save();

            AuditLog::record(
                operation: 'deployment.build_completed',
                resource: $deployment->refresh(),
                beforeState: $beforeState,
                afterState: array_merge($this->deploymentAuditState($deployment), [
                    'buildArtifactId' => $deployment->build_artifact_id,
                ]),
            );

            RunDeploymentJob::dispatch(
                deploymentId: (string) $deployment->getKey(),
                actorId: $this->actorId,
            );
        } catch (DeploymentCancelledException) {
            if (isset($ctx)) {
                $ctx->flushLog();
            }

            // CancelDeploymentAction already set CANCELLED and audited it; keep that status.
            event(new DeploymentCompleted($deployment->refresh()));
        } catch (DeploymentStepFailedException|ArtifactCorruptedException|ArtifactTransferFailedException $exception) {
            if (isset($ctx)) {
                $ctx->flushLog();
            }

            $this->markBuildFailed($deployment, $exception->getMessage(), $beforeState);
            event(new DeploymentCompleted($deployment->refresh()));
        } catch (Throwable $exception) {
            $this->markBuildFailed($deployment, $exception->getMessage(), $beforeState);
            event(new DeploymentCompleted($deployment->refresh()));

            throw $exception;
        } finally {
            $slotManager->release($runner, $slot);
            $cancellationService->clear((string) $deployment->getKey());
            $runnerConnection->disconnect();
            $targetConnection->disconnect();
        }
    }

    public function failed(Throwable $exception): void
    {
        $deployment = Deployment::query()
            ->withoutGlobalScope('owned_by_organization')
            ->with('buildRunner')
            ->whereKey($this->deploymentId)
            ->first();

        if ($deployment === null || ! in_array($deployment->status, [DeploymentStatus::BUILDING, DeploymentStatus::PENDING], true)) {
            return;
        }

        $runner = $deployment->buildRunner;
        if ($runner instanceof BuildRunner) {
            app(RunnerSlotManager::class)->releaseByBuildId($runner, (string) $deployment->getKey());
        }

        $beforeState = $this->deploymentAuditState($deployment);

        $deployment->forceFill([
            'status' => DeploymentStatus::FAILED,
            'finished_at' => now(),
        ])->recordFailureReason('Build failed: '.$exception->getMessage())->save();

        AuditLog::record(
            operation: 'deployment.build_failed',
            resource: $deployment->refresh(),
            beforeState: $beforeState,
            afterState: array_merge($this->deploymentAuditState($deployment), [
                'error' => $exception->getMessage(),
            ]),
        );

        event(new DeploymentCompleted($deployment));
    }

    /**
     * @param array<string, mixed> $beforeState
     */
    private function markBuildFailed(Deployment $deployment, string $message, array $beforeState): void
    {
        $deployment->forceFill([
            'status' => DeploymentStatus::FAILED,
            'finished_at' => now(),
        ])->recordFailureReason('Build failed: '.$message)->save();

        AuditLog::record(
            operation: 'deployment.build_failed',
            resource: $deployment->refresh(),
            beforeState: $beforeState,
            afterState: array_merge($this->deploymentAuditState($deployment), [
                'error' => $message,
            ]),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function deploymentAuditState(Deployment $deployment): array
    {
        return [
            'deploymentId' => (string) $deployment->getKey(),
            'siteId' => $deployment->site_id,
            'status' => $deployment->status->value,
            'branch' => $deployment->branch,
            'buildStrategy' => $deployment->build_strategy?->value,
            'buildRunnerId' => $deployment->build_runner_id,
        ];
    }
}
