<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Credentials\Models\Credential;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Sites\Enums\SslStatus;
use App\Modules\Sites\Jobs\UpdateSiteDomainsJob;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Services\NginxConfigGenerator;
use App\Modules\Sites\Services\SiteDeployPathResolver;
use App\Modules\Sites\Services\SiteHostnames;
use App\Modules\Teams\Enums\TeamRole;
use App\Packages\Connections\ServerConnectionManager;
use App\Packages\SSH\FakeSSHConnection;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * @param array<string, mixed> $siteOverrides
 * @return array{0: User, 1: Site}
 */
function domainsFixture(array $siteOverrides = [], TeamRole $role = TeamRole::ADMIN): array
{
    [$organization, $server, $site, $deployment] = executionFixture(siteOverrides: $siteOverrides);
    $user = User::query()->findOrFail($deployment->triggered_by);
    $organization->users()->attach($user->getKey(), ['role' => $role->value]);
    $credential = Credential::query()->create([
        'organization_id' => (string) $organization->getKey(), 'type' => 'ssh_private_key', 'name' => 'key',
        'encrypted_value' => 'c', 'nonce' => 'n', 'created_by' => (string) $user->getKey(),
    ]);
    $server->forceFill(['credential_id' => (string) $credential->getKey()])->save();

    return [$user, $site];
}

/**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function domainsPayload(array $overrides = []): array
{
    return [
        'domain' => 'new.example.test',
        'aliases' => ['www.new.example.test'],
        'redirectDomains' => ['app.example.test'],
        'redirects' => [['from' => '/old', 'to' => '/new', 'status' => 301]],
        ...$overrides,
    ];
}

/**
 * A server whose installed config is what HelixDeploy generated for the site.
 */
function domainsSsh(Site $site, ?string $installed = null): FakeSSHConnection
{
    $ssh = fakeSsh();
    $ssh->addResponse('cat *', sshSuccess($installed ?? (new NginxConfigGenerator())->generate($site)));
    $ssh->addResponse('*sudo cp *', sshSuccess());
    $ssh->addSequence('sudo systemctl reload nginx', sshSuccess(), sshSuccess());
    test()->mock(ServerConnectionManager::class)->shouldReceive('connect')->andReturn($ssh);

    return $ssh;
}

it('changes the domain without moving anything on the server', function (): void {
    [$user, $site] = domainsFixture();
    $ssh = domainsSsh($site);
    $ssh->addResponse('sudo nginx -t', sshSuccess());

    $this->actingAs($user)->putJson("/api/v1/sites/{$site->id}/domains", domainsPayload())
        ->assertStatus(202);

    $site->refresh();
    $config = $ssh->getUploads()['/tmp/helix-nginx-app.example.test.conf'];

    expect($site->domain)->toBe('new.example.test')
        ->and($site->aliases)->toBe(['www.new.example.test'])
        ->and($site->redirect_domains)->toBe(['app.example.test'])
        ->and($site->domain_update)->toBeNull()
        ->and($site->systemName())->toBe('app.example.test')
        ->and(app(SiteDeployPathResolver::class)->deployBase($site))->toBe('/var/www/app.example.test')
        ->and($site->resolvedComposeProjectName())->toBe('appexampletest')
        ->and($config)->toContain('server_name new.example.test www.new.example.test;')
        ->toContain('root /var/www/app.example.test/current/public;')
        ->toContain('return 301 http://new.example.test$request_uri;');

    $ssh->assertCommandExecuted("*'/etc/nginx/sites-available/app.example.test'*");
    $ssh->assertCommandNotExecuted('*/new.example.test*');

    $audit = AuditLog::query()->where('operation', 'site.domains_updated')->sole();
    expect($audit->before_state['domain'])->toBe('app.example.test')
        ->and($audit->after_state['domain'])->toBe('new.example.test');
});

it('puts the old config back and keeps the old domain when nginx rejects the new one', function (): void {
    [$user, $site] = domainsFixture();
    $ssh = domainsSsh($site);
    $ssh->addResponse('sudo nginx -t', sshFailure('nginx: [emerg] something is wrong'));
    $ssh->addResponse('if \[ -f *helix-previous*', sshSuccess());

    $this->actingAs($user)->putJson("/api/v1/sites/{$site->id}/domains", domainsPayload())->assertStatus(202);

    $site->refresh();
    expect($site->domain)->toBe('app.example.test')
        ->and($site->domain_update['status'])->toBe('failed')
        ->and($site->domain_update['error'])->toContain('something is wrong');
    $ssh->assertCommandExecuted('if \[ -f *helix-previous*');
    $ssh->assertCommandNotExecuted('sudo systemctl reload nginx');

    $this->getJson("/api/v1/sites/{$site->id}")
        ->assertJsonPath('data.domainUpdate.status', 'failed')
        ->assertJsonPath('data.domainUpdate.domain', 'new.example.test');
});

