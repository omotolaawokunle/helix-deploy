<?php

declare(strict_types=1);

namespace App\Modules\Servers\Actions;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Servers\DTOs\AgentInstallation;
use App\Modules\Servers\Models\Server;
use App\Modules\Servers\Models\ServerAgent;
use App\Modules\Servers\Support\AgentPanelUrl;
use App\Packages\Agent\AgentGateway;
use Illuminate\Support\Facades\DB;

/**
 * Creates the command that installs the agent on a server. The server keeps its current
 * connection until the command has run. An earlier command stops working.
 */
class CreateAgentInstallationAction
{
    private const VALID_MINUTES = 30;

    public function __construct(
        private readonly AgentGateway $gateway,
        private readonly AgentPanelUrl $panelUrl,
    ) {}

    /**
     * @param  bool  $allowRoot  Whether the agent may run commands as root, which provisioning needs.
     */
    public function execute(Server $server, bool $allowRoot): AgentInstallation
    {
        abort_unless($this->gateway->isConfigured(), 422, 'Agents are not set up on this panel. Set HELIX_GATEWAY_SECRET and start the gateway.');
        abort_unless($this->panelUrl->isSecure(), 422, 'Agents need a panel address that starts with https://. Set APP_URL or HELIX_PANEL_URL.');

        $token = bin2hex(random_bytes(32));
        $expiresAt = now()->addMinutes(self::VALID_MINUTES);

        DB::transaction(function () use ($server, $token, $expiresAt, $allowRoot): void {
            $agent = ServerAgent::query()->whereKey($server->getKey())->lockForUpdate()->first()
                ?? (new ServerAgent)->forceFill(['server_id' => (string) $server->getKey()]);
            $agent->forceFill([
                'token_hash' => hash('sha256', $token),
                'token_expires_at' => $expiresAt,
                'token_used_at' => null,
            ])->save();

            AuditLog::record(
                operation: 'server.agent_installation_created',
                resource: $server,
                afterState: ['expiresAt' => $expiresAt->toIso8601String(), 'allowRoot' => $allowRoot],
            );
        });

        return new AgentInstallation($this->command($server, $token, $allowRoot), $expiresAt);
    }

    private function command(Server $server, string $token, bool $allowRoot): string
    {
        $users = array_unique([(string) $server->ssh_user, ...($allowRoot ? ['deploy', 'root'] : [])]);
        $variables = 'HELIX_TOKEN='.$token;

        // Without HELIX_USERS the agent allows "deploy", or what the owner has configured.
        if ($users !== ['deploy']) {
            $variables .= ' HELIX_USERS='.escapeshellarg(implode(',', $users));
        }

        return sprintf('curl -fsSL %s | sudo %s sh', escapeshellarg($this->panelUrl->origin().'/agent/install.sh'), $variables);
    }
}
