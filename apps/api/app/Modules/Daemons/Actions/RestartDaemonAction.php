<?php

declare(strict_types=1);

namespace App\Modules\Daemons\Actions;

use App\Modules\Daemons\Models\SupervisorProcess;
use App\Modules\Daemons\Services\SupervisorService;
use App\Packages\Connections\ServerConnectionManager;

class RestartDaemonAction
{
    public function __construct(
        private readonly SupervisorService $supervisorService,
        private readonly ServerConnectionManager $connections,
    ) {
    }

    public function execute(string $daemonId): SupervisorProcess
    {
        $daemon = $this->resolveDaemon($daemonId);
        $server = $daemon->server;
        abort_if($server === null, 404);

        $connection = $this->connections->connect($server)->connect();

        try {
            return $this->supervisorService->restart($daemon, $connection);
        } finally {
            $connection->disconnect();
        }
    }

    private function resolveDaemon(string $daemonId): SupervisorProcess
    {
        return SupervisorProcess::query()
            ->withoutGlobalScope('owned_by_organization')
            ->whereKey($daemonId)
            ->firstOrFail();
    }
}
