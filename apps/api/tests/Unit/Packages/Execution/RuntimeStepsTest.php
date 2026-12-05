<?php

declare(strict_types=1);

use App\Modules\Sites\Enums\DeployMode;
use App\Modules\Sites\Enums\DockerBuildMode;
use App\Modules\Sites\Enums\Runtime;
use App\Packages\Execution\Exceptions\DeploymentStepFailedException;
use App\Packages\Execution\Exceptions\HealthCheckFailedException;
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
use App\Packages\Execution\Steps\Python\CollectStaticStep;
use App\Packages\Execution\Steps\Python\InstallPythonDepsStep;
use App\Packages\Execution\Steps\Python\ReloadPythonProcessStep;
use App\Packages\Execution\Support\SiteProcess;

it('node install npm runs npm ci', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::NODEJS);
    $ssh = fakeSsh();
    queueSshResponses($ssh, ['*npm ci*' => sshSuccess()]);
    $ctx = executionContext($site, $deployment, $server, $ssh);

    (new InstallNpmDepsNodeStep())->run($ctx);

    $ssh->assertCommandExecuted('*npm ci*');
});

it('node build assets runs npm run build', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::NODEJS);
    $ssh = fakeSsh();
    queueSshResponses($ssh, ['*npm run build*' => sshSuccess()]);
    $ctx = executionContext($site, $deployment, $server, $ssh);

    (new BuildNodeAssetsStep())->run($ctx);

    $ssh->assertCommandExecuted('*npm run build*');
});

it('always installs the packages of a node site, which it needs to run', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::NODEJS);
    $site->forceFill(['build_assets' => false])->save();
    $ctx = executionContext($site, $deployment, $server, fakeSsh());

    expect((new InstallNpmDepsNodeStep())->isSkippable($ctx))->toBeFalse();
});

it('node build assets is skippable when build assets is disabled', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::NODEJS);
    $site->forceFill(['build_assets' => false])->save();
    $ctx = executionContext($site, $deployment, $server, fakeSsh());

    expect((new BuildNodeAssetsStep())->isSkippable($ctx))->toBeTrue();
});

it('starts a node site with pm2 and waits for its port', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::NODEJS, ['app_port' => 3001]);
    $ssh = fakeSsh();
    queueSshResponses($ssh, ['[[] ! -f *' => sshFailure(), 'cd *pm2 start*' => sshSuccess(), 'bash -c *' => sshSuccess()]);

    (new ReloadPM2Step)->run(executionContext($site, $deployment, $server, $ssh));

    $config = $ssh->getUploads()['/var/www/app.example.test/shared/helix-pm2.config.cjs'];
    expect($config)->toContain(SiteProcess::MARKER)
        ->toContain('name: "app.example.test"')
        ->toContain('cwd: "/var/www/app.example.test/current"')
        ->toContain('...env, ...{"PORT":"3001"}');
    $ssh->assertCommandExecuted("cd '/var/www/app.example.test/shared'*pm2 delete 'app.example.test'*pm2 start *helix-pm2.config.cjs*pm2 save --force");
    $ssh->assertCommandExecuted('bash -c */dev/tcp/127.0.0.1/3001*error.log*');
});

it('only reloads a pm2 process that someone set up by hand', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::NODEJS, ['app_port' => 3001]);
    $ssh = fakeSsh();
    queueSshResponses($ssh, ['[[] ! -f *' => sshSuccess(), 'pm2 reload *' => sshSuccess()]);

    (new ReloadPM2Step)->run(executionContext($site, $deployment, $server, $ssh));

    $ssh->assertCommandExecuted("pm2 reload 'app.example.test'");
    expect($ssh->getUploads())->toBe([]);
});

