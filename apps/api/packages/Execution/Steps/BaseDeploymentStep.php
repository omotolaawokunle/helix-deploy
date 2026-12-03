<?php

declare(strict_types=1);

namespace App\Packages\Execution\Steps;

use App\Packages\Execution\Contracts\DeploymentStepInterface;
use App\Packages\Execution\DeploymentContext;
use App\Packages\Execution\Exceptions\DeploymentStepFailedException;
use App\Packages\Execution\Exceptions\HealthCheckFailedException;
use App\Packages\SSH\SSHResult;

abstract class BaseDeploymentStep implements DeploymentStepInterface
{
    protected const START_TIMEOUT_SECONDS = 90;

    private const PORT_WAIT_SECONDS = 30;

    public function rollback(DeploymentContext $ctx): void {}

    public function isSkippable(DeploymentContext $ctx): bool
    {
        return false;
    }

    protected function longCommandTimeoutSeconds(): int
    {
        return max(1, (int) config('helixdeploy.deployment_timeout_minutes', 30) * 60);
    }

    protected function runCommand(DeploymentContext $ctx, string $command, ?int $timeout = null): SSHResult
    {
        $previous = $ctx->executingStepName;
        $ctx->executingStepName = $this->name();

        try {
            return $ctx->run($command, $timeout);
        } finally {
            $ctx->executingStepName = $previous;
        }
    }

    /**
     * Waits until the site's process accepts connections. PM2 and systemd report success even
     * if the app stops a moment later. Counts as a failed health check, so that it can cause an
     * automatic rollback.
     */
    protected function waitForPort(DeploymentContext $ctx, string $logCommand): void
    {
        $port = (int) $ctx->site->app_port;

        if ($port === 0) {
            return;
        }

        $script = sprintf(
            'for i in $(seq %1$d); do if (exec 3<>/dev/tcp/127.0.0.1/%2$d) 2>/dev/null; then echo "The app accepts connections on port %2$d."; exit 0; fi; sleep 1; done;'
            .' echo "The app does not accept connections on 127.0.0.1:%2$d after %1$d seconds. It must listen on the port in the PORT variable. Its last log lines:"; %3$s; exit 1',
            self::PORT_WAIT_SECONDS,
            $port,
            $logCommand,
        );

        try {
            $this->runCommand($ctx, 'bash -c '.$this->shellQuote($script), self::START_TIMEOUT_SECONDS);
        } catch (DeploymentStepFailedException $exception) {
            throw new HealthCheckFailedException(
                sprintf('The app does not accept connections on port %d. The log of this step shows why.', $port),
                $exception->result,
                $this->name(),
            );
        }
    }

    protected function shellQuote(string $value): string
    {
        return escapeshellarg($value);
    }

    /**
     * True when the release already contains a Vite production build.
     */
    protected function hasPrebuiltViteManifest(DeploymentContext $ctx, string $appPath): bool
    {
        $manifest = rtrim($appPath, '/').'/public/build/manifest.json';
        $result = $ctx->ssh->run('test -f '.$this->shellQuote($manifest));

        return $result->exitCode === 0;
    }
}
