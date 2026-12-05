<?php

declare(strict_types=1);

use App\Packages\Execution\Steps\Docker\DockerComposeCli;

const DOCKER_COMPOSE_CLI_TEST_FILE = '/var/www/app/releases/1/docker-compose.yml';

/**
 * The part of the up command that runs when Compose V2 is available.
 */
function composeV2Branch(string $command): string
{
    $start = strpos($command, 'if docker compose version');
    $end = strpos($command, 'elif command -v docker-compose');

    return substr($command, (int) $start, (int) $end - (int) $start);
}

/**
 * The part of the up command that runs when only Compose V1 is available.
 */
function composeV1Branch(string $command): string
{
    $start = strpos($command, 'elif command -v docker-compose');
    $end = strpos($command, 'else echo "Neither docker compose');

    return substr($command, (int) $start, (int) $end - (int) $start);
}

it('builds a compose build command without container purge', function (): void {
    $command = DockerComposeCli::command(DOCKER_COMPOSE_CLI_TEST_FILE, 'build', '/var/www/app/shared/.env', 'myapp');

    expect($command)
        ->toContain("docker compose -p 'myapp' -f '".DOCKER_COMPOSE_CLI_TEST_FILE."' build")
        ->toContain("docker-compose -p 'myapp' -f '".DOCKER_COMPOSE_CLI_TEST_FILE."' build")
        ->not->toContain('docker rm -f')
        ->not->toContain('com.docker.compose.project');
});

it('runs a plain up -d --remove-orphans on compose v2, removing nothing', function (): void {
    $command = DockerComposeCli::upCommand(DOCKER_COMPOSE_CLI_TEST_FILE, '/var/www/app/shared/.env', 'galaxy');
    $v2 = composeV2Branch($command);

    expect($v2)->toBe("if docker compose version >/dev/null 2>&1; then docker compose -p 'galaxy' -f '".DOCKER_COMPOSE_CLI_TEST_FILE."' up -d --remove-orphans; ")
        ->and($command)->not->toContain('docker rm -f')
        ->and($command)->not->toContain('docker ps -aq');
});

it('keeps the env preparation and the stable project name', function (): void {
    $command = DockerComposeCli::upCommand(DOCKER_COMPOSE_CLI_TEST_FILE, '/var/www/app/shared/.env', 'galaxy');

    expect($command)
        ->toStartWith("if [ ! -f '/var/www/app/releases/1/.env' ]; then if [ -f '/var/www/app/shared/.env' ]; then cp ")
        ->toContain("cd '/var/www/app/releases/1' && if docker compose version")
        ->toContain("helix_dc() { docker-compose -p 'galaxy' -f '".DOCKER_COMPOSE_CLI_TEST_FILE."' \"\$@\"; }")
        ->toContain("helix_project='galaxy'")
        ->toEndWith("else echo \"Neither docker compose nor docker-compose is available on this server\" >&2; exit 127;\nfi");
});

it('on compose v1 stops and removes only the services compose was recreating', function (): void {
    $v1 = composeV1Branch(DockerComposeCli::upCommand(DOCKER_COMPOSE_CLI_TEST_FILE, null, 'galaxy'));

    expect($v1)
        ->toContain('if helix_dc up -d >"$helix_log" 2>&1')
        ->toContain("grep -q 'ContainerConfig'")
        // Containers come from the "Recreating <name> ..." lines of compose's own output...
        ->toContain('Recreating \([A-Za-z0-9][A-Za-z0-9_.-]*\) \.\.\.')
        // ...and are mapped to their services by label, within this project only.
        ->toContain('{{ index .Config.Labels "com.docker.compose.service" }}')
        ->toContain('[ "$helix_cproject" != "$helix_project" ]; then continue;')
        // stop honours stop_grace_period; then rm and up again.
        ->toContain('helix_dc stop $helix_services')
        ->toContain('helix_dc rm -f $helix_services')
        ->not->toContain('docker rm -f')
        ->not->toContain('-V')
        ->not->toContain('--renew-anon-volumes')
        ->not->toContain('down');
});

it('on compose v1 removes renamed leftovers of this project one by one, not their services', function (): void {
    $v1 = composeV1Branch(DockerComposeCli::upCommand(DOCKER_COMPOSE_CLI_TEST_FILE, null, 'galaxy'));

    expect($v1)
        ->toContain('docker ps -a --filter "label=com.docker.compose.project=$helix_project" --format \'{{.Names}}\'')
        ->toContain("grep -E '^[0-9a-f]{12}_'")
        // No -f: a running container is never removed.
        ->toContain('docker rm "$helix_name"');
});

it('on compose v1 retries at most three times, then fails with a clear message', function (): void {
    $v1 = composeV1Branch(DockerComposeCli::upCommand(DOCKER_COMPOSE_CLI_TEST_FILE, null, 'galaxy'));

    expect(DockerComposeCli::V1_MAX_RECOVERY_ATTEMPTS)->toBe(3)
        ->and($v1)->toContain("helix_max_attempts=3\n")
        ->and($v1)->toContain('while :; do')
        ->and($v1)->toContain('if [ "$helix_attempt" -ge "$helix_max_attempts" ]; then')
        ->and($v1)->toContain("still fails with KeyError: 'ContainerConfig' after \$helix_max_attempts recovery attempts")
        ->and($v1)->toContain('return 1');
});

it('on compose v1 passes other up failures through without recovery', function (): void {
    $v1 = composeV1Branch(DockerComposeCli::upCommand(DOCKER_COMPOSE_CLI_TEST_FILE, null, 'galaxy'));

    expect($v1)->toContain("if ! grep -q 'ContainerConfig' \"\$helix_log\"; then rm -f \"\$helix_log\"; return \"\$helix_ec\"; fi");
});

it('quotes the compose file and project name', function (): void {
    $command = DockerComposeCli::upCommand("/srv/my app/it's/docker-compose.yml", null, "we'ird");

    expect($command)
        ->toContain("-p 'we'\\''ird' -f '/srv/my app/it'\\''s/docker-compose.yml' up -d --remove-orphans")
        ->toContain("helix_project='we'\\''ird'")
        ->toContain("cd '/srv/my app/it'\\''s' && ");
});

it('up command still works without an explicit project name', function (): void {
    $command = DockerComposeCli::upCommand(DOCKER_COMPOSE_CLI_TEST_FILE, '/var/www/app/shared/.env', null);

    expect($command)
        ->toContain("docker compose -f '".DOCKER_COMPOSE_CLI_TEST_FILE."' up -d --remove-orphans")
        ->toContain("helix_dc() { docker-compose -f '".DOCKER_COMPOSE_CLI_TEST_FILE."' \"\$@\"; }")
        ->toContain("helix_project=''")
        ->not->toContain(' -p ');
});
