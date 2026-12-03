<?php

declare(strict_types=1);

namespace App\Packages\Execution\Steps\Build;

use App\Modules\Sites\Enums\Runtime;
use App\Packages\Execution\BuildContext;
use App\Packages\Execution\Steps\BaseBuildStep;

final class BuildAssetsBuildStep extends BaseBuildStep
{
    private const TIMEOUT_SECONDS = 600;

    public function name(): string
    {
        return 'build-assets';
    }

    public function run(BuildContext $ctx): void
    {
        $this->runCommand(
            $ctx,
            'cd '.$this->shellQuote($this->workPath($ctx)).' && npm run build'
                .($ctx->site->runtime === Runtime::NODEJS ? ' --if-present' : ''),
            self::TIMEOUT_SECONDS,
        );
    }

    public function isSkippable(BuildContext $ctx): bool
    {
        if (! $ctx->site->build_assets) {
            return true;
        }

        if ($this->hasPrebuiltViteManifest($ctx, $this->workPath($ctx))) {
            return true;
        }

        $result = $ctx->ssh->run('test -f '.$this->shellQuote($this->workPath($ctx).'/package.json'));

        return $result->exitCode !== 0;
    }
}
