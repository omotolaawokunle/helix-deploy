<?php

declare(strict_types=1);

namespace App\Modules\Databases\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Databases\Models\BackupDestination;
use App\Modules\Databases\Requests\StoreBackupDestinationRequest;
use App\Modules\Databases\Requests\UpdateBackupDestinationRequest;
use App\Modules\Databases\Resources\BackupDestinationResource;
use App\Modules\Databases\Services\BackupDestinationService;
use App\Modules\Databases\Services\BackupDestinationTableFilterService;
use App\Modules\Organizations\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class BackupDestinationController extends Controller
{
    public function __construct(
        private readonly BackupDestinationService $destinations,
    ) {
    }

    public function index(
        Organization $org,
        Request $request,
        BackupDestinationTableFilterService $filters,
    ): AnonymousResourceCollection {
        $this->authorize('viewAny', [BackupDestination::class, $org]);

        return BackupDestinationResource::collection($filters->paginate(
            BackupDestination::query()
                ->withoutGlobalScope('owned_by_organization')
                ->where('organization_id', (string) $org->getKey()),
            $request,
        ));
    }

    public function store(Organization $org, StoreBackupDestinationRequest $request): JsonResponse
    {
        $this->authorize('create', [BackupDestination::class, $org]);

        $destination = $this->destinations->create(
            $org,
            $request->user() ?? abort(401),
            $request->attributesToStore(),
            $request->storageKeys(),
        );

        return BackupDestinationResource::make($destination)->response()->setStatusCode(201);
    }

    public function update(string $destination, UpdateBackupDestinationRequest $request): BackupDestinationResource
    {
        $model = $this->resolve($destination);
        $this->authorize('manage', $model);

        return BackupDestinationResource::make($this->destinations->update(
            $model,
            (string) $request->validated('name'),
            $request->storageKeys(),
        ));
    }

    public function destroy(string $destination): JsonResponse
    {
        $model = $this->resolve($destination);
        $this->authorize('manage', $model);
        $this->destinations->delete($model);

        return response()->json(status: 204);
    }

    private function resolve(string $id): BackupDestination
    {
        return BackupDestination::query()->withoutGlobalScope('owned_by_organization')->findOrFail($id);
    }
}
