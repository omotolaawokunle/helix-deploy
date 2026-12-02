<?php

declare(strict_types=1);

namespace App\Modules\Sites\Actions;

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Sites\DTOs\SiteDomainsDTO;
use App\Modules\Sites\Enums\SiteStatus;
use App\Modules\Sites\Jobs\UpdateSiteDomainsJob;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Services\SiteHostnames;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Records what was asked for and queues it. The site keeps its current domains until the
 * new ones work on the server.
 */
final class RequestSiteDomainsUpdateAction
{
    /** After this, a worker that died is assumed and the change may be asked for again. */
    private const STALE_MINUTES = 20;

    public function __construct(
        private readonly SiteHostnames $siteHostnames,
    ) {
    }

    public function execute(Site $site, User $actor, SiteDomainsDTO $dto): Site
    {
        $server = $site->server;

        if ($site->status !== SiteStatus::ACTIVE || $server === null || ! $server->isManaged()) {
            throw new UnprocessableEntityHttpException('Domains can be changed on active sites on managed servers.');
        }

        if ($this->isApplying($site)) {
            throw new ConflictHttpException('A domain change is already being applied. Wait for it to finish.');
        }

        $this->siteHostnames->assertAvailable($server, [
            ...array_fill_keys($dto->redirectDomains, 'redirectDomains'),
            ...array_fill_keys($dto->aliases, 'aliases'),
            $dto->domain => 'domain',
        ], $site);

        $site->forceFill(['domain_update' => [
            'status' => 'applying',
            'domain' => $dto->domain,
            'aliases' => $dto->aliases,
            'redirectDomains' => $dto->redirectDomains,
            'redirects' => $dto->redirects,
            'replaceNginxConfig' => $dto->replaceNginxConfig,
            'requestedAt' => now()->toIso8601String(),
        ]])->save();

        AuditLog::record(
            operation: 'site.domains_update_requested',
            resource: $site,
            beforeState: UpdateSiteDomainsJob::auditState($site),
            afterState: [
                'domain' => $dto->domain,
                'aliases' => $dto->aliases,
                'redirectDomains' => $dto->redirectDomains,
                'redirects' => $dto->redirects,
            ],
        );

        UpdateSiteDomainsJob::dispatch((string) $site->getKey(), (string) $actor->getKey());

        return $site->refresh();
    }

    private function isApplying(Site $site): bool
    {
        $update = $site->domain_update;

        return is_array($update)
            && $update['status'] === 'applying'
            && Carbon::parse($update['requestedAt'])->isAfter(now()->subMinutes(self::STALE_MINUTES));
    }
}
