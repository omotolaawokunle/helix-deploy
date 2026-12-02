<?php

declare(strict_types=1);

namespace App\Modules\Databases\Jobs;

use App\Modules\Databases\Concerns\ActsForRequester;
use App\Modules\Databases\Contracts\BackupStorageInterface;
use App\Modules\Databases\Enums\DatabaseTaskStatus;
use App\Modules\Databases\Exceptions\BackupStorageException;
use App\Modules\Databases\Models\BackupDestination;
use App\Modules\Databases\Models\DatabaseBackup;
use App\Modules\Databases\Services\DatabaseScriptRunner;
use App\Modules\Databases\Services\DatabaseTaskService;
use App\Modules\Servers\Models\Server;
use App\Packages\DatabaseAdmin\DatabaseScripts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class RunDatabaseBackupJob implements ShouldQueue
{
    use ActsForRequester;
    use Queueable;

    public int $timeout;

    public int $tries = 1;

    public function __construct(
        public readonly string $backupId,
    ) {
        $this->onQueue('backups');
        $this->timeout = self::minutes() * 60 + 300;
    }

    public static function minutes(): int
    {
        return max(1, (int) config('helixdeploy.backup_timeout_minutes', 60));
    }

    public function handle(
        DatabaseTaskService $tasks,
        DatabaseScriptRunner $runner,
        BackupStorageInterface $storage,
    ): void {
        $backup = $this->backup();

        if ($backup === null || ! $tasks->start($backup)) {
            return;
        }

        $this->actFor($backup->triggered_by);

        try {
            $server = Server::query()->withoutGlobalScope('owned_by_organization')->find($backup->server_id)
                ?? throw new RuntimeException('The server no longer exists.');
            $destination = BackupDestination::query()->withoutGlobalScope('owned_by_organization')
                ->findOrFail($backup->backup_destination_id);

            $seconds = self::minutes() * 60;
            $url = $storage->uploadUrl($destination, $backup->object_key, $seconds + 600);
            $output = $runner->run(
                $server,
                DatabaseScripts::backup($backup->engine, $backup->database, $url),
                $seconds,
                [$url],
            );

            if (preg_match('/^HELIX_BACKUP (\d+) ([0-9a-f]{64}) (\d+)$/m', $output, $matches) !== 1) {
                throw new RuntimeException('The server did not report a finished backup.');
            }

            // Do not take the server's word for it: only an object of the right size in
            // the bucket is a backup.
            $stored = $storage->size($destination, $backup->object_key);

            if ($stored !== (int) $matches[1]) {
                throw new RuntimeException("The uploaded file is {$stored} bytes, but the backup is {$matches[1]} bytes.");
            }

            $tasks->succeed($backup, [
                'size_bytes' => (int) $matches[1],
                'checksum' => $matches[2],
                'database_size_bytes' => (int) $matches[3],
            ]);
        } catch (Throwable $exception) {
            $tasks->fail($backup, $exception->getMessage());

            return;
        }

        $this->prune($backup, $storage);
    }

    public function failed(Throwable $exception): void
    {
        $backup = $this->backup();

        if ($backup !== null) {
            app(DatabaseTaskService::class)->fail($backup, 'The backup job stopped unexpectedly.');
        }
    }

    /**
     * Only after a new backup succeeded, so a run of failures never eats the good ones.
     */
    private function prune(DatabaseBackup $backup, BackupStorageInterface $storage): void
    {
        $schedule = $backup->schedule()->withoutGlobalScope('owned_by_organization')->first();

        if ($schedule === null) {
            return;
        }

        $expired = DatabaseBackup::query()
            ->withoutGlobalScope('owned_by_organization')
            ->with(['destination' => fn ($query) => $query->withoutGlobalScope('owned_by_organization')])
            ->where('schedule_id', $schedule->getKey())
            ->where('status', DatabaseTaskStatus::SUCCEEDED->value)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->slice($schedule->keep_last);

        foreach ($expired as $old) {
            try {
                $storage->delete($old->destination, $old->object_key);
                $old->delete();
            } catch (BackupStorageException $exception) {
                // Kept in the list, and tried again after the next backup.
                Log::warning('Could not delete an expired database backup.', [
                    'backupId' => $old->getKey(),
                    'message' => $exception->getMessage(),
                ]);
            }
        }
    }

    private function backup(): ?DatabaseBackup
    {
        return DatabaseBackup::query()->withoutGlobalScope('owned_by_organization')->find($this->backupId);
    }
}
