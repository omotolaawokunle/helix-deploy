<?php

declare(strict_types=1);

namespace App\Modules\Databases\Jobs;

use App\Modules\Databases\Enums\DatabaseTaskStatus;
use App\Modules\Databases\Exceptions\DatabaseBusyException;
use App\Modules\Databases\Models\DatabaseBackup;
use App\Modules\Databases\Models\DatabaseBackupSchedule;
use App\Modules\Databases\Models\DatabaseOperation;
use App\Modules\Databases\Services\BackupScheduleService;
use App\Modules\Databases\Services\DatabaseTaskService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class DispatchDueBackupsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(DatabaseTaskService $tasks, BackupScheduleService $schedules): void
    {
        $this->failStuckTasks($tasks);

        DatabaseBackupSchedule::query()
            ->withoutGlobalScope('owned_by_organization')
            ->with([
                'server' => fn ($query) => $query->withoutGlobalScope('owned_by_organization'),
                'destination' => fn ($query) => $query->withoutGlobalScope('owned_by_organization'),
            ])
            ->where('enabled', true)
            ->where('next_run_at', '<=', now())
            ->get()
            ->each(function (DatabaseBackupSchedule $schedule) use ($tasks, $schedules): void {
                // Conditional on the time we read, so two schedulers cannot both run it.
                $claimed = DatabaseBackupSchedule::query()
                    ->withoutGlobalScope('owned_by_organization')
                    ->whereKey($schedule->getKey())
                    ->where('next_run_at', $schedule->next_run_at)
                    ->update(['next_run_at' => $schedules->nextRun($schedule->cron_expression)]) === 1;

                if (! $claimed || $schedule->server === null || $schedule->destination === null) {
                    return;
                }

                try {
                    $tasks->queueBackup(
                        $schedule->server,
                        $schedule->engine,
                        $schedule->database,
                        $schedule->destination,
                        $schedule,
                    );
                } catch (DatabaseBusyException) {
                    Log::info('Scheduled backup skipped: the database is busy.', ['scheduleId' => $schedule->getKey()]);
                } catch (Throwable $exception) {
                    Log::error('Scheduled backup could not be queued.', [
                        'scheduleId' => $schedule->getKey(),
                        'message' => $exception->getMessage(),
                    ]);
                }
            });
    }

    /**
     * A task whose worker died would block its database for good, and a backup nobody
     * runs must be reported rather than wait silently.
     */
    private function failStuckTasks(DatabaseTaskService $tasks): void
    {
        $limit = RunDatabaseBackupJob::minutes() + 15;

        foreach ([DatabaseOperation::class, DatabaseBackup::class] as $model) {
            $model::query()
                ->withoutGlobalScope('owned_by_organization')
                ->where('status', DatabaseTaskStatus::RUNNING->value)
                ->where('started_at', '<', now()->subMinutes($limit))
                ->get()
                ->each(fn ($task) => $tasks->fail($task, 'Timed out: the worker running it stopped.'));

            $model::query()
                ->withoutGlobalScope('owned_by_organization')
                ->where('status', DatabaseTaskStatus::PENDING->value)
                ->where('created_at', '<', now()->subMinutes($limit * 2))
                ->get()
                ->each(fn ($task) => $tasks->fail($task, 'Never started. Check that the worker for the "backups" queue is running.'));
        }
    }
}
