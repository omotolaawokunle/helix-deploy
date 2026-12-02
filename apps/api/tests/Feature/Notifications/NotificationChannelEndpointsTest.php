<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Notifications\Mail\NotificationMail;
use App\Modules\Notifications\Models\NotificationChannel;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Teams\Enums\TeamRole;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * @return array{0: Organization, 1: User}
 */
function notificationFixture(TeamRole $role = TeamRole::ADMIN): array
{
    $organization = Organization::query()->create([
        'name' => 'Notifications Org',
        'slug' => 'notifications-'.Str::random(6),
        'master_key_encrypted' => '{}',
        'settings' => [],
    ]);
    $user = User::factory()->create([
        'email_verified_at' => now(),
        'current_organization_id' => (string) $organization->getKey(),
    ]);
    $organization->users()->attach($user->getKey(), ['role' => $role->value]);

    return [$organization, $user];
}

/**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function channelPayload(array $overrides = []): array
{
    return [
        'name' => 'Ops',
        'type' => 'email',
        'recipients' => ['ops@example.test', 'dev@example.test'],
        'events' => ['deployment.failed'],
        ...$overrides,
    ];
}

function notificationChannel(Organization $organization): NotificationChannel
{
    return NotificationChannel::query()->create([
        'organization_id' => (string) $organization->getKey(),
        'name' => 'Ops',
        'type' => 'email',
        'config' => ['recipients' => ['ops@example.test']],
        'events' => ['deployment.failed'],
        'enabled' => true,
    ]);
}

it('creates, lists, updates and deletes a channel with audit logs', function (): void {
    [$organization, $user] = notificationFixture();
    $index = "/api/v1/organizations/{$organization->id}/notification-channels";

    $id = $this->actingAs($user)->postJson($index, channelPayload())
        ->assertCreated()
        ->assertJsonPath('data.enabled', true)
        ->json('data.id');

    $this->getJson($index)
        ->assertOk()
        ->assertJsonPath('data.0.recipients', ['ops@example.test', 'dev@example.test'])
        ->assertJsonPath('meta.total', 1);

    $this->putJson("/api/v1/notification-channels/{$id}", channelPayload([
        'recipients' => ['ops@example.test'],
        'events' => ['deployment.failed', 'deployment.succeeded'],
        'enabled' => false,
    ]))
        ->assertOk()
        ->assertJsonPath('data.enabled', false)
        ->assertJsonPath('data.recipients', ['ops@example.test']);

    $this->deleteJson("/api/v1/notification-channels/{$id}")->assertNoContent();

    expect(NotificationChannel::query()->exists())->toBeFalse()
        ->and(AuditLog::query()->where('operation', 'like', 'notification_channel.%')->pluck('operation')->sort()->values()->all())
        ->toBe(['notification_channel.created', 'notification_channel.deleted', 'notification_channel.updated']);

    $updated = AuditLog::query()->where('operation', 'notification_channel.updated')->sole();
    expect($updated->before_state['enabled'])->toBeTrue()
        ->and($updated->after_state['enabled'])->toBeFalse();
});

it('validates channels', function (array $overrides, string $field): void {
    [$organization, $user] = notificationFixture();

    $this->actingAs($user)
        ->postJson("/api/v1/organizations/{$organization->id}/notification-channels", channelPayload($overrides))
        ->assertJsonValidationErrors($field);
})->with([
    'no recipients' => [['recipients' => []], 'recipients'],
    'bad address' => [['recipients' => ['nope']], 'recipients.0'],
    'repeated address' => [['recipients' => ['a@example.test', 'A@example.test']], 'recipients.0'],
    'no events' => [['events' => []], 'events'],
    'unknown event' => [['events' => ['site.exploded']], 'events.0'],
    'unknown type' => [['type' => 'pigeon'], 'type'],
]);

it('lets developers and viewers look but not change', function (TeamRole $role): void {
    [$organization, $user] = notificationFixture($role);
    $channel = notificationChannel($organization);
    $index = "/api/v1/organizations/{$organization->id}/notification-channels";

    $this->actingAs($user)->getJson($index)->assertOk();
    $this->postJson($index, channelPayload())->assertForbidden();
    $this->putJson("/api/v1/notification-channels/{$channel->id}", channelPayload())->assertForbidden();
    $this->deleteJson("/api/v1/notification-channels/{$channel->id}")->assertForbidden();
    $this->postJson("/api/v1/notification-channels/{$channel->id}/test")->assertForbidden();
})->with([TeamRole::DEVELOPER, TeamRole::VIEWER]);

it('keeps organizations apart', function (): void {
    [$organization] = notificationFixture();
    [, $outsider] = notificationFixture(TeamRole::OWNER);
    $channel = notificationChannel($organization);

    $this->actingAs($outsider)
        ->getJson("/api/v1/organizations/{$organization->id}/notification-channels")
        ->assertForbidden();
    $this->putJson("/api/v1/notification-channels/{$channel->id}", channelPayload())->assertForbidden();
    $this->deleteJson("/api/v1/notification-channels/{$channel->id}")->assertForbidden();
    $this->postJson("/api/v1/notification-channels/{$channel->id}/test")->assertForbidden();
});

it('sends a test email', function (): void {
    Mail::fake();
    [$organization, $user] = notificationFixture();
    $channel = notificationChannel($organization);

    $this->actingAs($user)->postJson("/api/v1/notification-channels/{$channel->id}/test")
        ->assertStatus(202)
        ->assertJsonPath('data.delivered', true);

    Mail::assertQueued(NotificationMail::class, fn (NotificationMail $mail): bool => $mail->hasTo('ops@example.test'));
});

it('admits that the log mailer delivers nothing', function (): void {
    Mail::fake();
    config(['mail.default' => 'log']);
    [$organization, $user] = notificationFixture();
    $channel = notificationChannel($organization);

    $this->actingAs($user)->postJson("/api/v1/notification-channels/{$channel->id}/test")
        ->assertStatus(202)
        ->assertJsonPath('data.delivered', false);
});
