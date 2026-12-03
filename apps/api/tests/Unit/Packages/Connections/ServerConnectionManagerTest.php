<?php

declare(strict_types=1);

use App\Modules\Credentials\CredentialVault;
use App\Modules\Servers\Enums\ConnectionType;
use App\Modules\Servers\Models\Server;
use App\Packages\Agent\AgentConnection;
use App\Packages\Agent\AgentGateway;
use App\Packages\Agent\Exceptions\AgentConnectionException;
use App\Packages\Connections\ServerConnectionManager;
use App\Packages\SSH\FakeSSHConnection;
use App\Packages\SSH\SSHManager;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

it('connects to SSH servers through the SSH manager', function (string $method): void {
    $server = new Server();
    $connection = new FakeSSHConnection();
    $vault = app(CredentialVault::class);

    $ssh = Mockery::mock(SSHManager::class);
    $ssh->shouldReceive($method)->once()->with($server, $vault)->andReturn($connection);

    expect((new ServerConnectionManager($ssh, $vault, app(AgentGateway::class)))->{$method}($server))->toBe($connection);
})->with(['connect', 'connectAndVerify']);

it('uses SSH for servers stored without a connection type', function (): void {
    [, $server] = executionFixture();

    // As for servers that existed before the column did.
    $row = collect((array) DB::table('servers')->find($server->getKey()))
        ->except(['id', 'connection_type'])
        ->all();
    $id = (string) Str::uuid();
    DB::table('servers')->insert(['id' => $id, ...$row]);

    $stored = Server::query()->withoutGlobalScope('owned_by_organization')->findOrFail($id);

    expect($stored->connection_type)->toBe(ConnectionType::SSH);
});

it('needs a credential before an SSH server has a connection', function (): void {
    $server = new Server();
    expect($server->hasConnection())->toBeFalse();

    $server->credential_id = (string) Str::uuid();
    expect($server->hasConnection())->toBeTrue();
});

it('connects to servers with an agent through the gateway', function (bool $asRoot, string $user): void {
    [$server] = agentFixture();
    installAgent($server);
    fakeGateway([accepted(), exited(1)]);

    $connection = app(ServerConnectionManager::class)->connectAndVerify($server->fresh(), $asRoot);

    expect($connection)->toBeInstanceOf(AgentConnection::class);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT' && $request->data()['user'] === $user);
})->with([[false, 'deploy'], [true, 'root']]);

it('cannot connect before the agent is installed', function (): void {
    $server = new Server();
    $server->connection_type = ConnectionType::AGENT;

    expect(fn () => app(ServerConnectionManager::class)->connect($server))
        ->toThrow(AgentConnectionException::class, 'not installed');
});
