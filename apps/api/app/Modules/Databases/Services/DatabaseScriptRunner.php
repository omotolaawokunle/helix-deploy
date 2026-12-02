<?php

declare(strict_types=1);

namespace App\Modules\Databases\Services;

use App\Modules\Credentials\CredentialVault;
use App\Modules\Servers\Models\Server;
use App\Packages\SSH\Exceptions\SSHTimeoutException;
use App\Packages\SSH\SSHManager;
use RuntimeException;

/**
 * Runs an administration script on a server. The scripts contain passwords and signed
 * URLs, so nothing thrown from here may include the command.
 */
final class DatabaseScriptRunner
{
    public function __construct(
        private readonly SSHManager $sshManager,
        private readonly CredentialVault $credentialVault,
    ) {
    }

    /**
     * @param list<string> $secrets Removed from any error text.
     */
    public function run(Server $server, string $script, int $seconds, array $secrets = []): string
    {
        if (! $server->isManaged() || $server->credential_id === null) {
            throw new RuntimeException('This server is not managed, or has no SSH credential.');
        }

        $connection = $this->sshManager->connect($server, $this->credentialVault);
        $connection->connect();

        try {
            // `timeout` ends the script itself; without it a script that outlives the SSH
            // session would finish after its failure had already been reported.
            $result = $connection->run("timeout -k 30 {$seconds} {$script}", null, $seconds + 60);
        } catch (SSHTimeoutException) {
            throw new RuntimeException($this->timeoutMessage($seconds));
        } finally {
            $connection->disconnect();
        }

        if ($result->exitCode === 124 || $result->exitCode === 137) {
            throw new RuntimeException($this->timeoutMessage($seconds));
        }

        if ($result->failed()) {
            $output = trim($result->stderr) !== '' ? $result->stderr : $result->stdout;
            $output = trim(str_replace(array_filter($secrets), '***', $output));

            if (preg_match('/^sudo: .*(password is required|not allowed)|is not allowed to execute/m', $output) === 1) {
                throw new RuntimeException($this->sudoMessage((string) $server->ssh_user));
            }

            throw new RuntimeException($output !== ''
                ? mb_substr($output, -1500)
                : "The command failed with exit code {$result->exitCode}.");
        }

        return $result->stdout;
    }

    /**
     * Servers provisioned before database management have a deploy user without these rights.
     */
    private function sudoMessage(string $user): string
    {
        $user = $user !== '' ? $user : 'deploy';

        return "The SSH user {$user} may not manage databases on this server. As root, run "
            ."\"visudo -f /etc/sudoers.d/helix-databases\" and add these two lines:\n"
            ."{$user} ALL=(postgres) NOPASSWD: ALL\n"
            ."{$user} ALL=(root) NOPASSWD: /usr/bin/mysql, /usr/bin/mysql *, /usr/bin/mysqldump, /usr/bin/mysqldump *";
    }

    private function timeoutMessage(int $seconds): string
    {
        return sprintf('Stopped after %d minutes without finishing.', intdiv($seconds, 60));
    }
}
