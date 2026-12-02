<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Sites\Enums\DeployMode;
use App\Modules\Sites\Enums\Runtime;
use App\Modules\Sites\Models\Site;
use App\Modules\Teams\Enums\TeamRole;

/**
 * @param array<string, mixed> $siteOverrides
 * @return array{0: User, 1: Site}
 */
function healthCheckSettingsFixture(TeamRole $role = TeamRole::ADMIN, array $siteOverrides = []): array
{
    [$organization, , $site, $deployment] = executionFixture($siteOverrides['runtime'] ?? Runtime::PHP, $siteOverrides);
    $user = User::query()->findOrFail($deployment->triggered_by);
    $organization->users()->attach($user->getKey(), ['role' => $role->value]);

    return [$user, $site];
}

it('is off by default', function (): void {
    [$user, $site] = healthCheckSettingsFixture();

    $this->actingAs($user)->getJson("/api/v1/sites/{$site->id}")
        ->assertOk()
        ->assertJsonPath('data.healthCheckEnabled', false)
        ->assertJsonPath('data.healthCheckPath', '/')
        ->assertJsonPath('data.autoRollbackEnabled', false);
});

it('saves and audits the settings', function (): void {
    [$user, $site] = healthCheckSettingsFixture();

    $this->actingAs($user)->patchJson("/api/v1/sites/{$site->id}", [
        'healthCheckEnabled' => true,
        'healthCheckPath' => '/up',
        'autoRollbackEnabled' => true,
    ])
        ->assertOk()
        ->assertJsonPath('data.healthCheckEnabled', true)
        ->assertJsonPath('data.healthCheckPath', '/up')
        ->assertJsonPath('data.autoRollbackEnabled', true);

    expect(AuditLog::query()->where('operation', 'site.updated')->sole()->after_state)
        ->toBe(['healthCheckEnabled' => true, 'healthCheckPath' => '/up', 'autoRollbackEnabled' => true]);
});

it('rejects paths that are not a path', function (string $path): void {
    [$user, $site] = healthCheckSettingsFixture();

    $this->actingAs($user)->patchJson("/api/v1/sites/{$site->id}", ['healthCheckPath' => $path])
        ->assertJsonValidationErrors('healthCheckPath');
})->with(['up', 'https://example.com/up', '/up now', "/up\n/x", '']);

it('rejects automatic rollback on docker sites', function (): void {
    [$user, $site] = healthCheckSettingsFixture(siteOverrides: [
        'runtime' => Runtime::DOCKER,
        'deploy_mode' => DeployMode::DOCKER,
    ]);

    $this->actingAs($user)->patchJson("/api/v1/sites/{$site->id}", ['autoRollbackEnabled' => true])
        ->assertStatus(422);
});

it('is limited to owners and admins', function (TeamRole $role): void {
    [$user, $site] = healthCheckSettingsFixture($role);

    $this->actingAs($user)->patchJson("/api/v1/sites/{$site->id}", ['healthCheckEnabled' => true])
        ->assertForbidden();
})->with([TeamRole::DEVELOPER, TeamRole::VIEWER]);
