<?php

declare(strict_types=1);

namespace App\Packages\Execution\Steps\NodeJS;

use App\Packages\Execution\DeploymentContext;
use App\Packages\Execution\Steps\BaseDeploymentStep;
use App\Packages\Execution\Support\SiteProcess;
use RuntimeException;

final class ReloadPM2Step extends BaseDeploymentStep
{
    public function name(): string
    {
        return 'reload-pm2';
    }

    public function run(DeploymentContext $ctx): void
    {
        $process = new SiteProcess($ctx->site);
        $name = $this->shellQuote($process->name);
        $config = $this->shellQuote($process->pm2ConfigPath());

        $setUpByHand = $ctx->ssh
            ->run(sprintf('[ ! -f %s ] && pm2 describe %s > /dev/null 2>&1', $config, $name))
            ->successful();

        if ($setUpByHand) {
            $this->runCommand($ctx, 'pm2 reload '.$name);

            return;
        }

        if (! $ctx->ssh->upload($process->pm2Config(), $process->pm2ConfigPath())) {
            throw new RuntimeException('Failed to upload the PM2 configuration.');
        }

        // Reloading would keep variables that are no longer in .env. This is not slower: PM2
        // also stops one process before it starts the next.
        $this->runCommand($ctx, sprintf(
            'cd %s && mkdir -p logs && { pm2 delete %s > /dev/null 2>&1 || true; } && pm2 start %s && pm2 save --force',
            $this->shellQuote($ctx->sharedPath),
            $name,
            $config,
        ), self::START_TIMEOUT_SECONDS);

        $this->waitForPort($ctx, 'tail -n 30 '.$this->shellQuote($process->errorLogPath()));
    }
}
