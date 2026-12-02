<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Credentials\Models\Credential;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Sites\Enums\Runtime;
use App\Modules\Sites\Exceptions\NginxConfigInvalidException;
use App\Modules\Sites\Jobs\UpdateSiteMaintenanceJob;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Services\NginxConfigGenerator;
use App\Modules\Sites\Services\NginxMaintenanceConfig;
use App\Modules\Sites\Services\SiteNginxProvisioner;
use App\Modules\Teams\Enums\TeamRole;
use App\Packages\Connections\ServerConnectionManager;
use App\Packages\Execution\Steps\Shared\HealthCheckStep;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\SSH\RestrictedSudoConnection;

/**
 * @return array{0: User, 1: Site, 2: RestrictedSudoConnection}
 */
function maintenanceFixture(Runtime $runtime = Runtime::PHP, TeamRole $role = TeamRole::ADMIN): array
{
    [$organization, $server, $site, $deployment] = executionFixture($runtime, ['app_port' => 3000]);
    $user = User::query()->findOrFail($deployment->triggered_by);
    $organization->users()->attach($user->getKey(), ['role' => $role->value]);
    $credential = Credential::query()->create([
        'organization_id' => (string) $organization->getKey(), 'type' => 'ssh_private_key', 'name' => 'key',
        'encrypted_value' => 'c', 'nonce' => 'n', 'created_by' => (string) $user->getKey(),
    ]);
    $server->forceFill(['credential_id' => (string) $credential->getKey()])->save();

    $connection = new RestrictedSudoConnection(sys_get_temp_dir().'/helix-nginx-'.bin2hex(random_bytes(5)));
    test()->nginxRoot = $connection->root;
    test()->mock(ServerConnectionManager::class)->shouldReceive('connect')->andReturn($connection);
    app(SiteNginxProvisioner::class)->apply($server, $site, (new NginxConfigGenerator())->generate($site)."# mine\n");

    return [$user, $site, $connection];
}

afterEach(function (): void {
    if (isset($this->nginxRoot)) {
        (new Illuminate\Filesystem\Filesystem())->deleteDirectory($this->nginxRoot);
    }
});

it('closes and reopens any kind of site without touching its config', function (Runtime $runtime): void {
    [$user, $site, $nginx] = maintenanceFixture($runtime);
    $original = $nginx->live($site->domain);
    $url = "/api/v1/sites/{$site->id}/maintenance";

    $this->actingAs($user)->putJson($url, ['enabled' => true, 'message' => 'Back at 10:00'])->assertStatus(202);

    expect($nginx->live($site->domain))->toContain('Back at 10:00')->toContain('# mine')
        ->and(file_get_contents($nginx->root.'/etc/nginx/sites-available/'.$site->domain))->toBe($original);

    $secret = $site->refresh()->maintenance['secret'];
    $this->getJson("/api/v1/sites/{$site->id}")
        ->assertJsonPath('data.maintenance.enabled', true)
        ->assertJsonPath('data.maintenance.pending', null)
        ->assertJsonPath('data.maintenance.previewUrl', "http://{$site->domain}/?helix_preview={$secret}");

    $this->putJson($url, ['enabled' => true, 'message' => 'Later'])->assertStatus(202);
    expect($nginx->live($site->domain))->toContain('Later')->toContain($secret);

    $this->putJson($url, ['enabled' => false])->assertStatus(202);
    expect($nginx->live($site->domain))->toBe($original)
        ->and($site->refresh()->maintenance_enabled)->toBeFalse()
        ->and($site->maintenance)->not->toHaveKey('secret')
        ->and(glob($nginx->root.'/etc/nginx/sites-available/*maintenance'))->toBe([])
        ->and(AuditLog::query()->whereIn('operation', ['site.maintenance_on', 'site.maintenance_off'])->count())->toBe(3)
        ->and(AuditLog::query()->get()->toJson())->not->toContain($secret);

    $this->putJson($url, ['enabled' => false])->assertStatus(422);
})->with([Runtime::PHP, Runtime::NODEJS, Runtime::PYTHON, Runtime::GO, Runtime::DOCKER, Runtime::STATIC]);

it('leaves the site open when nginx rejects the maintenance config', function (): void {
    [$user, $site, $nginx] = maintenanceFixture();
    $original = $nginx->live($site->domain);
    $nginx->nginxAccepts = false;

    $this->actingAs($user)->putJson("/api/v1/sites/{$site->id}/maintenance", ['enabled' => true])->assertStatus(202);

    expect($nginx->live($site->domain))->toBe($original);
    $this->getJson("/api/v1/sites/{$site->id}")
        ->assertJsonPath('data.maintenance.enabled', false)
        ->assertJsonPath('data.maintenance.pending', null);
    expect($site->refresh()->maintenance['error'])->toContain('broken');
});

