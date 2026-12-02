<?php

declare(strict_types=1);

namespace App\Modules\Sites\Jobs;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Integrations\Events\SiteDnsSslStatusChanged;
use App\Modules\Sites\Contracts\SiteSslProvisionerInterface;
use App\Modules\Sites\Enums\SslStatus;
use App\Modules\Sites\Models\Site;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class RenewSiteCertificateJob implements ShouldQueue
{
    use Queueable;

    /** Longer than certbot may take, so its result is always recorded. */
    public int $timeout = 420;

    public int $tries;

    /** @var list<int> */
    public array $backoff = [60, 300, 900];

    /**
     * @param bool $force renew even if the certificate is not due yet (a user pressed
     *                    "Renew now"); scheduled renewals leave it false
     */
    public function __construct(
        public readonly string $siteId,
        public readonly bool $force = false,
    ) {
        $this->onQueue('provisioning');
        // Someone is waiting for the answer to a manual renewal; they can press it again.
        $this->tries = $force ? 1 : 3;
    }

    public function handle(SiteSslProvisionerInterface $siteSslProvisioner): void
    {
        $site = Site::query()
            ->withoutGlobalScope('owned_by_organization')
            ->whereKey($this->siteId)
            ->first();

        if ($site === null || ! $site->enable_ssl || $site->ssl_status !== SslStatus::ACTIVE) {
            $site?->forceFill(['ssl_renewal_requested_at' => null])->save();

            return;
        }

        try {
            $siteSslProvisioner->renew($site, $this->force);
        } catch (Throwable $exception) {
            AuditLog::record(
                operation: 'site.ssl_certificate.renewal_failed',
                resource: $site,
                afterState: [
                    'domain' => $site->domain,
                    'message' => $exception->getMessage(),
                    'attempt' => $this->attempts(),
                ],
            );

            throw $exception;
        }

        $site->forceFill(['ssl_error' => null, 'ssl_renewal_requested_at' => null])->save();
        event(new SiteDnsSslStatusChanged($site->refresh()));
    }

    /**
     * The existing certificate stays valid, so the status stays ACTIVE; the error is
     * kept so the site page can say the last renewal failed and why.
     */
    public function failed(Throwable $exception): void
    {
        $site = Site::query()
            ->withoutGlobalScope('owned_by_organization')
            ->whereKey($this->siteId)
            ->first();

        if ($site === null) {
            return;
        }

        $site->forceFill([
            'ssl_error' => 'Certificate renewal failed: '.mb_substr($exception->getMessage(), 0, 900),
            'ssl_renewal_requested_at' => null,
        ])->save();

        event(new SiteDnsSslStatusChanged($site->refresh()));
    }
}
