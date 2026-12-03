<?php

declare(strict_types=1);

use App\Packages\SSH\FakeSSHConnection;
use App\Packages\Connections\ServerConnectionManager;
use App\Modules\Deployments\Models\Release;
use App\Modules\Credentials\Models\Credential;
use App\Modules\Credentials\CredentialVault;
use App\Models\User;
use App\Modules\CronJobs\Models\CronJob;
use App\Modules\Daemons\Actions\DeleteDaemonAction;
use App\Modules\Daemons\Models\SupervisorProcess;
use App\Modules\Deployments\Models\Deployment;
use App\Modules\Integrations\Contracts\SiteDnsProvisionerInterface;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Sites\Actions\DeleteSiteAction;
use App\Modules\Sites\Contracts\SiteSslProvisionerInterface;
use App\Modules\Sites\Jobs\DeleteSiteJob;
use App\Modules\Sites\Services\SiteNginxProvisioner;
use App\Modules\Servers\Models\Server;
use App\Modules\Integrations\Enums\DnsStatus;
use App\Modules\Integrations\Jobs\ProvisionSiteDnsJob;
use App\Modules\Sites\Enums\SiteStatus;
use App\Modules\Sites\Enums\SslStatus;
use App\Modules\Sites\Events\SiteProvisioningStarted;
use App\Modules\Sites\Jobs\CreateSiteJob;
use App\Modules\Sites\Jobs\IssueSiteSslJob;
use App\Modules\Sites\Jobs\RenewSiteCertificateJob;
use App\Modules\Sites\Models\Site;
use App\Modules\Teams\Enums\TeamRole;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

it('dispatches site provisioning job and returns accepted response', function (): void {
    Queue::fake();
    Event::fake([SiteProvisioningStarted::class]);

    $organization = Organization::query()->create([
        'name' => 'Sites API Org',
        'slug' => 'sites-api-org-'.Str::random(6),
        'master_key_encrypted' => '{}',
        'settings' => [],
    ]);
    $organization->generateAndStoreMasterKey();

    $owner = User::factory()->create([
        'email_verified_at' => now(),
        'current_organization_id' => (string) $organization->getKey(),
    ]);
    $organization->users()->attach($owner->getKey(), ['role' => TeamRole::OWNER->value]);

    $server = Server::query()->withoutGlobalScope('owned_by_organization')->create([
        'organization_id' => (string) $organization->getKey(),
        'hostname' => 'sites-api.example.test',
        'ip_address' => '10.0.0.50',
        'ssh_port' => 22,
        'ssh_user' => 'deploy',
        'provider' => 'generic',
        'status' => 'active',
        'management_mode' => 'managed',
        'created_by' => (string) $owner->getKey(),
        'tags' => [],
        'installed_services' => [],
    ]);

    $this->actingAs($owner)
        ->postJson("/api/v1/servers/{$server->id}/sites", [
            'domain' => 'new-site.example.test',
            'runtime' => 'php',
            'phpVersion' => '8.3',
        ])
        ->assertAccepted()
        ->assertJsonPath('data.status', SiteStatus::PROVISIONING->value)
        ->assertJsonPath('data.domain', 'new-site.example.test')
        ->assertJsonPath('channel', "server.{$server->id}.sites");

    Queue::assertPushedOn('provisioning', CreateSiteJob::class);
    Event::assertDispatched(SiteProvisioningStarted::class);
});

it('lists organization sites with their server and latest deployment', function (): void {
    [$site, $owner] = siteDeletionFixture();

    foreach (['failed' => 30, 'success' => 5] as $status => $minutesAgo) {
        $deployment = Deployment::query()->withoutGlobalScope('owned_by_organization')->create([
            'site_id' => (string) $site->getKey(),
            'organization_id' => (string) $site->organization_id,
            'type' => 'deploy',
            'status' => $status,
            'trigger_type' => 'manual',
            'branch' => 'main',
            'commit_hash' => $status === 'success' ? 'newest123' : 'older456',
        ]);
        $deployment->newQuery()->withoutGlobalScope('owned_by_organization')->whereKey($deployment->getKey())
            ->update(['created_at' => now()->subMinutes($minutesAgo)]);
    }

    $this->actingAs($owner)
        ->getJson("/api/v1/organizations/{$site->organization_id}/sites")
        ->assertOk()
        ->assertJsonPath('data.0.server.hostname', 'sites-delete.example.test')
        ->assertJsonPath('data.0.latestDeployment.status', 'success')
        ->assertJsonPath('data.0.latestDeployment.commitHash', 'newest123');
});

