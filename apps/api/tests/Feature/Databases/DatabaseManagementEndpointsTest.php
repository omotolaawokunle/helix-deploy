<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Credentials\CredentialVault;
use App\Modules\Databases\Models\BackupDestination;
use App\Modules\Databases\Models\DatabaseBackup;
use App\Modules\Databases\Models\DatabaseBackupSchedule;
use App\Modules\Databases\Models\DatabaseUser;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Teams\Enums\TeamRole;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(fn () => Queue::fake());

/**
 * Every route that changes something, with a valid body.
 *
 * @return list<array{0: string, 1: string, 2: array<string, mixed>}>
 */
function databaseMutations(App\Modules\Servers\Models\Server $server, BackupDestination $destination): array
{
    $backup = databaseBackup($server, $destination);
    $user = DatabaseUser::query()->create([
        'organization_id' => $server->organization_id, 'server_id' => $server->id,
        'engine' => 'postgresql', 'username' => 'shop_user', 'database' => 'shop',
    ]);
    $schedule = ['engine' => 'postgresql', 'database' => 'shop', 'destinationId' => $destination->id, 'cronExpression' => '0 3 * * *', 'keepLast' => 7];
    $existing = DatabaseBackupSchedule::query()->create([
        'organization_id' => $server->organization_id, 'server_id' => $server->id, 'backup_destination_id' => $destination->id,
        'engine' => 'postgresql', 'database' => 'shop', 'cron_expression' => '0 3 * * *', 'keep_last' => 7,
    ]);
    $base = "/api/v1/servers/{$server->id}";

    return [
        ['POST', "{$base}/databases", ['engine' => 'postgresql', 'name' => 'new_db']],
        ['DELETE', "{$base}/databases/old_db", ['engine' => 'postgresql']],
        ['POST', "{$base}/database-users", ['engine' => 'postgresql', 'username' => 'someone', 'database' => 'third_db']],
        ['POST', "{$base}/database-backups", ['engine' => 'postgresql', 'database' => 'fourth_db', 'destinationId' => $destination->id]],
        ['POST', "{$base}/database-restores", ['backupId' => $backup->id, 'mode' => 'new', 'database' => 'fifth_db']],
        ['POST', "/api/v1/database-users/{$user->id}/reveal", []],
        ['DELETE', "/api/v1/database-users/{$user->id}", []],
        ['POST', "{$base}/backup-schedules", $schedule],
        ['PUT', "/api/v1/backup-schedules/{$existing->id}", $schedule],
        ['DELETE', "/api/v1/backup-schedules/{$existing->id}", []],
        ['POST', "/api/v1/organizations/{$server->organization_id}/backup-destinations", destinationPayload()],
        ['PUT', "/api/v1/backup-destinations/{$destination->id}", ['name' => 'Renamed']],
        ['DELETE', "/api/v1/backup-destinations/{$destination->id}", []],
    ];
}

