<?php

declare(strict_types=1);

namespace App\Modules\Deployments\Jobs;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Deployments\Actions\AutoRollbackDeploymentAction;
use App\Modules\Credentials\CredentialVault;
use App\Modules\Deployments\Enums\DeploymentStatus;
use App\Modules\Deployments\Enums\DeploymentStepPhase;
use App\Modules\Deployments\Enums\DeploymentStepStatus;
use App\Modules\Deployments\Events\DeploymentCompleted;
use App\Modules\Deployments\Models\Deployment;
use App\Modules\Deployments\Models\DeploymentStep;
use App\Modules\Deployments\Models\Release;
use App\Packages\Execution\Contracts\ExecutionRunnerInterface;
use App\Packages\Execution\DeploymentContext;
use App\Modules\Deployments\Services\DeploymentCancellationService;
use App\Packages\Execution\Exceptions\DeploymentCancelledException;
use App\Packages\Execution\Exceptions\DeploymentStepFailedException;
use App\Packages\Execution\Exceptions\HealthCheckFailedException;
use App\Modules\Sites\Services\Git\AuthenticatedGitCloneUrlResolver;
use App\Modules\Sites\Models\Site;
use App\Packages\Execution\PipelineBuilder;
use App\Packages\SSH\SSHManager;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class RunDeploymentJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $timeout;

    public int $tries = 1;

    public function __construct(
        public readonly string $deploymentId,
        public readonly ?string $actorId,
    ) {
        $this->onQueue('deployments');
        $this->timeout = (int) config('helixdeploy.deployment_timeout_minutes', 30) * 60;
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
        ExecutionRunnerInterface $runner,
        SSHManager $sshManager,
        CredentialVault $credentialVault,
        AuthenticatedGitCloneUrlResolver $cloneUrlResolver,
        DeploymentCancellationService $cancellationService,
    ): void {
        $deployment = Deployment::query()
            ->withoutGlobalScope('owned_by_organization')
            ->with(['site.server.environment', 'site.environment', 'buildArtifact'])
            ->whereKey($this->deploymentId)
            ->firstOrFail();

        $allowedStatuses = $deployment->isRunnerBuild()
            ? [DeploymentStatus::BUILT]
            : [DeploymentStatus::PENDING];

        if (! in_array($deployment->status, $allowedStatuses, true)) {
            return;
        }

        $site = $deployment->site;
        abort_if($site === null, 404, 'Deployment site not found.');

        $server = $site->server;
        abort_if($server === null, 404, 'Deployment server not found.');
        abort_if($server->credential_id === null, 422, 'Server SSH credential is required for deployment.');

        if ($this->actorId !== null) {
            Auth::loginUsingId($this->actorId);
        }

        $beforeState = $this->deploymentAuditState($deployment);

        $deployment->forceFill([
            'status' => DeploymentStatus::RUNNING,
            'started_at' => now(),
        ])->save();

        $deployment = $deployment->refresh();

        AuditLog::record(
            operation: 'deployment.started',
            resource: $deployment,
            beforeState: $beforeState,
            afterState: $this->deploymentAuditState($deployment),
        );

        $plan = $pipelineBuilder->buildPlan($site, $deployment);
        $pipelineSteps = $plan->deploySteps;

        foreach ($pipelineSteps as $order => $step) {
            DeploymentStep::query()->create([
                'id' => (string) Str::uuid(),
                'deployment_id' => (string) $deployment->getKey(),
                'name' => $step->name(),
                'phase' => DeploymentStepPhase::DEPLOY->value,
                'status' => DeploymentStepStatus::PENDING,
                'order' => $order,
            ]);
        }

        $connection = $sshManager->connect($server, $credentialVault);
        $connection->connect();

        try {
            $organization = $site->organization;
            abort_if($organization === null, 404, 'Deployment organization not found.');

            $repositoryCloneUrl = $cloneUrlResolver->resolve($site, $organization);

            $ctx = DeploymentContext::forDeployment(
                $deployment,
                $site,
                $server,
                $connection,
                repositoryCloneUrl: $repositoryCloneUrl,
            );
            $ctx->cancellation = $cancellationService;
            $ctx->artifact = $deployment->buildArtifact;

            $runner->run($ctx, $pipelineSteps);

            $deployment->forceFill([
                'status' => DeploymentStatus::SUCCESS,
                'finished_at' => now(),
                'release_path' => $ctx->releasePath,
                'commit_hash' => $deployment->commit_hash ?? $ctx->deployment->commit_hash,
                'commit_message' => $deployment->commit_message ?? $ctx->deployment->commit_message,
            ])->save();

            $deployment = $deployment->refresh();
            $activeRelease = Release::query()
                ->where('deployment_id', (string) $deployment->getKey())
                ->where('is_active', true)
                ->first();

            AuditLog::record(
                operation: 'deployment.completed',
                resource: $deployment,
                beforeState: $beforeState,
                afterState: array_merge($this->deploymentAuditState($deployment), [
                    'duration' => $deployment->duration(),
                    'releasePath' => $deployment->release_path,
                    'commitHash' => $deployment->commit_hash,
                ]),
            );

            event(new DeploymentCompleted(
                $deployment,
                $activeRelease !== null ? (string) $activeRelease->getKey() : null,
            ));
        } catch (DeploymentCancelledException) {
            if (isset($ctx)) {
                $ctx->flushLog();
            }

            $this->markRunningStepCancelled($deployment);
            event(new DeploymentCompleted($deployment->refresh()));
        } catch (HealthCheckFailedException $exception) {
            if (isset($ctx)) {
                $ctx->flushLog();
            }

            $this->handleFailedHealthCheck($deployment, $site, $exception, $beforeState);
            event(new DeploymentCompleted($deployment->refresh()));
        } catch (DeploymentStepFailedException $exception) {
            if (isset($ctx)) {
                $ctx->flushLog();
            }

            $this->markDeploymentFailed(
                $deployment,
                $exception->stepName,
                $exception->result->exitCode,
                $beforeState,
                outputTail: $this->outputTail($exception->result->stdout."\n".$exception->result->stderr),
            );
            event(new DeploymentCompleted($deployment->refresh()));
        } catch (Throwable $exception) {
            if (isset($ctx)) {
                $ctx->flushLog();
            }

            $this->markRunningStepsFailed($deployment, $exception->getMessage());
            $this->markDeploymentFailed($deployment, null, null, $beforeState, $exception->getMessage());
            event(new DeploymentCompleted($deployment->refresh()));

            throw $exception;
        } finally {
            $cancellationService->clear((string) $deployment->getKey());
            $connection->disconnect();
        }
    }

    /**
     * The rollback is created together with the failure, so the site never looks idle in
     * between and a queued push cannot start ahead of it.
     *
     * @param array<string, mixed> $beforeState
     */
    private function handleFailedHealthCheck(
        Deployment $deployment,
        Site $site,
        HealthCheckFailedException $exception,
        array $beforeState,
    ): void {
        DB::transaction(function () use ($deployment, $site, $exception, $beforeState): void {
            $outcome = 'The new release is still live.';

            if ($site->auto_rollback_enabled && $site->supportsAutoRollback()) {
                $rollback = app(AutoRollbackDeploymentAction::class)->execute($deployment);

                $outcome = $rollback !== null
                    ? 'Rolling back to the previous release automatically.'
                    : 'There is no earlier release to roll back to, so the new release is still live.';
            }

            $this->markDeploymentFailed(
                $deployment,
                $exception->stepName,
                $exception->result->exitCode,
                $beforeState,
                $exception->getMessage().' '.$outcome,
            );
        });
    }

    private function markRunningStepCancelled(Deployment $deployment): void
    {
        $this->markRunningStepsFailed($deployment);
    }

    private function markRunningStepsFailed(Deployment $deployment, ?string $output = null): void
    {
        $attributes = [
            'status' => DeploymentStepStatus::FAILED->value,
            'finished_at' => now(),
        ];

        if ($output !== null && $output !== '') {
            $attributes['output'] = $output;
        }

        DeploymentStep::query()
            ->where('deployment_id', (string) $deployment->getKey())
            ->where('status', DeploymentStepStatus::RUNNING->value)
            ->update($attributes);
    }

    public function failed(Throwable $exception): void
    {
        $deployment = Deployment::query()
            ->withoutGlobalScope('owned_by_organization')
            ->whereKey($this->deploymentId)
            ->first();

        // PENDING and BUILT matter too: a job that dies before it marks the deployment
        // RUNNING (e.g. the server has no SSH credential) would otherwise leave it
        // active forever, and every later deploy of the site is refused as concurrent.
        $failableStatuses = [DeploymentStatus::PENDING, DeploymentStatus::BUILT, DeploymentStatus::RUNNING];

        if ($deployment === null || ! in_array($deployment->status, $failableStatuses, true)) {
            return;
        }

        $beforeState = $this->deploymentAuditState($deployment);

        $deployment->forceFill([
            'status' => DeploymentStatus::FAILED,
            'finished_at' => now(),
        ])->recordFailureReason($exception->getMessage())->save();

        DeploymentStep::query()
            ->where('deployment_id', (string) $deployment->getKey())
            ->where('status', DeploymentStepStatus::RUNNING->value)
            ->update([
                'status' => DeploymentStepStatus::FAILED->value,
                'finished_at' => now(),
                'output' => 'Job process failed: '.$exception->getMessage(),
            ]);

        AuditLog::record(
            operation: 'deployment.failed_unexpectedly',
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
    private function markDeploymentFailed(
        Deployment $deployment,
        ?string $failedStepName,
        ?int $exitCode,
        array $beforeState,
        ?string $errorMessage = null,
        ?string $outputTail = null,
    ): void {
        $reason = $errorMessage ?? ($failedStepName !== null
            ? sprintf('Step "%s" failed%s.', $failedStepName, $exitCode !== null ? " with exit code {$exitCode}" : '')
            : null);

        // "Step X failed" alone sends people digging through the log; the last lines of
        // the failed command are almost always the actual error.
        if ($reason !== null && $outputTail !== null && $outputTail !== '') {
            $reason .= "\n\n".$outputTail;
        }

        $deployment->forceFill([
            'status' => DeploymentStatus::FAILED,
            'finished_at' => now(),
        ])->recordFailureReason($reason)->save();

        AuditLog::record(
            operation: 'deployment.failed',
            resource: $deployment->refresh(),
            beforeState: $beforeState,
            afterState: array_merge($this->deploymentAuditState($deployment), array_filter([
                'step' => $failedStepName,
                'exitCode' => $exitCode,
                'error' => $errorMessage,
            ])),
        );
    }

    /**
     * The last few non-empty lines of a command's combined output (errors usually go to
     * stderr, which SSHResult::output() ignores when there is stdout).
     */
    private function outputTail(string $output, int $lines = 8): string
    {
        $nonEmpty = array_values(array_filter(
            array_map('rtrim', preg_split('/\r\n|\r|\n/', $output) ?: []),
            static fn (string $line): bool => trim($line) !== '',
        ));

        return implode("\n", array_slice($nonEmpty, -$lines));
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
            'commitHash' => $deployment->commit_hash,
        ];
    }
}