it('queues a forced renewal for one site\'s active certificate', function (): void {
    Queue::fake();
    [$site, $owner] = siteDeletionFixture();
    $site->forceFill(['enable_ssl' => true, 'ssl_status' => SslStatus::ACTIVE->value])->save();

    $this->actingAs($owner)
        ->postJson("/api/v1/sites/{$site->id}/ssl/renew")
        ->assertAccepted();

    Queue::assertPushedOn('provisioning', RenewSiteCertificateJob::class, fn (RenewSiteCertificateJob $job): bool => $job->siteId === (string) $site->getKey() && $job->force);

    $this->getJson("/api/v1/sites/{$site->id}")->assertJsonPath('data.sslRenewal', 'pending');
    $this->postJson("/api/v1/sites/{$site->id}/ssl/renew")->assertStatus(409);
});

it('refuses renewal without an active certificate or for developers', function (): void {
    Queue::fake();
    [$site, $owner] = siteDeletionFixture();
    $site->forceFill(['enable_ssl' => true, 'ssl_status' => SslStatus::FAILED->value])->save();

    $this->actingAs($owner)->postJson("/api/v1/sites/{$site->id}/ssl/renew")->assertUnprocessable();

    $developer = User::factory()->create([
        'email_verified_at' => now(),
        'current_organization_id' => (string) $site->organization_id,
    ]);
    Organization::query()->whereKey($site->organization_id)->first()
        ?->users()->attach($developer->getKey(), ['role' => TeamRole::DEVELOPER->value]);
    $site->forceFill(['ssl_status' => SslStatus::ACTIVE->value])->save();

    $this->actingAs($developer)->postJson("/api/v1/sites/{$site->id}/ssl/renew")->assertForbidden();

    Queue::assertNothingPushed();
});

it('dispatches ssl retry job for failed ssl sites', function (): void {
    Queue::fake();

    $organization = Organization::query()->create([
        'name' => 'Sites SSL Org',
        'slug' => 'sites-ssl-org-'.Str::random(6),
        'master_key_encrypted' => '{}',
        'settings' => [],
    ]);
    $organization->generateAndStoreMasterKey();

    $owner = User::factory()->create([
        'email_verified_at' => now(),
        'current_organization_id' => (string) $organization->getKey(),
    ]);
    $organization->users()->attach($owner->getKey(), ['role' => TeamRole::OWNER->value]);

    $server = Server::query()->withoutGlobalScope('owned_by_organization')->create([
        'organization_id' => (string) $organization->getKey(),
        'hostname' => 'sites-ssl.example.test',
        'ip_address' => '10.0.0.51',
        'ssh_port' => 22,
        'ssh_user' => 'deploy',
        'provider' => 'generic',
        'status' => 'active',
        'management_mode' => 'managed',
        'created_by' => (string) $owner->getKey(),
        'tags' => [],
        'installed_services' => [],
    ]);

    $site = Site::query()->create([
        'server_id' => (string) $server->getKey(),
        'organization_id' => (string) $organization->getKey(),
        'domain' => 'ssl-retry.example.test',
        'aliases' => [],
        'webroot' => '/var/www/ssl-retry.example.test/current/public',
        'runtime' => 'php',
        'deploy_mode' => 'git',
        'deploy_branch' => 'main',
        'run_migrations' => true,
        'docker_compose_path' => 'docker-compose.yml',
        'status' => SiteStatus::ACTIVE->value,
        'enable_ssl' => true,
        'ssl_status' => SslStatus::FAILED->value,
        'ssl_error' => 'challenge failed',
    ]);

    $this->actingAs($owner)
        ->postJson("/api/v1/sites/{$site->id}/ssl/retry")
        ->assertAccepted()
        ->assertJsonPath('data.sslStatus', SslStatus::PENDING->value)
        ->assertJsonPath('data.sslError', null);

    Queue::assertPushedOn('provisioning', IssueSiteSslJob::class, function (IssueSiteSslJob $job) use ($site): bool {
        return $job->siteId === (string) $site->getKey();
    });
});

