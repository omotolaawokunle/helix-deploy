<?php

declare(strict_types=1);

use App\Modules\Deployments\Events\DeploymentCompleted;
use App\Modules\Deployments\Listeners\DeployQueuedPushListener;
use App\Modules\Notifications\Listeners\RecordDeploymentNotification;
use App\Modules\Pipelines\Listeners\ResumePipelineAfterDeploymentListener;
use Illuminate\Support\Facades\Event;

/**
 * Laravel only discovers app/Listeners by default; module listeners depend on the
 * discover paths in bootstrap/app.php. Without them, pipelines never resumed after
 * their deploy stage, and nothing failed loudly.
 */
it('registers listeners that live inside modules', function (string $listener): void {
    Event::fake();

    Event::assertListening(DeploymentCompleted::class, $listener);
})->with([
    ResumePipelineAfterDeploymentListener::class,
    DeployQueuedPushListener::class,
    RecordDeploymentNotification::class,
]);
