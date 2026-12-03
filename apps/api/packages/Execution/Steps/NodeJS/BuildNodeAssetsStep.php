<?php

declare(strict_types=1);

namespace App\Packages\Execution\Steps\NodeJS;

use App\Packages\Execution\DeploymentContext;
use App\Packages\Execution\Steps\BaseDeploymentStep;

final class BuildNodeAssetsStep extends BaseDeploymentStep
{
    public function name(): string
    {
        return 'build-node-assets';
    }

    public function run(DeploymentContext $ctx): void
    {
        // Many servers written in Node.js have nothing to build.
        $this->runCommand(
            $ctx,
            'cd '.$this->shellQuote($ctx->releasePath).' && npm run build --if-present',
        );
    }

    public function isSkippable(DeploymentContext $ctx): bool
    {
        return ! $ctx->site->build_assets;
    }
}
