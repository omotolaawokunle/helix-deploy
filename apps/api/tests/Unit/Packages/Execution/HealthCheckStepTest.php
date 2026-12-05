<?php

declare(strict_types=1);

use App\Modules\Sites\Enums\DeployMode;
use App\Modules\Sites\Enums\DockerBuildMode;
use App\Modules\Sites\Enums\Runtime;
use App\Modules\Sites\Enums\SslStatus;
use App\Packages\Execution\Exceptions\DeploymentStepFailedException;
use App\Packages\Execution\Exceptions\HealthCheckFailedException;
use App\Packages\Execution\PipelineBuilder;
use App\Packages\Execution\Steps\Shared\HealthCheckStep;
use App\Packages\SSH\SSHResult;
use Illuminate\Support\Sleep;

beforeEach(fn () => Sleep::fake());

it('accepts 2xx and 3xx answers', function (string $status): void {
    [, $server, $site, $deployment] = executionFixture();
    $ssh = fakeSsh();
    $ssh->addResponse('curl *', sshSuccess($status));

    (new HealthCheckStep())->run(executionContext($site, $deployment, $server, $ssh));

    $ssh->assertCommandCount(1);
    Sleep::assertNeverSlept();
})->with(['200', '204', '302']);

it('requests the site on this server, over https when its certificate is active', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::PHP, [
        'health_check_path' => "/up?a=1&b='x'",
        'ssl_status' => SslStatus::ACTIVE,
    ]);
    $ssh = fakeSsh();
    $ssh->addResponse('curl *', sshSuccess('200'));

    (new HealthCheckStep())->run(executionContext($site, $deployment, $server, $ssh));

    expect($ssh->getExecutedCommands()[0])
        ->toContain("--resolve 'app.example.test:443:127.0.0.1'")
        ->toEndWith(escapeshellarg("https://app.example.test/up?a=1&b='x'"));
});

it('retries while services restart', function (): void {
    [, $server, $site, $deployment] = executionFixture();
    $ssh = fakeSsh();
    $ssh->addSequence('curl *', sshSuccess('502'), sshSuccess('502'), sshSuccess('200'));

    (new HealthCheckStep())->run(executionContext($site, $deployment, $server, $ssh));

    $ssh->assertCommandCount(3);
    Sleep::assertSleptTimes(2);
});

it('fails with the last status after every attempt', function (): void {
    [, $server, $site, $deployment] = executionFixture();
    $ssh = fakeSsh();
    $ssh->addSequence('curl *', ...array_fill(0, HealthCheckStep::ATTEMPTS, sshSuccess('500')));

    expect(fn () => (new HealthCheckStep())->run(executionContext($site, $deployment, $server, $ssh)))
        ->toThrow(HealthCheckFailedException::class, 'GET http://app.example.test/ returned 500 after 5 attempts.');
});

it('reports a site that does not respond', function (): void {
    [, $server, $site, $deployment] = executionFixture();
    $ssh = fakeSsh();
    $ssh->addSequence('curl *', ...array_fill(
        0,
        HealthCheckStep::ATTEMPTS,
        new SSHResult('curl', 7, '000', 'curl: (7) Connection refused', 0.1),
    ));

    expect(fn () => (new HealthCheckStep())->run(executionContext($site, $deployment, $server, $ssh)))
        ->toThrow(HealthCheckFailedException::class, 'did not respond (curl: (7) Connection refused)');
});

it('does not call a site unhealthy when curl is missing', function (): void {
    [, $server, $site, $deployment] = executionFixture();
    $ssh = fakeSsh();
    $ssh->addResponse('curl *', new SSHResult('curl', 127, '', 'curl: command not found', 0.1));

    try {
        (new HealthCheckStep())->run(executionContext($site, $deployment, $server, $ssh));
        $this->fail('Expected the step to fail.');
    } catch (DeploymentStepFailedException $exception) {
        expect($exception)->not->toBeInstanceOf(HealthCheckFailedException::class)
            ->and($exception->getMessage())->toContain('curl is not installed');
    }
});

it('runs before old releases are pruned, only when enabled', function (array $site, string $cleanup): void {
    [, , $siteModel, $deployment] = executionFixture($site['runtime'] ?? Runtime::PHP, $site);
    $names = static fn (): array => array_map(
        static fn ($step): string => $step->name(),
        (new PipelineBuilder())->build($siteModel, $deployment),
    );

    expect($names())->not->toContain('health-check');

    $siteModel->health_check_enabled = true;
    $steps = $names();

    expect(array_search('health-check', $steps, true))->toBe(array_search($cleanup, $steps, true) - 1);
})->with([
    'php' => [[], 'cleanup-old-releases'],
    'docker' => [[
        'runtime' => Runtime::DOCKER,
        'deploy_mode' => DeployMode::DOCKER,
        'docker_build_mode' => DockerBuildMode::BUILD,
    ], 'cleanup-old-releases'],
    'docker pull' => [[
        'runtime' => Runtime::DOCKER,
        'deploy_mode' => DeployMode::DOCKER,
        'docker_build_mode' => DockerBuildMode::PULL,
        'docker_image' => 'ghcr.io/helix/app:latest',
    ], 'docker-cleanup'],
]);

it('also checks the site after a rollback', function (): void {
    [, , $site] = executionFixture(Runtime::PHP, ['health_check_enabled' => true]);

    $steps = (new PipelineBuilder())->buildRollback($site);

    expect(end($steps))->toBeInstanceOf(HealthCheckStep::class);
});
