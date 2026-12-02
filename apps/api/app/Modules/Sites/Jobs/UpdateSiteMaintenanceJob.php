<?php

declare(strict_types=1);

namespace App\Modules\Sites\Jobs;

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Sites\Exceptions\NginxConfigInvalidException;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Services\SiteNginxProvisioner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Throwable;

class UpdateSiteMaintenanceJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 110;

    public int $tries = 1;

    public function __construct(
        public readonly string $siteId,
        public readonly string $actorId,
    ) {
        // Not provisioning: closing a site must not wait for a server to be set up.
        $this->onQueue('commands');
    }

    public function handle(SiteNginxProvisioner $nginx): void
    {
        $site = $this->site();
        $next = $site?->maintenance['next'] ?? null;
        $server = $site?->server;

        if ($site === null || $server === null || ! is_array($next)) {
            return;
        }

        $actor = User::query()->find($this->actorId);
        $actor !== null ? Auth::setUser($actor) : Auth::forgetUser();

        try {
            $next['enabled']
                ? $nginx->startMaintenance($server, $site, ['message' => $next['message'], 'secret' => $next['secret']])
                : $nginx->stopMaintenance($server, $site);
        } catch (NginxConfigInvalidException $exception) {
            $this->markFailed($site, 'nginx rejected the change, so it was undone. '.$exception->nginxTestOutput);

            return;
        } catch (Throwable $exception) {
            $this->markFailed($site, $exception->getMessage());

            return;
        }

        $wasEnabled = $site->maintenance_enabled;
        $site->forceFill([
            'maintenance_enabled' => $next['enabled'],
            'maintenance' => $next['enabled'] ? [
                'message' => $next['message'],
                'secret' => $next['secret'],
                'startedAt' => $wasEnabled ? $site->maintenance['startedAt'] : now()->toIso8601String(),
            ] : ['message' => $site->maintenance['message'] ?? null],
        ])->save();

        AuditLog::record(
            operation: $next['enabled'] ? 'site.maintenance_on' : 'site.maintenance_off',
            resource: $site,
            beforeState: ['enabled' => $wasEnabled],
            afterState: ['enabled' => $next['enabled']],
        );
    }

    public function failed(Throwable $exception): void
    {
        $site = $this->site();

        if ($site !== null && isset($site->maintenance['next'])) {
            $this->markFailed($site, 'The change stopped unexpectedly: '.$exception->getMessage());
        }
    }

    private function markFailed(Site $site, string $error): void
    {
        $settings = $site->maintenance ?? [];
        $wanted = $settings['next']['enabled'] ?? null;
        unset($settings['next'], $settings['requestedAt']);
        $error = mb_substr(trim($error), 0, 2000);

        $site->forceFill(['maintenance' => [...$settings, 'error' => $error]])->save();

        AuditLog::record(
            operation: 'site.maintenance_failed',
            resource: $site,
            afterState: ['wanted' => $wanted === true ? 'on' : 'off', 'error' => $error],
        );
    }

    private function site(): ?Site
    {
        return Site::query()->withoutGlobalScope('owned_by_organization')->with('server')->find($this->siteId);
    }
}
