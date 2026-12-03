<?php

declare(strict_types=1);

namespace App\Packages\Connections;

use App\Modules\Credentials\CredentialVault;
use App\Modules\Servers\Enums\ConnectionType;
use App\Modules\Servers\Models\Server;
use App\Packages\Agent\AgentConnection;
use App\Packages\Agent\AgentGateway;
use App\Packages\Agent\Exceptions\AgentConnectionException;
use App\Packages\SSH\Contracts\SSHConnectionInterface;
use App\Packages\SSH\SSHManager;

/**
 * Opens connections to servers, whatever their connection type. Use this rather than a
 * transport such as SSHManager, so callers do not need to know how a server is reached.
 */
class ServerConnectionManager
{
    /** Long enough for the agent to come back after an update or a restart of the gateway. */
    private const AGENT_PATIENCE_SECONDS = 300;

    private const AGENT_PATIENCE_IN_REQUEST_SECONDS = 10;

    public function __construct(
        private readonly SSHManager $sshManager,
        private readonly CredentialVault $credentialVault,
        private readonly AgentGateway $agentGateway,
    ) {
    }

    /**
     * The connection is not open yet; call connect() on it first.
     */
    public function connect(Server $server): SSHConnectionInterface
    {
        return match ($server->connection_type) {
            ConnectionType::SSH => $this->sshManager->connect($server, $this->credentialVault),
            ConnectionType::AGENT => $this->agentConnection($server, (string) $server->ssh_user),
        };
    }

    /**
     * Opens the connection and checks that the server runs commands.
     *
     * @param bool $asRoot Whether commands need root. With SSH, the server's user has to be
     *                     root for that. The agent can do it if its configuration allows it.
     */
    public function connectAndVerify(Server $server, bool $asRoot = false): SSHConnectionInterface
    {
        if ($server->connection_type === ConnectionType::SSH) {
            return $this->sshManager->connectAndVerify($server, $this->credentialVault);
        }

        $connection = $this->agentConnection($server, $asRoot ? 'root' : (string) $server->ssh_user)->connect();
        $connection->run('echo "_helix_ok_"')->throw();

        return $connection;
    }

    private function agentConnection(Server $server, string $user): AgentConnection
    {
        $agent = $server->agent;
        if ($agent === null || ! $agent->isEnrolled()) {
            throw new AgentConnectionException('The agent is not installed on this server yet.');
        }

        return new AgentConnection(
            gateway: $this->agentGateway,
            agent: $agent,
            user: $user,
            patienceSeconds: app()->runningInConsole()
                ? self::AGENT_PATIENCE_SECONDS
                : self::AGENT_PATIENCE_IN_REQUEST_SECONDS,
        );
    }
}
