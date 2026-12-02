<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Services;

use App\Modules\Deployments\Enums\DeploymentStatus;
use App\Modules\Deployments\Enums\DeploymentType;
use App\Modules\Deployments\Models\Deployment;
use App\Modules\Notifications\DTOs\NotificationMessage;
use App\Modules\Notifications\Enums\NotificationEvent;
use App\Modules\Sites\Models\Site;
use Illuminate\Support\Str;

final class DeploymentMessageFactory
{
    /**
     * Null for outcomes nobody needs telling about: still running, or cancelled by a person.
     */
    public function eventFor(Deployment $deployment): ?NotificationEvent
    {
        return match ($deployment->status) {
            DeploymentStatus::SUCCESS => $deployment->type === DeploymentType::ROLLBACK
                ? NotificationEvent::DEPLOYMENT_ROLLED_BACK
                : NotificationEvent::DEPLOYMENT_SUCCEEDED,
            DeploymentStatus::FAILED => NotificationEvent::DEPLOYMENT_FAILED,
            default => null,
        };
    }

    public function make(Deployment $deployment, Site $site, NotificationEvent $event): NotificationMessage
    {
        $isRollback = $deployment->type === DeploymentType::ROLLBACK;
        $domain = (string) $site->domain;
        $output = null;

        if ($event === NotificationEvent::DEPLOYMENT_FAILED) {
            // Stored as a sentence, a blank line, then the tail of the failed command's output.
            $parts = explode("\n\n", (string) $deployment->failureReason(), 2);
            $title = ($isRollback ? 'Rollback failed: ' : 'Deploy failed: ').$domain;
            $summary = $parts[0] !== '' ? $parts[0] : 'No reason was recorded. Open the deployment to see its log.';
            $output = $parts[1] ?? null;
        } elseif ($event === NotificationEvent::DEPLOYMENT_ROLLED_BACK) {
            $title = 'Rolled back: '.$domain;
            $summary = $deployment->rollback_reason ?: 'The site is serving an earlier release again.';
        } else {
            $title = 'Deployed: '.$domain;
            $summary = 'The new release is live.';
        }

        $commit = trim(sprintf(
            '%s %s',
            Str::substr((string) $deployment->commit_hash, 0, 7),
            Str::limit(Str::before(trim((string) $deployment->commit_message), "\n"), 120),
        ));

        return new NotificationMessage(
            title: $title,
            summary: $summary,
            details: array_filter([
                'Site' => $domain,
                'Environment' => (string) $site->effectiveEnvironment()?->name,
                'Tag' => (string) $deployment->requestedTag(),
                'Branch' => $deployment->requestedTag() === null ? (string) $deployment->branch : '',
                'Commit' => $commit,
                'Started by' => $deployment->triggeredBy?->name ?? $deployment->trigger_type->label(),
            ], static fn (string $value): bool => $value !== ''),
            output: $output,
            url: rtrim((string) config('helixdeploy.spa_url'), '/').'/deployments/'.$deployment->getKey(),
            urlLabel: 'View deployment',
        );
    }
}
