<?php

declare(strict_types=1);

namespace App\Packages\Execution;

use App\Modules\BuildRunners\Enums\BuildStrategy;
use App\Modules\Deployments\Models\Deployment;
use App\Modules\Sites\Enums\DeployMode;
use App\Modules\Sites\Enums\DockerBuildMode;
use App\Modules\Sites\Enums\Runtime;
use App\Modules\Sites\Models\Site;
use App\Packages\Execution\Contracts\BuildStepInterface;
use App\Packages\Execution\Contracts\DeploymentStepInterface;
use App\Packages\Execution\Steps\Build\BuildAssetsBuildStep;
use App\Packages\Execution\Steps\Build\CleanupRunnerArtifactStep;
use App\Packages\Execution\Steps\Build\CloneRepositoryBuildStep;
use App\Packages\Execution\Steps\Build\CreateArtifactStep;
use App\Packages\Execution\Steps\Build\InstallComposerDepsBuildStep;
use App\Packages\Execution\Steps\Build\InstallNpmDepsBuildStep;
use App\Packages\Execution\Steps\Build\PrepareBuildDirectoryStep;
use App\Packages\Execution\Steps\Build\RunPreBuildScriptStep;
use App\Packages\Execution\Steps\Build\SyncEnvVarsBuildStep;
use App\Packages\Execution\Steps\Build\TransferArtifactStep;
use App\Packages\Execution\Steps\Build\VerifyBuildRunnerStep;
use App\Packages\Execution\Steps\Docker\DockerBuildStep;
use App\Packages\Execution\Steps\Docker\DockerCleanupStep;
use App\Packages\Execution\Steps\Docker\DockerComposeUpStep;
use App\Packages\Execution\Steps\Docker\DockerLoginStep;
use App\Packages\Execution\Steps\Docker\DockerPullStep;
use App\Packages\Execution\Steps\Go\DownloadBinaryStep;
use App\Packages\Execution\Steps\Go\ReplaceBinaryStep;
use App\Packages\Execution\Steps\Go\RestartGoServiceStep;
use App\Packages\Execution\Steps\NodeJS\BuildNodeAssetsStep;
use App\Packages\Execution\Steps\NodeJS\InstallNpmDepsNodeStep;
use App\Packages\Execution\Steps\NodeJS\ReloadPM2Step;
use App\Packages\Execution\Steps\PHP\BuildAssetsStep;
use App\Packages\Execution\Steps\PHP\ClearCacheStep;
use App\Packages\Execution\Steps\PHP\InstallComposerDepsStep;
use App\Packages\Execution\Steps\PHP\InstallNpmDepsStep;
use App\Packages\Execution\Steps\PHP\ReloadPHPFPMStep;
use App\Packages\Execution\Steps\PHP\RestartWorkersStep;
use App\Packages\Execution\Steps\PHP\RunMigrationsStep;
use App\Packages\Execution\Steps\Python\CollectStaticStep;
use App\Packages\Execution\Steps\Python\InstallPythonDepsStep;
use App\Packages\Execution\Steps\Python\ReloadPythonProcessStep;
use App\Packages\Execution\Steps\RunnerDeploy\CleanupTargetArtifactStep;
use App\Packages\Execution\Steps\RunnerDeploy\ExtractArtifactStep;
use App\Packages\Execution\Steps\RunnerDeploy\VerifyTargetArtifactChecksumStep;
use App\Packages\Execution\Steps\Shared\ActivateReleaseStep;
use App\Packages\Execution\Steps\Shared\CleanupOldReleasesStep;
use App\Packages\Execution\Steps\Shared\CloneRepositoryStep;
use App\Packages\Execution\Steps\Shared\CreateReleaseDirectoryStep;
use App\Packages\Execution\Steps\Shared\HealthCheckStep;
use App\Packages\Execution\Steps\Shared\LinkSharedDirectoriesStep;
use App\Packages\Execution\Steps\Shared\ReloadNginxStep;
use App\Packages\Execution\Steps\Shared\ReloadServicesStep;
use App\Packages\Execution\Steps\Shared\RunPostDeployScriptStep;
use App\Packages\Execution\Steps\Shared\RunPreDeployScriptStep;
use App\Packages\Execution\Steps\Shared\SyncEnvVarsStep;
use App\Packages\Execution\Steps\Shared\VerifyConnectionStep;
use App\Packages\Execution\Steps\Shared\VerifyReleaseExistsStep;
use App\Packages\Execution\Steps\Static\BuildStaticAssetsStep;
use InvalidArgumentException;

final class PipelineBuilder
{
    /**
     * @return list<DeploymentStepInterface>
     */
    public function buildRollback(Site $site): array
    {
        return $this->withHealthCheck($site, [
            new VerifyConnectionStep,
            new VerifyReleaseExistsStep,
            new ActivateReleaseStep,
            new ReloadServicesStep,
        ]);
    }

