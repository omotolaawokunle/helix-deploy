<?php

declare(strict_types=1);

namespace App\Modules\Commands\Jobs;

use App\Modules\Commands\Enums\CommandStatus;
use App\Modules\Commands\Events\CommandCompleted;
use App\Modules\Commands\Models\Command;
use App\Modules\Commands\Services\CommandService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class RunCommandJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 600;

    public int $tries = 1;

    public function __construct(
        public readonly string $commandId,
    ) {
        $this->onQueue('commands');
    }

    public function handle(CommandService $commandService): void
    {
        $command = Command::query()
            ->withoutGlobalScope('owned_by_organization')
            ->whereKey($this->commandId)
            ->first();

        if ($command === null) {
            return;
        }

        $commandService->execute($command);
    }

    /**
     * Covers failures execute() cannot catch itself (the worker killing the job on
     * timeout, memory exhaustion), which would otherwise leave the command RUNNING.
     */
    public function failed(Throwable $exception): void
    {
        $command = Command::query()
            ->withoutGlobalScope('owned_by_organization')
            ->whereKey($this->commandId)
            ->whereIn('status', [CommandStatus::PENDING->value, CommandStatus::RUNNING->value])
            ->first();

        if ($command === null) {
            return;
        }

        $command->forceFill([
            'status' => CommandStatus::FAILED,
            'finished_at' => now(),
            'output' => trim(($command->output ?? '')."\nCommand job failed: ".$exception->getMessage()),
        ])->save();

        event(new CommandCompleted($command->refresh()));
    }
}
