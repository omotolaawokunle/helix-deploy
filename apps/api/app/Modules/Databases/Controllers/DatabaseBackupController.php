<?php

declare(strict_types=1);

namespace App\Modules\Databases\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Databases\Contracts\BackupStorageInterface;
use App\Modules\Databases\Enums\DatabaseOperationType;
use App\Modules\Databases\Enums\DatabaseTaskStatus;
use App\Modules\Databases\Exceptions\BackupStorageException;
use App\Modules\Databases\Models\BackupDestination;
use App\Modules\Databases\Models\DatabaseBackup;
use App\Modules\Databases\Models\DatabaseBackupSchedule;
use App\Modules\Databases\Models\DatabaseOperation;
use App\Modules\Databases\Requests\SaveBackupScheduleRequest;
use App\Modules\Databases\Requests\StoreDatabaseBackupRequest;
use App\Modules\Databases\Requests\StoreDatabaseRestoreRequest;
use App\Modules\Databases\Resources\BackupScheduleResource;
use App\Modules\Databases\Resources\DatabaseBackupResource;
use App\Modules\Databases\Resources\DatabaseOperationResource;
use App\Modules\Databases\Services\BackupScheduleService;
use App\Modules\Databases\Services\BackupScheduleTableFilterService;
use App\Modules\Databases\Services\DatabaseBackupTableFilterService;
use App\Modules\Databases\Services\DatabaseTaskService;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Servers\Models\Server;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

class DatabaseBackupController extends Controller
{
    public function __construct(
        private readonly DatabaseTaskService $tasks,
        private readonly BackupScheduleService $schedules,
    ) {
    }

    /**
     * Every backup in the organization, so a lost server's data can be restored on another.
     */
    public function indexForOrganization(
        Organization $org,
        Request $request,
        DatabaseBackupTableFilterService $filters,
    ): AnonymousResourceCollection {
        $this->authorize('viewAny', [DatabaseBackup::class, $org]);

        return DatabaseBackupResource::collection($filters->paginate(
            $this->backups()->where('organization_id', (string) $org->getKey()),
            $request,
        ));
    }

    public function index(
        string $server,
        Request $request,
        DatabaseBackupTableFilterService $filters,
    ): AnonymousResourceCollection {
        $model = $this->resolveServer($server);
        $this->authorize('view', $model);

        return DatabaseBackupResource::collection($filters->paginate(
            $this->backups()->where('server_id', (string) $model->getKey()),
            $request,
        ));
    }

    public function store(string $server, StoreDatabaseBackupRequest $request): JsonResponse
    {
        $model = $this->resolveServer($server);
        $this->authorize('manageDatabases', [$model, $request->engine()]);

        $backup = $this->tasks->queueBackup(
            $model,
            $request->engine(),
            (string) $request->validated('database'),
            $this->destinationFor($model, (string) $request->validated('destinationId')),
            actorId: (string) $request->user()?->getKey(),
        );

        return DatabaseBackupResource::make($backup->refresh())->response()->setStatusCode(202);
    }

    public function destroy(string $backup, BackupStorageInterface $storage): JsonResponse
    {
        $model = $this->backups()->findOrFail($backup);
        $this->authorize('delete', $model);

        $active = in_array($model->status->value, DatabaseTaskStatus::active(), true);
        $restoring = DatabaseOperation::query()
            ->withoutGlobalScope('owned_by_organization')
            ->where('database_backup_id', (string) $model->getKey())
            ->whereIn('status', DatabaseTaskStatus::active())
            ->exists();
        abort_if($active || $restoring, 409, 'This backup is in use. Wait for it to finish.');

        try {
            $storage->delete($model->destination, $model->object_key);
        } catch (BackupStorageException $exception) {
            abort(422, $exception->getMessage().' The backup was not deleted.');
        }

        AuditLog::record(operation: 'database_backup.deleted', resource: $model, beforeState: [
            'server' => $model->server_name,
            'engine' => $model->engine->value,
            'database' => $model->database,
            'objectKey' => $model->object_key,
        ]);
        $model->delete();

        return response()->json(status: 204);
    }

