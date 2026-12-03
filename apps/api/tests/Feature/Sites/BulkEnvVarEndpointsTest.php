<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Credentials\Contracts\CredentialVaultInterface;
use App\Modules\Credentials\Models\Credential;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Servers\Models\Server;
use App\Modules\Sites\Models\Site;
use App\Modules\Teams\Enums\TeamRole;
use Illuminate\Support\Str;

it('gives every editable value, and writes one audit entry without values', function (): void {
    [$site, $owner, $organization] = bulkEnvVarFixture(['APP_KEY' => 'super-secret-value', 'APP_ENV' => 'production']);
    linkBulkEnvVar($site, $organization, 'DB_PASSWORD', 'server-secret');
    AuditLog::query()->delete();

    $response = $this->actingAs($owner)->getJson("/api/v1/sites/{$site->id}/env-vars/bulk")->assertOk();

    expect($response->json('data'))->toBe([
        ['key' => 'APP_ENV', 'value' => 'production'],
        ['key' => 'APP_KEY', 'value' => 'super-secret-value'],
    ]);
    expect($response->headers->get('Cache-Control'))->toContain('no-store');

    $entry = AuditLog::query()->sole();
    expect($entry->operation)->toBe('env_vars.revealed');
    expect($entry->after_state['names'])->toBe(['APP_ENV', 'APP_KEY']);
    expect(json_encode($entry->after_state))->not->toContain('super-secret-value');
});

it('adds, changes and deletes variables in one request with one audit entry', function (): void {
    [$site, $owner] = bulkEnvVarFixture(['APP_KEY' => 'old-secret', 'APP_ENV' => 'production', 'OLD' => 'gone', 'KEPT' => 'kept']);
    AuditLog::query()->delete();

    $this->actingAs($owner)
        ->postJson("/api/v1/sites/{$site->id}/env-vars/bulk", [
            'set' => [
                ['key' => 'APP_KEY', 'value' => 'new-secret'],
                ['key' => 'APP_ENV', 'value' => 'production'],
                ['key' => 'APP_URL', 'value' => 'https://example.test'],
            ],
            'delete' => ['OLD', 'ALREADY_GONE'],
        ])
        ->assertOk()
        ->assertExactJson(['data' => [
            'created' => ['APP_URL'],
            'updated' => ['APP_KEY'],
            'deleted' => ['OLD'],
            'unchanged' => ['APP_ENV'],
        ]]);

    $entry = AuditLog::query()->sole();
    expect($entry->operation)->toBe('env_vars.bulk_updated');
    expect($entry->actor_id)->toBe((string) $owner->getKey());
    expect($entry->after_state)->toMatchArray(['created' => ['APP_URL'], 'updated' => ['APP_KEY'], 'deleted' => ['OLD']]);
    expect(json_encode($entry->toArray()))->not->toContain('new-secret')->not->toContain('old-secret');

    expect(bulkEnvVarValues($this, $site, $owner))->toBe([
        'APP_ENV' => 'production',
        'APP_KEY' => 'new-secret',
        'APP_URL' => 'https://example.test',
        'KEPT' => 'kept',
    ]);
});

it('keeps every value exactly as it was sent', function (string $value): void {
    [$site, $owner] = bulkEnvVarFixture(['EXISTING' => 'before']);

    $this->actingAs($owner)
        ->postJson("/api/v1/sites/{$site->id}/env-vars/bulk", [
            'set' => [['key' => 'NEW', 'value' => $value], ['key' => 'EXISTING', 'value' => $value]],
        ])
        ->assertOk();

    expect(bulkEnvVarValues($this, $site, $owner))->toBe(['EXISTING' => $value, 'NEW' => $value]);
})->with([
    'empty' => '',
    'spaces around it' => '  padded  ',
    'line breaks' => "-----BEGIN KEY-----\nabc\n-----END KEY-----\n",
    'quotes, backslashes and dollars' => 'a"b\'c\\d$e#f',
]);

it('saves nothing when one variable is linked to a server credential', function (array $changes): void {
    [$site, $owner, $organization] = bulkEnvVarFixture(['APP_KEY' => 'unchanged']);
    linkBulkEnvVar($site, $organization, 'DB_PASSWORD', 'server-secret');

    $response = $this->actingAs($owner)
        ->postJson("/api/v1/sites/{$site->id}/env-vars/bulk", $changes)
        ->assertUnprocessable();

    expect($response->json('errors.set.0'))->toContain('DB_PASSWORD');
    expect(bulkEnvVarValues($this, $site, $owner))->toBe(['APP_KEY' => 'unchanged']);
    expect(Credential::query()->where('name', 'DB_PASSWORD')->exists())->toBeTrue();
})->with([
    'a value for it' => [['set' => [['key' => 'APP_KEY', 'value' => 'x'], ['key' => 'DB_PASSWORD', 'value' => 'x']]]],
    'deleting it' => [['set' => [['key' => 'APP_KEY', 'value' => 'x']], 'delete' => ['DB_PASSWORD']]],
]);

