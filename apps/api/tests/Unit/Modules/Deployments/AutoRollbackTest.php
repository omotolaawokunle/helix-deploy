<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Credentials\Models\Credential;
use App\Modules\Deployments\Actions\AutoRollbackDeploymentAction;
use App\Modules\Deployments\Enums\DeploymentStatus;
use App\Modules\Deployments\Enums\DeploymentType;
use App\Modules\Deployments\Enums\TriggerType;
use App\Modules\Deployments\Jobs\RunDeploymentJob;
use App\Modules\Deployments\Jobs\RunRollbackJob;
use App\Modules\Deployments\Models\Deployment;
use App\Modules\Deployments\Models\Release;
use App\Modules\Notifications\Mail\NotificationMail;
use App\Modules\Notifications\Models\NotificationChannel;
use App\Modules\Sites\Enums\DeployMode;
use App\Modules\Sites\Enums\Runtime;
use App\Modules\Sites\Models\Site;
use App\Packages\Connections\ServerConnectionManager;
use App\Packages\Execution\Steps\Shared\HealthCheckStep;
use App\Packages\SSH\FakeSSHConnection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

beforeEach(function (): void {
    Sleep::fake();
    Mail::fake();
});

/**
 * @param array<string, mixed> $siteOverrides
 * @return array{0: Deployment, 1: Site, 2: FakeSSHConnection}
 */
function healthCheckedDeployment(array $siteOverrides = []): array
{
    [, $server, $site, $deployment] = executionFixture(Runtime::STATIC, [
        'health_check_enabled' => true,
        'auto_rollback_enabled' => true,
        'build_assets' => false,
        ...$siteOverrides,
    ]);

    $credential = Credential::query()->create([
        'organization_id' => (string) $site->organization_id,
        'type' => 'ssh_private_key',
        'name' => 'Deploy key',
        'encrypted_value' => 'ciphertext',
        'nonce' => 'nonce',
        'key_fingerprint' => 'fp',
        'created_by' => $deployment->triggered_by,
    ]);
    $server->forceFill(['credential_id' => (string) $credential->getKey()])->save();
    $deployment->forceFill(['status' => DeploymentStatus::PENDING])->save();

    $fake = fakeSsh();
    $new = '/var/www/'.$site->domain.'/releases/'.$deployment->getKey();
    $many = static fn (): array => array_fill(0, 12, sshSuccess());

    $fake->addSequence('echo "_ok_"', sshSuccess('_ok_'), sshSuccess('_ok_'));
    $fake->addSequence('df -h / | awk *', sshSuccess('10G'), sshSuccess('10G'));
    $fake->addSequence('git -C * rev-parse HEAD', sshSuccess('deadbeef'));
    $fake->addSequence('git -C * log -1 *', sshSuccess('Break the homepage'));
    $fake->addSequence('git clone *', sshSuccess());
    $fake->addSequence('test -d * && echo exists*', sshSuccess('exists'));
    $fake->addSequence('test -f *', ...array_fill(0, 10, sshFailure()));
    $fake->addSequence('readlink -f *', sshSuccess($new), sshSuccess('/releases/good'));
    $fake->addSequence('rm -rf *', ...$many());
    $fake->addSequence('sudo rm -rf *', ...$many());

    foreach (['sudo mkdir *', 'sudo chown *', 'sudo chmod *', 'sudo ln *', 'ln *', 'sudo nginx -t', 'sudo systemctl reload nginx'] as $pattern) {
        $fake->addSequence($pattern, ...$many());
    }

    return [$deployment, $site, $fake];
}

function liveRelease(Site $site, Deployment $current, string $path = '/releases/good'): Deployment
{
    $previous = Deployment::query()->withoutGlobalScope('owned_by_organization')->create([
        'site_id' => (string) $site->getKey(),
        'organization_id' => (string) $site->organization_id,
        'type' => DeploymentType::DEPLOY,
        'status' => DeploymentStatus::SUCCESS,
        'triggered_by' => $current->triggered_by,
        'trigger_type' => TriggerType::MANUAL,
        'branch' => 'main',
        'commit_hash' => 'cafebabe',
        'release_path' => $path,
    ]);

    Release::query()->create([
        'site_id' => (string) $site->getKey(),
        'deployment_id' => (string) $previous->getKey(),
        'organization_id' => (string) $site->organization_id,
        'path' => $path,
        'commit_hash' => 'cafebabe',
        'is_active' => true,
        'created_at' => now()->subHour(),
    ]);

    return $previous;
}

function runHealthCheckedDeployment(Deployment $deployment, FakeSSHConnection $fake): void
{
    test()->mock(ServerConnectionManager::class, fn ($mock) => $mock->shouldReceive('connect')->andReturn($fake));

    app()->call([
        new RunDeploymentJob((string) $deployment->getKey(), (string) $deployment->triggered_by),
        'handle',
    ]);
}

