<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Databases\Events\DatabaseBackupFailed;
use App\Modules\Deployments\Enums\DeploymentStatus;
use App\Modules\Deployments\Enums\DeploymentType;
use App\Modules\Deployments\Events\DeploymentCompleted;
use App\Modules\Deployments\Events\DeploymentRolledBack;
use App\Modules\Deployments\Models\Deployment;
use App\Modules\Notifications\Events\UserNotificationCreated;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Projects\Models\Project;
use App\Modules\Teams\Enums\TeamRole;
use App\Modules\Teams\Models\Team;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

function orgMember(Organization $organization, TeamRole $role): User
{
    $user = User::factory()->create([
        'email_verified_at' => now(),
        'current_organization_id' => (string) $organization->getKey(),
    ]);
    $organization->users()->attach($user->getKey(), ['role' => $role->value]);

    return $user;
}

/** A developer on a team that can only see the given project. */
function scopedDeveloper(Organization $organization, Project $project): User
{
    $developer = orgMember($organization, TeamRole::DEVELOPER);
    $team = Team::query()->create([
        'organization_id' => (string) $organization->getKey(),
        'name' => 'Scoped '.Str::random(4),
        'slug' => 'scoped-'.Str::lower(Str::random(6)),
    ]);
    $team->users()->attach($developer->getKey(), ['role' => TeamRole::DEVELOPER->value]);
    $team->projects()->attach($project->getKey());

    return $developer;
}

/**
 * An organization with an owner, a developer who can see the site's project, and one
 * who cannot.
 *
 * @return array{deployment: Deployment, organization: Organization, owner: User, allowed: User, blocked: User}
 */
function notificationScenario(DeploymentStatus $status = DeploymentStatus::FAILED, DeploymentType $type = DeploymentType::DEPLOY): array
{
    [$organization, , $site, $deployment] = executionFixture();
    $deployment->forceFill(['status' => $status, 'type' => $type, 'finished_at' => now()])->save();

    $otherProject = Project::query()->create([
        'organization_id' => (string) $organization->getKey(),
        'name' => 'Other project',
    ]);

    return [
        'deployment' => $deployment->refresh(),
        'organization' => $organization,
        'owner' => orgMember($organization, TeamRole::OWNER),
        'allowed' => scopedDeveloper($organization, Project::query()->findOrFail($site->project_id)),
        'blocked' => scopedDeveloper($organization, $otherProject),
    ];
}

function notificationsFor(User $user): array
{
    return UserNotification::query()->where('user_id', (string) $user->getKey())->pluck('title')->all();
}

it('notifies everyone who can see the project when a deploy fails', function (): void {
    Event::fake([UserNotificationCreated::class]);
    ['deployment' => $deployment, 'owner' => $owner, 'allowed' => $allowed, 'blocked' => $blocked] = notificationScenario();

    event(new DeploymentCompleted($deployment));

    expect(notificationsFor($owner))->toBe(['Deploy failed: app.example.test'])
        ->and(notificationsFor($allowed))->toBe(['Deploy failed: app.example.test'])
        ->and(notificationsFor($blocked))->toBe([]);

    $notification = UserNotification::query()->where('user_id', (string) $owner->getKey())->firstOrFail();
    expect($notification->path)->toBe('/deployments/'.$deployment->getKey())
        ->and($notification->path_label)->toBe('View deployment')
        ->and($notification->read_at)->toBeNull();

    Event::assertDispatched(UserNotificationCreated::class, 2);
    Event::assertDispatched(
        UserNotificationCreated::class,
        fn (UserNotificationCreated $event): bool => $event->broadcastOn()[0]->name === 'private-App.Models.User.'.$owner->getKey(),
    );
});

it('notifies about rollbacks but not successful deploys', function (): void {
    Event::fake([UserNotificationCreated::class]);
    ['deployment' => $deployment, 'owner' => $owner] = notificationScenario(DeploymentStatus::SUCCESS);

    event(new DeploymentCompleted($deployment));
    expect(notificationsFor($owner))->toBe([]);

    $deployment->forceFill(['type' => DeploymentType::ROLLBACK])->save();
    event(new DeploymentRolledBack($deployment->refresh()));
    expect(notificationsFor($owner))->toBe(['Rolled back: app.example.test']);
});

