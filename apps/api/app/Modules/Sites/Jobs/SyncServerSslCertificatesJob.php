<?php

declare(strict_types=1);

namespace App\Modules\Sites\Jobs;

use App\Modules\Servers\Models\Server;
use App\Modules\Shared\Support\FetchGate;
use App\Modules\Sites\Actions\SyncServerSslCertificatesAction;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class SyncServerSslCertificatesJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public int $tries = 2;

    public function __construct(
        public readonly string $serverId,
    ) {
        $this->onQueue('provisioning');
    }

    public function handle(SyncServerSslCertificatesAction $action): void
    {
        try {
            $server = Server::query()
                ->withoutGlobalScope('owned_by_organization')
                ->whereKey($this->serverId)
                ->first();

            if ($server !== null) {
                $action->execute($server);
            }
        } finally {
            FetchGate::leave(self::gateKey($this->serverId));
        }
    }

    public static function gateKey(string $serverId): string
    {
        return 'ssl_sync:'.$serverId;
    }
}