it('rejects ssl retry when ssl is not enabled', function (): void {
    Queue::fake();

    $organization = Organization::query()->create([
        'name' => 'Sites SSL Disabled Org',
        'slug' => 'sites-ssl-disabled-org-'.Str::random(6),
        'master_key_encrypted' => '{}',
        'settings' => [],
    ]);
    $organization->generateAndStoreMasterKey();

    $owner = User::factory()->create([
        'email_verified_at' => now(),
        'current_organization_id' => (string) $organization->getKey(),
    ]);
    $organization->users()->attach($owner->getKey(), ['role' => TeamRole::OWNER->value]);

    $server = Server::query()->withoutGlobalScope('owned_by_organization')->create([
        'organization_id' => (string) $organization->getKey(),
        'hostname' => 'sites-no-ssl.example.test',
        'ip_address' => '10.0.0.52',
        'ssh_port' => 22,
        'ssh_user' => 'deploy',
        'provider' => 'generic',
        'status' => 'active',
        'management_mode' => 'managed',
        'created_by' => (string) $owner->getKey(),
        'tags' => [],
        'installed_services' => [],
    ]);

    $site = Site::query()->create([
        'server_id' => (string) $server->getKey(),
        'organization_id' => (string) $organization->getKey(),
        'domain' => 'no-ssl.example.test',
        'aliases' => [],
        'webroot' => '/var/www/no-ssl.example.test/current/public',
        'runtime' => 'php',
        'deploy_mode' => 'git',
        'deploy_branch' => 'main',
        'run_migrations' => true,
        'docker_compose_path' => 'docker-compose.yml',
        'status' => SiteStatus::ACTIVE->value,
        'enable_ssl' => false,
        'ssl_status' => SslStatus::NONE->value,
    ]);

    $this->actingAs($owner)
        ->postJson("/api/v1/sites/{$site->id}/ssl/retry")
        ->assertUnprocessable()
        ->assertJsonPath('message', 'SSL is not enabled for this site.');

    Queue::assertNothingPushed();
});

it('dispatches dns retry job for failed dns sites', function (): void {
    Queue::fake();

    $organization = Organization::query()->create([
        'name' => 'Sites DNS Org',
        'slug' => 'sites-dns-org-'.Str::random(6),
        'master_key_encrypted' => '{}',
        'settings' => [],
    ]);
    $organization->generateAndStoreMasterKey();

    $owner = User::factory()->create([
        'email_verified_at' => now(),
        'current_organization_id' => (string) $organization->getKey(),
    ]);
    $organization->users()->attach($owner->getKey(), ['role' => TeamRole::OWNER->value]);

    $server = Server::query()->withoutGlobalScope('owned_by_organization')->create([
        'organization_id' => (string) $organization->getKey(),
        'hostname' => 'sites-dns.example.test',
        'ip_address' => '10.0.0.53',
        'ssh_port' => 22,
        'ssh_user' => 'deploy',
        'provider' => 'generic',
        'status' => 'active',
        'management_mode' => 'managed',
        'created_by' => (string) $owner->getKey(),
        'tags' => [],
        'installed_services' => [],
    ]);

    $site = Site::query()->create([
        'server_id' => (string) $server->getKey(),
        'organization_id' => (string) $organization->getKey(),
        'domain' => 'dns-retry.example.test',
        'aliases' => [],
        'webroot' => '/var/www/dns-retry.example.test/current/public',
        'runtime' => 'php',
        'deploy_mode' => 'git',
        'deploy_branch' => 'main',
        'run_migrations' => true,
        'docker_compose_path' => 'docker-compose.yml',
        'status' => SiteStatus::ACTIVE->value,
        'auto_create_dns' => true,
        'dns_zone_id' => 'zone-dns-retry',
        'dns_status' => DnsStatus::FAILED->value,
        'dns_error' => 'provider timeout',
    ]);

    $this->actingAs($owner)
        ->postJson("/api/v1/sites/{$site->id}/dns/retry")
        ->assertAccepted()
        ->assertJsonPath('data.dnsStatus', DnsStatus::PENDING->value)
        ->assertJsonPath('data.dnsError', null);

    Queue::assertPushedOn('provisioning', ProvisionSiteDnsJob::class, function (ProvisionSiteDnsJob $job) use ($site): bool {
        return $job->siteId === (string) $site->getKey();
    });
});

it('queues site deletion instead of tearing down inside the request', function (): void {
    Queue::fake();
    [$site, $owner] = siteDeletionFixture();

    $this->actingAs($owner)
        ->deleteJson("/api/v1/sites/{$site->id}")
        ->assertAccepted()
        ->assertJsonPath('data.status', SiteStatus::DELETING->value);

    // A double submit must not queue a second teardown.
    $this->actingAs($owner)->deleteJson("/api/v1/sites/{$site->id}")->assertAccepted();

    Queue::assertPushedOn('provisioning', DeleteSiteJob::class);
    Queue::assertPushed(DeleteSiteJob::class, 1);
});