it('counts an app that does not listen as a failed health check', function (Runtime $runtime): void {
    [, $server, $site, $deployment] = executionFixture($runtime, ['app_port' => 3001]);
    $ssh = fakeSsh();
    queueSshResponses($ssh, ['bash -c *' => sshFailure('broken'), '*' => [sshFailure(), sshSuccess(), sshSuccess()]]);
    $step = $runtime === Runtime::GO ? new RestartGoServiceStep : new ReloadPM2Step;

    expect(fn () => $step->run(executionContext($site, $deployment, $server, $ssh)))
        ->toThrow(HealthCheckFailedException::class, 'does not accept connections on port 3001');
})->with([Runtime::NODEJS, Runtime::GO]);

it('python install deps runs pip install', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::PYTHON);
    $ssh = fakeSsh();
    queueSshResponses($ssh, ['*pip install*' => sshSuccess()]);
    $ctx = executionContext($site, $deployment, $server, $ssh);

    (new InstallPythonDepsStep())->run($ctx);

    $ssh->assertCommandExecuted('*pip install -r requirements.txt*');
});

it('collect static is skippable without manage.py', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::PYTHON);
    $ssh = fakeSsh();
    queueSshResponses($ssh, ['test -f *' => sshFailure()]);
    $ctx = executionContext($site, $deployment, $server, $ssh);

    expect((new CollectStaticStep())->isSkippable($ctx))->toBeTrue();
});

it('collect static runs manage.py collectstatic', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::PYTHON);
    $ssh = fakeSsh();
    queueSshResponses($ssh, ['*collectstatic*' => sshSuccess()]);
    $ctx = executionContext($site, $deployment, $server, $ssh);

    (new CollectStaticStep())->run($ctx);

    $ssh->assertCommandExecuted('*collectstatic --noinput*');
});

it('reload python process reloads gunicorn service', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::PYTHON);
    $ssh = fakeSsh();
    queueSshResponses($ssh, ['*systemctl reload*' => sshSuccess()]);
    $ctx = executionContext($site, $deployment, $server, $ssh);

    (new ReloadPythonProcessStep())->run($ctx);

    $ssh->assertCommandExecuted('*gunicorn-app.example.test*');
});

it('go download binary runs go build', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::GO);
    $ssh = fakeSsh();
    queueSshResponses($ssh, ['*go build*' => sshSuccess()]);
    $ctx = executionContext($site, $deployment, $server, $ssh);

    (new DownloadBinaryStep())->run($ctx);

    $ssh->assertCommandExecuted('*go build -o*');
});

it('go replace binary copies built artifact', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::GO);
    $ssh = fakeSsh();
    queueSshResponses($ssh, ['sudo cp *' => sshSuccess()]);
    $ctx = executionContext($site, $deployment, $server, $ssh);

    (new ReplaceBinaryStep())->run($ctx);

    $ssh->assertCommandExecuted('sudo cp *');
});

it('sets up a service for a go site and waits for its port', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::GO, ['app_port' => 3002, 'go_service_name' => null, 'go_binary_path' => null]);
    $ssh = fakeSsh();
    queueSshResponses($ssh, [
        'systemctl cat *' => sshFailure(),
        'sudo cp *' => sshSuccess(),
        'sudo systemctl restart *' => sshSuccess(),
        'bash -c *' => sshSuccess(),
    ]);

    (new RestartGoServiceStep())->run(executionContext($site, $deployment, $server, $ssh));

    expect($ssh->getUploads()['/var/www/app.example.test/shared/helix.service'])
        ->toContain(SiteProcess::MARKER)
        ->toContain("User=deploy\n")
        ->toContain("EnvironmentFile=/var/www/app.example.test/shared/.env\n")
        ->toContain("ExecStart=/usr/bin/env PORT=3002 /usr/local/bin/app.example.test\n");
    $ssh->assertCommandExecuted("sudo cp *'/etc/systemd/system/app.example.test.service'*daemon-reload*enable 'app.example.test'*");
    $ssh->assertCommandExecuted("sudo systemctl restart 'app.example.test'");
    $ssh->assertCommandExecuted('bash -c */dev/tcp/127.0.0.1/3002*journalctl*');
});

