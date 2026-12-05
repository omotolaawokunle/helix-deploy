<?php

declare(strict_types=1);

namespace App\Packages\Execution\Steps\Shared;

use App\Packages\Execution\DeploymentContext;
use App\Packages\Execution\Steps\BaseDeploymentStep;

final class CleanupOldReleasesStep extends BaseDeploymentStep
{
    public function name(): string
    {
        return 'cleanup-old-releases';
    }

    public function run(DeploymentContext $ctx): void
    {
        $releasesGlob = dirname($ctx->releasePath).'/*/';

        $listResult = $this->runCommand($ctx, 'ls -1dt '.$releasesGlob);
        $paths = array_values(array_filter(
            array_map(static fn (string $line): string => rtrim(trim($line), '/'), explode("\n", trim($listResult->stdout))),
            static fn (string $path): bool => $path !== '',
        ));

        // Docker sites have no `current` link (until a rollback makes one). A missing link
        // must not fail the step, and its path never matches a release.
        $activeResult = $this->runCommand(
            $ctx,
            'readlink -f '.$this->shellQuote($ctx->currentPath).' 2>/dev/null || true',
        );
        $activePath = rtrim(trim($activeResult->stdout), '/');
        $deployedPath = rtrim($ctx->releasePath, '/');

        $retention = max(1, (int) config('helixdeploy.release_retention', 5));
        $toDelete = array_slice($paths, $retention);

        foreach ($toDelete as $path) {
            if ($path === $activePath || $path === $deployedPath) {
                continue;
            }

            $this->runCommand($ctx, 'sudo rm -rf '.$this->shellQuote($path));
        }
    }
}
