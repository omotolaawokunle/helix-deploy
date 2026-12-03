<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Credentials\Contracts\CredentialVaultInterface;
use App\Modules\Sites\Services\EnvFileManager;
use App\Packages\Execution\Steps\Shared\SyncEnvVarsStep;
use App\Packages\SSH\Contracts\SSHConnectionInterface;
use App\Packages\SSH\FakeSSHConnection;
use App\Packages\SSH\SSHResult;

it('uploads env vars to shared path and writes audit log during deployment', function (): void {
    [$organization, $server, $site, $deployment] = executionFixture();
    $organization->users()->attach($deployment->triggered_by, ['role' => 'owner']);
    $ssh = (new FakeSSHConnection())->connect();

    $ssh->addSequence('sudo chmod 640 *', sshSuccess());
    $ssh->addSequence('sudo chown *', sshSuccess());

    $vault = app(CredentialVaultInterface::class);
    $vault->storeSecret($organization, $site, 'APP_KEY', 'secret-value');

    $ctx = executionContext($site, $deployment, $server, $ssh);

    (new SyncEnvVarsStep())->run($ctx);

    $remotePath = '/var/www/'.$site->domain.'/shared/.env';
    $uploads = $ssh->getUploads();

    expect($uploads)->toHaveKey($remotePath)
        ->and($uploads[$remotePath])->toBe("APP_KEY=\"secret-value\"\n");

    expect(AuditLog::query()->where('operation', 'env_vars.synced')->exists())->toBeTrue();
});

it('uploads empty env file when site has no variables', function (): void {
    [$organization, $server, $site, $deployment] = executionFixture();
    $ssh = (new FakeSSHConnection())->connect();

    $ssh->addSequence('sudo chmod 640 *', sshSuccess());
    $ssh->addSequence('sudo chown *', sshSuccess());

    $ctx = executionContext($site, $deployment, $server, $ssh);

    (new SyncEnvVarsStep())->run($ctx);

    $remotePath = '/var/www/'.$site->domain.'/shared/.env';

    expect($ssh->getUploads()[$remotePath])->toBe('');
});

it('writes one audit entry per deployment with the names of the variables', function (): void {
    [$organization, $server, $site, $deployment] = executionFixture();
    $organization->users()->attach($deployment->triggered_by, ['role' => 'owner']);
    $vault = app(CredentialVaultInterface::class);
    $vault->storeSecret($organization, $site, 'DB_PASSWORD', 'secret-value');
    $vault->storeSecret($organization, $site, 'APP_KEY', 'other-value');

    $ssh = (new FakeSSHConnection)->connect();
    $ssh->addSequence('sudo *', ...array_fill(0, 6, sshSuccess()));
    $manager = app(EnvFileManager::class);
    $entries = fn () => AuditLog::query()->where('operation', 'env_vars.synced')->get();

    // For the build, then on the server.
    $manager->writeTo($site, $organization, $ssh, '/builds/1/.env', $deployment);
    (new SyncEnvVarsStep)->run(executionContext($site, $deployment, $server, $ssh));

    expect($entries())->toHaveCount(1)
        ->and($entries()->first()->after_state)->toEqual([
            'site_id' => (string) $site->getKey(),
            'count' => 2,
            'names' => ['APP_KEY', 'DB_PASSWORD'],
            'written' => true,
            'deployment_id' => (string) $deployment->getKey(),
        ])
        ->and(json_encode($entries()))->not->toContain('secret-value')
        ->and(AuditLog::query()->where('operation', 'credential.accessed')->count())->toBe(0);

    // A variable that was added between the two is not left out.
    $vault->storeSecret($organization, $site, 'NEW_KEY', 'new-value');
    $manager->sync($site, $organization, $ssh, $deployment);
    expect($entries())->toHaveCount(2);

    // Outside a deployment each time counts.
    $manager->sync($site, $organization, $ssh);
    expect($entries())->toHaveCount(3);

    // And reading one variable is recorded as before.
    $manager->generate($site, $organization);
    expect(AuditLog::query()->where('operation', 'credential.accessed')->count())->toBe(3);
});

it('also records the variables when they could not be written', function (): void {
    [$organization, , $site, $deployment] = executionFixture();
    $organization->users()->attach($deployment->triggered_by, ['role' => 'owner']);
    app(CredentialVaultInterface::class)->storeSecret($organization, $site, 'APP_KEY', 'secret-value');

    $ssh = Mockery::mock(SSHConnectionInterface::class);
    $ssh->shouldReceive('upload')->andReturn(false);

    expect(fn () => app(EnvFileManager::class)->writeTo($site, $organization, $ssh, '/x/.env', $deployment))->toThrow(RuntimeException::class)
        ->and(AuditLog::query()->where('operation', 'env_vars.synced')->sole()->after_state)
        ->toMatchArray(['names' => ['APP_KEY'], 'written' => false]);
});