it('does not overwrite a config edited by hand unless told to', function (): void {
    [$user, $site] = domainsFixture();
    $edited = (new NginxConfigGenerator())->generate($site)."\n# my own rule\n";
    $ssh = domainsSsh($site, $edited);

    $this->actingAs($user)->putJson("/api/v1/sites/{$site->id}/domains", domainsPayload())->assertStatus(202);
    expect($site->refresh()->domain_update['code'])->toBe('nginx_edited')
        ->and($ssh->getUploads())->toBe([]);

    $ssh->addResponse('cat *', sshSuccess($edited));
    $ssh->addResponse('sudo nginx -t', sshSuccess());
    $this->putJson("/api/v1/sites/{$site->id}/domains", domainsPayload(['replaceNginxConfig' => true]))->assertStatus(202);
    expect($site->refresh()->domain)->toBe('new.example.test');
});

it('updates the certificate in place for the new names', function (): void {
    [$user, $site] = domainsFixture(['enable_ssl' => true, 'ssl_status' => SslStatus::ACTIVE]);
    $ssh = domainsSsh($site);
    $ssh->addResponse('sudo nginx -t', sshSuccess());
    $ssh->addResponse('*command -v certbot*', sshSuccess('yes'));
    $ssh->addSequence('sudo mkdir -p *', sshSuccess(), sshSuccess(), sshSuccess());
    $ssh->addSequence('sudo chown *', sshSuccess(), sshSuccess());
    $ssh->addResponse('sudo certbot certonly*', sshSuccess());
    queueSslExpiryInspectionResponses($ssh, domain: 'app.example.test');

    $this->actingAs($user)->putJson("/api/v1/sites/{$site->id}/domains", domainsPayload())->assertStatus(202);

    $certbot = collect($ssh->getExecutedCommands())->first(fn (string $c): bool => str_contains($c, 'certbot certonly'));
    expect($certbot)->toContain("--cert-name 'app.example.test'")
        ->toContain('--renew-with-new-domains')
        ->toContain("-d 'new.example.test' -d 'www.new.example.test' -d 'app.example.test'")
        ->and($site->refresh()->ssl_status)->toBe(SslStatus::ACTIVE)
        ->and($site->ssl_error)->toBeNull();
});

it('keeps https working when the new certificate cannot be issued, and allows a retry', function (): void {
    [$user, $site] = domainsFixture(['enable_ssl' => true, 'ssl_status' => SslStatus::ACTIVE]);
    $ssh = domainsSsh($site);
    $ssh->addResponse('sudo nginx -t', sshSuccess());
    $ssh->addResponse('*command -v certbot*', sshSuccess('yes'));
    $ssh->addSequence('sudo mkdir -p *', sshSuccess(), sshSuccess(), sshSuccess());
    $ssh->addSequence('sudo chown *', sshSuccess(), sshSuccess());
    $ssh->addResponse('sudo certbot certonly*', sshFailure('no DNS record'));

    $this->actingAs($user)->putJson("/api/v1/sites/{$site->id}/domains", domainsPayload())->assertStatus(202);

    $site->refresh();
    expect($site->domain)->toBe('new.example.test')
        ->and($site->ssl_status)->toBe(SslStatus::ACTIVE)
        ->and($site->ssl_error)->toContain('points to this server')
        ->and((new NginxConfigGenerator())->generate($site))->toContain('listen 443 ssl');

    Queue::fake();
    $this->postJson("/api/v1/sites/{$site->id}/ssl/retry")->assertStatus(202)->assertJsonPath('data.sslStatus', 'active');
    $this->postJson("/api/v1/sites/{$site->id}/ssl/retry")->assertStatus(422);
});

it('leaves the certificate alone when only paths change', function (): void {
    [$user, $site] = domainsFixture(['enable_ssl' => true, 'ssl_status' => SslStatus::ACTIVE]);
    $ssh = domainsSsh($site);
    $ssh->addResponse('sudo nginx -t', sshSuccess());

    $this->actingAs($user)->putJson("/api/v1/sites/{$site->id}/domains", domainsPayload([
        'domain' => 'app.example.test', 'aliases' => [], 'redirectDomains' => [],
    ]))->assertStatus(202);

    $ssh->assertCommandNotExecuted('*certbot*');
    expect($site->refresh()->redirects)->toHaveCount(1);
});

