<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Deployments\Enums\DeploymentStatus;
use App\Modules\Deployments\Enums\DeploymentStepStatus;
use App\Modules\Deployments\Jobs\StuckDeploymentWatchdogJob;
use App\Modules\Deployments\Models\DeploymentStep;
use Illuminate\Support\Str;

it('marks stuck deployments and running steps as failed', function (): void {
    [, , , $deployment] = executionFixture();
    $deployment->forceFill([
        'status' => DeploymentStatus::RUNNING,
        'started_at' => now()->subMinutes(60),
    ])->save();

    $step = DeploymentStep::query()->create([
        'id' => (string) Str::uuid(),
        'deployment_id' => (string) $deployment->getKey(),
        'name' => 'clone-repository',
        'status' => DeploymentStepStatus::RUNNING,
        'order' => 1,
        'started_at' => now()->subMinutes(30),
    ]);

    (new StuckDeploymentWatchdogJob())->handle();

    $deployment->refresh();
    $step->refresh();

    expect($deployment->status)->toBe(DeploymentStatus::FAILED)
        ->and($step->status)->toBe(DeploymentStepStatus::FAILED)
        ->and($step->output)->toBe('Deployment timed out')
        ->and(AuditLog::query()->where('operation', 'deployment.timed_out')->exists())->toBeTrue();
});

it('fails deployments that never left pending so the site deploy lock is released', function (): void {
    [, , , $deployment] = executionFixture();
    $deployment->forceFill(['status' => DeploymentStatus::PENDING])->save();
    $deployment->newQuery()->withoutGlobalScope('owned_by_organization')
        ->whereKey($deployment->getKey())
        ->update(['created_at' => now()->subMinutes(60)]);

    (new StuckDeploymentWatchdogJob())->handle();

    $deployment->refresh();

    expect($deployment->status)->toBe(DeploymentStatus::FAILED)
        ->and($deployment->failureReason())->toContain('never started');
});

it('leaves recently queued and pipeline-driven pending deployments alone', function (): void {
    [, , , $deployment] = executionFixture();
    $deployment->forceFill(['status' => DeploymentStatus::PENDING])->save();

    (new StuckDeploymentWatchdogJob())->handle();

    expect($deployment->refresh()->status)->toBe(DeploymentStatus::PENDING);

    // 60 minutes is past the plain threshold but inside a pipeline run's window.
    $deployment->newQuery()->withoutGlobalScope('owned_by_organization')
        ->whereKey($deployment->getKey())
        ->update(['created_at' => now()->subMinutes(60), 'pipeline_run_id' => (string) Str::uuid()]);

    (new StuckDeploymentWatchdogJob())->handle();

    expect($deployment->refresh()->status)->toBe(DeploymentStatus::PENDING);
});
