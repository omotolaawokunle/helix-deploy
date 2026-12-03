<?php

declare(strict_types=1);

namespace App\Modules\Servers\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

class ServerDeletionFailed implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(
        public readonly string $serverId,
        public readonly string $organizationId,
        public readonly string $hostname,
        public readonly string $reason,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('organizations.'.$this->organizationId)];
    }

    public function broadcastAs(): string
    {
        return 'server.deletion_failed';
    }

    /**
     * @return array<string, string>
     */
    public function broadcastWith(): array
    {
        return [
            'serverId' => $this->serverId,
            'hostname' => $this->hostname,
            'reason' => $this->reason,
        ];
    }
}
