<?php

declare(strict_types=1);

namespace App\Modules\Sites\Services;

use App\Modules\Servers\Models\Server;
use App\Modules\Sites\Enums\Runtime;
use App\Modules\Sites\Models\Site;
use App\Packages\Connections\ServerConnectionManager;
use App\Packages\Execution\Support\SiteProcess;

/**
 * Stops the process of a deleted Node.js or Go site, if HelixDeploy set it up.
 */
class SiteProcessRemover
{
    public function __construct(
        private readonly ServerConnectionManager $connections,
    ) {}

    public function remove(Server $server, Site $site): void
    {
        $command = match ($site->runtime) {
            Runtime::NODEJS => $this->removePm2Process(new SiteProcess($site)),
            Runtime::GO => $this->removeService(new SiteProcess($site)),
            default => null,
        };

        if ($command === null) {
            return;
        }

        $connection = $this->connections->connect($server)->connect();

        try {
            $connection->run($command)->throw();
        } finally {
            $connection->disconnect();
        }
    }

    private function removePm2Process(SiteProcess $process): string
    {
        return sprintf(
            'if [ -f %s ] && pm2 describe %2$s > /dev/null 2>&1; then pm2 delete %2$s && pm2 save --force; fi',
            escapeshellarg($process->pm2ConfigPath()),
            escapeshellarg($process->name),
        );
    }

    private function removeService(SiteProcess $process): string
    {
        return sprintf(
            'if grep -qsF %s %2$s; then sudo systemctl stop %3$s; sudo systemctl disable %3$s;'
            .' sudo rm -f %2$s %4$s && sudo systemctl daemon-reload; fi',
            escapeshellarg(SiteProcess::MARKER),
            escapeshellarg($process->unitPath()),
            escapeshellarg($process->serviceName()),
            escapeshellarg($process->binaryPath()),
        );
    }
}
