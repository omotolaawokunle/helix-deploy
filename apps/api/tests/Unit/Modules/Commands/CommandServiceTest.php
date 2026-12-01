<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Commands\Enums\CommandStatus;
use App\Modules\Commands\Exceptions\DangerousCommandException;
use App\Modules\Commands\Models\Command;
use App\Modules\Commands\Services\CommandCancellationService;
use App\Modules\Commands\Services\CommandService;
use App\Modules\Commands\Services\DangerousCommandGuard;
use App\Modules\Credentials\CredentialVault;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Servers\Models\Server;
use App\Modules\Teams\Enums\TeamRole;
use App\Packages\SSH\FakeSSHConnection;
use App\Packages\SSH\SSHManager;
use App\Packages\SSH\SSHResult;
use Illuminate\Support\Str;

it('throws before ssh manager is called for blocked commands', function (): void {
    [$server, $actor, $org] = commandServiceFixture();

    $sshManager = \Mockery::mock(SSHManager::class);
    $sshManager->shouldNotReceive('connect');

    $service = new CommandService(
        dangerousCommandGuard: new DangerousCommandGuard(),
        sshManager: $sshManager,
        credentialVault: app(CredentialVault::class),
        cancellationService: new CommandCancellationService(),
    );

    expect(fn () => $service->queue($server, 'rm -rf /', $actor, $org))
        ->toThrow(DangerousCommandException::class);
});

it('records command execution without output in audit log', function (): void {
    [$server, $actor, $org] = commandServiceFixture();

    $fake = (new FakeSSHConnection())->connect();
    $fake->addResponse('*uptime', new SSHResult(
        command: 'uptime',
        exitCode: 0,
        stdout: "up 1 day\n",
        stderr: '',
        duration: 0.1,
    ));

    $this->mock(SSHManager::class, function ($mock) use ($fake): void {
        $mock->shouldReceive('connect')->once()->andReturn($fake);
    });

    $service = app(CommandService::class);
    $queued = $service->queue($server, 'uptime', $actor, $org);
    $command = $service->execute($queued);

    expect($command->output)->toContain('up 1 day')
        ->and($command->status)->toBe(CommandStatus::COMPLETED);

    $audit = AuditLog::query()
        ->where('operation', 'command.executed')
        ->where('resource_id', (string) $command->getKey())
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit?->after_state)->toMatchArray([
            'command_text' => 'uptime',
            'exit_code' => 0,
            'server_id' => (string) $server->getKey(),
            'status' => CommandStatus::COMPLETED->value,
        ])
        ->and(json_encode($audit?->after_state))->not->toContain('up 1 day');
});

it('marks queued command cancelled without connecting when cancellation is already requested', function (): void {
    [$server, $actor, $org] = commandServiceFixture();

    $sshManager = \Mockery::mock(SSHManager::class);
    $sshManager->shouldNotReceive('connect');

    $cancellation = new CommandCancellationService();
    $service = new CommandService(
        dangerousCommandGuard: new DangerousCommandGuard(),
        sshManager: $sshManager,
        credentialVault: app(CredentialVault::class),
        cancellationService: $cancellation,
    );

    $queued = $service->queue($server, 'uptime', $actor, $org);
    $cancellation->request((string) $queued->getKey());

    $command = $service->execute($queued);

    expect($command->status)->toBe(CommandStatus::CANCELLED);
});

it('hides the process and heartbeat markers from command output', function (): void {
    [$server, $actor, $org] = commandServiceFixture();

    $fake = (new FakeSSHConnection())->connect();
    $fake->addResponse('*uptime', new SSHResult(
        command: 'uptime',
        exitCode: 0,
        stdout: "__HELIX_PID__:4321:4321\nup 1 day\n__HELIX_TICK__\nload__HELIX_TICK__ 0.1\n",
        stderr: '',
        duration: 0.1,
    ));

    $this->mock(SSHManager::class, fn ($mock) => $mock->shouldReceive('connect')->once()->andReturn($fake));

    $service = app(CommandService::class);
    $command = $service->execute($service->queue($server, 'uptime', $actor, $org));

    expect($command->output)->toBe("up 1 day\nload 0.1\n")
        ->and($command->status)->toBe(CommandStatus::COMPLETED);
});