it('saves nothing when something fails halfway', function (): void {
    [$site, $owner] = bulkEnvVarFixture(['APP_KEY' => 'unchanged', 'OLD' => 'still here']);
    AuditLog::query()->delete();

    Credential::deleting(static fn () => throw new RuntimeException('The database went away.'));

    $this->actingAs($owner)
        ->postJson("/api/v1/sites/{$site->id}/env-vars/bulk", [
            'set' => [['key' => 'APP_KEY', 'value' => 'x'], ['key' => 'NEW', 'value' => 'x']],
            'delete' => ['OLD'],
        ])
        ->assertServerError();

    expect(AuditLog::query()->count())->toBe(0);
    expect(bulkEnvVarValues($this, $site, $owner))->toBe(['APP_KEY' => 'unchanged', 'OLD' => 'still here']);
});

it('refuses a request that is not valid', function (array $changes, string $field): void {
    [$site, $owner] = bulkEnvVarFixture(['APP_KEY' => 'unchanged']);

    $this->actingAs($owner)
        ->postJson("/api/v1/sites/{$site->id}/env-vars/bulk", $changes)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect(bulkEnvVarValues($this, $site, $owner))->toBe(['APP_KEY' => 'unchanged']);
})->with([
    'nothing to do' => [[], 'set'],
    'a name in small letters' => [['set' => [['key' => 'app_key', 'value' => 'x']]], 'set.0.key'],
    'a name with a line break' => [['set' => [['key' => "APP_KEY\n", 'value' => 'x']]], 'set.0.key'],
    'the same name twice' => [['set' => [['key' => 'A', 'value' => 'x'], ['key' => 'A', 'value' => 'y']]], 'set.0.key'],
    'no value' => [['set' => [['key' => 'A']]], 'set.0.value'],
    'a value that is too long' => [['set' => [['key' => 'A', 'value' => str_repeat('x', 65536)]]], 'set.0.value'],
    'saving and deleting the same name' => [['set' => [['key' => 'APP_KEY', 'value' => 'x']], 'delete' => ['APP_KEY']], 'delete'],
    'too many variables' => [['set' => array_map(static fn (int $i): array => ['key' => "A{$i}", 'value' => 'x'], range(1, 501))], 'set'],
]);

it('is closed to developers and to other organizations', function (): void {
    [$site, , $organization] = bulkEnvVarFixture(['APP_KEY' => 'super-secret-value']);
    [, $stranger] = bulkEnvVarFixture([]);

    $developer = User::factory()->create([
        'email_verified_at' => now(),
        'current_organization_id' => (string) $organization->getKey(),
    ]);
    $organization->users()->attach($developer->getKey(), ['role' => TeamRole::DEVELOPER->value]);

    foreach ([$developer, $stranger] as $user) {
        $this->actingAs($user)->getJson("/api/v1/sites/{$site->id}/env-vars/bulk")->assertForbidden();
        $this->actingAs($user)
            ->postJson("/api/v1/sites/{$site->id}/env-vars/bulk", ['delete' => ['APP_KEY']])
            ->assertForbidden();
    }

    expect(Credential::query()->withoutGlobalScopes()->where('name', 'APP_KEY')->exists())->toBeTrue();
});

/**
 * @return array<string, string>
 */
function bulkEnvVarValues(object $test, Site $site, User $user): array
{
    return array_column(
        $test->actingAs($user)->getJson("/api/v1/sites/{$site->id}/env-vars/bulk")->assertOk()->json('data'),
        'value',
        'key',
    );
}

function linkBulkEnvVar(Site $site, Organization $organization, string $name, string $secret): void
{
    $vault = app(CredentialVaultInterface::class);
    $serverSecret = $vault->storeServerSecret($organization, $site->server, 'bulk-env.test-postgresql', $secret);
    $vault->storeEnvVarReference($organization, $site, $name, (string) $serverSecret->getKey());
}

/**
 * @param  array<string, string>  $variables
 * @return array{0: Site, 1: User, 2: Organization}
 */
function bulkEnvVarFixture(array $variables): array
{
    $organization = Organization::query()->create([
        'name' => 'Bulk Env Org',
        'slug' => 'bulk-env-'.Str::random(6),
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
        'hostname' => 'bulk-env-'.Str::lower(Str::random(6)).'.test',
        'ip_address' => '10.0.0.21',
        'ssh_port' => 22,
        'ssh_user' => 'deploy',
        'provider' => 'generic',
        'status' => 'active',
        'management_mode' => 'managed',
        'created_by' => (string) $owner->getKey(),
        'tags' => [],
        'installed_services' => [],
    ]);

    $site = Site::query()->withoutGlobalScope('owned_by_organization')->create([
        'server_id' => (string) $server->getKey(),
        'organization_id' => (string) $organization->getKey(),
        'domain' => 'bulk-'.Str::lower(Str::random(6)).'.example.test',
        'aliases' => [],
        'webroot' => '/var/www/bulk.example.test/current/public',
        'runtime' => 'php',
        'deploy_mode' => 'git',
        'deploy_branch' => 'main',
        'run_migrations' => false,
        'status' => 'active',
    ]);

    foreach ($variables as $name => $value) {
        app(CredentialVaultInterface::class)->storeSecret($organization, $site, $name, $value);
    }

    return [$site, $owner, $organization];
}
