<?php

declare(strict_types=1);

namespace App\Modules\Sites\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Integrations\Events\SiteDnsSslStatusChanged;
use App\Modules\Sites\Enums\SslStatus;
use App\Modules\Sites\Jobs\IssueSiteSslJob;
use App\Modules\Sites\Jobs\RenewSiteCertificateJob;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Resources\SiteResource;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SiteSslController extends Controller
{
    public function retry(string $site, Request $request): JsonResponse
    {
        $siteModel = $this->resolveSite($site);
        $this->authorize('retrySsl', $siteModel);

        if (! $siteModel->enable_ssl) {
            return response()->json([
                'message' => 'SSL is not enabled for this site.',
            ], 422);
        }

        $isActive = $siteModel->ssl_status === SslStatus::ACTIVE;

        if ($isActive && $siteModel->ssl_error === null) {
            return response()->json([
                'message' => 'SSL is already active for this site.',
            ], 422);
        }

        IssueSiteSslJob::dispatch((string) $siteModel->getKey());

        $siteModel->forceFill([
            'ssl_status' => $isActive ? SslStatus::ACTIVE->value : SslStatus::PENDING->value,
            'ssl_error' => null,
        ])->save();

        event(new SiteDnsSslStatusChanged($siteModel->refresh()));

        return SiteResource::make($siteModel)
            ->response()
            ->setStatusCode(202);
    }

    /**
     * Renew this site's certificate now, even if it is not due yet, and reload nginx so
     * the new certificate is served.
     */
    public function renew(string $site, Request $request): JsonResponse
    {
        $siteModel = $this->resolveSite($site);
        $this->authorize('renewSsl', $siteModel);

        if (! $siteModel->enable_ssl || $siteModel->ssl_status !== SslStatus::ACTIVE) {
            return response()->json([
                'message' => 'Only an active certificate can be renewed. Use "Retry SSL" to issue one.',
            ], 422);
        }

        if ($siteModel->sslRenewalState() === 'pending') {
            return response()->json([
                'message' => 'This certificate is already being renewed.',
            ], 409);
        }

        // Before dispatching: the job clears it, and may finish first.
        $siteModel->forceFill(['ssl_renewal_requested_at' => now(), 'ssl_error' => null])->save();

        RenewSiteCertificateJob::dispatch((string) $siteModel->getKey(), force: true);

        AuditLog::record(
            operation: 'site.ssl_certificate.renewal_requested',
            resource: $siteModel,
            afterState: ['domain' => $siteModel->domain],
        );

        return response()->json([
            'message' => 'Certificate renewal has been queued.',
        ], 202);
    }

    private function resolveSite(string $siteId): Site
    {
        $site = Site::query()
            ->withoutGlobalScope('owned_by_organization')
            ->whereKey($siteId)
            ->first();

        if ($site === null) {
            throw (new ModelNotFoundException())->setModel(Site::class, [$siteId]);
        }

        return $site;
    }
}
