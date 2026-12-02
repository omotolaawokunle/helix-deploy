<?php

declare(strict_types=1);

namespace App\Modules\Servers\Actions;

use App\Models\Organization as VaultOrganization;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Credentials\CredentialVault;
use App\Modules\Servers\Enums\ConnectionType;
use App\Modules\Servers\Models\Server;
use App\Modules\Servers\Models\ServerAgent;
use Illuminate\Support\Facades\DB;

/**
 * Deletes the SSH key of a server that uses the agent. After that it cannot go back to SSH.
 */
class DeleteServerSshKeyAction
{
    public function __construct(private readonly CredentialVault $credentialVault) {}

    public function execute(Server $server): void
    {
        DB::transaction(function () use ($server): void {
            // Revoking the agent takes this lock too. It may have just gone back to SSH.
            $agent = ServerAgent::query()->whereKey($server->getKey())->lockForUpdate()->first();
            $server->refresh();
            abort_unless(
                $server->connection_type === ConnectionType::AGENT && $agent?->isEnrolled() === true,
                409,
                'This server still needs its SSH key. Install the agent first.',
            );

            $credentialId = $server->credential_id;
            if ($credentialId === null) {
                return;
            }

            $server->forceFill(['credential_id' => null, 'fingerprint' => null])->save();
            $this->credentialVault->delete(
                (string) $credentialId,
                VaultOrganization::query()->findOrFail($server->organization_id),
            );

            AuditLog::record(
                operation: 'server.ssh_key_deleted',
                resource: $server,
                beforeState: ['credentialId' => (string) $credentialId],
                afterState: ['credentialId' => null],
            );
        });
    }
}