it('validates names and redirects', function (array $overrides, string $field): void {
    Queue::fake();
    [$user, $site] = domainsFixture();

    $this->actingAs($user)->putJson("/api/v1/sites/{$site->id}/domains", domainsPayload($overrides))
        ->assertJsonValidationErrors($field);
})->with([
    'nginx injection in domain' => [['domain' => 'a.test; return 200'], 'domain'],
    'trailing newline' => [['aliases' => ["a.test\n;"]], 'aliases.0'],
    'single label' => [['domain' => 'localhost'], 'domain'],
    'same name twice' => [['aliases' => ['NEW.example.test']], 'aliases'],
    'alias that also redirects' => [['aliases' => ['app.example.test']], 'redirectDomains'],
    'nginx variable in target' => [['redirects' => [['from' => '/a', 'to' => '/$host', 'status' => 301]]], 'redirects.0.to'],
    'quote in target' => [['redirects' => [['from' => '/a', 'to' => '/"; }', 'status' => 301]]], 'redirects.0.to'],
    'script target' => [['redirects' => [['from' => '/a', 'to' => 'javascript:alert(1)', 'status' => 301]]], 'redirects.0.to'],
    'relative source' => [['redirects' => [['from' => 'a', 'to' => '/b', 'status' => 301]]], 'redirects.0.from'],
    'certificate path' => [['redirects' => [['from' => '/.well-known/x', 'to' => '/b', 'status' => 301]]], 'redirects.0.from'],
    'odd status' => [['redirects' => [['from' => '/a', 'to' => '/b', 'status' => 200]]], 'redirects.0.status'],
    'redirect to itself' => [['redirects' => [['from' => '/a', 'to' => '/a?x=1', 'status' => 301]]], 'redirects'],
    'loop through own domain' => [['redirects' => [
        ['from' => '/a', 'to' => 'https://new.example.test/b', 'status' => 301],
        ['from' => '/b', 'to' => '/a', 'status' => 302],
    ]], 'redirects'],
]);

it('allows a path to redirect to the same path on another site', function (): void {
    Queue::fake();
    [$user, $site] = domainsFixture();

    $this->actingAs($user)->putJson("/api/v1/sites/{$site->id}/domains", domainsPayload([
        'redirects' => [['from' => '/docs', 'to' => 'https://other.test/docs', 'status' => 302]],
    ]))->assertStatus(202);
    Queue::assertPushedOn('provisioning', UpdateSiteDomainsJob::class);

    $this->putJson("/api/v1/sites/{$site->id}/domains", domainsPayload())->assertStatus(409);
});

it('refuses a name another site on the server uses', function (): void {
    Queue::fake();
    [$user, $site] = domainsFixture();
    $other = $site->replicate()->forceFill(['domain' => 'taken.test', 'redirect_domains' => ['also-taken.test']]);
    $other->save();

    $this->actingAs($user)->putJson("/api/v1/sites/{$site->id}/domains", domainsPayload(['aliases' => ['also-taken.test']]))
        ->assertJsonValidationErrors('aliases');
});

it('gives a new site on a freed domain its own files', function (): void {
    [, $site] = domainsFixture(['domain' => 'moved.test', 'system_name' => 'app.example.test']);

    expect(app(SiteHostnames::class)->availableSystemName($site->server, 'app.example.test'))->toBe('app.example.test-2')
        ->and(app(SiteHostnames::class)->availableSystemName($site->server, 'fresh.test'))->toBe('fresh.test');
});

it('is limited to owners and admins of the organization', function (): void {
    Queue::fake();
    [$user, $site] = domainsFixture(role: TeamRole::DEVELOPER);
    $this->actingAs($user)->putJson("/api/v1/sites/{$site->id}/domains", domainsPayload())->assertForbidden();

    $other = Organization::query()->create(['name' => 'O', 'slug' => 'o-'.Str::random(5), 'master_key_encrypted' => '{}', 'settings' => []]);
    $outsider = User::factory()->create(['email_verified_at' => now(), 'current_organization_id' => $other->id]);
    $other->users()->attach($outsider->id, ['role' => TeamRole::OWNER->value]);
    $this->actingAs($outsider)->putJson("/api/v1/sites/{$site->id}/domains", domainsPayload())->assertForbidden();
});

it('keeps the change visible when the job dies', function (): void {
    Queue::fake();
    [$user, $site] = domainsFixture();
    $this->actingAs($user)->putJson("/api/v1/sites/{$site->id}/domains", domainsPayload())->assertStatus(202);

    (new UpdateSiteDomainsJob((string) $site->id, (string) $user->id))->failed(new RuntimeException('worker gone'));

    expect($site->refresh()->domain_update['error'])->toContain('worker gone')
        ->and($site->domain)->toBe('app.example.test');
});