    /**
     * Placed before old releases and images are pruned, so a failed check still has
     * something to roll back to.
     *
     * @param  list<DeploymentStepInterface>  $steps
     * @return list<DeploymentStepInterface>
     */
    private function withHealthCheck(Site $site, array $steps): array
    {
        if (! $site->health_check_enabled) {
            return $steps;
        }

        $position = count($steps);

        foreach ($steps as $index => $step) {
            if ($step instanceof CleanupOldReleasesStep || $step instanceof DockerCleanupStep) {
                $position = $index;

                break;
            }
        }

        array_splice($steps, $position, 0, [new HealthCheckStep]);

        return $steps;
    }

    /**
     * @return list<DeploymentStepInterface>
     */
    public function build(Site $site, Deployment $deployment): array
    {
        return $this->buildPlan($site, $deployment)->deploySteps;
    }

    public function buildPlan(Site $site, Deployment $deployment): BuildPlan
    {
        $strategy = $deployment->build_strategy ?? $site->build_strategy;

        if ($strategy === BuildStrategy::RUNNER) {
            return new BuildPlan(
                buildSteps: $this->buildRunnerBuildSteps($site),
                deploySteps: $this->withHealthCheck($site, $this->buildRunnerDeploySteps($site)),
            );
        }

        return new BuildPlan(
            buildSteps: [],
            deploySteps: $this->withHealthCheck($site, $this->buildOnServerDeploySteps($site, $deployment)),
        );
    }

    /**
     * @return list<BuildStepInterface>
     */
    private function buildRunnerBuildSteps(Site $site): array
    {
        if ($site->deploy_mode !== DeployMode::GIT) {
            throw new InvalidArgumentException('Runner builds require git deploy mode.');
        }

        $shared = [
            new VerifyBuildRunnerStep,
            new PrepareBuildDirectoryStep,
            new CloneRepositoryBuildStep,
            new SyncEnvVarsBuildStep,
        ];

        $runtimeSteps = match ($site->runtime) {
            Runtime::PHP => [
                new InstallComposerDepsBuildStep,
                new InstallNpmDepsBuildStep,
                new BuildAssetsBuildStep,
            ],
            Runtime::NODEJS => [
                new InstallNpmDepsBuildStep,
                new BuildAssetsBuildStep,
            ],
            Runtime::STATIC => [
                new BuildAssetsBuildStep,
            ],
            default => throw new InvalidArgumentException('Runner build is not supported for runtime: '.$site->runtime->value),
        };

        return array_merge($shared, $runtimeSteps, [
            new RunPreBuildScriptStep,
            new CreateArtifactStep,
            new TransferArtifactStep,
            new CleanupRunnerArtifactStep,
        ]);
    }

    /**
     * @return list<DeploymentStepInterface>
     */
    private function buildRunnerDeploySteps(Site $site): array
    {
        if ($site->runtime === Runtime::DOCKER) {
            throw new InvalidArgumentException('Runner deploy pipeline is not supported for docker runtime.');
        }

        if ($site->deploy_mode !== DeployMode::GIT) {
            throw new InvalidArgumentException('Runner deploy requires git deploy mode.');
        }

        $prefix = [
            new VerifyConnectionStep,
            new CreateReleaseDirectoryStep,
            new VerifyTargetArtifactChecksumStep,
            new ExtractArtifactStep,
            new SyncEnvVarsStep,
            new LinkSharedDirectoriesStep,
        ];

        $runtimeSteps = match ($site->runtime) {
            Runtime::PHP => [
                new RunMigrationsStep,
                new ClearCacheStep,
                new RunPreDeployScriptStep,
                new ActivateReleaseStep,
                new ReloadPHPFPMStep,
                new RestartWorkersStep,
                new RunPostDeployScriptStep,
            ],
            Runtime::NODEJS => [
                new RunPreDeployScriptStep,
                new ActivateReleaseStep,
                new ReloadPM2Step,
                new RunPostDeployScriptStep,
            ],
            Runtime::PYTHON => [
                new RunPreDeployScriptStep,
                new ActivateReleaseStep,
                new ReloadPythonProcessStep,
                new RunPostDeployScriptStep,
            ],
            Runtime::GO => [
                new RunPreDeployScriptStep,
                new ActivateReleaseStep,
                new ReplaceBinaryStep,
                new RestartGoServiceStep,
                new RunPostDeployScriptStep,
            ],
            Runtime::STATIC => [
                new RunPreDeployScriptStep,
                new ActivateReleaseStep,
                new ReloadNginxStep,
                new RunPostDeployScriptStep,
            ],
            default => throw new InvalidArgumentException('Unsupported runtime for runner deploy: '.$site->runtime->value),
        };

        return array_merge($prefix, $runtimeSteps, [
            new CleanupTargetArtifactStep,
            new CleanupOldReleasesStep,
        ]);
    }

