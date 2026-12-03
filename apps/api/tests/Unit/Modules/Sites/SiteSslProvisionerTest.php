<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Integrations\Services\DnsProviderRegistry;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Servers\Models\Server;
use App\Modules\Sites\Enums\Runtime;
use App\Modules\Sites\Enums\SslStatus;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Services\NginxConfigGenerator;
use App\Modules\Sites\Services\SiteNginxProvisioner;
use App\Modules\Sites\Services\SiteSslCertificateInspector;
use App\Modules\Sites\Services\SiteSslProvisioner;
use App\Modules\Teams\Enums\TeamRole;
use App\Packages\Connections\ServerConnectionManager;
use App\Packages\SSH\FakeSSHConnection;
use Tests\Support\SSH\PendingFakeSshConnection;
use Illuminate\Support\Str;

it('issues a lets encrypt certificate via webroot and updates nginx', function (): void {
    [$site, $fake] = siteSslProvisionerFixture();

    $fake->addResponse('*command -v certbot*', sshSuccess('yes'));
    $fake->addResponse('sudo mkdir -p *', sshSuccess());
    $fake->addResponse('*certbot certonly*', sshSuccess());
    queueSslExpiryInspectionResponses($fake, domain: $site->domain);

    mockSiteSslSshManager($fake);

    $nginxProvisioner = \Mockery::mock(SiteNginxProvisioner::class);
    $nginxProvisioner->shouldReceive('ensureBootstrapCurrent')->once();
    $nginxProvisioner->shouldReceive('apply')->once();

    $provisioner = siteSslProvisionerInstance($nginxProvisioner);

    $provisioner->issue($site);

    $site->refresh();

    expect($site->ssl_status)->toBe(SslStatus::ACTIVE)
        ->and($site->ssl_error)->toBeNull()
        ->and($site->ssl_expires_at)->not->toBeNull();

    $fake->assertCommandExecuted('*certbot certonly*');

    expect(AuditLog::query()->where('operation', 'site.ssl_certificate.issued')->exists())->toBeTrue();
});

it('renews with an nginx reload hook, forcing only when asked', function (bool $force): void {
    [$site, $fake] = siteSslProvisionerFixture();
    $site->forceFill(['ssl_status' => SslStatus::ACTIVE->value, 'enable_ssl' => true])->save();

    $fake->addResponse('*command -v certbot*', sshSuccess('yes'));
    $fake->addResponse('*certbot renew*', sshSuccess());
    queueSslExpiryInspectionResponses($fake, domain: $site->domain);

    mockSiteSslSshManager($fake);

    siteSslProvisionerInstance(\Mockery::mock(SiteNginxProvisioner::class))->renew($site, $force);

    $renew = collect($fake->getExecutedCommands())->first(fn (string $c): bool => str_contains($c, 'certbot renew'));

    // certbot's random sleep plus the 30 second default made every renewal time out.
    expect($renew)->toContain('--no-random-sleep-on-renew');
    $fake->assertCommandTimeout('*certbot renew*', 300);

    // Without the reload, nginx keeps serving the old certificate until it expires.
    expect($renew)->toContain("--deploy-hook 'systemctl reload nginx'")
        ->and(str_contains((string) $renew, '--force-renewal'))->toBe($force);
})->with(['scheduled' => false, 'manual' => true]);

it('reports what certbot said when a renewal fails', function (): void {
    [$site, $fake] = siteSslProvisionerFixture();
    $site->forceFill(['ssl_status' => SslStatus::ACTIVE->value, 'enable_ssl' => true])->save();
    $fake->addResponse('*command -v certbot*', sshSuccess('yes'));
    $fake->addResponse('*certbot renew*', new \App\Packages\SSH\SSHResult('certbot', 1, 'Processing renewal', 'Too many certificates already issued', 1.0));
    mockSiteSslSshManager($fake);

    expect(fn () => siteSslProvisionerInstance(\Mockery::mock(SiteNginxProvisioner::class))->renew($site, true))
        ->toThrow(\App\Modules\Sites\Exceptions\SiteSslException::class, 'Too many certificates already issued');
});

