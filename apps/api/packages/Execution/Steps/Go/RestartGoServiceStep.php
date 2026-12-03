<?php

declare(strict_types=1);

namespace App\Packages\Execution\Steps\Go;

use App\Packages\Execution\DeploymentContext;
use App\Packages\Execution\Steps\BaseDeploymentStep;
use App\Packages\Execution\Support\SiteProcess;
use RuntimeException;

final class RestartGoServiceStep extends BaseDeploymentStep
{
    public function name(): string
    {
        return 'restart-go-service';
    }

    public function run(DeploymentContext $ctx): void
    {
        $process = new SiteProcess($ctx->site);
        $service = $this->shellQuote($process->serviceName());

        $existing = $ctx->ssh->run('systemctl cat '.$service.' 2>/dev/null');
        $setUpByHand = $existing->successful() && ! str_contains($existing->stdout, SiteProcess::MARKER);

        if (! $setUpByHand) {
            $this->writeUnit($ctx, $process);
        }

        $this->runCommand($ctx, 'sudo systemctl restart '.$service, self::START_TIMEOUT_SECONDS);

        if (! $setUpByHand) {
            $this->waitForPort($ctx, 'journalctl -u '.$service.' -n 30 --no-pager -o cat');
        }
    }

    private function writeUnit(DeploymentContext $ctx, SiteProcess $process): void
    {
        $temporary = $ctx->sharedPath.'/helix.service';

        if (! $ctx->ssh->upload($process->unit((string) $ctx->server->ssh_user), $temporary)) {
            throw new RuntimeException('Failed to upload the systemd unit.');
        }

        $this->runCommand($ctx, sprintf(
            'sudo cp %1$s %2$s && rm -f %1$s && { { sudo -n systemctl daemon-reload && sudo -n systemctl enable %3$s; }'
            .' || { echo %4$s; exit 1; }; }',
            $this->shellQuote($temporary),
            $this->shellQuote($process->unitPath()),
            $this->shellQuote($process->serviceName()),
            $this->shellQuote('HelixDeploy could not set up the service. If it was not allowed to, provision "Deploy user" on this server again.'),
        ));
    }
}