it('refuses to delete a site while a deployment is in progress', function (): void {
    Queue::fake();
    [$site, $owner] = siteDeletionFixture();

    Deployment::query()->withoutGlobalScope('owned_by_organization')->create([
        'site_id' => (string) $site->getKey(),
        'organization_id' => (string) $site->organization_id,
        'type' => 'deploy',
        'status' => 'running',
        'trigger_type' => 'manual',
        'branch' => 'main',
    ]);

    $this->actingAs($owner)
        ->deleteJson("/api/v1/sites/{$site->id}")
        ->assertStatus(409);

    expect($site->fresh()->status)->toBe(SiteStatus::ACTIVE);
    Queue::assertNothingPushed();
});

it('removes the site workers and cron jobs before deleting the site', function (): void {
    Queue::fake();
    [$site, $owner] = siteDeletionFixture();

    $worker = SupervisorProcess::query()->withoutGlobalScope('owned_by_organization')->create([
        'server_id' => (string) $site->server_id,
        'organization_id' => (string) $site->organization_id,
        'site_id' => (string) $site->getKey(),
        'name' => 'site-queue-worker',
        'command' => 'php artisan queue:work',
        'directory' => '/var/www/delete.example.test/current',
        'user' => 'deploy',
        'numprocs' => 1,
        'status' => 'running',
        'created_by' => (string) $owner->getKey(),
    ]);
    $otherWorker = SupervisorProcess::query()->withoutGlobalScope('owned_by_organization')->create([
        'server_id' => (string) $site->server_id,
        'organization_id' => (string) $site->organization_id,
        'name' => 'unrelated-worker',
        'command' => 'node worker.js',
        'directory' => '/srv/other',
        'user' => 'deploy',
        'numprocs' => 1,
        'status' => 'running',
        'created_by' => (string) $owner->getKey(),
    ]);
    $cron = CronJob::query()->withoutGlobalScope('owned_by_organization')->create([
        'server_id' => (string) $site->server_id,
        'organization_id' => (string) $site->organization_id,
        'site_id' => (string) $site->getKey(),
        'command' => 'php artisan schedule:run',
        'expression' => '* * * * *',
        'user' => 'deploy',
        'is_active' => true,
        'created_by' => (string) $owner->getKey(),
    ]);

    $this->mock(DeleteDaemonAction::class, function ($mock) use ($worker): void {
        $mock->shouldReceive('execute')->once()->with((string) $worker->getKey());
    });
    $this->mock(SiteNginxProvisioner::class, function ($mock): void {
        $mock->shouldReceive('remove')->once();
        $mock->shouldReceive('removeWebroot')->once();
    });
    $this->mock(SiteDnsProvisionerInterface::class, fn ($mock) => $mock->shouldReceive('deleteRecords')->once());
    $this->mock(SiteSslProvisionerInterface::class, fn ($mock) => $mock->shouldReceive('revoke')->once());

    $this->actingAs($owner);
    app(DeleteSiteAction::class)->execute($site, $owner);

    expect(Site::query()->withoutGlobalScope('owned_by_organization')->whereKey($site->getKey())->exists())->toBeFalse()
        ->and(CronJob::query()->withoutGlobalScope('owned_by_organization')->whereKey($cron->getKey())->exists())->toBeFalse()
        ->and(SupervisorProcess::query()->withoutGlobalScope('owned_by_organization')->whereKey($otherWorker->getKey())->exists())->toBeTrue();
});

it('only forgets a site that was discovered, and leaves the server alone', function (): void {
    Queue::fake();
    $this->mock(ServerConnectionManager::class, fn ($mock) => $mock->shouldNotReceive('connect'));
    [$site, $owner] = siteDeletionFixture();
    $site->forceFill(['status' => SiteStatus::DISCOVERED])->save();

    $this->actingAs($owner)->deleteJson("/api/v1/sites/{$site->id}")->assertNoContent();

    expect(Site::query()->withoutGlobalScopes()->whereKey($site->getKey())->exists())->toBeFalse();
    Queue::assertNothingPushed();
});