it('replaces only its own service', function (string $unit, bool $replaced): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::GO, ['app_port' => 3002]);
    $ssh = fakeSsh();
    queueSshResponses($ssh, ['systemctl cat *' => sshSuccess($unit), '*' => [sshSuccess(), sshSuccess(), sshSuccess()]]);

    (new RestartGoServiceStep())->run(executionContext($site, $deployment, $server, $ssh));

    $ssh->assertCommandExecuted("sudo systemctl restart 'app.example.test'");
    expect($ssh->getUploads() !== [])->toBe($replaced);
})->with([
    'its own' => ['# '.SiteProcess::MARKER, true],
    'set up by hand' => ['[Service]', false],
]);

it('docker login runs when registry is configured', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::DOCKER, [
        'deploy_mode' => DeployMode::DOCKER,
        'docker_registry' => 'ghcr.io',
    ]);
    $ssh = fakeSsh();
    queueSshResponses($ssh, ['docker login *' => sshSuccess()]);
    $ctx = executionContext($site, $deployment, $server, $ssh);

    (new DockerLoginStep())->run($ctx);

    $ssh->assertCommandExecuted('docker login *ghcr.io*');
});

it('docker build falls back to docker build in release path without compose file', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::DOCKER, [
        'deploy_mode' => DeployMode::DOCKER,
        'docker_build_mode' => DockerBuildMode::BUILD,
        'docker_image' => 'helix/app:latest',
        'docker_compose_path' => '',
    ]);
    $ssh = fakeSsh();
    queueSshResponses($ssh, ['docker build *' => sshSuccess()]);
    $ctx = executionContext($site, $deployment, $server, $ssh);

    (new DockerBuildStep())->run($ctx);

    $ssh->assertCommandExecuted('docker build -t *helix/app:latest*');
});

it('docker build uses the long-running SSH timeout', function (): void {
    config(['helixdeploy.deployment_timeout_minutes' => 30]);

    [, $server, $site, $deployment] = executionFixture(Runtime::DOCKER, [
        'deploy_mode' => DeployMode::DOCKER,
        'docker_build_mode' => DockerBuildMode::BUILD,
        'docker_image' => 'helix/app:latest',
        'docker_compose_path' => '',
    ]);
    $ssh = fakeSsh();
    queueSshResponses($ssh, ['docker build *' => sshSuccess()]);
    $ctx = executionContext($site, $deployment, $server, $ssh);

    (new DockerBuildStep())->run($ctx);

    $ssh->assertCommandTimeout('docker build *', 1800);
});

it('docker compose up uses the long-running SSH timeout', function (): void {
    config(['helixdeploy.deployment_timeout_minutes' => 30]);

    [, $server, $site, $deployment] = executionFixture(Runtime::DOCKER, [
        'deploy_mode' => DeployMode::DOCKER,
        'docker_compose_path' => 'docker-compose.yml',
    ]);
    $ssh = fakeSsh();
    queueSshResponses($ssh, ['*docker-compose*-f*up -d*' => sshSuccess()]);
    $ctx = executionContext($site, $deployment, $server, $ssh);

    (new DockerComposeUpStep())->run($ctx);

    $ssh->assertCommandTimeout('*up -d*', 1800);
});

it('docker pull uses the long-running SSH timeout', function (): void {
    config(['helixdeploy.deployment_timeout_minutes' => 30]);

    [, $server, $site, $deployment] = executionFixture(Runtime::DOCKER, [
        'deploy_mode' => DeployMode::DOCKER,
        'docker_image' => 'ghcr.io/helix/app:latest',
    ]);
    $ssh = fakeSsh();
    queueSshResponses($ssh, ['docker pull *' => sshSuccess()]);
    $ctx = executionContext($site, $deployment, $server, $ssh);

    (new DockerPullStep())->run($ctx);

    $ssh->assertCommandTimeout('docker pull *', 1800);
});