it('marks ssl as failed when certbot fails', function (): void {
    [$site, $fake] = siteSslProvisionerFixture();

    $fake->addResponse('*command -v certbot*', sshSuccess('yes'));
    $fake->addResponse('sudo mkdir -p *', sshSuccess());
    $fake->addResponse('*certbot certonly*', sshFailure('challenge failed'));

    mockSiteSslSshManager($fake);

    $nginxProvisioner = \Mockery::mock(SiteNginxProvisioner::class);
    $nginxProvisioner->shouldReceive('ensureBootstrapCurrent')->once();
    $nginxProvisioner->shouldNotReceive('apply');

    $provisioner = siteSslProvisionerInstance($nginxProvisioner);

    $provisioner->issue($site);

    $site->refresh();

    expect($site->ssl_status)->toBe(SslStatus::FAILED)
        ->and($site->ssl_error)->toContain('challenge failed');

    expect(AuditLog::query()->where('operation', 'site.ssl_certificate.failed')->exists())->toBeTrue();
});

it('issues a lets encrypt certificate via digitalocean dns-01', function (): void {
    [$site, $fake, $registry] = digitalOceanSslFixture();
    $nginxProvisioner = \Mockery::mock(SiteNginxProvisioner::class);
    $nginxProvisioner->shouldReceive('apply')->once();

    siteSslProvisionerInstance($nginxProvisioner, $registry)->issue($site);

    expect($site->refresh()->ssl_status)->toBe(SslStatus::ACTIVE);
    $fake->assertCommandExecuted('*certbot certonly --dns-digitalocean*');
});

it('renews over dns with the token, which certbot renew no longer has', function (bool $force): void {
    [$site, $fake, $registry] = digitalOceanSslFixture();
    $site->forceFill(['ssl_status' => SslStatus::ACTIVE->value, 'enable_ssl' => true])->save();

    siteSslProvisionerInstance(\Mockery::mock(SiteNginxProvisioner::class), $registry)->renew($site, $force);

    $fake->assertCommandExecuted("*certbot certonly --dns-digitalocean*--deploy-hook 'systemctl reload nginx'*".($force ? '--force-renewal' : '--keep-until-expiring').'*');
    $fake->assertCommandExecuted('*rm -f*');
    $fake->assertCommandNotExecuted('*certbot renew*');
})->with(['scheduled' => false, 'manual' => true]);

it('lets challenges through to older sites that pass everything to an app', function (Runtime $runtime, string $installed, int $applied): void {
    [$site, $fake] = siteSslProvisionerFixture();
    $site->forceFill(['runtime' => $runtime, 'app_port' => 3000])->save();
    $fake->addResponse('*command -v certbot*', sshSuccess('yes'));
    $fake->addResponse('sudo mkdir -p *', sshSuccess());
    $fake->addResponse('*certbot certonly*', sshSuccess());
    queueSslExpiryInspectionResponses($fake, domain: $site->domain);
    mockSiteSslSshManager($fake);

    $nginxProvisioner = \Mockery::mock(SiteNginxProvisioner::class);
    $nginxProvisioner->shouldReceive('ensureBootstrapCurrent');
    $nginxProvisioner->shouldReceive('readInstalledConfig')->andReturn($installed);
    $nginxProvisioner->shouldReceive('apply')->times($applied);

    siteSslProvisionerInstance($nginxProvisioner)->issue($site);

    expect($site->refresh()->ssl_status)->toBe(SslStatus::ACTIVE);
})->with([
    // Each is applied once more with the certificate.
    'old node site' => [Runtime::NODEJS, 'proxy_pass http://127.0.0.1:3000;', 2],
    'new node site' => [Runtime::NODEJS, 'location /.well-known/acme-challenge/ {', 1],
    'php site' => [Runtime::PHP, '', 1],
]);

/**
 * @return array{0: Site, 1: FakeSSHConnection, 2: DnsProviderRegistry}
 */