it('does not forget a site that was claimed in the meantime', function (): void {
    [$site, $owner] = siteDeletionFixture();
    $this->actingAs($owner);

    expect(app(DeleteSiteAction::class)->forget($site))->toBeFalse()
        ->and($site->fresh())->not->toBeNull();
});

it('deletes a site that has been deployed, with its process, history and secrets', function (string $runtime, array $expected): void {
    [$site, $owner] = siteDeletionFixture();
    $site->forceFill(['runtime' => $runtime, 'app_port' => 3001])->save();
    $ids = ['site_id' => (string) $site->getKey(), 'organization_id' => (string) $site->organization_id];
    $deployment = Deployment::query()->withoutGlobalScopes()->create([...$ids, 'type' => 'deploy', 'status' => 'success', 'trigger_type' => 'manual', 'branch' => 'main']);
    Deployment::query()->withoutGlobalScopes()->create([...$ids, 'type' => 'rollback', 'status' => 'success', 'trigger_type' => 'manual', 'branch' => 'main', 'rollback_target_id' => (string) $deployment->getKey()]);
    Release::query()->withoutGlobalScopes()->create([...$ids, 'deployment_id' => (string) $deployment->getKey(), 'path' => '/var/www/x', 'commit_hash' => 'abc', 'is_active' => true]);
    app(CredentialVault::class)->storeSecret($site->organization, $site, 'SECRET', 'value');

    $ssh = new FakeSSHConnection();
    queueSshResponses($ssh, ['*' => [sshSuccess()]]);
    $this->mock(ServerConnectionManager::class, fn ($mock) => $mock->shouldReceive('connect')->andReturn($ssh));
    $this->mock(SiteNginxProvisioner::class)->shouldIgnoreMissing();
    $this->mock(SiteDnsProvisionerInterface::class)->shouldIgnoreMissing();
    $this->mock(SiteSslProvisionerInterface::class)->shouldIgnoreMissing();

    $this->actingAs($owner);
    app(DeleteSiteAction::class)->execute($site, $owner);

    foreach ([Site::class, Deployment::class, Release::class] as $model) {
        expect($model::query()->withoutGlobalScopes()->count())->toBe(0);
    }
    expect(Credential::query()->withoutGlobalScopes()->where('credentialable_id', $ids['site_id'])->count())->toBe(0);
    expect($ssh->getExecutedCommands())->toHaveCount(count($expected));
    foreach ($expected as $command) {
        $ssh->assertCommandExecuted($command);
    }
})->with([
    'node' => ['nodejs', ["if [[] -f *helix-pm2.config.cjs*pm2 delete 'delete.example.test' && pm2 save --force; fi"]],
    'go' => ['go', ["if grep -qsF 'Written by HelixDeploy*systemctl stop 'delete.example.test'*rm -f '/etc/systemd/system/delete.example.test.service' '/usr/local/bin/delete.example.test'*"]],
    'php' => ['php', []],
]);

/**
 * @return array{0: Site, 1: User}
 */
function siteDeletionFixture(): array
{
    $organization = Organization::query()->create([
        'name' => 'Sites Delete Org',
        'slug' => 'sites-delete-org-'.Str::random(6),
        'master_key_encrypted' => '{}',
        'settings' => [],
    ]);
    $organization->generateAndStoreMasterKey();

    $owner = User::factory()->create([
        'email_verified_at' => now(),
        'current_organization_id' => (string) $organization->getKey(),
    ]);
    $organization->users()->attach($owner->getKey(), ['role' => TeamRole::OWNER->value]);

    $server = Server::query()->withoutGlobalScope('owned_by_organization')->create([
        'organization_id' => (string) $organization->getKey(),
        'hostname' => 'sites-delete.example.test',
        'ip_address' => '10.0.0.54',
        'ssh_port' => 22,
        'ssh_user' => 'deploy',
        'provider' => 'generic',
        'status' => 'active',
        'management_mode' => 'managed',
        'created_by' => (string) $owner->getKey(),
        'tags' => [],
        'installed_services' => [],
    ]);

    $site = Site::query()->create([
        'server_id' => (string) $server->getKey(),
        'organization_id' => (string) $organization->getKey(),
        'domain' => 'delete.example.test',
        'aliases' => [],
        'webroot' => '/var/www/delete.example.test/current/public',
        'runtime' => 'php',
        'deploy_mode' => 'git',
        'deploy_branch' => 'main',
        'status' => SiteStatus::ACTIVE->value,
    ]);

    return [$site, $owner];
}