it('docker build uses compose build when compose path is relative to release', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::DOCKER, [
        'deploy_mode' => DeployMode::DOCKER,
        'docker_build_mode' => DockerBuildMode::BUILD,
        'docker_compose_path' => 'infrastructure/docker-compose.yml',
    ]);
    $ssh = fakeSsh();
    queueSshResponses($ssh, ['*docker-compose*-f*build*' => sshSuccess()]);
    $ctx = executionContext($site, $deployment, $server, $ssh);

    (new DockerBuildStep())->run($ctx);

    $commands = $ssh->getExecutedCommands();
    expect($commands)->toHaveCount(1)
        ->and($commands[0])->toContain('docker compose')
        ->and($commands[0])->toContain('docker-compose')
        ->and($commands[0])->toContain(' -p ')
        ->and($commands[0])->toContain($ctx->releasePath.'/infrastructure/docker-compose.yml')
        ->and($commands[0])->toContain('build')
        ->and($commands[0])->toContain('touch ')
        ->and($commands[0])->toContain('/.env');
});

it('docker build uses configured compose project name', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::DOCKER, [
        'deploy_mode' => DeployMode::DOCKER,
        'docker_build_mode' => DockerBuildMode::BUILD,
        'docker_compose_path' => 'infrastructure/docker-compose.yml',
        'compose_project_name' => 'helixdeploy',
    ]);
    $ssh = fakeSsh();
    queueSshResponses($ssh, ['*docker-compose*-f*build*' => sshSuccess()]);
    $ctx = executionContext($site, $deployment, $server, $ssh);

    (new DockerBuildStep())->run($ctx);

    $commands = $ssh->getExecutedCommands();
    expect($commands)->toHaveCount(1)
        ->and($commands[0])->toContain("-p 'helixdeploy'")
        ->and($commands[0])->toContain('build');
});

it('docker login is skippable without registry', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::DOCKER, [
        'deploy_mode' => DeployMode::DOCKER,
        'docker_registry' => null,
    ]);
    $ctx = executionContext($site, $deployment, $server, fakeSsh());

    expect((new DockerLoginStep())->isSkippable($ctx))->toBeTrue();
});

it('docker pull runs docker pull with image', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::DOCKER, [
        'deploy_mode' => DeployMode::DOCKER,
        'docker_image' => 'ghcr.io/helix/app:latest',
    ]);
    $ssh = fakeSsh();
    queueSshResponses($ssh, ['docker pull *' => sshSuccess()]);
    $ctx = executionContext($site, $deployment, $server, $ssh);

    (new DockerPullStep())->run($ctx);

    $ssh->assertCommandExecuted('docker pull *ghcr.io/helix/app:latest*');
});

it('docker compose up never force-removes the project containers', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::DOCKER, [
        'deploy_mode' => DeployMode::DOCKER,
        'docker_compose_path' => 'docker-compose.yml',
        'compose_project_name' => 'galaxy',
    ]);
    $ssh = fakeSsh();
    queueSshResponses($ssh, ['*up -d*' => sshSuccess()]);
    $ctx = executionContext($site, $deployment, $server, $ssh);

    (new DockerComposeUpStep())->run($ctx);

    $commands = $ssh->getExecutedCommands();
    expect($commands)->toHaveCount(1)
        ->and($commands[0])->toContain("docker compose -p 'galaxy' -f '".$ctx->releasePath."/docker-compose.yml' up -d --remove-orphans;")
        ->and($commands[0])->not->toContain('docker rm -f')
        ->and($commands[0])->not->toContain('docker ps -aq')
        // V1 recovery is limited to the services compose was recreating.
        ->and($commands[0])->toContain('helix_dc stop $helix_services')
        ->and($commands[0])->toContain('ContainerConfig');
});