it('only tells people who see every project about a backup on a server outside any project', function (): void {
    Event::fake([UserNotificationCreated::class]);
    [$organization, $server, , $destination] = databaseFixture();
    $owner = orgMember($organization, TeamRole::OWNER);
    $scoped = scopedDeveloper($organization, Project::query()->create([
        'organization_id' => (string) $organization->getKey(),
        'name' => 'Scoped',
    ]));
    $backup = databaseBackup($server, $destination, ['error' => 'Could not reach the bucket.']);

    event(new DatabaseBackupFailed($backup));

    expect(notificationsFor($owner))->toBe(['Database backup failed: my_app'])
        ->and(notificationsFor($scoped))->toBe([]);
    expect(UserNotification::query()->where('user_id', (string) $owner->getKey())->value('path'))
        ->toBe("/servers/{$server->getKey()}?tab=databases");
});

it('lists only your own notifications, newest first, with the unread count', function (): void {
    Event::fake([UserNotificationCreated::class]);
    ['deployment' => $deployment, 'organization' => $organization, 'owner' => $owner, 'allowed' => $allowed] = notificationScenario();
    event(new DeploymentCompleted($deployment));
    $this->travel(1)->minutes();
    event(new DeploymentCompleted($deployment));
    UserNotification::query()->where('user_id', (string) $owner->getKey())->oldest()->first()?->forceFill(['read_at' => now()])->save();

    $response = $this->actingAs($owner)
        ->getJson("/api/v1/organizations/{$organization->getKey()}/notifications")
        ->assertOk()
        ->assertJsonPath('meta.unreadCount', 1)
        ->assertJsonCount(2, 'data');
    expect($response->json('data.0.readAt'))->toBeNull()
        ->and($response->json('data.1.readAt'))->not->toBeNull();

    $this->getJson("/api/v1/organizations/{$organization->getKey()}/notifications?unread=1")
        ->assertJsonCount(1, 'data');

    $allowedIds = UserNotification::query()->where('user_id', (string) $allowed->getKey())->pluck('id')->all();
    expect(collect($response->json('data'))->pluck('id')->intersect($allowedIds))->toBeEmpty();
});

it('marks one or all of your notifications read, and never someone else\'s', function (): void {
    Event::fake([UserNotificationCreated::class]);
    ['deployment' => $deployment, 'organization' => $organization, 'owner' => $owner, 'allowed' => $allowed] = notificationScenario();
    event(new DeploymentCompleted($deployment));
    event(new DeploymentCompleted($deployment));
    $theirs = UserNotification::query()->where('user_id', (string) $allowed->getKey())->firstOrFail();
    $mine = UserNotification::query()->where('user_id', (string) $owner->getKey())->firstOrFail();

    $this->actingAs($owner)->postJson("/api/v1/notifications/{$theirs->getKey()}/read")->assertNotFound();
    $this->postJson("/api/v1/notifications/{$mine->getKey()}/read")
        ->assertOk()
        ->assertJsonPath('data.id', (string) $mine->getKey());
    expect($mine->fresh()?->read_at)->not->toBeNull();

    $this->postJson("/api/v1/organizations/{$organization->getKey()}/notifications/read-all")
        ->assertOk()
        ->assertJsonPath('updated', 1);
    expect(UserNotification::query()->where('user_id', (string) $owner->getKey())->whereNull('read_at')->count())->toBe(0)
        ->and(UserNotification::query()->where('user_id', (string) $allowed->getKey())->whereNull('read_at')->count())->toBe(2);
});

it('refuses people outside the organization', function (): void {
    ['organization' => $organization] = notificationScenario();
    $outsider = User::factory()->create(['email_verified_at' => now()]);

    $this->actingAs($outsider)
        ->getJson("/api/v1/organizations/{$organization->getKey()}/notifications")
        ->assertForbidden();
    $this->postJson("/api/v1/organizations/{$organization->getKey()}/notifications/read-all")
        ->assertForbidden();
});

it('keeps the deploy going when a notification cannot be recorded', function (): void {
    ['deployment' => $deployment] = notificationScenario();
    Event::listen(UserNotificationCreated::class, static function (): void {
        throw new RuntimeException('broadcast down');
    });

    event(new DeploymentCompleted($deployment));

    expect(UserNotification::query()->count())->toBeGreaterThan(0);
});
