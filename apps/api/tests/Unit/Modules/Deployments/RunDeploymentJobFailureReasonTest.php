<?php

declare(strict_types=1);

use App\Modules\Deployments\Enums\DeploymentStatus;
use App\Modules\Deployments\Jobs\RunDeploymentJob;
use App\Modules\Deployments\Services\DeploymentCancellationService;
use App\Modules\Sites\Services\Git\AuthenticatedGitCloneUrlResolver;
use App\Packages\Execution\Contracts\ExecutionRunnerInterface;
use App\Packages\Execution\DeploymentContext;
use App\Packages\Execution\DeploymentRunCallbacks;
use App\Packages\Execution\Exceptions\DeploymentStepFailedException;
use App\Packages\Execution\PipelineBuilder;
use App\Packages\SSH\FakeSSHConnection;
use App\Packages\SSH\SSHManager;
use App\Packages\SSH\SSHResult;

it('puts the failed command\'s last output lines in the failure reason', function (): void {
    [$organization, $server, $site, $deployment] = executionFixture();

    $credential = \App\Modules\Credentials\Models\Credential::query()->create([
        'organization_id' => (string) $organization->getKey(),
        'type' => 'ssh_private_key',
        'name' => 'Failure Reason Key',
        'encrypted_value' => 'ciphertext',
        'nonce' => 'nonce',
        'key_fingerprint' => 'fp',
        'created_by' => (string) \App\Models\User::factory()->create()->getKey(),
    ]);
    $server->forceFill(['credential_id' => (string) $credential->getKey()])->save();
    $deployment->forceFill(['status' => DeploymentStatus::PENDING])->save();

    $this->mock(SSHManager::class, fn ($mock) => $mock->shouldReceive('connect')->andReturn((new FakeSSHConnection())->connect()));

    // The migration step fails: the real error is on stderr, after some stdout noise.
    $runner = new class implements ExecutionRunnerInterface {
        public function run(DeploymentContext $ctx, array $steps, ?DeploymentRunCallbacks $callbacks = null): void
        {
            throw new DeploymentStepFailedException(
                '[run-migrations] command failed',
                new SSHResult(
                    command: 'php artisan migrate --force',
                    exitCode: 1,
                    stdout: "INFO  Running migrations.\n\n2026_11_30_add_discount_rules ........ FAIL\n",
                    stderr: "SQLSTATE[42S01]: Base table or view already exists: 1050 Table 'discount_rules' already exists\n",
                    duration: 1.2,
                ),
                'run-migrations',
            );
        }
    };

    (new RunDeploymentJob((string) $deployment->getKey(), null))->handle(
        app(PipelineBuilder::class),
        $runner,
        app(SSHManager::class),
        app(\App\Modules\Credentials\CredentialVault::class),
        app(AuthenticatedGitCloneUrlResolver::class),
        app(DeploymentCancellationService::class),
    );

    $reason = $deployment->refresh()->failureReason();

    expect($deployment->status)->toBe(DeploymentStatus::FAILED)
        ->and($reason)->toStartWith('Step "run-migrations" failed with exit code 1.')
        ->and($reason)->toContain("Table 'discount_rules' already exists")
        ->and($reason)->toContain('2026_11_30_add_discount_rules');
});
