<?php

declare(strict_types=1);

namespace App\Packages\Execution\Steps\Build;

use App\Packages\Execution\BuildContext;
use App\Packages\Execution\Steps\BaseBuildStep;
use App\Packages\Execution\Support\CredentialRedactor;
use App\Packages\Execution\Support\GitCheckout;

final class CloneRepositoryBuildStep extends BaseBuildStep
{
    public function name(): string
    {
        return 'clone-repository';
    }

    public function run(BuildContext $ctx): void
    {
        $branch = $ctx->deployment->branch ?? $ctx->site->deploy_branch;
        $repoUrl = $ctx->repositoryCloneUrl ?? $ctx->site->repository_url;

        if ($repoUrl === null || $repoUrl === '') {
            throw new \RuntimeException('Site repository_url is required for git deployments');
        }

        $this->runCommand(
            $ctx,
            GitCheckout::command($ctx->deployment, $branch, $repoUrl, $this->workPath($ctx)),
            $this->longCommandTimeoutSeconds(),
        );

        // The work directory is packed into the artifact shipped to the target server,
        // so the token must not stay in .git/config here either.
        $publicUrl = CredentialRedactor::stripCredentials($repoUrl);

        if ($publicUrl !== $repoUrl) {
            $this->runCommand($ctx, sprintf(
                'git -C %s remote set-url origin %s',
                $this->shellQuote($this->workPath($ctx)),
                $this->shellQuote($publicUrl),
            ));
        }

        $hashResult = $this->runCommand($ctx, 'git -C '.$this->shellQuote($this->workPath($ctx)).' rev-parse HEAD');
        GitCheckout::assertRequestedCommit($ctx->deployment, trim($hashResult->stdout), $hashResult, $this->name());
        $messageResult = $this->runCommand($ctx, 'git -C '.$this->shellQuote($this->workPath($ctx)).' log -1 --pretty=%s');

        $ctx->deployment->forceFill([
            'commit_hash' => trim($hashResult->stdout),
            'commit_message' => trim($messageResult->stdout),
        ])->save();
    }
}
