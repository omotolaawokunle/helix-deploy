<?php

declare(strict_types=1);

namespace App\Modules\Servers\Jobs;

use App\Packages\Agent\AgentGateway;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Closes the session of an agent whose key was removed. The key must be gone first, or the
 * agent could connect again.
 */
class DisconnectAgentJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 10;

    public function __construct(
        public readonly string $agentId,
    ) {
        $this->onQueue('monitoring');
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [5, 15, 60, 300];
    }

    public function handle(AgentGateway $gateway): void
    {
        $gateway->disconnect($this->agentId);
    }
}
