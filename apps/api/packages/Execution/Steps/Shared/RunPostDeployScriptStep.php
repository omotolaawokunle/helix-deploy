<?php

declare(strict_types=1);

namespace App\Packages\Execution\Steps\Shared;

use App\Packages\Execution\DeploymentContext;
use App\Packages\Execution\Steps\BaseDeploymentStep;
use App\Packages\Execution\Steps\Docker\DockerScriptEnvironment;

final class RunPostDeployScriptStep extends BaseDeploymentStep
{
    private const TIMEOUT_SECONDS = 600;

    public function name(): string
    {
        return 'run-post-deploy-script';
    }

    public function run(DeploymentContext $ctx): void
    {
        $script = $ctx->site->post_deploy_script;

        if ($script === null || $script === '') {
            return;
        }

        // A Docker script often runs a one-off container (migrations), which can take
        // longer than a plain script: it gets the long timeout of the other Docker steps.
        $this->runCommand(
            $ctx,
            DockerScriptEnvironment::exportPrefix($ctx).'cd '.$this->shellQuote($ctx->releasePath).' && '.$script,
            DockerScriptEnvironment::appliesTo($ctx) ? $this->longCommandTimeoutSeconds() : self::TIMEOUT_SECONDS,
        );
    }

    public function isSkippable(DeploymentContext $ctx): bool
    {
        $script = $ctx->site->post_deploy_script;

        return $script === null || $script === '';
    }
}
