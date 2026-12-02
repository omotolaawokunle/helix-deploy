<?php

declare(strict_types=1);

namespace App\Modules\Databases\Services;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Databases\Enums\DatabaseOperationType;
use App\Modules\Databases\Enums\DatabaseTaskStatus;
use App\Modules\Databases\Events\DatabaseBackupFailed;
use App\Modules\Databases\Events\ServerDatabasesChanged;
use App\Modules\Databases\Exceptions\DatabaseBusyException;
use App\Modules\Databases\Jobs\RunDatabaseBackupJob;
use App\Modules\Databases\Jobs\RunDatabaseOperationJob;
use App\Modules\Databases\Models\BackupDestination;
use App\Modules\Databases\Models\DatabaseBackup;
use App\Modules\Databases\Models\DatabaseBackupSchedule;
use App\Modules\Databases\Models\DatabaseOperation;
use App\Modules\Servers\Models\Server;
use App\Packages\DatabaseBrowser\Enums\DatabaseEngine;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Queues work on a server's databases, one task per database at a time.
 */
final class DatabaseTaskService
{
    public function queueOperation(
        Server $server,
        DatabaseEngine $engine,
        DatabaseOperationType $type,
        ?string $database,
        ?string $username = null,
        ?DatabaseBackup $backup = null,
        ?string $actorId = null,
    ): DatabaseOperation {
        $operation = $this->whenIdle($server, $engine, $database, fn (): DatabaseOperation => DatabaseOperation::query()->create([
            'organization_id' => (string) $server->organization_id,
            'server_id' => (string) $server->getKey(),
            'database_backup_id' => $backup?->getKey(),
            'engine' => $engine,
            'type' => $type,
            'database' => $database,
            'username' => $username,
            'kept_as' => $type === DatabaseOperationType::RESTORE_OVER
                ? substr((string) $database, 0, 40).'_before_'.now()->format('YmdHis')
                : null,
            'status' => DatabaseTaskStatus::PENDING,
            'triggered_by' => $actorId,
        ]));

        $this->auditOperation($operation, 'requested');
        // A new user should not have to wait behind an hour-long backup.
        RunDatabaseOperationJob::dispatch((string) $operation->getKey())
            ->onQueue($type->isRestore() ? 'backups' : 'provisioning');

        return $operation;
    }

    public function queueBackup(
        Server $server,
        DatabaseEngine $engine,
        string $database,
        BackupDestination $destination,
        ?DatabaseBackupSchedule $schedule = null,
        ?string $actorId = null,
    ): DatabaseBackup {
        $id = (string) Str::uuid();

        $backup = $this->whenIdle($server, $engine, $database, fn (): DatabaseBackup => $this->saved((new DatabaseBackup())->forceFill([
            'id' => $id,
            'organization_id' => (string) $server->organization_id,
            'server_id' => (string) $server->getKey(),
            'server_name' => (string) $server->hostname,
            'backup_destination_id' => (string) $destination->getKey(),
            'schedule_id' => $schedule?->getKey(),
            'engine' => $engine,
            'database' => $database,
            'status' => DatabaseTaskStatus::PENDING,
            'object_key' => $this->objectKey($destination, $server, $engine, $database, $id),
            'triggered_by' => $actorId,
        ])));

        AuditLog::record(operation: 'database_backup.requested', resource: $backup, afterState: [
            'server' => $backup->server_name,
            'engine' => $engine->value,
            'database' => $database,
            'destination' => $destination->name,
            'scheduled' => $schedule !== null,
        ]);
        RunDatabaseBackupJob::dispatch($id);

        return $backup;
    }

