<?php

declare(strict_types=1);

namespace App\Modules\Databases\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Tells open Databases tabs to reload; carries no data of its own.
 */
final class ServerDatabasesChanged implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(
        public readonly string $serverId,
    ) {
    }

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('server.'.$this->serverId.'.databases')];
    }

    public function broadcastAs(): string
    {
        return 'server.databases.changed';
    }

    /**
     * @return array<string, string>
     */
    public function broadcastWith(): array
    {
        return ['serverId' => $this->serverId];
    }
}