it('rolls an unhealthy release back and emails both outcomes', function (): void {
    [$deployment, $site, $fake] = healthCheckedDeployment();
    $previous = liveRelease($site, $deployment);

    NotificationChannel::query()->create([
        'organization_id' => (string) $site->organization_id,
        'name' => 'Ops',
        'type' => 'email',
        'config' => ['recipients' => ['ops@example.test']],
        'events' => ['deployment.failed', 'deployment.rolled_back'],
        'enabled' => true,
    ]);

    $fake->addSequence(
        'curl *',
        ...[...array_fill(0, HealthCheckStep::ATTEMPTS, sshSuccess('500')), sshSuccess('200')],
    );

    runHealthCheckedDeployment($deployment, $fake);

    $deployment->refresh();
    $rollback = Deployment::query()->where('type', DeploymentType::ROLLBACK)->sole();

    expect($deployment->status)->toBe(DeploymentStatus::FAILED)
        ->and($deployment->failureReason())->toContain('returned 500')->toContain('Rolling back')
        ->and($deployment->metadata['autoRollbackDeploymentId'])->toBe((string) $rollback->getKey())
        ->and($rollback->failureReason())->toBeNull()
        ->and($rollback->status)->toBe(DeploymentStatus::SUCCESS)
        ->and($rollback->trigger_type)->toBe(TriggerType::AUTOMATIC)
        ->and($rollback->triggered_by)->toBeNull()
        ->and($rollback->rollback_target_id)->toBe((string) $previous->getKey())
        ->and(Release::query()->where('is_active', true)->sole()->path)->toBe('/releases/good');

    expect(AuditLog::query()->where('operation', 'deployment.rollback_triggered')->sole()->after_state)
        ->toMatchArray(['automatic' => true]);

    Mail::assertQueued(NotificationMail::class, 2);
    Mail::assertQueued(NotificationMail::class, fn (NotificationMail $mail): bool => $mail->notification->title === 'Deploy failed: app.example.test');
    Mail::assertQueued(NotificationMail::class, fn (NotificationMail $mail): bool => $mail->notification->title === 'Rolled back: app.example.test');
});

it('leaves the unhealthy release live and intact when automatic rollback is off', function (): void {
    Queue::fake([RunRollbackJob::class]);
    [$deployment, $site, $fake] = healthCheckedDeployment(['auto_rollback_enabled' => false]);
    liveRelease($site, $deployment);
    $fake->addSequence('curl *', ...array_fill(0, HealthCheckStep::ATTEMPTS, sshSuccess('500')));

    runHealthCheckedDeployment($deployment, $fake);
    $deployment->refresh();

    expect($deployment->status)->toBe(DeploymentStatus::FAILED)
        ->and($deployment->failureReason())->toEndWith('The new release is still live.')
        ->and(Release::query()->where('is_active', true)->sole()->deployment_id)->toBe((string) $deployment->getKey());

    $fake->assertCommandNotExecuted("sudo rm -rf '".$deployment->release_path."'");
    Queue::assertNothingPushed();
});

it('says so when there is no earlier release', function (): void {
    [$deployment, , $fake] = healthCheckedDeployment();
    $fake->addSequence('curl *', ...array_fill(0, HealthCheckStep::ATTEMPTS, sshSuccess('500')));

    runHealthCheckedDeployment($deployment, $fake);

    expect($deployment->refresh()->failureReason())->toContain('no earlier release')
        ->and(Deployment::query()->where('type', DeploymentType::ROLLBACK)->exists())->toBeFalse();
});

it('does not delete the live release when a later step fails', function (): void {
    [$deployment, $site, $fake] = healthCheckedDeployment(['post_deploy_script' => 'exit 1']);
    liveRelease($site, $deployment);
    $fake->addSequence('cd * && exit 1', sshFailure('script broke'));

    runHealthCheckedDeployment($deployment, $fake);
    $deployment->refresh();

    expect($deployment->status)->toBe(DeploymentStatus::FAILED);
    $fake->assertCommandNotExecuted("sudo rm -rf '".$deployment->release_path."'");
    expect(Deployment::query()->where('type', DeploymentType::ROLLBACK)->exists())->toBeFalse();
});

it('returns to what was live, skipping releases that were never healthy', function (): void {
    Bus::fake();
    [, , $site, $current] = executionFixture();
    $good = liveRelease($site, $current, '/releases/v1');
    // Newer and successful, but someone already rolled it back to v1.
    $abandoned = liveRelease($site, $current, '/releases/v2');
    $abandoned->forceFill(['created_at' => now()->addMinute()])->save();
    $broken = liveRelease($site, $current, '/releases/v3');
    $broken->forceFill([
        'status' => DeploymentStatus::FAILED,
        'metadata' => ['previousDeploymentId' => (string) $good->getKey()],
    ])->save();
    $current->forceFill(['metadata' => ['previousDeploymentId' => (string) $broken->getKey()]])->save();

    $rollback = app(AutoRollbackDeploymentAction::class)->execute($current);

    expect($rollback?->rollback_target_id)->toBe((string) $good->getKey());
    Bus::assertDispatched(RunRollbackJob::class);
});

it('does not support automatic rollback on docker sites', function (): void {
    $site = new Site(['runtime' => Runtime::DOCKER, 'deploy_mode' => DeployMode::DOCKER]);

    expect($site->supportsAutoRollback())->toBeFalse();
});

it('unlocks the site when a rollback dies before it starts', function (): void {
    [, , , $deployment] = executionFixture();
    $deployment->forceFill(['type' => DeploymentType::ROLLBACK, 'status' => DeploymentStatus::PENDING])->save();

    (new RunRollbackJob((string) $deployment->getKey(), null))->failed(new RuntimeException('No SSH credential.'));

    expect($deployment->refresh()->status)->toBe(DeploymentStatus::FAILED)
        ->and($deployment->failureReason())->toBe('No SSH credential.');
});