    public function restore(string $server, StoreDatabaseRestoreRequest $request): JsonResponse
    {
        $model = $this->resolveServer($server);
        $backup = $this->backups()
            ->where('organization_id', (string) $model->organization_id)
            ->where('status', DatabaseTaskStatus::SUCCEEDED->value)
            ->find((string) $request->validated('backupId'));

        // Authorize first: whether a backup id exists is nobody else's business.
        $this->authorize('manageServices', $model);

        if ($backup === null) {
            throw ValidationException::withMessages(['backupId' => ['This backup is not available.']]);
        }

        $this->authorize('manageDatabases', [$model, $backup->engine]);

        $operation = $this->tasks->queueOperation(
            $model,
            $backup->engine,
            $request->validated('mode') === 'new' ? DatabaseOperationType::RESTORE_NEW : DatabaseOperationType::RESTORE_OVER,
            (string) $request->validated('database'),
            $request->validated('username'),
            $backup,
            (string) $request->user()?->getKey(),
        );

        return DatabaseOperationResource::make($operation->refresh())->response()->setStatusCode(202);
    }

    public function schedules(
        string $server,
        Request $request,
        BackupScheduleTableFilterService $filters,
    ): AnonymousResourceCollection {
        $model = $this->resolveServer($server);
        $this->authorize('view', $model);

        return BackupScheduleResource::collection($filters->paginate(
            DatabaseBackupSchedule::query()
                ->withoutGlobalScope('owned_by_organization')
                ->where('server_id', (string) $model->getKey())
                ->with(['destination' => fn ($query) => $query->withoutGlobalScope('owned_by_organization')]),
            $request,
        ));
    }

    public function storeSchedule(string $server, SaveBackupScheduleRequest $request): JsonResponse
    {
        $model = $this->resolveServer($server);
        $this->authorize('manageDatabases', [$model, $request->engine()]);

        return BackupScheduleResource::make($this->schedules->create($model, $this->scheduleAttributes($model, $request)))
            ->response()
            ->setStatusCode(201);
    }

    public function updateSchedule(string $schedule, SaveBackupScheduleRequest $request): BackupScheduleResource
    {
        $model = $this->resolveSchedule($schedule);
        $this->authorize('manageDatabases', [$model->server, $request->engine()]);

        return BackupScheduleResource::make(
            $this->schedules->update($model, $this->scheduleAttributes($model->server, $request)),
        );
    }

    public function destroySchedule(string $schedule): JsonResponse
    {
        $model = $this->resolveSchedule($schedule);
        // Not manageDatabases: a schedule must stay removable after its engine is gone.
        $this->authorize('update', $model->server);
        $this->schedules->delete($model);

        return response()->json(status: 204);
    }

    /**
     * @return array<string, mixed>
     */
    private function scheduleAttributes(Server $server, SaveBackupScheduleRequest $request): array
    {
        return [
            'engine' => $request->engine(),
            'database' => (string) $request->validated('database'),
            'backup_destination_id' => (string) $this->destinationFor($server, (string) $request->validated('destinationId'))->getKey(),
            'cron_expression' => (string) $request->validated('cronExpression'),
            'keep_last' => (int) $request->validated('keepLast'),
            'enabled' => (bool) $request->validated('enabled', true),
        ];
    }

    private function destinationFor(Server $server, string $id): BackupDestination
    {
        return BackupDestination::query()
            ->withoutGlobalScope('owned_by_organization')
            ->where('organization_id', (string) $server->organization_id)
            ->find($id)
            ?? throw ValidationException::withMessages(['destinationId' => ['Choose a storage from this organization.']]);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<DatabaseBackup>
     */
    private function backups(): \Illuminate\Database\Eloquent\Builder
    {
        return DatabaseBackup::query()
            ->withoutGlobalScope('owned_by_organization')
            ->with(['destination' => fn ($query) => $query->withoutGlobalScope('owned_by_organization')]);
    }

    private function resolveServer(string $id): Server
    {
        return Server::query()->withoutGlobalScope('owned_by_organization')->findOrFail($id);
    }

    private function resolveSchedule(string $id): DatabaseBackupSchedule
    {
        return DatabaseBackupSchedule::query()
            ->withoutGlobalScope('owned_by_organization')
            ->with(['server' => fn ($query) => $query->withoutGlobalScope('owned_by_organization')])
            ->findOrFail($id);
    }
}
