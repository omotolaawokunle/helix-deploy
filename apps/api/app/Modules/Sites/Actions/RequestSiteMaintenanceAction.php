<?php

declare(strict_types=1);

namespace App\Modules\Sites\Actions;

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Sites\Enums\SiteStatus;
use App\Modules\Sites\Jobs\UpdateSiteMaintenanceJob;
use App\Modules\Sites\Models\Site;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class RequestSiteMaintenanceAction
{
    public const DEFAULT_MESSAGE = 'We are making some changes and will be back soon.';

    private const STALE_MINUTES = 5;

    public function execute(Site $site, User $actor, bool $enabled, ?string $message): Site
    {
        if ($site->status !== SiteStatus::ACTIVE || $site->server?->isManaged() !== true) {
            throw new UnprocessableEntityHttpException('Maintenance mode is available for active sites on managed servers.');
        }

        if (self::pendingChange($site) !== null) {
            throw new ConflictHttpException('A maintenance change is already being applied. Wait for it to finish.');
        }

        if (! $enabled && ! $site->maintenance_enabled) {
            throw new UnprocessableEntityHttpException('Maintenance mode is already off.');
        }

        $settings = $site->maintenance ?? [];
        $site->forceFill(['maintenance' => [
            ...$settings,
            'error' => null,
            'requestedAt' => now()->toIso8601String(),
            'next' => [
                'enabled' => $enabled,
                'message' => $message ?? self::DEFAULT_MESSAGE,
                // A new secret each time, so old preview links stop working.
                'secret' => $site->maintenance_enabled ? $settings['secret'] : bin2hex(random_bytes(16)),
            ],
        ]])->save();

        AuditLog::record(
            operation: $enabled ? 'site.maintenance_on_requested' : 'site.maintenance_off_requested',
            resource: $site,
            afterState: $enabled ? ['message' => $message ?? self::DEFAULT_MESSAGE] : null,
        );

        UpdateSiteMaintenanceJob::dispatch((string) $site->getKey(), (string) $actor->getKey());

        return $site->refresh();
    }

    /**
     * @return array{enabled: bool, message: string, secret: string}|null
     */
    public static function pendingChange(Site $site): ?array
    {
        $settings = $site->maintenance;

        return is_array($settings['next'] ?? null)
            && Carbon::parse($settings['requestedAt'])->isAfter(now()->subMinutes(self::STALE_MINUTES))
            ? $settings['next']
            : null;
    }
}
