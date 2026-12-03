<?php

declare(strict_types=1);

namespace App\Modules\Servers\Actions;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Servers\Enums\ConnectionType;
use App\Modules\Servers\Enums\ServerStatus;
use App\Modules\Servers\Jobs\DisconnectAgentJob;
use App\Modules\Servers\Jobs\VerifyServerConnectionJob;
use App\Modules\Servers\Models\Server;
use App\Modules\Servers\Models\ServerAgent;
use Illuminate\Support\Facades\DB;

/**
 * Stops trusting the agent on a server, and any install command that was not used yet. The
 * server goes back to SSH if it still has a key.
 */
class RevokeAgentAction
{
    public function execute(Server $server): void
    {
        DB::transaction(function () use ($server): void {
            $agent = ServerAgent::query()->whereKey($server->getKey())->lockForUpdate()->first();
            if ($agent === null) {
                return;
            }

            // The lock is also held while an agent enrols, so this is the current state.
            $server->refresh();
            $agentId = $agent->agent_id;
            $beforeState = ['connectionType' => $server->connection_type->value, 'agentId' => $agentId];
            $agent->delete();
            $server->unsetRelation('agent');

            if ($server->connection_type === ConnectionType::AGENT) {
                $useSsh = $server->credential_id !== null;
                $server->forceFill([
                    'connection_type' => $useSsh ? ConnectionType::SSH : ConnectionType::AGENT,
                    'status' => $useSsh ? ServerStatus::CONNECTING : ServerStatus::DISCONNECTED,
                ])->save();

                if ($useSsh) {
                    VerifyServerConnectionJob::dispatch((string) $server->getKey())->afterCommit();
                }
            }

            AuditLog::record(
                operation: 'server.agent_revoked',
                resource: $server,
                beforeState: $beforeState,
                afterState: ['connectionType' => $server->connection_type->value, 'agentId' => null],
            );

            if ($agentId !== null) {
                DisconnectAgentJob::dispatch($agentId)->afterCommit();
            }
        });
    }
}
