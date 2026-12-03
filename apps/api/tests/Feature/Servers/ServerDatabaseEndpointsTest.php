<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Credentials\Contracts\CredentialVaultInterface;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Servers\Jobs\BrowseServerDatabaseJob;
use App\Modules\Servers\Models\Server;
use App\Modules\Teams\Enums\TeamRole;
use App\Packages\Connections\ServerConnectionManager;
use App\Packages\DatabaseBrowser\DTOs\DatabaseRowQuery;
use App\Packages\DatabaseBrowser\Enums\DatabaseBrowseKind;
use App\Packages\DatabaseBrowser\Enums\DatabaseEngine;
use App\Packages\DatabaseBrowser\Support\BrowseRequestGate;
use App\Packages\SSH\FakeSSHConnection;
use App\Packages\SSH\SSHResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

it('accepts refresh=true as a query string for database browse', function (): void {
    Queue::fake();

    [$server, $owner] = serverDatabaseApiFixture();

    $this->actingAs($owner)
        ->getJson("/api/v1/servers/{$server->id}/databases?engine=postgresql&refresh=true")
        ->assertOk();
});

it('queues server database browse and returns loading status', function (): void {
    Queue::fake();

    [$server, $owner] = serverDatabaseApiFixture();

    $vault = app(CredentialVaultInterface::class);
    $vault->storeServerSecret(
        $server->organization,
        $server,
        'db-browser.test-postgresql-deploy-password',
        'postgres-secret',
    );

    $this->actingAs($owner)
        ->getJson("/api/v1/servers/{$server->id}/databases?engine=postgresql")
        ->assertOk()
        ->assertJsonPath('data.status', 'loading')
        ->assertJsonPath('data.kind', 'databases');

    Queue::assertPushed(BrowseServerDatabaseJob::class);
});

it('lists server databases from cache after job completes', function (): void {
    [$server, $owner] = serverDatabaseApiFixture();

    $vault = app(CredentialVaultInterface::class);
    $vault->storeServerSecret(
        $server->organization,
        $server,
        'db-browser.test-postgresql-deploy-password',
        'postgres-secret',
    );

    $cacheKey = BrowseServerDatabaseJob::cacheKey(
        (string) $server->getKey(),
        DatabaseEngine::POSTGRESQL,
        DatabaseBrowseKind::DATABASES,
        null,
        null,
        null,
    );

    Cache::put($cacheKey, [
        'status' => 'ready',
        'databases' => ['app_production', 'postgres'],
    ], now()->addMinutes(5));

    $this->actingAs($owner)
        ->getJson("/api/v1/servers/{$server->id}/databases?engine=postgresql")
        ->assertOk()
        ->assertJsonPath('data.status', 'ready')
        ->assertJsonCount(2, 'data.databases');
});

it('rejects invalid table names for row browse', function (): void {
    [$server, $owner] = serverDatabaseApiFixture();

    $this->actingAs($owner)
        ->getJson("/api/v1/servers/{$server->id}/databases/app/tables/users%5Cdrop/rows?engine=postgresql")
        ->assertUnprocessable();
});

it('writes audit log when browsing table rows', function (): void {
    Queue::fake();

    [$server, $owner] = serverDatabaseApiFixture();

    $vault = app(CredentialVaultInterface::class);
    $vault->storeServerSecret(
        $server->organization,
        $server,
        'db-browser.test-postgresql-deploy-password',
        'postgres-secret',
    );

    $this->actingAs($owner)
        ->getJson("/api/v1/servers/{$server->id}/databases/app/tables/users/rows?engine=postgresql")
        ->assertOk();

    expect(AuditLog::query()->where('operation', 'database.browsed')->exists())->toBeTrue();
});

it('rejects row filters without required values', function (): void {
    [$server, $owner] = serverDatabaseApiFixture();

    $this->actingAs($owner)
        ->getJson("/api/v1/servers/{$server->id}/databases/app/tables/users/rows?engine=postgresql&filter[0][column]=email&filter[0][operator]=eq")
        ->assertUnprocessable();
});

it('returns paginated rows from cache with hasMore', function (): void {
    [$server, $owner] = serverDatabaseApiFixture();

    $rowQuery = new DatabaseRowQuery(page: 2, limit: 2);

    $cacheKey = BrowseServerDatabaseJob::cacheKey(
        (string) $server->getKey(),
        DatabaseEngine::POSTGRESQL,
        DatabaseBrowseKind::ROWS,
        'app',
        'users',
        $rowQuery,
    );

    Cache::put($cacheKey, [
        'status' => 'ready',
        'database' => 'app',
        'table' => 'users',
        'columns' => ['id', 'email'],
        'rows' => [['3', 'c@example.com'], ['4', 'd@example.com']],
        'rowCount' => 2,
        'hasMore' => true,
        'page' => 2,
        'limit' => 2,
        'offset' => 2,
        'filters' => [],
    ], now()->addMinutes(5));

    $this->actingAs($owner)
        ->getJson("/api/v1/servers/{$server->id}/databases/app/tables/users/rows?engine=postgresql&page=2&limit=2")
        ->assertOk()
        ->assertJsonPath('data.status', 'ready')
        ->assertJsonPath('data.page', 2)
        ->assertJsonPath('data.hasMore', true)
        ->assertJsonCount(2, 'data.rows');
});

