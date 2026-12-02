<?php

declare(strict_types=1);

namespace App\Modules\Pipelines\StageHandlers;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Notifications\Contracts\NotificationDispatcherInterface;
use App\Modules\Notifications\DTOs\NotificationMessage;
use App\Modules\Pipelines\Contracts\PipelineStageHandlerInterface;
use App\Modules\Pipelines\DTOs\PipelineExecutionContext;
use App\Modules\Pipelines\Enums\PipelineStageResult;
use App\Modules\Pipelines\Enums\PipelineStepType;
use App\Modules\Pipelines\Models\PipelineRunStep;

class NotifyStageHandler implements PipelineStageHandlerInterface
{
    public function __construct(
        private readonly NotificationDispatcherInterface $dispatcher,
    ) {
    }

    public function type(): PipelineStepType
    {
        return PipelineStepType::NOTIFY;
    }

    public function handle(PipelineExecutionContext $context, PipelineRunStep $step): PipelineStageResult
    {
        $config = $step->config ?? [];
        $channelId = is_string($config['channelId'] ?? null) && $config['channelId'] !== ''
            ? $config['channelId']
            : null;
        $text = is_string($config['message'] ?? null) && trim($config['message']) !== ''
            ? trim($config['message'])
            : sprintf('The pipeline reached the "%s" stage.', $step->name);

        $channelCount = $this->dispatcher->dispatchMessage(
            (string) $context->run->organization_id,
            $channelId,
            new NotificationMessage(
                title: 'Pipeline update: '.$context->site->domain,
                summary: $text,
                details: array_filter([
                    'Site' => (string) $context->site->domain,
                    'Stage' => (string) $step->name,
                    'Branch' => (string) $context->deployment->branch,
                ]),
                url: rtrim((string) config('helixdeploy.spa_url'), '/').'/deployments/'.$context->deployment->getKey(),
                urlLabel: 'View deployment',
            ),
        );

        // A missing channel is not worth failing a release over, but must not look sent.
        $step->output = $channelCount > 0
            ? sprintf('Notification queued on %d channel(s).', $channelCount)
            : 'Nothing was sent: no enabled notification channel matches this stage.';

        AuditLog::record(
            operation: 'pipeline.notify',
            resource: $context->run,
            metadata: [
                'stepId' => (string) $step->getKey(),
                'channelId' => $channelId,
                'message' => $text,
                'channelCount' => $channelCount,
            ],
        );

        return PipelineStageResult::COMPLETED;
    }
}
