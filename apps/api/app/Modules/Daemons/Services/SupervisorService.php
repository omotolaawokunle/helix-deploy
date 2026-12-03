<?php

declare(strict_types=1);

namespace App\Modules\Daemons\Services;

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Daemons\DTOs\CreateDaemonDTO;
use App\Modules\Daemons\Enums\DaemonStatus;
use App\Modules\Daemons\Models\SupervisorProcess;
use App\Modules\Servers\Models\Server;
use App\Packages\SSH\Contracts\SSHConnectionInterface;
use App\Packages\SSH\SSHResult;

class SupervisorService
{
    public function __construct(
        private readonly SupervisorConfigGenerator $configGenerator,
    ) {
    }

    public function create(Server $server, SSHConnectionInterface $ssh, CreateDaemonDTO $dto, User $actor): SupervisorProcess
    {
        $configPath = '/etc/supervisor/conf.d/'.$dto->name.'.conf';

        $daemon = SupervisorProcess::query()->create([
            'server_id' => (string) $server->getKey(),
            'organization_id' => (string) $server->organization_id,
            'name' => $dto->name,
            'command' => $dto->command,
            'directory' => $dto->directory,
            'user' => $dto->user,
            'processes' => $dto->processes,
            'status' => DaemonStatus::STOPPED,
            'config_path' => $configPath,
            'created_by' => (string) $actor->getKey(),
        ]);

        $config = $this->configGenerator->generate($daemon);

        try {
            $this->installConfig($ssh, $config, $configPath, $dto->name);
            $ssh->run('sudo supervisorctl reread && sudo supervisorctl update')->throw();
            // autostart may already have started it; ignore start output and read real status
            $ssh->run($this->supervisorCommand('start', $dto->name));
            $this->syncStatus($daemon, $ssh);
        } catch (\Throwable $e) {
            $daemon->delete();

            throw $e;
        }

        AuditLog::record(
            operation: 'daemon.created',
            resource: $daemon,
            afterState: [
                'server_id' => (string) $server->getKey(),
                'name' => $dto->name,
            ],
        );

        return $daemon->refresh();
    }

    public function restart(SupervisorProcess $daemon, SSHConnectionInterface $ssh): SupervisorProcess
    {
        $ssh->run($this->supervisorCommand('restart', $daemon->name));
        $this->syncStatus($daemon, $ssh);

        AuditLog::record(
            operation: 'daemon.restarted',
            resource: $daemon,
            afterState: ['name' => $daemon->name],
        );

        return $daemon->refresh();
    }

    public function start(SupervisorProcess $daemon, SSHConnectionInterface $ssh): SupervisorProcess
    {
        $ssh->run($this->supervisorCommand('start', $daemon->name));
        $this->syncStatus($daemon, $ssh);

        AuditLog::record(
            operation: 'daemon.started',
            resource: $daemon,
            afterState: ['name' => $daemon->name],
        );

        return $daemon->refresh();
    }

    public function stop(SupervisorProcess $daemon, SSHConnectionInterface $ssh): SupervisorProcess
    {
        $ssh->run($this->supervisorCommand('stop', $daemon->name));
        $this->syncStatus($daemon, $ssh);

        AuditLog::record(
            operation: 'daemon.stopped',
            resource: $daemon,
            afterState: ['name' => $daemon->name],
        );

        return $daemon->refresh();
    }

    public function getLogs(SupervisorProcess $daemon, SSHConnectionInterface $ssh, int $lines = 50): string
    {
        // Everyone may read these files, and the deploy user may not run tail with sudo. sudo
        // is for servers where they are not readable.
        return $ssh->run(sprintf(
            'tail -n %1$d %2$s 2>/dev/null || sudo -n tail -n %1$d %2$s',
            $lines,
            escapeshellarg('/var/log/supervisor/'.$daemon->name.'.log'),
        ))->output();
    }

    public function delete(SupervisorProcess $daemon, SSHConnectionInterface $ssh): void
    {
        $ssh->run($this->supervisorCommand('stop', $daemon->name));
        $configPath = $daemon->config_path ?? '/etc/supervisor/conf.d/'.$daemon->name.'.conf';
        $ssh->run('sudo rm -f '.escapeshellarg($configPath));
        $ssh->run('sudo supervisorctl reread && sudo supervisorctl update')->throw();

        $server = $daemon->server;
        $beforeState = ['name' => $daemon->name, 'server_id' => $daemon->server_id];

        $daemon->delete();

        AuditLog::record(
            operation: 'daemon.deleted',
            resource: $server,
            beforeState: $beforeState,
        );
    }

    public function syncStatus(SupervisorProcess $daemon, SSHConnectionInterface $ssh): SupervisorProcess
    {
        $result = $ssh->run($this->supervisorCommand('status', $daemon->name));
        $daemon->forceFill(['status' => $this->parseStatus($result)])->save();

        return $daemon->refresh();
    }

    private function installConfig(
        SSHConnectionInterface $ssh,
        string $config,
        string $configPath,
        string $name,
    ): void {
        $tmpPath = '/tmp/helix-supervisor-'.$name.'.conf';

        if (! $ssh->upload($config, $tmpPath)) {
            throw new \RuntimeException('Failed to upload supervisor configuration.');
        }

        $ssh->run(sprintf(
            'sudo cp %s %s && rm -f %s',
            escapeshellarg($tmpPath),
            escapeshellarg($configPath),
            escapeshellarg($tmpPath),
        ))->throw();
    }

    private function supervisorCommand(string $action, string $name): string
    {
        $group = escapeshellarg($name.':*');
        $process = escapeshellarg($name);

        return sprintf(
            'sudo supervisorctl %s %s || sudo supervisorctl %s %s',
            $action,
            $group,
            $action,
            $process,
        );
    }

    private function parseStatus(SSHResult $result): DaemonStatus
    {
        $output = $result->stdout."\n".$result->stderr;

        if (str_contains($output, 'RUNNING') || str_contains($output, 'already started')) {
            return DaemonStatus::RUNNING;
        }

        if (
            str_contains($output, 'FATAL')
            || str_contains($output, 'BACKOFF')
            || str_contains($output, 'EXITED')
            || preg_match('/\bERROR\b/', $output) === 1
        ) {
            return DaemonStatus::ERROR;
        }

        return DaemonStatus::STOPPED;
    }
}
