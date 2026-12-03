<?php

declare(strict_types=1);

namespace App\Modules\Deployments\Models;

use App\Models\User;
use App\Modules\BuildRunners\Enums\BuildStrategy;
use App\Modules\BuildRunners\Models\BuildArtifact;
use App\Modules\BuildRunners\Models\BuildRunner;
use App\Modules\Deployments\Enums\DeploymentStatus;
use App\Modules\Deployments\Enums\DeploymentType;
use App\Modules\Deployments\Enums\DeploymentStepStatus;
use App\Modules\Deployments\Enums\TriggerType;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Shared\Concerns\OwnedByOrganization;
use App\Modules\Sites\Models\Site;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use App\Packages\Execution\Support\CredentialRedactor;

class Deployment extends Model
{
    use HasUuids;
    use OwnedByOrganization;

    protected $table = 'deployments';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'build_strategy' => 'on_server',
    ];

    protected $fillable = [
        'site_id',
        'organization_id',
        'type',
        'status',
        'triggered_by',
        'trigger_type',
        'branch',
        'commit_hash',
        'commit_message',
        'release_path',
        'rollback_target_id',
        'rollback_reason',
        'pipeline_run_id',
        'build_runner_id',
        'build_artifact_id',
        'build_strategy',
        'metadata',
        'started_at',
        'finished_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => DeploymentStatus::class,
            'type' => DeploymentType::class,
            'trigger_type' => TriggerType::class,
            'build_strategy' => BuildStrategy::class,
            'metadata' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(DeploymentStep::class)->orderBy('order');
    }

    public function buildRunner(): BelongsTo
    {
        return $this->belongsTo(BuildRunner::class);
    }

    public function buildArtifact(): HasOne
    {
        return $this->hasOne(BuildArtifact::class);
    }

    public function rollbackTarget(): BelongsTo
    {
        return $this->belongsTo(self::class, 'rollback_target_id');
    }

    public function isRunnerBuild(): bool
    {
        return $this->build_strategy === BuildStrategy::RUNNER;
    }

    /**
     * Statuses that hold the site's deploy lock: while one exists, new deploys are refused.
     *
     * @return list<DeploymentStatus>
     */
    public static function activeStatuses(): array
    {
        return [
            DeploymentStatus::PENDING,
            DeploymentStatus::BUILDING,
            DeploymentStatus::BUILT,
            DeploymentStatus::RUNNING,
            DeploymentStatus::AWAITING_APPROVAL,
        ];
    }

    /**
     * Keeps a human-readable reason for a failure that may have happened before any
     * step ran (so there is no step output to explain it). Does not save.
     */
    public function recordFailureReason(?string $reason): static
    {
        if ($reason === null || trim($reason) === '') {
            return $this;
        }

        $this->metadata = array_merge($this->metadata ?? [], [
            'failureReason' => mb_substr(trim(CredentialRedactor::redact($reason)), 0, 1000),
        ]);

        return $this;
    }

    /**
     * The exact commit this deployment was asked for. Not the same as commit_hash, which
     * webhooks also set while still deploying the tip of the branch.
     */
    public function requestedCommit(): ?string
    {
        $commit = $this->metadata['requestedCommit'] ?? null;

        return is_string($commit) ? $commit : null;
    }

    public function requestedTag(): ?string
    {
        $tag = $this->metadata['requestedTag'] ?? null;

        return is_string($tag) ? $tag : null;
    }

    public function failureReason(): ?string
    {
        $reason = $this->metadata['failureReason'] ?? null;

        return is_string($reason) ? $reason : null;
    }

    public function isOnServerBuild(): bool
    {
        return $this->build_strategy === BuildStrategy::ON_SERVER;
    }

    public function releases(): HasMany
    {
        return $this->hasMany(Release::class);
    }

    public function duration(): ?float
    {
        if ($this->started_at === null || $this->finished_at === null) {
            return null;
        }

        return (float) $this->started_at->floatDiffInSeconds($this->finished_at);
    }

    public function isRollbackable(): bool
    {
        return $this->type === DeploymentType::DEPLOY
            && $this->status === DeploymentStatus::SUCCESS;
    }

    /**
     * Whether the site runs this release. After a rollback to it that failed, it may be only
     * half live, so that going back to it again still makes sense.
     */
    public function isLive(): bool
    {
        if (! $this->releases->contains('is_active', true)) {
            return false;
        }

        $latest = self::query()
            ->withoutGlobalScope('owned_by_organization')
            ->where('site_id', (string) $this->site_id)
            ->latest('created_at')
            ->first(['id', 'type', 'status', 'rollback_target_id']);

        return $latest === null
            || $latest->type !== DeploymentType::ROLLBACK
            || $latest->status !== DeploymentStatus::FAILED
            || (string) $latest->rollback_target_id !== (string) $this->getKey();
    }

    public function currentStep(): ?DeploymentStep
    {
        $runningStep = $this->steps()->where('status', DeploymentStepStatus::RUNNING->value)->first();

        if ($runningStep !== null) {
            return $runningStep;
        }

        return $this->steps()
            ->whereIn('status', [DeploymentStepStatus::PENDING->value, DeploymentStepStatus::FAILED->value])
            ->orderBy('order')
            ->first();
    }
}