/**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function destinationPayload(array $overrides = []): array
{
    return [
        'name' => 'Spaces',
        'endpoint' => 'https://fra1.digitaloceanspaces.com',
        'region' => 'fra1',
        'bucket' => 'my-backups',
        'prefix' => 'helix/prod',
        'accessKeyId' => 'AKIATEST',
        'secretAccessKey' => 'very-secret',
        ...$overrides,
    ];
}

it('refuses every change to developers, viewers and other organizations', function (): void {
    [$organization, $server, , $destination] = databaseFixture();
    $mutations = databaseMutations($server, $destination);

    $people = [];
    foreach ([TeamRole::DEVELOPER, TeamRole::VIEWER] as $role) {
        $member = User::factory()->create(['email_verified_at' => now(), 'current_organization_id' => $organization->id]);
        $organization->users()->attach($member->id, ['role' => $role->value]);
        $people[] = $member;
    }
    $other = Organization::query()->create(['name' => 'Other', 'slug' => 'o-'.Str::random(5), 'master_key_encrypted' => '{}', 'settings' => []]);
    $outsider = User::factory()->create(['email_verified_at' => now(), 'current_organization_id' => $other->id]);
    $other->users()->attach($outsider->id, ['role' => TeamRole::OWNER->value]);
    $people[] = $outsider;

    foreach ($people as $person) {
        foreach ($mutations as [$method, $url, $body]) {
            $status = $this->actingAs($person)->json($method, $url, $body)->status();
            expect($status)->toBe(403, "{$method} {$url}");
        }
    }

    foreach (['databases', 'database-backups', 'database-users', 'database-operations', 'backup-schedules'] as $list) {
        if ($list !== 'databases') {
            $this->actingAs($outsider)->getJson("/api/v1/servers/{$server->id}/{$list}")->assertForbidden();
            $this->actingAs($people[1])->getJson("/api/v1/servers/{$server->id}/{$list}")->assertOk();
        }
    }
    $this->actingAs($people[0])->getJson("/api/v1/organizations/{$organization->id}/database-backups")->assertForbidden();
});

it('queues changes for admins and lists them', function (): void {
    [, $server, $admin] = databaseFixture();

    $this->actingAs($admin)->postJson("/api/v1/servers/{$server->id}/databases", [
        'engine' => 'postgresql', 'name' => 'shop', 'username' => 'shop_user',
    ])->assertStatus(202)->assertJsonPath('data.type', 'create_database')->assertJsonPath('data.status', 'pending');

    $this->getJson("/api/v1/servers/{$server->id}/database-operations")
        ->assertOk()
        ->assertJsonPath('data.0.username', 'shop_user')
        ->assertJsonPath('data.0.triggeredByName', $admin->name);

    expect(AuditLog::query()->where('operation', 'database.create_database_requested')->exists())->toBeTrue();

    $this->postJson("/api/v1/servers/{$server->id}/databases", ['engine' => 'postgresql', 'name' => 'shop'])->assertStatus(409);
});

it('refuses servers it only observes, and engines that are not installed', function (): void {
    [, $server, $admin] = databaseFixture();
    $server->forceFill(['installed_services' => ['mysql' => ['installed' => true]]])->save();
    $create = fn (string $engine) => $this->actingAs($admin)->postJson("/api/v1/servers/{$server->id}/databases", ['engine' => $engine, 'name' => 'shop']);

    $create('postgresql')->assertForbidden();
    $server->forceFill(['management_mode' => 'observe'])->save();
    $create('mysql')->assertForbidden();
});

it('validates names', function (): void {
    [, $server, $admin] = databaseFixture();
    $base = "/api/v1/servers/{$server->id}";

    $this->actingAs($admin)->postJson("{$base}/databases", ['engine' => 'mysql', 'name' => 'mysql'])->assertJsonValidationErrors('name');
    $this->postJson("{$base}/databases", ['engine' => 'mysql', 'name' => 'a;b'])->assertJsonValidationErrors('name');
    $this->postJson("{$base}/databases", ['engine' => 'mysql', 'name' => 'ok', 'username' => 'root'])->assertJsonValidationErrors('username');
    $this->deleteJson("{$base}/databases/postgres", ['engine' => 'postgresql'])->assertStatus(422);
});

it('restores only finished backups of the same organization', function (): void {
    [, $server, $admin, $destination] = databaseFixture();
    $failed = databaseBackup($server, $destination, ['status' => 'failed']);
    $restore = fn (array $body) => $this->actingAs($admin)->postJson("/api/v1/servers/{$server->id}/database-restores", $body);

    $restore(['backupId' => $failed->id, 'mode' => 'replace', 'database' => 'my_app'])->assertJsonValidationErrors('backupId');

    $other = Organization::query()->create(['name' => 'Other', 'slug' => 'o-'.Str::random(5), 'master_key_encrypted' => '{}', 'settings' => []]);
    $foreign = databaseBackup($server, backupDestination($other), ['organization_id' => $other->id]);
    $restore(['backupId' => $foreign->id, 'mode' => 'replace', 'database' => 'my_app'])->assertJsonValidationErrors('backupId');

    $good = databaseBackup($server, $destination);
    $restore(['backupId' => $good->id, 'mode' => 'replace', 'database' => 'my_app', 'username' => 'x'])->assertJsonValidationErrors('username');
    $restore(['backupId' => $good->id, 'mode' => 'replace', 'database' => 'my_app'])
        ->assertStatus(202)
        ->assertJsonPath('data.type', 'restore_over');
});

it('lists backups of servers that are gone', function (): void {
    [$organization, $server, $admin, $destination] = databaseFixture();
    databaseBackup($server, $destination, ['server_id' => null, 'server_name' => 'lost.example.test']);

    $this->actingAs($admin)->getJson("/api/v1/organizations/{$organization->id}/database-backups")
        ->assertOk()
        ->assertJsonPath('data.0.serverName', 'lost.example.test')
        ->assertJsonMissingPath('data.0.objectKey');
});

it('reveals a stored password to admins and audits it', function (): void {
    [$organization, $server, $admin] = databaseFixture();
    $credential = app(CredentialVault::class)->storeServerSecret($organization, $server, 'x-user', 'p4ssw0rd');
    $user = DatabaseUser::query()->create([
        'organization_id' => $organization->id, 'server_id' => $server->id, 'credential_id' => $credential->id,
        'engine' => 'mysql', 'username' => 'shop_user', 'database' => 'shop',
    ]);

    $this->actingAs($admin)->postJson("/api/v1/database-users/{$user->id}/reveal")->assertOk()->assertJsonPath('data.value', 'p4ssw0rd');
    $this->getJson("/api/v1/servers/{$server->id}/database-users")->assertOk()->assertDontSee('p4ssw0rd');
});

it('keeps a database user whose password a site uses', function (): void {
    [$organization, $server, $admin] = databaseFixture();
    $site = App\Modules\Sites\Models\Site::query()->withoutGlobalScopes()->firstOrFail();
    $vault = app(CredentialVault::class);
    $credential = $vault->storeServerSecret($organization, $server, 'x-user', 'p4ssw0rd');
    $user = DatabaseUser::query()->create([
        'organization_id' => $organization->id, 'server_id' => $server->id, 'credential_id' => $credential->id,
        'engine' => 'postgresql', 'username' => 'shop_user', 'database' => 'shop',
    ]);
    $variable = $vault->storeEnvVarReference($organization, $site, 'DB_PASSWORD', (string) $credential->id);

    $this->actingAs($admin)->deleteJson("/api/v1/database-users/{$user->id}")
        ->assertUnprocessable()
        ->assertJsonPath('message', "The site {$site->domain} uses this password in DB_PASSWORD. Change or delete that variable first.");

    $variable->delete();
    $this->deleteJson("/api/v1/database-users/{$user->id}")->assertStatus(202);
});

it('stores a destination only when the bucket works, and never returns its keys', function (): void {
    [$organization, , $admin, , $storage] = databaseFixture();
    $url = "/api/v1/organizations/{$organization->id}/backup-destinations";

    $storage->error = 'Could not write to the bucket my-backups (AccessDenied).';
    $this->actingAs($admin)->postJson($url, destinationPayload())->assertJsonValidationErrors('bucket');
    expect(BackupDestination::query()->count())->toBe(1);

    $storage->error = null;
    $response = $this->postJson($url, destinationPayload())->assertCreated()->assertJsonPath('data.bucket', 'my-backups');

    expect($response->getContent())->not->toContain('very-secret')->not->toContain('AKIATEST')
        ->and(AuditLog::query()->get()->toJson())->not->toContain('very-secret');

    $destination = BackupDestination::query()->findOrFail($response->json('data.id'));
    expect(app(CredentialVault::class)->getCloudProviderCredential($organization, $destination->credentialName()))->toContain('very-secret');
});

it('validates destinations', function (array $overrides, string $field): void {
    [$organization, , $admin] = databaseFixture();

    $this->actingAs($admin)
        ->postJson("/api/v1/organizations/{$organization->id}/backup-destinations", destinationPayload($overrides))
        ->assertJsonValidationErrors($field);
})->with([
    'plain http' => [['endpoint' => 'http://minio.local'], 'endpoint'],
    'credentials in address' => [['endpoint' => 'https://a:b@host'], 'endpoint'],
    'bucket url' => [['bucket' => 'https://x/y'], 'bucket'],
    'path traversal' => [['prefix' => '../other'], 'prefix'],
]);

it('keeps a destination that a schedule uses, and forgets its backups otherwise', function (): void {
    [, $server, $admin, $destination] = databaseFixture();
    databaseBackup($server, $destination);
    $schedule = DatabaseBackupSchedule::query()->create([
        'organization_id' => $server->organization_id, 'server_id' => $server->id, 'backup_destination_id' => $destination->id,
        'engine' => 'postgresql', 'database' => 'shop', 'cron_expression' => '0 3 * * *', 'keep_last' => 7,
    ]);

    $this->actingAs($admin)->deleteJson("/api/v1/backup-destinations/{$destination->id}")->assertStatus(409);
    $schedule->delete();
    $this->deleteJson("/api/v1/backup-destinations/{$destination->id}")->assertNoContent();

    expect(DatabaseBackup::query()->exists())->toBeFalse();
});

it('deletes a backup from the bucket first', function (): void {
    [, $server, $admin, $destination, $storage] = databaseFixture();
    $backup = databaseBackup($server, $destination);

    $storage->error = 'Could not delete from the bucket backups (AccessDenied).';
    $this->actingAs($admin)->deleteJson("/api/v1/database-backups/{$backup->id}")->assertStatus(422);
    expect($backup->fresh())->not->toBeNull();

    $storage->error = null;
    $this->deleteJson("/api/v1/database-backups/{$backup->id}")->assertNoContent();
    expect($storage->deleted)->toBe([$backup->object_key])->and($backup->fresh())->toBeNull();
});

it('manages schedules', function (): void {
    [, $server, $admin, $destination] = databaseFixture();
    $body = ['engine' => 'mysql', 'database' => 'shop', 'destinationId' => $destination->id, 'cronExpression' => '0 3 * * *', 'keepLast' => 7];
    $url = "/api/v1/servers/{$server->id}/backup-schedules";

    $this->actingAs($admin)->postJson($url, [...$body, 'cronExpression' => '* * * * *'])->assertJsonValidationErrors('cronExpression');
    $this->postJson($url, [...$body, 'destinationId' => (string) Str::uuid()])->assertJsonValidationErrors('destinationId');

    $id = $this->postJson($url, $body)->assertCreated()->json('data.id');
    $this->putJson("/api/v1/backup-schedules/{$id}", [...$body, 'enabled' => false])->assertOk()->assertJsonPath('data.nextRunAt', null);
    $this->deleteJson("/api/v1/backup-schedules/{$id}")->assertNoContent();
});
