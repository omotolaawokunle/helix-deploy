<?php

declare(strict_types=1);

namespace App\Packages\Agent;

use App\Modules\Servers\Models\ServerAgent;
use App\Packages\Agent\Exceptions\AgentConnectionException;
use App\Packages\SSH\Contracts\SSHConnectionInterface;
use App\Packages\SSH\SSHResult;

/**
 * Runs commands through the agent on a server, with the same behaviour as SSHConnection.
 */
final class AgentConnection implements SSHConnectionInterface
{
    private const DEFAULT_TIMEOUT_SECONDS = 30;

    private const MAX_TIMEOUT_SECONDS = 24 * 60 * 60;

    private const MAX_UPLOAD_BYTES = 512 * 1024;

    private bool $connected = false;

    public function __construct(
        private readonly AgentGateway $gateway,
        private readonly ServerAgent $agent,
        private readonly string $user,
        private readonly int $patienceSeconds,
    ) {}

    public function connect(): static
    {
        $version = $this->gateway->connectedVersion((string) $this->agent->agent_id);
        if ($version === null) {
            throw new AgentConnectionException('The agent is not connected. Check on the server with: systemctl status helix-agent');
        }

        if ($version !== $this->agent->version) {
            $this->agent->forceFill(['version' => $version])->save(); // It was updated.
        }
        $this->connected = true;

        return $this;
    }

    public function run(string $command, ?callable $lineCallback = null, ?int $timeout = null, ?callable $onWait = null): SSHResult
    {
        return $this->execute($command, $lineCallback, $timeout, onWait: $onWait);
    }

    /**
     * The content goes through stdin, so that it does not show in the server's process list.
     */
    public function upload(string $content, string $remotePath): bool
    {
        if (strlen($content) > self::MAX_UPLOAD_BYTES) {
            throw new AgentConnectionException(sprintf(
                'The file %s is too large to send through the agent. The limit is %d KB.',
                $remotePath,
                self::MAX_UPLOAD_BYTES / 1024,
            ));
        }

        return $this->execute('cat > '.escapeshellarg($remotePath), stdin: $content)->successful();
    }

    public function interrupt(): void
    {
        // A running command is cancelled when a callback throws.
        $this->disconnect();
    }

    public function disconnect(): void
    {
        $this->connected = false;
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    private function execute(string $command, ?callable $lineCallback = null, ?int $timeout = null, ?string $stdin = null, ?callable $onWait = null): SSHResult
    {
        if (! $this->connected) {
            throw new AgentConnectionException('The connection to the agent is not established.');
        }

        // With phpseclib, 0 means no limit.
        $seconds = $timeout === 0 ? self::MAX_TIMEOUT_SECONDS : ($timeout ?? self::DEFAULT_TIMEOUT_SECONDS);

        return (new AgentCommand(
            gateway: $this->gateway,
            agentId: (string) $this->agent->agent_id,
            user: $this->user,
            script: $command,
            timeoutSeconds: max(1, min($seconds, self::MAX_TIMEOUT_SECONDS)),
            patienceSeconds: $this->patienceSeconds,
            stdin: $stdin,
            lineCallback: $lineCallback,
            onWait: $onWait,
        ))->run();
    }
}
