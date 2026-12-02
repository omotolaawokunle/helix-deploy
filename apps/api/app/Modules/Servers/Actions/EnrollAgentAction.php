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
use Illuminate\Support\Str;

/**
 * Connects an agent to the server that its token is for. From then on, HelixDeploy uses the
 * agent for that server.
 */
class EnrollAgentAction
{
    /** The agent starts after it has the answer. */
    private const VERIFY_AFTER_SECONDS = 10;

    /**
     * @param  string  $publicKey  In base64. The caller has checked that the agent has the private key.
     * @param  array{version: string, hostname: string|null, arch: string|null}  $details
     */
    public function execute(string $token, string $publicKey, array $details): ServerAgent
    {
        return DB::transaction(function () use ($token, $publicKey, $details): ServerAgent {
            $agent = ServerAgent::query()->where('token_hash', hash('sha256', $token))->lockForUpdate()->first();
            abort_if($agent === null || $agent->token_expires_at?->isFuture() !== true, 401, 'This token is unknown or has expired.');

            if ($agent->token_used_at !== null) {
                abort_unless($agent->public_key === $publicKey, 409, 'This token was already used.');

                return $agent; // The agent did not get the answer the first time.
            }

            $server = Server::query()->withoutGlobalScope('owned_by_organization')->findOrFail($agent->server_id);
            $previousId = $agent->agent_id;
            $beforeState = ['connectionType' => $server->connection_type->value, 'agentId' => $previousId];

            $agent->forceFill([
                'agent_id' => (string) Str::uuid(),
                'public_key' => $publicKey,
                'version' => $details['version'],
                'hostname' => $details['hostname'],
                'arch' => $details['arch'],
                'enrolled_at' => now(),
                'token_used_at' => now(),
            ])->save();
            $server->forceFill([
                'connection_type' => ConnectionType::AGENT,
                'status' => ServerStatus::CONNECTING,
            ])->save();

            AuditLog::record(
                operation: 'server.agent_enrolled',
                resource: $server,
                beforeState: $beforeState,
                afterState: [
                    'connectionType' => ConnectionType::AGENT->value,
                    'agentId' => $agent->agent_id,
                    'hostname' => $agent->hostname,
                    'version' => $agent->version,
                ],
            );

            if ($previousId !== null) {
                DisconnectAgentJob::dispatch($previousId)->afterCommit();
            }
            VerifyServerConnectionJob::dispatch((string) $server->getKey())
                ->delay(now()->addSeconds(self::VERIFY_AFTER_SECONDS))
                ->afterCommit();

            return $agent;
        });
    }
}
