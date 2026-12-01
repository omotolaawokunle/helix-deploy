<?php

declare(strict_types=1);

namespace App\Modules\Commands\Services;

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Commands\Enums\CommandStatus;
use App\Modules\Commands\Events\CommandCompleted;
use App\Modules\Commands\Events\CommandLogLine;
use App\Modules\Commands\Exceptions\CommandCancelledException;
use App\Modules\Commands\Models\Command;
use App\Modules\Credentials\CredentialVault;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Servers\Models\Server;
use App\Modules\Sites\Enums\Runtime;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Services\SiteDeployPathResolver;
use App\Packages\Execution\Support\PhpBinary;
use App\Packages\SSH\Contracts\SSHConnectionInterface;
use App\Packages\SSH\Exceptions\SSHTimeoutException;
use App\Packages\SSH\SSHManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class CommandService
{
    private const DEFAULT_TIMEOUT_SECONDS = 60;

    private const OUTPUT_FLUSH_SIZE = 10;

    public function __construct(
        private readonly DangerousCommandGuard $dangerousCommandGuard,
        private readonly SSHManager $sshManager,
        private readonly CredentialVault $credentialVault,
        private readonly CommandCancellationService $cancellationService,
        private readonly RemoteCommandWrapper $wrapper = new RemoteCommandWrapper(),
        private readonly SiteDeployPathResolver $sitePaths = new SiteDeployPathResolver(),
    ) {}

    public function queue(
        Server $server,
        string $commandText,
        User $actor,
        Organization $org,
        ?int $timeoutSeconds = null,
        ?Site $site = null,
    ): Command {
        $this->dangerousCommandGuard->check($commandText);

        return Command::query()->create([
            'server_id' => (string) $server->getKey(),
            'site_id' => $site !== null ? (string) $site->getKey() : null,
            'organization_id' => (string) $org->getKey(),
            'user_id' => (string) $actor->getKey(),
            'command' => $commandText,
            'status' => CommandStatus::PENDING,
            'timeout_seconds' => $timeoutSeconds ?? self::DEFAULT_TIMEOUT_SECONDS,
            'executed_at' => now(),
        ]);
    }

    public function execute(Command $command): Command
    {
        $command = $command->fresh(['server', 'site']);

        if ($command === null || $command->status !== CommandStatus::PENDING) {
            return $command ?? throw new \RuntimeException('Command not found.');
        }

        if ($this->cancellationService->isRequested((string) $command->getKey())) {
            $command->forceFill([
                'status' => CommandStatus::CANCELLED,
                'finished_at' => now(),
            ])->save();

            event(new CommandCompleted($command->refresh()));

            return $command;
        }

        $server = $command->server;
        abort_if($server === null, 404, 'Command server not found.');

        $command->forceFill([
            'status' => CommandStatus::RUNNING,
            'started_at' => now(),
        ])->save();

        $connection = null;
        /** @var array{pid: int, pgid: int|null}|null $remoteProcess */
        $remoteProcess = null;

        /** @var list<string> */
        $outputBuffer = [];

        $flushOutput = function () use (&$outputBuffer, $command): void {
            if ($outputBuffer === []) {
                return;
            }

            $this->appendOutputChunk($command, $outputBuffer);
            $outputBuffer = [];
        };

        // Everything from connecting onward is inside the try: before, a connection
        // failure escaped with the command still RUNNING, and it stayed that way forever.
        try {
            $connection = $this->sshManager->connect($server, $this->credentialVault)->connect();

            $script = $command->site !== null
                ? $this->wrapper->sitePrelude(
                    currentPath: $this->sitePaths->currentPath($command->site),
                    basePath: $this->sitePaths->deployBase($command->site),
                    phpBinary: $command->site->runtime === Runtime::PHP ? PhpBinary::forSite($command->site) : null,
                ).$command->command
                : $command->command;

            $result = $connection->run(
                $this->wrapper->wrap($script),
                function (string $line) use ($command, &$outputBuffer, $flushOutput, &$remoteProcess): void {
                    $process = $this->wrapper->parseProcessLine($line);

                    if ($process !== null) {
                        $remoteProcess = $process;
                    } elseif (($cleaned = $this->wrapper->cleanLine($line)) !== null) {
                        $outputBuffer[] = $cleaned;

                        if (count($outputBuffer) >= self::OUTPUT_FLUSH_SIZE) {
                            $flushOutput();
                        }

                        event(new CommandLogLine($command, $cleaned));
                    }

                    // Heartbeat lines reach here too, so a silent command still sees a cancel.
                    if ($this->cancellationService->isRequested((string) $command->getKey())) {
                        throw new CommandCancelledException();
                    }
                },
                (int) $command->timeout_seconds,
            );

            $command->forceFill([
                'status' => CommandStatus::COMPLETED,
                'exit_code' => $result->exitCode,
                'finished_at' => now(),
            ])->save();
        } catch (CommandCancelledException) {
            $this->stopRemoteProcess($server, $connection, $remoteProcess);
            $command->forceFill([
                'status' => CommandStatus::CANCELLED,
                'finished_at' => now(),
            ])->save();
        } catch (SSHTimeoutException) {
            $this->stopRemoteProcess($server, $connection, $remoteProcess);
            $outputBuffer[] = sprintf('Command timed out after %d seconds and was stopped.', (int) $command->timeout_seconds);
            $command->forceFill([
                'status' => CommandStatus::FAILED,
                'exit_code' => 124,
                'finished_at' => now(),
            ])->save();
        } catch (Throwable $exception) {
            Log::warning('Command execution failed.', [
                'commandId' => $command->getKey(),
                'serverId' => $server->getKey(),
                'message' => $exception->getMessage(),
            ]);
            $outputBuffer[] = 'Command could not run: '.$exception->getMessage();
            $command->forceFill([
                'status' => CommandStatus::FAILED,
                'finished_at' => now(),
            ])->save();
        } finally {
            $flushOutput();
            $connection?->disconnect();
            $this->cancellationService->clear((string) $command->getKey());
        }

        $command = $command->refresh();

        AuditLog::record(
            operation: 'command.executed',
            resource: $command,
            afterState: [
                'command_text' => $command->command,
                'exit_code' => $command->exit_code,
                'server_id' => (string) $command->server_id,
                'status' => $command->status->value,
            ],
        );

        event(new CommandCompleted($command));

        return $command;
    }

    /**
     * Closing the channel does not signal a non-PTY remote process, so kill its process
     * group over a fresh connection. Best effort: a failure here must not mask the
     * cancel/timeout outcome.
     *
     * @param array{pid: int, pgid: int|null}|null $remoteProcess
     */
    private function stopRemoteProcess(
        Server $server,
        ?SSHConnectionInterface $connection,
        ?array $remoteProcess,
    ): void {
        $connection?->disconnect();

        if ($remoteProcess === null) {
            return;
        }

        try {
            $killer = $this->sshManager->connect($server, $this->credentialVault)->connect();

            try {
                $killer->run($this->wrapper->killCommand($remoteProcess), null, 15);
            } finally {
                $killer->disconnect();
            }
        } catch (Throwable $exception) {
            Log::warning('Could not stop remote command process.', [
                'serverId' => $server->getKey(),
                'pid' => $remoteProcess['pid'],
                'message' => $exception->getMessage(),
            ]);
        }
    }

    public function isWarnCommand(string $command): bool
    {
        return $this->dangerousCommandGuard->warn($command);
    }

    /**
     * @param list<string> $lines
     */
    private function appendOutputChunk(Command $command, array $lines): void
    {
        $chunk = implode("\n", $lines)."\n";
        $quoted = DB::connection()->getPdo()->quote($chunk);

        $command->newQueryWithoutScopes()
            ->whereKey($command->getKey())
            ->update([
                'output' => DB::raw("COALESCE(output, '') || {$quoted}"),
            ]);

        $existing = (string) ($command->output ?? '');
        $command->setAttribute('output', $existing.$chunk);
    }
}
