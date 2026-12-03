<?php

declare(strict_types=1);

namespace App\Modules\Deployments\Resources;

use App\Modules\BuildRunners\Enums\BuildStrategy;
use App\Modules\Deployments\Enums\DeploymentStatus;
use App\Modules\Deployments\Enums\DeploymentType;
use App\Modules\Deployments\Enums\TriggerType;
use App\Modules\Pipelines\Models\PipelineRun;
use App\Packages\Execution\Support\GitCheckout;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Modules\Deployments\Models\Deployment
 */
class DeploymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            'organizationId' => $this->organization_id,
            'siteId' => $this->site_id,
            'type' => $this->type instanceof DeploymentType ? $this->type->value : $this->type,
            'status' => $this->status instanceof DeploymentStatus ? $this->status->value : $this->status,
            'triggerType' => $this->trigger_type instanceof TriggerType
                ? $this->trigger_type->value
                : $this->trigger_type,
            'branch' => $this->branch,
            // Set when a tag was deployed rather than the tip of the branch.
            'tag' => $this->requestedTag(),
            'commitHash' => $this->commit_hash,
            'commitMessage' => $this->commit_message,
            'releasePath' => $this->release_path,
            'pipelineRunId' => $this->pipeline_run_id,
            'buildStrategy' => $this->build_strategy instanceof BuildStrategy
                ? $this->build_strategy->value
                : $this->build_strategy,
            'buildRunnerId' => $this->build_runner_id,
            'buildArtifactId' => $this->build_artifact_id,
            'isRollbackable' => $this->isRollbackable() && ! $this->isLive(),
            'failureReason' => $this->failureReason(),
            'rollbackReason' => $this->rollback_reason,
            // Set on a deploy that failed its health check and was rolled back for it.
            'autoRollbackDeploymentId' => $this->metadata['autoRollbackDeploymentId'] ?? null,
            // What the current user may do, from the same policies the endpoints enforce,
            // so the UI never shows an action that will 403 or hides one that is allowed.
            'can' => $this->abilities($request),
            'triggeredBy' => $this->whenLoaded('triggeredBy', fn () => [
                'id' => (string) $this->triggeredBy?->getKey(),
                'name' => $this->triggeredBy?->name,
            ]),
            'startedAt' => $this->started_at?->toIso8601String(),
            'finishedAt' => $this->finished_at?->toIso8601String(),
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
            'steps' => DeploymentStepResource::collection($this->whenLoaded('steps')),
        ];
    }

    /**
     * @return array{rollback: bool, redeploy: bool, cancel: bool, approve: bool}
     */
    private function abilities(Request $request): array
    {
        $user = $request->user();

        if ($user === null) {
            return ['rollback' => false, 'redeploy' => false, 'cancel' => false, 'approve' => false];
        }

        $run = $this->pipeline_run_id !== null
            ? PipelineRun::query()->withoutGlobalScope('owned_by_organization')->find($this->pipeline_run_id)
            : null;

        return [
            'rollback' => $user->can('rollback', $this->resource),
            'redeploy' => $this->site !== null
                && $this->status->isTerminal()
                && GitCheckout::isCommit((string) $this->commit_hash)
                && $this->site->deploysFromRepository()
                && $user->can('execute', $this->site),
            'cancel' => $user->can('cancel', $this->resource),
            'approve' => $run !== null && $user->can('approve', $run),
        ];
    }
}