function digitalOceanSslFixture(): array
{
    [$site, $fake] = siteSslProvisionerFixture();

    $ownerId = \App\Models\User::query()->where('current_organization_id', $site->organization_id)->value('id');

    $projectDnsZone = \App\Modules\Integrations\Models\ProjectDnsZone::query()->create([
        'organization_id' => (string) $site->organization_id,
        'project_id' => \App\Modules\Projects\Models\Project::query()->create([
            'organization_id' => (string) $site->organization_id,
            'name' => 'SSL DO Project',
            'slug' => 'ssl-do-project-'.\Illuminate\Support\Str::random(6),
            'description' => null,
            'repository_url' => null,
        ])->getKey(),
        'dns_provider' => \App\Modules\Integrations\Enums\DnsProvider::DIGITALOCEAN->value,
        'zone_id' => 'do-example.test',
        'base_domain' => 'do-example.test',
        'assigned_by' => null,
    ]);

    $site->forceFill([
        'ssl_challenge' => \App\Modules\Sites\Enums\SslChallenge::DNS_01->value,
        'dns_provider' => \App\Modules\Integrations\Enums\DnsProvider::DIGITALOCEAN->value,
        'project_dns_zone_id' => (string) $projectDnsZone->getKey(),
    ])->save();

    $credential = \App\Modules\Credentials\Models\Credential::query()->create([
        'organization_id' => (string) $site->organization_id,
        'credentialable_type' => null,
        'credentialable_id' => null,
        'type' => 'dns_provider_credential',
        'name' => \App\Modules\Integrations\Enums\DnsProvider::DIGITALOCEAN->credentialName(),
        'encrypted_value' => 'ciphertext',
        'nonce' => 'nonce',
        'key_fingerprint' => null,
        'created_by' => (string) $ownerId,
        'last_used_at' => null,
    ]);

    \App\Modules\Integrations\Models\DigitalOceanDnsConnection::query()->create([
        'id' => (string) \Illuminate\Support\Str::uuid(),
        'organization_id' => (string) $site->organization_id,
        'credential_id' => (string) $credential->getKey(),
        'status' => \App\Modules\Integrations\Enums\CloudflareConnectionStatus::CONNECTED->value,
        'connected_by' => null,
    ]);

    $fake->addResponse('*command -v certbot*', sshSuccess('yes'));
    $fake->addResponse('*chmod 600*', sshSuccess());
    $fake->addResponse('*certbot certonly --dns-digitalocean*', sshSuccess());
    $fake->addResponse('*rm -f*', sshSuccess());
    queueSslExpiryInspectionResponses($fake, domain: $site->domain);

    mockSiteSslSshManager($fake);

    $vault = \Mockery::mock(\App\Modules\Credentials\CredentialVault::class);
    $vault->shouldReceive('getDnsProviderCredential')->andReturn('do-test-token');

    $registry = new DnsProviderRegistry(
        $vault,
        app(\App\Modules\Integrations\Contracts\CloudflareClientInterface::class),
        new \App\Modules\Integrations\Services\DigitalOcean\DigitalOceanDnsClient(),
        app(\App\Modules\Integrations\Services\CloudflareConnectionService::class),
        app(\App\Modules\Integrations\Services\DigitalOceanConnectionService::class),
    );

    return [$site->refresh(), $fake, $registry];
}

function mockSiteSslSshManager(FakeSSHConnection $fake): void
{
    $pending = new PendingFakeSshConnection($fake);

    test()->mock(ServerConnectionManager::class, function ($mock) use ($pending): void {
        $mock->shouldReceive('connect')->andReturn($pending);
    });
}

function siteSslProvisionerInstance(
    \Mockery\MockInterface|SiteNginxProvisioner $nginxProvisioner,
    ?DnsProviderRegistry $registry = null,
): SiteSslProvisioner {
    return new SiteSslProvisioner(
        app(ServerConnectionManager::class),
        new NginxConfigGenerator(),
        $nginxProvisioner,
        $registry ?? app(DnsProviderRegistry::class),
        new SiteSslCertificateInspector(),
        new \App\Modules\Sites\Services\SiteDeployPathResolver(),
    );
}

/**
 * @return array{Site, FakeSSHConnection}
 */
function siteSslProvisionerFixture(): array
{
    $organization = Organization::query()->create([
        'name' => 'SSL Provisioner Org',
        'slug' => 'ssl-provisioner-org-'.Str::random(6),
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
        'hostname' => 'ssl.example.test',
        'ip_address' => '10.0.0.40',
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
        'domain' => 'secure.example.test',
        'aliases' => [],
        'webroot' => '/var/www/secure.example.test/current/public',
        'runtime' => Runtime::PHP->value,
        'deploy_mode' => 'git',
        'deploy_branch' => 'main',
        'run_migrations' => true,
        'docker_compose_path' => 'docker-compose.yml',
        'status' => 'provisioning',
        'enable_ssl' => true,
        'ssl_status' => SslStatus::PENDING->value,
    ]);

    return [$site, (new FakeSSHConnection())->connect()];
}
