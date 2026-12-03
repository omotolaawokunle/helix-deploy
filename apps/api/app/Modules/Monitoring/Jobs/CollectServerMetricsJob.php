<?php

declare(strict_types=1);

namespace App\Modules\Monitoring\Jobs;

use App\Modules\Credentials\RoutineCredentialUse;
use App\Modules\Deployments\Enums\DeploymentStatus;
use App\Modules\Deployments\Models\Deployment;
use App\Modules\Monitoring\Contracts\ServerMetricsCollectorInterface;
use App\Modules\Monitoring\Events\ServerMetricsUpdated;
use App\Modules\Servers\Enums\ServerStatus;
use App\Modules\Servers\Models\Server;
use App\Packages\Connections\ServerConnectionManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class CollectServerMetricsJob implements ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        $this->onQueue('monitoring');
    }

    public function handle(
        ServerConnectionManager $connections,
        ServerMetricsCollectorInterface $collector,
    ): void {
        Server::query()
            ->withoutGlobalScope('owned_by_organization')
            ->where('status', ServerStatus::ACTIVE->value)
            ->chunkById(50, function ($servers) use ($connections, $collector): void {
                foreach ($servers as $server) {
                    if ($this->hasRunningDeployment((string) $server->getKey())) {
                        continue;
                    }

                    RoutineCredentialUse::during(fn () => $this->collectForServer($server, $connections, $collector));
                }
            }, 'id');
    }

    private function collectForServer(
        Server $server,
        ServerConnectionManager $connections,
        ServerMetricsCollectorInterface $collector,
    ): void {
        try {
            $connection = $connections->connect($server)->connect();
            $metrics = $collector->collect($server, $connection);

            if ($metrics !== null) {
                $server->forceFill(['health_status' => $metrics])->save();
                event(new ServerMetricsUpdated($server->refresh()));
            }
        } catch (Throwable) {
            return;
        } finally {
            if (isset($connection)) {
                $connection->disconnect();
            }
        }
    }

    private function hasRunningDeployment(string $serverId): bool
    {
        return Deployment::query()
            ->withoutGlobalScope('owned_by_organization')
            ->where('status', DeploymentStatus::RUNNING->value)
            ->whereHas('site', fn ($query) => $query->where('server_id', $serverId))
            ->exists();
    }
}
