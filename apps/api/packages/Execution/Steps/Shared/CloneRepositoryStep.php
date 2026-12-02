<?php

declare(strict_types=1);

namespace App\Packages\Execution\Steps\Shared;

use App\Modules\Deployments\Models\Release;
use App\Packages\Execution\DeploymentContext;
use App\Packages\Execution\Steps\BaseDeploymentStep;
use App\Packages\Execution\Support\CredentialRedactor;
use App\Packages\Execution\Support\GitCheckout;

final class CloneRepositoryStep extends BaseDeploymentStep
{
    public function name(): string
    {
        return 'clone-repository';
    }

    public function run(DeploymentContext $ctx): void
    {
        $branch = $ctx->deployment->branch ?? $ctx->site->deploy_branch;
        $repoUrl = $ctx->repositoryCloneUrl ?? $ctx->site->repository_url;

        if ($repoUrl === null || $repoUrl === '') {
            throw new \RuntimeException('Site repository_url is required for git deployments');
        }

        $this->runCommand(
            $ctx,
            GitCheckout::command($ctx->deployment, $branch, $repoUrl, $ctx->releasePath),
            $this->longCommandTimeoutSeconds(),
        );

        // git stores the clone URL, token included, in .git/config of every release
        // kept on disk. Swap it for the plain URL right away.
        $publicUrl = CredentialRedactor::stripCredentials($repoUrl);

        if ($publicUrl !== $repoUrl) {
            $this->runCommand($ctx, sprintf(
                'git -C %s remote set-url origin %s',
                $this->shellQuote($ctx->releasePath),
                $this->shellQuote($publicUrl),
            ));
        }

        $hashResult = $this->runCommand($ctx, 'git -C '.$this->shellQuote($ctx->releasePath).' rev-parse HEAD');
        GitCheckout::assertRequestedCommit($ctx->deployment, trim($hashResult->stdout), $hashResult, $this->name());
        $messageResult = $this->runCommand($ctx, 'git -C '.$this->shellQuote($ctx->releasePath).' log -1 --pretty=%s');

        $commitHash = trim($hashResult->stdout);
        $commitMessage = trim($messageResult->stdout);

        $ctx->deployment->forceFill([
            'commit_hash' => $commitHash,
            'commit_message' => $commitMessage,
        ])->save();

        Release::query()
            ->where('deployment_id', (string) $ctx->deployment->getKey())
            ->where('path', $ctx->releasePath)
            ->update(['commit_hash' => $commitHash]);
    }

    public function rollback(DeploymentContext $ctx): void
    {
        $this->runCommand($ctx, 'sudo rm -rf '.$this->shellQuote($ctx->releasePath));
    }
}
