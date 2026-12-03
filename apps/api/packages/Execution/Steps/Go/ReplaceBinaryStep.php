<?php

declare(strict_types=1);

namespace App\Packages\Execution\Steps\Go;

use App\Packages\Execution\DeploymentContext;
use App\Packages\Execution\Steps\BaseDeploymentStep;
use App\Packages\Execution\Support\SiteProcess;

final class ReplaceBinaryStep extends BaseDeploymentStep
{
    public function name(): string
    {
        return 'replace-binary';
    }

    public function run(DeploymentContext $ctx): void
    {
        $target = (new SiteProcess($ctx->site))->binaryPath();
        $source = $ctx->releasePath.'/app';

        // A program that is running cannot be overwritten, only replaced by a new file.
        $this->runCommand($ctx, sprintf(
            'sudo cp --remove-destination %s %s && sudo chmod +x %s',
            $this->shellQuote($source),
            $this->shellQuote($target),
            $this->shellQuote($target),
        ));
    }
}
