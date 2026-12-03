<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Commands\Models\Command;
use App\Modules\Credentials\CredentialVault;
use App\Modules\Credentials\Models\Credential;
use App\Modules\CronJobs\Models\CronJob;
use App\Modules\Deployments\Models\Deployment;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Servers\Events\ServerDeleted;
use App\Modules\Servers\Events\ServerDeletionFailed;
use App\Modules\Servers\Exceptions\ServerHasSitesException;
use App\Modules\Servers\Jobs\DeleteServerJob;
use App\Modules\Servers\Models\Server;
use App\Modules\Sites\Models\Site;
use App\Modules\Teams\Enums\TeamRole;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

it('delete server job removes server writes audit log and broadcasts server deleted', function (): void {
    Event::fake([ServerDeleted::class]);

    $organization = Organization::query()->create([
        'name' => 'Delete Server Org',
        'slug' => 'delete-server-'.Str::random(6),
        'master_key_encrypted' => '{}',
        'settings' => [],
    ]);

    $actor = User::factory()->create();

    $server = Server::query()->withoutGlobalScope('owned_by_organization')->create([
        'organization_id' => (string) $organization->getKey(),
        'hostname' => 'delete-me.test',
        'ip_address' => '10.0.0.99',
        'ssh_port' => 22,
        'ssh_user' => 'deploy',
        'provider' => 'generic',
        'status' => 'active',
        'management_mode' => 'managed',
        'created_by' => (string) $actor->getKey(),
        'tags' => [],
        'installed_services' => [],
    ]);

    $serverId = (string) $server->getKey();

    (new DeleteServerJob($serverId, (string) $actor->getKey()))->handle(
        app(CredentialVault::class),
    );

    expect(Server::query()->withoutGlobalScope('owned_by_organization')->whereKey($serverId)->exists())->toBeFalse();

    expect(AuditLog::query()
        ->where('operation', 'server.deleted')
        ->where('resource_id', $serverId)
        ->exists())->toBeTrue();

    Event::assertDispatched(ServerDeleted::class, function (ServerDeleted $event) use ($serverId, $organization): bool {
        return $event->serverId === $serverId
            && $event->organizationId === (string) $organization->getKey();
    });
});

it('deletes a server with a history, its records and its stored passwords', function (): void {
    [$server, $user, $organization] = agentFixture();
    Site::query()->withoutGlobalScopes()->get()->each(function (Site $site): void {
        Deployment::query()->withoutGlobalScopes()->where('site_id', $site->getKey())->delete();
        $site->delete();
    });
    $ids = ['server_id' => (string) $server->getKey(), 'organization_id' => (string) $organization->getKey()];
    Command::query()->withoutGlobalScopes()->create([...$ids, 'user_id' => (string) $user->getKey(), 'command' => 'uptime', 'status' => 'completed', 'timeout_seconds' => 30, 'executed_at' => now()]);
    CronJob::query()->withoutGlobalScopes()->create([...$ids, 'command' => 'true', 'expression' => '* * * * *', 'user' => 'deploy', 'is_active' => true, 'created_by' => (string) $user->getKey()]);
    app(CredentialVault::class)->storeServerSecret($organization, $server, 'x-postgresql-deploy-password', 'secret');

    app()->call([new DeleteServerJob((string) $server->getKey(), (string) $user->getKey()), 'handle']);

    foreach ([Server::class, Command::class, CronJob::class] as $model) {
        expect($model::query()->withoutGlobalScopes()->count())->toBe(0);
    }
    expect(Credential::query()->withoutGlobalScopes()->where('credentialable_id', $ids['server_id'])->count())->toBe(0);
});

it('does not delete a server that got a site during the grace period, and says so', function (): void {
    Event::fake([ServerDeleted::class, ServerDeletionFailed::class]);
    [$server, $user] = agentFixture();
    $job = new DeleteServerJob((string) $server->getKey(), (string) $user->getKey());

    $error = null;
    try {
        app()->call([$job, 'handle']);
    } catch (ServerHasSitesException $exception) {
        $error = $exception;
    }
    $job->failed($error);

    expect($error)->not->toBeNull()
        ->and($server->fresh())->not->toBeNull()
        ->and(AuditLog::query()->where('operation', 'server.delete_failed')->where('resource_id', $server->getKey())->exists())->toBeTrue();
    Event::assertNotDispatched(ServerDeleted::class);
    Event::assertDispatched(ServerDeletionFailed::class, fn (ServerDeletionFailed $event): bool => str_contains($event->reason, 'still has sites: app.example.test.'));
});

it('does not show database errors to people', function (): void {
    Event::fake([ServerDeletionFailed::class]);
    [$server, $user] = agentFixture();

    (new DeleteServerJob((string) $server->getKey(), (string) $user->getKey()))->failed(new RuntimeException('SQLSTATE[23503]'));

    Event::assertDispatched(ServerDeletionFailed::class, fn (ServerDeletionFailed $event): bool => ! str_contains($event->reason, 'SQLSTATE'));
});

it('refuses to delete a server that still has sites', function (string $status): void {
    Queue::fake();
    [$server, $owner] = agentFixture(TeamRole::OWNER);
    Site::query()->withoutGlobalScopes()->update(['status' => $status]);

    $this->actingAs($owner)->deleteJson("/api/v1/servers/{$server->id}")
        ->assertUnprocessable()
        ->assertJsonPath('message', 'This server still has sites: app.example.test. Delete them first. Sites that HelixDeploy only discovered keep their files.');

    Queue::assertNothingPushed();
    expect(AuditLog::query()->where('operation', 'server.delete_requested')->exists())->toBeFalse();
})->with(['active', 'discovered']);