    /**
     * @return list<DeploymentStepInterface>
     */
    private function buildOnServerDeploySteps(Site $site, Deployment $deployment): array
    {
        if ($site->runtime === Runtime::DOCKER || $site->deploy_mode === DeployMode::DOCKER) {
            return $this->buildDockerPipeline($site);
        }

        if ($site->deploy_mode !== DeployMode::GIT) {
            throw new InvalidArgumentException('Unsupported deploy mode: '.$site->deploy_mode->value);
        }

        return match ($site->runtime) {
            Runtime::PHP => $this->phpGitPipeline(),
            Runtime::NODEJS => $this->nodeGitPipeline(),
            Runtime::PYTHON => $this->pythonGitPipeline(),
            Runtime::GO => $this->goGitPipeline(),
            Runtime::STATIC => $this->staticGitPipeline(),
            default => throw new InvalidArgumentException('Unsupported runtime: '.$site->runtime->value),
        };
    }

    /**
     * @return list<DeploymentStepInterface>
     */
    private function phpGitPipeline(): array
    {
        return [
            new VerifyConnectionStep,
            new CreateReleaseDirectoryStep,
            new CloneRepositoryStep,
            new InstallComposerDepsStep,
            new InstallNpmDepsStep,
            new SyncEnvVarsStep,
            new LinkSharedDirectoriesStep,
            new BuildAssetsStep,
            new RunMigrationsStep,
            new ClearCacheStep,
            new RunPreDeployScriptStep,
            new ActivateReleaseStep,
            new ReloadPHPFPMStep,
            new RestartWorkersStep,
            new RunPostDeployScriptStep,
            new CleanupOldReleasesStep,
        ];
    }

    /**
     * @return list<DeploymentStepInterface>
     */
    private function nodeGitPipeline(): array
    {
        return [
            new VerifyConnectionStep,
            new CreateReleaseDirectoryStep,
            new CloneRepositoryStep,
            new InstallNpmDepsNodeStep,
            new SyncEnvVarsStep,
            new LinkSharedDirectoriesStep,
            new BuildNodeAssetsStep,
            new RunPreDeployScriptStep,
            new ActivateReleaseStep,
            new ReloadPM2Step,
            new RunPostDeployScriptStep,
            new CleanupOldReleasesStep,
        ];
    }

    /**
     * @return list<DeploymentStepInterface>
     */
    private function pythonGitPipeline(): array
    {
        return [
            new VerifyConnectionStep,
            new CreateReleaseDirectoryStep,
            new CloneRepositoryStep,
            new InstallPythonDepsStep,
            new SyncEnvVarsStep,
            new LinkSharedDirectoriesStep,
            new CollectStaticStep,
            new RunPreDeployScriptStep,
            new ActivateReleaseStep,
            new ReloadPythonProcessStep,
            new RunPostDeployScriptStep,
            new CleanupOldReleasesStep,
        ];
    }

    /**
     * @return list<DeploymentStepInterface>
     */
    private function goGitPipeline(): array
    {
        return [
            new VerifyConnectionStep,
            new CreateReleaseDirectoryStep,
            new CloneRepositoryStep,
            new DownloadBinaryStep,
            new SyncEnvVarsStep,
            new LinkSharedDirectoriesStep,
            new RunPreDeployScriptStep,
            new ActivateReleaseStep,
            new ReplaceBinaryStep,
            new RestartGoServiceStep,
            new RunPostDeployScriptStep,
            new CleanupOldReleasesStep,
        ];
    }

    /**
     * @return list<DeploymentStepInterface>
     */
    private function staticGitPipeline(): array
    {
        return [
            new VerifyConnectionStep,
            new CreateReleaseDirectoryStep,
            new CloneRepositoryStep,
            new SyncEnvVarsStep,
            new LinkSharedDirectoriesStep,
            new BuildStaticAssetsStep,
            new RunPreDeployScriptStep,
            new ActivateReleaseStep,
            new ReloadNginxStep,
            new RunPostDeployScriptStep,
            new CleanupOldReleasesStep,
        ];
    }

    /**
     * @return list<DeploymentStepInterface>
     */
    private function buildDockerPipeline(Site $site): array
    {
        if ($site->docker_build_mode === DockerBuildMode::BUILD) {
            return [
                new VerifyConnectionStep,
                new CreateReleaseDirectoryStep,
                new CloneRepositoryStep,
                new SyncEnvVarsStep,
                new DockerBuildStep,
                new RunPreDeployScriptStep,
                new DockerComposeUpStep,
                new RunPostDeployScriptStep,
                new CleanupOldReleasesStep,
                new DockerCleanupStep,
            ];
        }

        // Pull mode has no release directory, so it runs no scripts and keeps no releases.
        return [
            new VerifyConnectionStep,
            new DockerLoginStep,
            new DockerPullStep,
            new SyncEnvVarsStep,
            new DockerComposeUpStep,
            new DockerCleanupStep,
        ];
    }
}
