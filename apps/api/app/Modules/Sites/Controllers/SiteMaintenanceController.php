<?php

declare(strict_types=1);

namespace App\Modules\Sites\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Sites\Actions\RequestSiteMaintenanceAction;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Requests\UpdateSiteMaintenanceRequest;
use App\Modules\Sites\Resources\SiteResource;
use Illuminate\Http\JsonResponse;

final class SiteMaintenanceController extends Controller
{
    public function update(
        string $site,
        UpdateSiteMaintenanceRequest $request,
        RequestSiteMaintenanceAction $action,
    ): JsonResponse {
        $model = Site::query()->withoutGlobalScope('owned_by_organization')->findOrFail($site);
        // Whoever may ship to a site may close it: developers, except on production.
        $this->authorize('execute', $model);

        $message = $request->validated('message');

        return SiteResource::make($action->execute(
            $model,
            $request->user() ?? abort(401),
            $request->boolean('enabled'),
            is_string($message) ? $message : null,
        ))->response()->setStatusCode(202);
    }
}