it('stays closed when the site is changed during maintenance, also if that fails', function (): void {
    [$user, $site, $nginx] = maintenanceFixture();
    $this->actingAs($user)->putJson("/api/v1/sites/{$site->id}/maintenance", ['enabled' => true])->assertStatus(202);
    $provisioner = app(SiteNginxProvisioner::class);

    // $site was loaded before maintenance started, as in a long-running job.
    $provisioner->apply($site->server, $site, "server {\n    listen 80; # v2\n}\n");
    expect($nginx->live($site->domain))->toContain('# v2')->toContain('helix_down');

    $nginx->nginxAccepts = false;
    expect(fn () => $provisioner->apply($site->server, $site, "server {\n    listen 80; # v3\n}\n"))
        ->toThrow(NginxConfigInvalidException::class)
        ->and($nginx->live($site->domain))->toContain('# v2')->toContain('helix_down');
});

it('refuses to replace a config that exists only in sites-enabled', function (): void {
    [$user, $site, $nginx] = maintenanceFixture();
    $enabled = $nginx->root.'/etc/nginx/sites-enabled/'.$site->domain;
    unlink($enabled);
    file_put_contents($enabled, 'the only copy');

    $this->actingAs($user)->putJson("/api/v1/sites/{$site->id}/maintenance", ['enabled' => true])->assertStatus(202);

    expect(file_get_contents($enabled))->toBe('the only copy')
        ->and($site->refresh()->maintenance['error'])->toContain('Nothing was changed');
});

it('checks the site behind the notice after a deploy', function (): void {
    [$organization, $server, $site, $deployment] = executionFixture();
    $site->forceFill(['maintenance_enabled' => true, 'maintenance' => ['message' => 'm', 'secret' => str_repeat('a', 32)]])->save();
    $ssh = fakeSsh();
    $ssh->addResponse('curl *', sshSuccess('200'));

    (new HealthCheckStep())->run(executionContext($site, $deployment, $server, $ssh));

    expect($ssh->getExecutedCommands()[0])->toContain("-b 'helix_preview=".str_repeat('a', 32)."'");
});

it('gives the preview link and the switch only to those who may deploy', function (): void {
    Queue::fake();
    [$admin, $site] = maintenanceFixture();
    $site->forceFill(['maintenance_enabled' => true, 'maintenance' => ['message' => 'm', 'secret' => str_repeat('a', 32)]])->save();
    $organization = Organization::query()->findOrFail($site->organization_id);

    // The fixture's site is production, which developers may not deploy.
    foreach ([TeamRole::DEVELOPER, TeamRole::VIEWER] as $role) {
        $member = User::factory()->create(['email_verified_at' => now(), 'current_organization_id' => $organization->id]);
        $organization->users()->attach($member->id, ['role' => $role->value]);

        $this->actingAs($member)->putJson("/api/v1/sites/{$site->id}/maintenance", ['enabled' => false])->assertForbidden();
        $this->getJson("/api/v1/sites/{$site->id}")->assertOk()
            ->assertJsonPath('data.maintenance.enabled', true)
            ->assertJsonPath('data.maintenance.previewUrl', null)
            ->assertDontSee(str_repeat('a', 32));
    }

    $other = Organization::query()->create(['name' => 'O', 'slug' => 'o-'.Str::random(5), 'master_key_encrypted' => '{}', 'settings' => []]);
    $outsider = User::factory()->create(['email_verified_at' => now(), 'current_organization_id' => $other->id]);
    $other->users()->attach($outsider->id, ['role' => TeamRole::OWNER->value]);
    $this->actingAs($outsider)->putJson("/api/v1/sites/{$site->id}/maintenance", ['enabled' => false])->assertForbidden();

    $this->actingAs($admin)->putJson("/api/v1/sites/{$site->id}/maintenance", ['enabled' => false])->assertStatus(202);
    Queue::assertPushedOn('commands', UpdateSiteMaintenanceJob::class);
    $this->putJson("/api/v1/sites/{$site->id}/maintenance", ['enabled' => true])->assertStatus(409);

    $this->travel(6)->minutes();
    expect($this->getJson("/api/v1/sites/{$site->id}")->json('data.maintenance.error'))->toContain('commands queue');
});

it('keeps the page inside one nginx string', function (): void {
    $config = new NginxMaintenanceConfig();
    $wrapped = $config->wrap(
        "upstream app {\n    server 127.0.0.1:3000;\n}\nserver {\n}\nserver\n{\n}\n# server { }\n",
        str_repeat('a', 32),
        str_repeat('"$\\', 100),
        true,
    );

    preg_match('/return 503 "([^"]*)";/', $wrapped, $page);

    expect(substr_count($wrapped, 'set $helix_down 1;'))->toBe(2)
        ->and($page[1])->not->toContain('$')->not->toContain('\\')
        ->and(strlen($page[1]))->toBeLessThan(4000)
        ->and(fn () => $config->wrap('include other.conf;', str_repeat('a', 32), 'm', false))->toThrow(RuntimeException::class)
        ->and(fn () => $config->wrap('server {', 'x"; }', 'm', false))->toThrow(RuntimeException::class);
});
