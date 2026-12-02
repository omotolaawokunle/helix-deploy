<?php

declare(strict_types=1);

namespace App\Packages\Connections;

use App\Modules\Credentials\CredentialVault;
use App\Modules\Servers\Enums\ConnectionType;
use App\Modules\Servers\Models\Server;
use App\Packages\SSH\Contracts\SSHConnectionInterface;
use App\Packages\SSH\SSHManager;

/**
 * Opens connections to servers, whatever their connection type. Use this rather than a
 * transport such as SSHManager, so callers do not need to know how a server is reached.
 */
class ServerConnectionManager
{
    public function __construct(
        private readonly SSHManager $sshManager,
        private readonly CredentialVault $credentialVault,
    ) {
    }

    /**
     * The connection is not open yet; call connect() on it first.
     */
    public function connect(Server $server): SSHConnectionInterface
    {
        return match ($server->connection_type) {
            ConnectionType::SSH => $this->sshManager->connect($server, $this->credentialVault),
        };
    }

    /**
     * Opens the connection and checks that the server runs commands.
     */
    public function connectAndVerify(Server $server): SSHConnectionInterface
    {
        return match ($server->connection_type) {
            ConnectionType::SSH => $this->sshManager->connectAndVerify($server, $this->credentialVault),
        };
    }
}