it('marks the command failed instead of leaving it running when ssh cannot connect', function (): void {
    [$server, $actor, $org] = commandServiceFixture();

    $this->mock(SSHManager::class, fn ($mock) => $mock->shouldReceive('connect')
        ->andThrow(new \App\Packages\SSH\Exceptions\SSHConnectionException('Connection refused')));

    $service = app(CommandService::class);
    $command = $service->execute($service->queue($server, 'uptime', $actor, $org));

    expect($command->status)->toBe(CommandStatus::FAILED)
        ->and($command->output)->toContain('Connection refused')
        ->and($command->finished_at)->not->toBeNull();
});

it('cancels a silent command on the heartbeat and kills its process group on the server', function (): void {
    [$server, $actor, $org] = commandServiceFixture();

    // Silent command: only the wrapper's PID line and a heartbeat ever arrive.
    $main = (new FakeSSHConnection())->connect();
    $main->addResponse('*sleep 600', new SSHResult(
        command: 'sleep 600',
        exitCode: 0,
        stdout: "__HELIX_PID__:4321:4321\n__HELIX_TICK__\n",
        stderr: '',
        duration: 2.0,
    ));

    $killer = (new FakeSSHConnection())->connect();
    $killer->addResponse('kill -TERM -- -4321*', new SSHResult('kill', 0, '', '', 0.1));

    $this->mock(SSHManager::class, fn ($mock) => $mock->shouldReceive('connect')->twice()->andReturn($main, $killer));

    // The user presses Cancel after the command has started.
    Command::updated(function (Command $command): void {
        if ($command->status === CommandStatus::RUNNING) {
            app(CommandCancellationService::class)->request((string) $command->getKey());
        }
    });

    $service = app(CommandService::class);
    $command = $service->execute($service->queue($server, 'sleep 600', $actor, $org));

    expect($command->status)->toBe(CommandStatus::CANCELLED);
    $killer->assertCommandExecuted('kill -TERM -- -4321*');
});

/**
 * @return array{0: Server, 1: User, 2: Organization}
 */
function commandServiceFixture(): array
{
    $organization = Organization::query()->create([
        'name' => 'Command Service Org',
        'slug' => 'command-service-'.Str::random(6),
        'master_key_encrypted' => '{}',
        'settings' => [],
    ]);
    $organization->generateAndStoreMasterKey();

    $actor = User::factory()->create([
        'current_organization_id' => (string) $organization->getKey(),
    ]);
    $organization->users()->attach($actor->getKey(), ['role' => TeamRole::OWNER->value]);

    $server = Server::query()->withoutGlobalScope('owned_by_organization')->create([
        'organization_id' => (string) $organization->getKey(),
        'hostname' => 'command-service.test',
        'ip_address' => '10.0.0.55',
        'ssh_port' => 22,
        'ssh_user' => 'deploy',
        'provider' => 'generic',
        'status' => 'active',
        'management_mode' => 'managed',
        'created_by' => (string) $actor->getKey(),
        'tags' => [],
        'installed_services' => [],
    ]);

    $credential = \App\Modules\Credentials\Models\Credential::query()->create([
        'organization_id' => (string) $organization->getKey(),
        'credentialable_type' => null,
        'credentialable_id' => null,
        'type' => 'ssh_private_key',
        'name' => 'Command Service Key',
        'encrypted_value' => 'ciphertext',
        'nonce' => 'nonce',
        'key_fingerprint' => 'fp',
        'created_by' => (string) $actor->getKey(),
        'last_used_at' => null,
    ]);
    $server->forceFill(['credential_id' => (string) $credential->getKey()])->save();

    return [$server, $actor, $organization];
}
