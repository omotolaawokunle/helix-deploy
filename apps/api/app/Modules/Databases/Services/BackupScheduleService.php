<?php

declare(strict_types=1);

namespace App\Modules\Databases\Services;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Databases\Models\DatabaseBackupSchedule;
use App\Modules\Servers\Models\Server;
use Carbon\CarbonImmutable;
use Cron\CronExpression;

final class BackupScheduleService
{
    /**
     * Valid, and never more often than once an hour.
     */
    public static function isAllowed(string $expression): bool
    {
        if (! CronExpression::isValidExpression($expression)) {
            return false;
        }

        $runs = (new CronExpression($expression))->getMultipleRunDates(25, 'now', false, false, 'UTC');

        foreach (array_slice($runs, 1) as $index => $run) {
            if ($run->getTimestamp() - $runs[$index]->getTimestamp() < 3600) {
                return false;
            }
        }

        return count($runs) === 25;
    }

    public function nextRun(string $expression): CarbonImmutable
    {
        return CarbonImmutable::instance((new CronExpression($expression))->getNextRunDate('now', 0, false, 'UTC'));
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function create(Server $server, array $attributes): DatabaseBackupSchedule
    {
        $schedule = DatabaseBackupSchedule::query()->create([
            ...$attributes,
            'organization_id' => (string) $server->organization_id,
            'server_id' => (string) $server->getKey(),
            'next_run_at' => $this->nextRun($attributes['cron_expression']),
        ]);

        AuditLog::record(operation: 'backup_schedule.created', resource: $schedule, afterState: $this->auditState($schedule));

        return $schedule;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function update(DatabaseBackupSchedule $schedule, array $attributes): DatabaseBackupSchedule
    {
        $before = $this->auditState($schedule);
        $schedule->fill([...$attributes, 'next_run_at' => $this->nextRun($attributes['cron_expression'])])->save();

        AuditLog::record(
            operation: 'backup_schedule.updated',
            resource: $schedule,
            beforeState: $before,
            afterState: $this->auditState($schedule),
        );

        return $schedule;
    }

    public function delete(DatabaseBackupSchedule $schedule): void
    {
        AuditLog::record(operation: 'backup_schedule.deleted', resource: $schedule, beforeState: $this->auditState($schedule));
        $schedule->delete();
    }

    /**
     * @return array<string, mixed>
     */
    private function auditState(DatabaseBackupSchedule $schedule): array
    {
        return [
            'serverId' => $schedule->server_id,
            'engine' => $schedule->engine->value,
            'database' => $schedule->database,
            'destinationId' => $schedule->backup_destination_id,
            'cronExpression' => $schedule->cron_expression,
            'keepLast' => $schedule->keep_last,
            'enabled' => $schedule->enabled,
        ];
    }
}
