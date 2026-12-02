<?php

declare(strict_types=1);

use App\Modules\Deployments\Enums\DeploymentStatus;
use App\Modules\Deployments\Enums\DeploymentType;
use App\Modules\Deployments\Events\DeploymentCompleted;
use App\Modules\Deployments\Events\DeploymentRolledBack;
use App\Modules\Deployments\Models\Deployment;
use App\Modules\Notifications\Contracts\NotificationDispatcherInterface;
use App\Modules\Notifications\DTOs\NotificationMessage;
use App\Modules\Notifications\Mail\NotificationMail;
use App\Modules\Notifications\Models\NotificationChannel;
use App\Modules\Organizations\Models\Organization;
use Illuminate\Support\Facades\Mail;

/**
 * @param list<string> $events
 * @param list<string> $recipients
 */
function emailChannel(string $organizationId, array $events, array $recipients = ['ops@example.test'], bool $enabled = true): NotificationChannel
{
    return NotificationChannel::query()->create([
        'organization_id' => $organizationId,
        'name' => 'Ops',
        'type' => 'email',
        'config' => ['recipients' => $recipients],
        'events' => $events,
        'enabled' => $enabled,
    ]);
}

function finishedDeployment(DeploymentStatus $status, DeploymentType $type = DeploymentType::DEPLOY): Deployment
{
    [, , , $deployment] = executionFixture();
    $deployment->forceFill([
        'status' => $status,
        'type' => $type,
        'commit_hash' => 'deadbeefcafe',
        'commit_message' => "Fix login\n\nLong body",
        'finished_at' => now(),
    ])->save();

    return $deployment->refresh();
}

it('emails each recipient of subscribed channels separately', function (): void {
    Mail::fake();
    $deployment = finishedDeployment(DeploymentStatus::SUCCESS);
    emailChannel($deployment->organization_id, ['deployment.succeeded'], ['a@example.test', 'b@example.test']);
    emailChannel($deployment->organization_id, ['deployment.failed'], ['failures-only@example.test']);
    emailChannel($deployment->organization_id, ['deployment.succeeded'], ['disabled@example.test'], enabled: false);

    event(new DeploymentCompleted($deployment));

    Mail::assertQueued(NotificationMail::class, 2);
    foreach (['a@example.test', 'b@example.test'] as $address) {
        Mail::assertQueued(NotificationMail::class, fn (NotificationMail $mail): bool => $mail->hasTo($address)
            && count($mail->to) === 1
            && $mail->notification->title === 'Deployed: app.example.test'
            && $mail->notification->details['Commit'] === 'deadbee Fix login'
            && str_ends_with((string) $mail->notification->url, '/deployments/'.$deployment->getKey()));
    }
});

it('puts the reason and the command output in failure emails', function (): void {
    Mail::fake();
    $deployment = finishedDeployment(DeploymentStatus::FAILED);
    $deployment->recordFailureReason("Step \"build\" failed with exit code 1.\n\nnpm ERR! missing script")->save();
    emailChannel($deployment->organization_id, ['deployment.failed']);

    event(new DeploymentCompleted($deployment));

    Mail::assertQueued(NotificationMail::class, fn (NotificationMail $mail): bool => $mail->notification->summary === 'Step "build" failed with exit code 1.'
        && $mail->notification->output === 'npm ERR! missing script');
});

it('reports rollbacks and stays quiet about cancellations', function (): void {
    Mail::fake();
    $rollback = finishedDeployment(DeploymentStatus::SUCCESS, DeploymentType::ROLLBACK);
    emailChannel($rollback->organization_id, ['deployment.rolled_back', 'deployment.succeeded', 'deployment.failed']);

    event(new DeploymentRolledBack($rollback));
    $rollback->forceFill(['status' => DeploymentStatus::CANCELLED])->save();
    event(new DeploymentCompleted($rollback));

    Mail::assertQueued(NotificationMail::class, 1);
    Mail::assertQueued(NotificationMail::class, fn (NotificationMail $mail): bool => $mail->notification->title === 'Rolled back: app.example.test');
});

it('never emails another organization', function (): void {
    Mail::fake();
    $deployment = finishedDeployment(DeploymentStatus::SUCCESS);
    $other = Organization::query()->create([
        'name' => 'Other', 'slug' => 'other', 'master_key_encrypted' => '{}', 'settings' => [],
    ]);
    $foreign = emailChannel((string) $other->getKey(), ['deployment.succeeded']);

    event(new DeploymentCompleted($deployment));
    $sent = app(NotificationDispatcherInterface::class)->dispatchMessage(
        $deployment->organization_id,
        (string) $foreign->getKey(),
        new NotificationMessage('Title', 'Summary'),
    );

    expect($sent)->toBe(0);
    Mail::assertNothingQueued();
});

it('does not break the deployment when notifying fails', function (): void {
    $deployment = finishedDeployment(DeploymentStatus::SUCCESS);
    $this->mock(NotificationDispatcherInterface::class)
        ->shouldReceive('dispatchEvent')->once()->andThrow(new RuntimeException('queue down'));

    event(new DeploymentCompleted($deployment));
});

it('sends pipeline messages to one channel or to all, and ignores a malformed id', function (): void {
    Mail::fake();
    $organizationId = finishedDeployment(DeploymentStatus::SUCCESS)->organization_id;
    $one = emailChannel($organizationId, ['deployment.failed'], ['one@example.test']);
    emailChannel($organizationId, ['deployment.failed'], ['two@example.test']);
    $dispatcher = app(NotificationDispatcherInterface::class);
    $message = new NotificationMessage('Title', 'Summary');

    expect($dispatcher->dispatchMessage($organizationId, (string) $one->getKey(), $message))->toBe(1)
        ->and($dispatcher->dispatchMessage($organizationId, null, $message))->toBe(2)
        ->and($dispatcher->dispatchMessage($organizationId, 'slack', $message))->toBe(0);
});

it('renders untrusted text as text', function (): void {
    $mail = new NotificationMail(new NotificationMessage(
        title: 'Deploy failed: app.example.test',
        summary: 'Failed [reset password](https://evil.test)',
        details: ['Commit' => 'abc1234 [click](https://evil.test) <img src=x>'],
        output: "line one\n\n[link](https://evil.test) & more",
        url: 'https://helix.test/deployments/1',
        urlLabel: 'View deployment',
    ));

    $html = $mail->render();

    expect($html)->not->toContain('href="https://evil.test"')
        ->not->toContain('<img src=x>')
        ->toContain('https://helix.test/deployments/1');

    $mail->assertSeeInText('line one');
    $mail->assertSeeInText('& more');
    $mail->assertDontSeeInText('<pre');
});
