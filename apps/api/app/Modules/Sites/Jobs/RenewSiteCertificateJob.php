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

    public int $timeout = 300;

    public int $tries = 3;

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
    }

    public function handle(SiteSslProvisionerInterface $siteSslProvisioner): void
    {
        $site = Site::query()
            ->withoutGlobalScope('owned_by_organization')
            ->whereKey($this->siteId)
            ->first();

        if ($site === null || ! $site->enable_ssl || $site->ssl_status !== SslStatus::ACTIVE) {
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

        $site->forceFill(['ssl_error' => null])->save();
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
        ])->save();

        event(new SiteDnsSslStatusChanged($site->refresh()));
    }
}
