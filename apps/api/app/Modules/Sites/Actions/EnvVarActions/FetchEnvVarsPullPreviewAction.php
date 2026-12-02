<?php

declare(strict_types=1);

namespace App\Modules\Sites\Actions\EnvVarActions;

use App\Modules\Organizations\Models\Organization;
use App\Modules\Servers\Models\Server;
use App\Modules\Sites\DTOs\EnvVarsPullDiff;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Services\EnvFileManager;
use App\Modules\Sites\Services\EnvVarsPullComparer;
use App\Packages\Connections\ServerConnectionManager;
use App\Packages\SSH\Contracts\SSHConnectionInterface;

final class FetchEnvVarsPullPreviewAction
{
    public function __construct(
        private readonly EnvFileManager $envFileManager,
        private readonly EnvVarsPullComparer $envVarsPullComparer,
        private readonly ServerConnectionManager $connections,
    ) {
    }

    public function execute(Site $site, Organization $org): EnvVarsPullDiff
    {
        $server = $site->server;
        abort_if($server === null, 404);

        return $this->withConnection($server, function (SSHConnectionInterface $connection) use ($site, $org): EnvVarsPullDiff {
            $content = $this->envFileManager->read($site, $connection);

            return $this->envVarsPullComparer->compare($site, $org, $content);
        });
    }

    private function withConnection(Server $server, callable $callback): EnvVarsPullDiff
    {
        $connection = $this->connections->connect($server)->connect();

        try {
            return $callback($connection);
        } finally {
            $connection->disconnect();
        }
    }
}
