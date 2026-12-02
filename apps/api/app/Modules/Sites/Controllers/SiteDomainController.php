<?php

declare(strict_types=1);

namespace App\Modules\Sites\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Sites\Actions\RequestSiteDomainsUpdateAction;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Requests\UpdateSiteDomainsRequest;
use App\Modules\Sites\Resources\SiteResource;
use Illuminate\Http\JsonResponse;

final class SiteDomainController extends Controller
{
    public function update(
        string $site,
        UpdateSiteDomainsRequest $request,
        RequestSiteDomainsUpdateAction $action,
    ): JsonResponse {
        $model = Site::query()->withoutGlobalScope('owned_by_organization')->findOrFail($site);
        $this->authorize('update', $model);

        $updated = $action->execute($model, $request->user() ?? abort(401), $request->toDto());

        return SiteResource::make($updated)->response()->setStatusCode(202);
    }
}
