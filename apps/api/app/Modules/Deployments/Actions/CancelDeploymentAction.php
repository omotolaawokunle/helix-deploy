<?php

declare(strict_types=1);

namespace App\Modules\Deployments\Actions;

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Deployments\Enums\DeploymentStatus;
use App\Modules\Deployments\Events\DeploymentCancelled;
use App\Modules\Deployments\Models\Deployment;
use App\Modules\Deployments\Services\DeploymentCancellationService;
use InvalidArgumentException;

class CancelDeploymentAction
{
    public function __construct(
        private readonly DeploymentCancellationService $cancellationService,
    ) {
    }

    public function execute(Deployment $deployment, User $actor): Deployment
    {
        // BUILDING: RunBuildJob checks the cancellation flag between commands.
        // BUILT: the queued RunDeploymentJob only proceeds from BUILT, so it will skip.
        // AWAITING_APPROVAL is left to the pipeline's reject action.
        $cancellable = [
            DeploymentStatus::PENDING,
            DeploymentStatus::BUILDING,
            DeploymentStatus::BUILT,
            DeploymentStatus::RUNNING,
        ];

        if (! in_array($deployment->status, $cancellable, true)) {
            throw new InvalidArgumentException('Only pending, building, built or running deployments can be cancelled.');
        }

        $beforeState = [
            'status' => $deployment->status->value,
        ];

        $this->cancellationService->request((string) $deployment->getKey());

        $deployment->forceFill([
            'status' => DeploymentStatus::CANCELLED,
            'finished_at' => now(),
        ])->save();

        $deployment = $deployment->refresh();

        event(new DeploymentCancelled($deployment));

        AuditLog::record(
            operation: 'deployment.cancelled',
            resource: $deployment,
            beforeState: $beforeState,
            afterState: [
                'status' => DeploymentStatus::CANCELLED->value,
                'cancelledBy' => (string) $actor->getKey(),
            ],
        );

        return $deployment->refresh();
    }
}