it('starts one job while the page keeps asking for the same thing', function (): void {
    Queue::fake();

    [$server, $owner] = serverDatabaseApiFixture();
    $url = "/api/v1/servers/{$server->id}/databases/app/tables/users/rows?engine=postgresql";

    foreach (range(1, 3) as $ignored) {
        $this->actingAs($owner)->getJson($url)->assertOk()->assertJsonPath('data.status', 'loading');
    }

    Queue::assertPushed(BrowseServerDatabaseJob::class, 1);
    expect(AuditLog::query()->where('operation', 'database.browsed')->count())->toBe(1);

    // Another page is another question.
    $this->actingAs($owner)->getJson($url.'&page=2')->assertOk();
    Queue::assertPushed(BrowseServerDatabaseJob::class, 2);
});

it('passes the sort column on and echoes it back', function (): void {
    Queue::fake();

    [$server, $owner] = serverDatabaseApiFixture();

    $this->actingAs($owner)
        ->getJson("/api/v1/servers/{$server->id}/databases/app/tables/users/rows?engine=postgresql&sort=email&direction=desc")
        ->assertOk()
        ->assertJsonPath('data.sort', 'email')
        ->assertJsonPath('data.direction', 'desc');

    Queue::assertPushed(
        BrowseServerDatabaseJob::class,
        static fn (BrowseServerDatabaseJob $job): bool => $job->rowQuery?->sort === 'email' && $job->rowQuery->descending,
    );
});

it('rejects a sort that is not a column name or direction', function (string $query): void {
    [$server, $owner] = serverDatabaseApiFixture();

    $this->actingAs($owner)
        ->getJson("/api/v1/servers/{$server->id}/databases/app/tables/users/rows?engine=postgresql&{$query}")
        ->assertUnprocessable();
})->with(['sort=id%5Cdrop', 'schema=a%0Ab', 'sort=id&direction=sideways']);

it('shows why the database refused, and lets the page ask again', function (): void {
    [$server, $owner] = serverDatabaseApiFixture();

    app(CredentialVaultInterface::class)->storeServerSecret(
        $server->organization,
        $server,
        'db-browser.test-postgresql-deploy-password',
        'postgres-secret',
    );

    $ssh = new FakeSSHConnection;
    $ssh->addResponse('PGPASSWORD=*', new SSHResult('psql', 1, '', "ERROR:  invalid input syntax for type bigint: \"abc\"\n", 0.0));
    $connections = Mockery::mock(ServerConnectionManager::class);
    $connections->shouldReceive('connect')->andReturn($ssh);
    app()->instance(ServerConnectionManager::class, $connections);

    $url = "/api/v1/servers/{$server->id}/databases/app/tables/users/rows?engine=postgresql";
    $this->actingAs($owner)->getJson($url)->assertOk();

    $this->actingAs($owner)->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.status', 'failed')
        ->assertJsonPath('data.message', 'The database answered: invalid input syntax for type bigint: "abc"');

    expect(BrowseRequestGate::enter(BrowseServerDatabaseJob::cacheKey(
        (string) $server->getKey(),
        DatabaseEngine::POSTGRESQL,
        DatabaseBrowseKind::ROWS,
        'app',
        'users',
        new DatabaseRowQuery,
    )))->toBeTrue();
});

it('counts rows and reads one value, each with its own audit entry', function (string $path, DatabaseBrowseKind $kind, string $operation): void {
    Queue::fake();

    [$server, $owner] = serverDatabaseApiFixture();
    $table = rawurlencode('a/b c');

    $this->actingAs($owner)
        ->getJson("/api/v1/servers/{$server->id}/databases/my%20shop/tables/{$table}/rows{$path}?engine=postgresql&schema=sales&column=doc")
        ->assertOk()
        ->assertJsonPath('data.kind', $kind->value)
        ->assertJsonPath('data.table', 'a/b c')
        ->assertJsonPath('data.schema', 'sales');

    Queue::assertPushed(
        BrowseServerDatabaseJob::class,
        static fn (BrowseServerDatabaseJob $job): bool => $job->kind === $kind
            && $job->table === 'a/b c'
            && $job->rowQuery?->schema === 'sales'
            && $job->rowQuery->column === 'doc',
    );
    expect(AuditLog::query()->where('operation', $operation)->count())->toBe(1);
})->with([
    'rows' => ['', DatabaseBrowseKind::ROWS, 'database.browsed'],
    'count' => ['/count', DatabaseBrowseKind::COUNT, 'database.rows_counted'],
    'value' => ['/value', DatabaseBrowseKind::VALUE, 'database.value_read'],
]);

/**
 * @return array{0: Server, 1: User}
 */
function serverDatabaseApiFixture(): array
{
    $organization = Organization::query()->create([
        'name' => 'DB Browser Org',
        'slug' => 'db-browser-'.Str::random(6),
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
        'hostname' => 'db-browser.test',
        'ip_address' => '10.0.0.40',
        'ssh_port' => 22,
        'ssh_user' => 'deploy',
        'provider' => 'generic',
        'status' => 'active',
        'management_mode' => 'managed',
        'created_by' => (string) $owner->getKey(),
        'tags' => [],
        'installed_services' => [
            'postgresql' => ['installed' => true, 'status' => 'running'],
        ],
    ]);

    return [$server, $owner];
}
