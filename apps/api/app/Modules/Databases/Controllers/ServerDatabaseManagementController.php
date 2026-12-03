<?php

declare(strict_types=1);

namespace App\Modules\Databases\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Credentials\CredentialVault;
use App\Modules\Credentials\Models\Credential;
use App\Modules\Databases\Enums\DatabaseOperationType;
use App\Modules\Databases\Models\DatabaseOperation;
use App\Modules\Databases\Models\DatabaseUser;
use App\Modules\Databases\Requests\DropDatabaseRequest;
use App\Modules\Databases\Requests\StoreDatabaseRequest;
use App\Modules\Databases\Requests\StoreDatabaseUserRequest;
use App\Modules\Databases\Resources\DatabaseOperationResource;
use App\Modules\Databases\Resources\DatabaseUserResource;
use App\Modules\Databases\Services\DatabaseOperationTableFilterService;
use App\Modules\Databases\Services\DatabaseTaskService;
use App\Modules\Databases\Services\DatabaseUserTableFilterService;
use App\Modules\Servers\Models\Server;
use App\Packages\DatabaseAdmin\DatabaseName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Databases and users on one server. Changes are queued; the response is the operation.
 */
class ServerDatabaseManagementController extends Controller
{
    public function __construct(
        private readonly DatabaseTaskService $tasks,
    ) {
    }

    public function operations(
        string $server,
        Request $request,
        DatabaseOperationTableFilterService $filters,
    ): AnonymousResourceCollection {
        $model = $this->resolveServer($server);
        $this->authorize('view', $model);

        return DatabaseOperationResource::collection($filters->paginate(
            DatabaseOperation::query()
                ->withoutGlobalScope('owned_by_organization')
                ->where('server_id', (string) $model->getKey())
                ->with('triggeredBy'),
            $request,
        ));
    }

    public function store(string $server, StoreDatabaseRequest $request): JsonResponse
    {
        $model = $this->resolveServer($server);
        $this->authorize('manageDatabases', [$model, $request->engine()]);

        return $this->accepted($this->tasks->queueOperation(
            $model,
            $request->engine(),
            DatabaseOperationType::CREATE_DATABASE,
            (string) $request->validated('name'),
            $request->validated('username'),
            actorId: (string) $request->user()?->getKey(),
        ));
    }

    public function destroy(string $server, string $database, DropDatabaseRequest $request): JsonResponse
    {
        $model = $this->resolveServer($server);
        $this->authorize('manageDatabases', [$model, $request->engine()]);
        abort_unless(DatabaseName::isExistingDatabase($database), 422, 'This database cannot be managed here.');

        return $this->accepted($this->tasks->queueOperation(
            $model,
            $request->engine(),
            DatabaseOperationType::DROP_DATABASE,
            $database,
            actorId: (string) $request->user()?->getKey(),
        ));
    }

    public function users(
        string $server,
        Request $request,
        DatabaseUserTableFilterService $filters,
    ): AnonymousResourceCollection {
        $model = $this->resolveServer($server);
        $this->authorize('view', $model);

        return DatabaseUserResource::collection($filters->paginate(
            DatabaseUser::query()
                ->withoutGlobalScope('owned_by_organization')
                ->where('server_id', (string) $model->getKey()),
            $request,
        ));
    }

    public function storeUser(string $server, StoreDatabaseUserRequest $request): JsonResponse
    {
        $model = $this->resolveServer($server);
        $this->authorize('manageDatabases', [$model, $request->engine()]);

        return $this->accepted($this->tasks->queueOperation(
            $model,
            $request->engine(),
            DatabaseOperationType::CREATE_USER,
            (string) $request->validated('database'),
            (string) $request->validated('username'),
            actorId: (string) $request->user()?->getKey(),
        ));
    }

    public function destroyUser(string $databaseUser, Request $request): JsonResponse
    {
        $user = $this->resolveUser($databaseUser);
        $this->authorize('manageDatabases', [$user->server, $user->engine]);
        $this->assertPasswordIsNotLinked($user);

        return $this->accepted($this->tasks->queueOperation(
            $user->server,
            $user->engine,
            DatabaseOperationType::DROP_USER,
            null,
            $user->username,
            actorId: (string) $request->user()?->getKey(),
        ));
    }

    public function revealPassword(string $databaseUser, CredentialVault $vault): JsonResponse
    {
        $user = $this->resolveUser($databaseUser);
        $this->authorize('revealServiceCredentials', $user->server);
        abort_if($user->credential_id === null, 404, 'The password for this user is no longer stored.');

        // The vault writes the audit entry.
        return response()->json(['data' => [
            'id' => (string) $user->getKey(),
            'value' => $vault->getServerSecret((string) $user->credential_id, $user->organization),
        ]]);
    }

    /**
     * The variable would become empty, and the site would fail at its next deployment.
     */
    private function assertPasswordIsNotLinked(DatabaseUser $user): void
    {
        if ($user->credential_id === null) {
            return;
        }

        $variable = Credential::query()
            ->where('referenced_credential_id', (string) $user->credential_id)
            ->with(['credentialable' => fn ($query) => $query->withoutGlobalScopes()])
            ->first();

        abort_if($variable !== null, 422, sprintf(
            'The site %s uses this password in %s. Change or delete that variable first.',
            $variable?->credentialable?->domain,
            $variable?->name,
        ));
    }

    private function accepted(DatabaseOperation $operation): JsonResponse
    {
        return DatabaseOperationResource::make($operation->refresh())->response()->setStatusCode(202);
    }

    private function resolveServer(string $id): Server
    {
        return Server::query()->withoutGlobalScope('owned_by_organization')->findOrFail($id);
    }

    private function resolveUser(string $id): DatabaseUser
    {
        return DatabaseUser::query()
            ->withoutGlobalScope('owned_by_organization')
            ->with(['server' => fn ($query) => $query->withoutGlobalScope('owned_by_organization')])
            ->findOrFail($id);
    }
}