    /**
     * Claims the task for this worker; false when it is no longer waiting.
     */
    public function start(DatabaseOperation|DatabaseBackup $task): bool
    {
        $claimed = $task->newQueryWithoutScopes()
            ->whereKey($task->getKey())
            ->where('status', DatabaseTaskStatus::PENDING->value)
            ->update(['status' => DatabaseTaskStatus::RUNNING->value, 'started_at' => now()]) === 1;

        if ($claimed) {
            $task->refresh();
            $this->announce($task);
        }

        return $claimed;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function succeed(DatabaseOperation|DatabaseBackup $task, array $attributes = []): void
    {
        if (! $this->finish($task, DatabaseTaskStatus::SUCCEEDED, $attributes)) {
            return;
        }

        $task instanceof DatabaseOperation
            ? $this->auditOperation($task, 'succeeded')
            : AuditLog::record(operation: 'database_backup.succeeded', resource: $task, afterState: ['sizeBytes' => $task->size_bytes]);
    }

    public function fail(DatabaseOperation|DatabaseBackup $task, string $error): void
    {
        $error = mb_substr(trim($error), 0, 2000);

        if (! $this->finish($task, DatabaseTaskStatus::FAILED, ['error' => $error])) {
            return;
        }

        if ($task instanceof DatabaseOperation) {
            $this->auditOperation($task, 'failed');

            return;
        }

        AuditLog::record(operation: 'database_backup.failed', resource: $task, afterState: ['error' => $error]);
        event(new DatabaseBackupFailed($task));
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function finish(DatabaseOperation|DatabaseBackup $task, DatabaseTaskStatus $status, array $attributes): bool
    {
        // Conditional, so a late worker cannot overturn what the watchdog already reported.
        $finished = $task->newQueryWithoutScopes()
            ->whereKey($task->getKey())
            ->whereIn('status', DatabaseTaskStatus::active())
            ->update([...$attributes, 'status' => $status->value, 'finished_at' => now()]) === 1;

        if ($finished) {
            $task->refresh();
            $this->announce($task);
        }

        return $finished;
    }

    /**
     * @template T
     *
     * @param callable(): T $create
     * @return T
     */
    private function whenIdle(Server $server, DatabaseEngine $engine, ?string $database, callable $create): mixed
    {
        if ($database === null) {
            return $create();
        }

        $name = strtolower($database);

        return Cache::lock("database-task:{$server->getKey()}:{$engine->value}:{$name}", 10)->block(5, function () use ($server, $engine, $database, $create): mixed {
            foreach ([DatabaseOperation::class, DatabaseBackup::class] as $model) {
                $busy = $model::query()
                    ->withoutGlobalScope('owned_by_organization')
                    ->where('server_id', (string) $server->getKey())
                    ->where('engine', $engine->value)
                    ->where('database', $database)
                    ->whereIn('status', DatabaseTaskStatus::active())
                    ->exists();

                if ($busy) {
                    throw new DatabaseBusyException($database);
                }
            }

            return $create();
        });
    }

    private function saved(DatabaseBackup $backup): DatabaseBackup
    {
        $backup->save();

        return $backup;
    }

    private function objectKey(BackupDestination $destination, Server $server, DatabaseEngine $engine, string $database, string $id): string
    {
        return ltrim(implode('/', [
            $destination->prefix,
            Str::slug((string) $server->hostname) ?: 'server',
            $engine->value,
            $database,
            now()->utc()->format('Y-m-d\THis\Z').'-'.substr($id, 0, 8).($engine === DatabaseEngine::MYSQL ? '.sql.gz' : '.dump'),
        ]), '/');
    }

    private function announce(DatabaseOperation|DatabaseBackup $task): void
    {
        if ($task->server_id !== null) {
            rescue(fn () => event(new ServerDatabasesChanged((string) $task->server_id)));
        }
    }

    private function auditOperation(DatabaseOperation $operation, string $outcome): void
    {
        AuditLog::record(
            operation: "database.{$operation->type->value}_{$outcome}",
            resource: $operation,
            afterState: array_filter([
                'serverId' => $operation->server_id,
                'engine' => $operation->engine->value,
                'database' => $operation->database,
                'username' => $operation->username,
                'backupId' => $operation->database_backup_id,
                'keptAs' => $operation->kept_as,
                'error' => $operation->error,
            ], static fn (mixed $value): bool => $value !== null),
        );
    }
}
