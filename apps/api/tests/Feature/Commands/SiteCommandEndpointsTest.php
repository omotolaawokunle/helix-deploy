<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Commands\Enums\CommandStatus;
use App\Modules\Commands\Jobs\RunCommandJob;
use App\Modules\Commands\Models\Command;
use App\Modules\Commands\Services\CommandService;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Servers\Models\Server;
use App\Modules\Sites\Enums\SiteStatus;
use App\Modules\Sites\Models\Site;
use App\Modules\Teams\Enums\TeamRole;
use App\Packages\Connections\ServerConnectionManager;
use App\Packages\SSH\FakeSSHConnection;
use App\Packages\SSH\SSHResult;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

it('queues a command scoped to the site and lists only that site\'s history', function (): void {
    Queue::fake();
    [$site, $owner] = siteCommandFixture();

    $this->actingAs($owner)
        ->postJson("/api/v1/sites/{$site->id}/commands", ['command' => 'php artisan about'])
        ->assertAccepted()
        ->assertJsonPath('data.siteId', (string) $site->getKey())
        ->assertJsonPath('data.command', 'php artisan about');

    // A plain server command must not appear in the site's history.
    $this->actingAs($owner)
        ->postJson("/api/v1/servers/{$site->server_id}/commands", ['command' => 'uptime'])
        ->assertAccepted();

    $this->actingAs($owner)
        ->getJson("/api/v1/sites/{$site->id}/commands")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.command', 'php artisan about');

    Queue::assertPushed(RunCommandJob::class, 2);
});

it('applies the same confirmation rule as server commands', function (): void {
    Queue::fake();
    [$site, $owner] = siteCommandFixture();

    $this->actingAs($owner)
        ->postJson("/api/v1/sites/{$site->id}/commands", ['command' => 'sudo systemctl restart php8.3-fpm'])
        ->assertOk()
        ->assertJsonPath('status', 'confirmation_required');

    Queue::assertNothingPushed();
});

it('refuses site commands for viewers and while the site is being deleted', function (): void {
    Queue::fake();
    [$site, $owner] = siteCommandFixture();

    $viewer = User::factory()->create([
        'email_verified_at' => now(),
        'current_organization_id' => (string) $site->organization_id,
    ]);
    Organization::query()->whereKey($site->organization_id)->first()
        ?->users()->attach($viewer->getKey(), ['role' => TeamRole::VIEWER->value]);

    $this->actingAs($viewer)
        ->postJson("/api/v1/sites/{$site->id}/commands", ['command' => 'php artisan about'])
        ->assertForbidden();

    $site->forceFill(['status' => SiteStatus::DELETING->value])->save();

    $this->actingAs($owner)
        ->postJson("/api/v1/sites/{$site->id}/commands", ['command' => 'php artisan about'])
        ->assertStatus(409);

    Queue::assertNothingPushed();
});

it('runs a site command in its current release with the site PHP version', function (): void {
    [$site, $owner] = siteCommandFixture();
    $site->forceFill(['php_version' => '8.2'])->save();

    $fake = (new FakeSSHConnection())->connect();
    $fake->addResponse('*php artisan about', new SSHResult('php artisan about', 0, "Laravel 12\n", '', 0.1));
    $this->mock(ServerConnectionManager::class, fn ($mock) => $mock->shouldReceive('connect')->once()->andReturn($fake));

    $service = app(CommandService::class);
    $queued = $service->queue(
        server: $site->server,
        commandText: 'php artisan about',
        actor: $owner,
        org: $site->organization,
        site: $site,
    );
    $command = $service->execute($queued);

    $script = $fake->getExecutedCommands()[0];

    expect($command->status)->toBe(CommandStatus::COMPLETED)
        ->and($command->output)->toBe("Laravel 12\n")
        // Stored and audited exactly as typed; the site context is added only at run time.
        ->and($command->command)->toBe('php artisan about')
        ->and($script)->toContain("cd '/var/www/site-cmd.example.test/current'")
        ->and($script)->toContain("php() { command 'php8.2' \"\$@\"; }")
        ->and($script)->toContain("composer() { command 'php8.2'");
});

/**
 * @return array{0: Site, 1: User}
 */
function siteCommandFixture(): array
{
    $organization = Organization::query()->create([
        'name' => 'Site Command Org',
        'slug' => 'site-command-'.Str::random(6),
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
        'hostname' => 'site-command.test',
        'ip_address' => '10.0.0.57',
        'ssh_port' => 22,
        'ssh_user' => 'deploy',
        'provider' => 'generic',
        'status' => 'active',
        'management_mode' => 'managed',
        'created_by' => (string) $owner->getKey(),
        'tags' => [],
        'installed_services' => [],
    ]);

    $credential = \App\Modules\Credentials\Models\Credential::query()->create([
        'organization_id' => (string) $organization->getKey(),
        'type' => 'ssh_private_key',
        'name' => 'Site Command Key',
        'encrypted_value' => 'ciphertext',
        'nonce' => 'nonce',
        'key_fingerprint' => 'fp',
        'created_by' => (string) $owner->getKey(),
    ]);
    $server->forceFill(['credential_id' => (string) $credential->getKey()])->save();

    $site = Site::query()->withoutGlobalScope('owned_by_organization')->create([
        'server_id' => (string) $server->getKey(),
        'organization_id' => (string) $organization->getKey(),
        'domain' => 'site-cmd.example.test',
        'aliases' => [],
        'webroot' => '/var/www/site-cmd.example.test/current/public',
        'runtime' => 'php',
        'deploy_mode' => 'git',
        'deploy_branch' => 'main',
        'status' => SiteStatus::ACTIVE->value,
    ]);

    return [$site, $owner];
}
