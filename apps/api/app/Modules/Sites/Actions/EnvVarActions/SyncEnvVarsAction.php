<?php

declare(strict_types=1);

namespace App\Modules\Sites\Actions\EnvVarActions;

use App\Modules\Organizations\Models\Organization;
use App\Modules\Servers\Models\Server;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Services\EnvFileManager;
use App\Packages\Connections\ServerConnectionManager;
use App\Packages\SSH\Contracts\SSHConnectionInterface;

class SyncEnvVarsAction
{
    public function __construct(
        private readonly EnvFileManager $envFileManager,
        private readonly ServerConnectionManager $connections,
    ) {
    }

    public function execute(Site $site, Organization $org): void
    {
        $server = $site->server;
        abort_if($server === null, 404);

        $this->withConnection($server, function (SSHConnectionInterface $connection) use ($site, $org): void {
            $this->envFileManager->sync($site, $org, $connection);
        });
    }

    private function withConnection(Server $server, callable $callback): void
    {
        $connection = $this->connections->connect($server)->connect();

        try {
            $callback($connection);
        } finally {
            $connection->disconnect();
        }
    }
}
