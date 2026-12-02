<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Deployments\Enums\DeploymentStatus;
use App\Modules\Deployments\Models\Deployment;
use App\Modules\Pipelines\Enums\PipelineStepType;
use App\Modules\Pipelines\Models\Pipeline;
use App\Modules\Pipelines\Models\PipelineStep;
use App\Modules\Sites\Enums\DeployMode;
use App\Modules\Sites\Enums\DockerBuildMode;
use App\Modules\Sites\Enums\Runtime;
use App\Modules\Sites\Models\Site;
use App\Modules\Teams\Enums\TeamRole;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => Queue::fake());

/**
 * @param array<string, mixed> $siteOverrides
 * @return array{0: User, 1: Site, 2: Deployment}
 */
function revisionFixture(TeamRole $role = TeamRole::ADMIN, array $siteOverrides = []): array
{
    [$organization, , $site, $deployment] = executionFixture($siteOverrides['runtime'] ?? Runtime::PHP, $siteOverrides);
    $deployment->forceFill(['status' => DeploymentStatus::SUCCESS, 'commit_hash' => 'deadbeef'])->save();
    $user = User::query()->findOrFail($deployment->triggered_by);
    $organization->users()->attach($user->getKey(), ['role' => $role->value]);

    return [$user, $site, $deployment];
}

it('deploys a chosen commit and audits it', function (): void {
    [$user, $site] = revisionFixture();

    $id = $this->actingAs($user)
        ->postJson("/api/v1/sites/{$site->id}/deployments", ['commit' => 'cafebabe'])
        ->assertAccepted()
        ->assertJsonPath('data.commitHash', 'cafebabe')
        ->json('data.id');

    expect(Deployment::query()->findOrFail($id)->requestedCommit())->toBe('cafebabe')
        ->and(AuditLog::query()->where('operation', 'deployment.triggered')->sole()->after_state['requestedCommit'])
        ->toBe('cafebabe');
});

it('deploys a chosen tag', function (): void {
    [$user, $site] = revisionFixture();

    $this->actingAs($user)
        ->postJson("/api/v1/sites/{$site->id}/deployments", ['tag' => 'v1.4.0'])
        ->assertAccepted()
        ->assertJsonPath('data.tag', 'v1.4.0')
        ->assertJsonPath('data.commitHash', null);
});

it('keeps the chosen commit when the site uses a pipeline', function (): void {
    [$user, $site] = revisionFixture();
    $pipeline = Pipeline::query()->create([
        'organization_id' => (string) $site->organization_id,
        'name' => 'Release',
        'stages' => [],
        'created_by' => (string) $user->getKey(),
    ]);
    PipelineStep::query()->create([
        'pipeline_id' => (string) $pipeline->getKey(),
        'name' => 'Deploy',
        'type' => PipelineStepType::DEPLOY,
        'order' => 0,
        'config' => [],
        'requires_approval' => false,
        'retry_attempts' => 0,
    ]);
    $site->forceFill(['pipeline_id' => (string) $pipeline->getKey()])->save();

    $id = $this->actingAs($user)
        ->postJson("/api/v1/sites/{$site->id}/deployments", ['commit' => 'cafebabe'])
        ->assertAccepted()
        ->json('data.id');

    expect(Deployment::query()->findOrFail($id)->requestedCommit())->toBe('cafebabe');
});

it('validates the revision', function (array $payload, string $field): void {
    [$user, $site] = revisionFixture();

    $this->actingAs($user)->postJson("/api/v1/sites/{$site->id}/deployments", $payload)
        ->assertJsonValidationErrors($field);
})->with([
    'branch name as commit' => [['commit' => 'main'], 'commit'],
    'option as tag' => [['tag' => '--upload-pack=x'], 'tag'],
    'both' => [['commit' => 'cafebabe', 'tag' => 'v1'], 'commit'],
]);

it('refuses a revision for prebuilt images', function (): void {
    [$user, $site, $deployment] = revisionFixture(siteOverrides: [
        'runtime' => Runtime::DOCKER,
        'deploy_mode' => DeployMode::DOCKER,
        'docker_build_mode' => DockerBuildMode::PULL,
    ]);

    $this->actingAs($user)->postJson("/api/v1/sites/{$site->id}/deployments", ['commit' => 'cafebabe'])
        ->assertUnprocessable();
    $this->getJson("/api/v1/deployments/{$deployment->id}")->assertJsonPath('data.can.redeploy', false);
});

it('offers redeploy to those who may deploy the site', function (TeamRole $role, bool $allowed): void {
    [$user, $site, $deployment] = revisionFixture($role);

    $this->actingAs($user)->getJson("/api/v1/deployments/{$deployment->id}")
        ->assertOk()
        ->assertJsonPath('data.can.redeploy', $allowed);
    $this->getJson("/api/v1/sites/{$site->id}/deployments")
        ->assertJsonPath('data.0.can.redeploy', $allowed);
})->with([
    'admin' => [TeamRole::ADMIN, true],
    'developer on production' => [TeamRole::DEVELOPER, false],
    'viewer' => [TeamRole::VIEWER, false],
]);

it('deploys a commit from the command line', function (): void {
    [, $site] = revisionFixture(TeamRole::OWNER);

    $this->artisan('deploy:trigger', ['site_id' => (string) $site->id, '--commit' => 'cafebabe'])->assertSuccessful();
    expect(Deployment::query()->latest('created_at')->get()->contains(fn (Deployment $d): bool => $d->requestedCommit() === 'cafebabe'))->toBeTrue();

    Deployment::query()->update(['status' => DeploymentStatus::SUCCESS->value]);
    $this->artisan('deploy:trigger', ['site_id' => (string) $site->id, '--commit' => 'main'])->assertFailed();
});