it('docker compose up resolves absolute compose path', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::DOCKER, [
        'deploy_mode' => DeployMode::DOCKER,
        'docker_compose_path' => '/var/www/app.example.test/shared/docker-compose.yml',
    ]);
    $ssh = fakeSsh();
    queueSshResponses($ssh, ['*docker-compose*-f*up -d*' => sshSuccess()]);
    $ctx = executionContext($site, $deployment, $server, $ssh);

    (new DockerComposeUpStep())->run($ctx);

    $commands = $ssh->getExecutedCommands();
    expect($commands)->toHaveCount(1)
        ->and($commands[0])->toContain('docker compose')
        ->and($commands[0])->toContain('docker-compose')
        ->and($commands[0])->toContain(' -p ')
        ->and($commands[0])->toContain('/var/www/app.example.test/shared/docker-compose.yml')
        ->and($commands[0])->toContain('up -d')
        ->and($commands[0])->toContain('/.env');
});

it('docker compose up resolves relative compose path against release', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::DOCKER, [
        'deploy_mode' => DeployMode::DOCKER,
        'docker_compose_path' => 'infrastructure/docker-compose.yml',
    ]);
    $ssh = fakeSsh();
    queueSshResponses($ssh, ['*docker-compose*-f*up -d*' => sshSuccess()]);
    $ctx = executionContext($site, $deployment, $server, $ssh);

    (new DockerComposeUpStep())->run($ctx);

    $commands = $ssh->getExecutedCommands();
    expect($commands)->toHaveCount(1)
        ->and($commands[0])->toContain($ctx->releasePath.'/infrastructure/docker-compose.yml')
        ->and($commands[0])->toContain('up -d')
        ->and($commands[0])->toContain('docker-compose')
        ->and($commands[0])->toContain(' -p ')
        ->and($commands[0])->toContain($ctx->sharedPath.'/.env');
});

it('docker cleanup prunes dangling images and only this project\'s stopped containers', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::DOCKER, [
        'deploy_mode' => DeployMode::DOCKER,
        'compose_project_name' => 'galaxy',
    ]);
    $ssh = fakeSsh();
    queueSshResponses($ssh, [
        'docker image prune*' => sshSuccess(),
        'docker container prune*' => sshSuccess(),
    ]);
    $ctx = executionContext($site, $deployment, $server, $ssh);

    (new DockerCleanupStep())->run($ctx);

    expect($ssh->getExecutedCommands())->toBe([
        'docker image prune -f',
        "docker container prune -f --filter 'label=com.docker.compose.project=galaxy'",
    ]);
});

it('docker cleanup uses the long-running SSH timeout', function (): void {
    config(['helixdeploy.deployment_timeout_minutes' => 30]);

    [, $server, $site, $deployment] = executionFixture(Runtime::DOCKER, ['deploy_mode' => DeployMode::DOCKER]);
    $ssh = fakeSsh();
    queueSshResponses($ssh, [
        'docker image prune*' => sshSuccess(),
        'docker container prune*' => sshSuccess(),
    ]);
    $ctx = executionContext($site, $deployment, $server, $ssh);

    (new DockerCleanupStep())->run($ctx);

    $ssh->assertCommandTimeout('docker image prune*', 1800);
    $ssh->assertCommandTimeout('docker container prune*', 1800);
});

it('docker cleanup treats prune failures as non-fatal', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::DOCKER, ['deploy_mode' => DeployMode::DOCKER]);
    $ssh = fakeSsh();
    queueSshResponses($ssh, [
        'docker image prune*' => sshFailure('prune busy'),
    ]);
    $ctx = executionContext($site, $deployment, $server, $ssh);

    (new DockerCleanupStep())->run($ctx);

    $ssh->assertCommandExecuted('docker image prune*');
    $ssh->assertCommandNotExecuted('docker container prune*');
});

it('docker pull failure throws deployment step failed exception', function (): void {
    [, $server, $site, $deployment] = executionFixture(Runtime::DOCKER, [
        'deploy_mode' => DeployMode::DOCKER,
        'docker_image' => 'ghcr.io/helix/app:latest',
    ]);
    $ssh = fakeSsh();
    queueSshResponses($ssh, ['docker pull *' => sshFailure('denied')]);
    $ctx = executionContext($site, $deployment, $server, $ssh);

    expect(fn () => (new DockerPullStep())->run($ctx))
        ->toThrow(DeploymentStepFailedException::class);
});
