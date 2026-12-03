<?php

declare(strict_types=1);

namespace App\Modules\Servers\Jobs;

use App\Models\Organization as VaultOrganization;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Commands\Models\Command;
use App\Modules\Credentials\CredentialVault;
use App\Modules\Credentials\Models\Credential;
use App\Modules\CronJobs\Models\CronJob;
use App\Modules\Daemons\Models\SupervisorProcess;
use App\Modules\Monitoring\Models\InfrastructureEvent;
use App\Modules\Servers\Events\ServerDeleted;
use App\Modules\Servers\Events\ServerDeletionFailed;
use App\Modules\Servers\Exceptions\ServerHasSitesException;
use App\Modules\Servers\Models\Server;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

class DeleteServerJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly string $serverId,
        public readonly string $actorId,
    ) {
        $this->onQueue('monitoring');
    }

    public function handle(CredentialVault $credentialVault): void
    {
        $server = Server::query()
            ->withoutGlobalScope('owned_by_organization')
            ->whereKey($this->serverId)
            ->first();

        if ($server === null) {
            return;
        }

        // Someone may have added a site during the grace period.
        ServerHasSitesException::throwIfAny($server);

        $beforeState = [
            'hostname' => $server->hostname,
            'ipAddress' => $server->ip_address,
            'status' => $server->status?->value,
        ];

        $organizationId = (string) $server->organization_id;
        $credentialId = $server->credential_id;
        $agentId = $server->agent?->agent_id;
        $organization = VaultOrganization::query()->find($organizationId);

        $this->deleteRecords($server);

        if ($credentialId !== null && $organization !== null) {
            $credentialVault->delete((string) $credentialId, $organization);
        }

        if ($agentId !== null) {
            DisconnectAgentJob::dispatch($agentId);
        }

        AuditLog::query()->create([
            'organization_id' => (string) $server->organization_id,
            'actor_id' => $this->actorId,
            'operation' => 'server.deleted',
            'resource_type' => Server::class,
            'resource_id' => $this->serverId,
            'before_state' => $beforeState,
            'after_state' => ['deleted' => true],
            'ip_address' => null,
            'user_agent' => null,
            'request_id' => null,
            'created_at' => now(),
        ]);

        event(new ServerDeleted(
            serverId: $this->serverId,
            organizationId: $organizationId,
        ));
    }

    /**
     * The page still waits for the server to disappear, so it has to hear about this.
     */
    public function failed(?Throwable $exception): void
    {
        $server = Server::query()
            ->withoutGlobalScope('owned_by_organization')
            ->whereKey($this->serverId)
            ->first();

        if ($server === null) {
            return;
        }

        AuditLog::query()->create([
            'organization_id' => (string) $server->organization_id,
            'actor_id' => $this->actorId,
            'operation' => 'server.delete_failed',
            'resource_type' => Server::class,
            'resource_id' => $this->serverId,
            'before_state' => null,
            'after_state' => ['error' => $exception?->getMessage()],
            'ip_address' => null,
            'user_agent' => null,
            'request_id' => null,
            'created_at' => now(),
        ]);

        event(new ServerDeletionFailed(
            serverId: $this->serverId,
            organizationId: (string) $server->organization_id,
            hostname: (string) $server->hostname,
            reason: $exception instanceof ServerHasSitesException
                ? $exception->getMessage()
                : 'Something went wrong. The audit log has the details.',
        ));
    }

    /**
     * These belong to the server and would stop the database from deleting it. Nothing
     * changes on the server itself.
     */
    private function deleteRecords(Server $server): void
    {
        DB::transaction(function () use ($server): void {
            foreach ([Command::class, CronJob::class, SupervisorProcess::class, InfrastructureEvent::class] as $model) {
                $model::query()->withoutGlobalScopes()->where('server_id', $this->serverId)->delete();
            }

            $server->delete();

            // Passwords of its databases and the like. The vault deletes the SSH key.
            Credential::query()
                ->withoutGlobalScopes()
                ->where('credentialable_type', $server->getMorphClass())
                ->where('credentialable_id', $this->serverId)
                ->when($server->credential_id, fn ($query, $sshKey) => $query->whereKeyNot($sshKey))
                ->delete();
        });
    }
}
