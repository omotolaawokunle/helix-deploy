<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Credentials\Models\Credential;
use App\Modules\Servers\Enums\ConnectionType;
use App\Modules\Servers\Enums\ServerStatus;
use App\Modules\Servers\Jobs\DeleteServerJob;
use App\Modules\Servers\Jobs\DisconnectAgentJob;
use App\Modules\Servers\Jobs\VerifyServerConnectionJob;
use App\Modules\Servers\Models\Server;
use App\Modules\Servers\Models\ServerAgent;
use App\Modules\Teams\Enums\TeamRole;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    Queue::fake();
    $this->keyPair = sodium_crypto_sign_keypair();
});

/**
 * Creates the install command and returns its token.
 */
function agentToken(Server $server, User $user): string
{
    $command = test()->actingAs($user)
        ->postJson("/api/v1/servers/{$server->id}/agent")
        ->assertCreated()
        ->json('data.command');
    auth()->forgetGuards();

    expect(preg_match('/HELIX_TOKEN=([0-9a-f]{64}) /', $command, $matches))->toBe(1);

    return $matches[1];
}

/**
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function enrolment(string $token, ?string $keyPair = null, array $changes = []): array
{
    $keyPair ??= test()->keyPair;
    $publicKey = base64_encode(sodium_crypto_sign_publickey($keyPair));

    return [
        'token' => $token,
        'public_key' => $publicKey,
        'signature' => base64_encode(sodium_crypto_sign_detached(
            "helix-agent-enroll-v1\n{$token}\n{$publicKey}",
            sodium_crypto_sign_secretkey($keyPair),
        )),
        'agent_version' => '0.1.0',
        'hostname' => 'web-1',
        'os' => 'linux',
        'arch' => 'arm64',
        ...$changes,
    ];
}

function askForKey(string $agentId, ?string $secret = TEST_GATEWAY_SECRET): TestResponse
{
    return test()->postJson(
        "/api/internal/agents/{$agentId}/authorize",
        ['agent_version' => '0.1.0', 'remote_ip' => '203.0.113.7'],
        $secret === null ? [] : ['Authorization' => 'Bearer '.$secret],
    );
}

it('registers a server that will use the agent', function (): void {
    [, $user, $organization] = agentFixture();

    $response = $this->actingAs($user)->postJson("/api/v1/organizations/{$organization->id}/servers", [
        'name' => 'web', 'hostname' => 'web-1', 'ipAddress' => '203.0.113.5',
        'provider' => 'generic', 'managementMode' => 'managed', 'authMethod' => 'agent',
    ])->assertSuccessful();

    expect($response->json('data.server.connectionType'))->toBe('agent')
        ->and($response->json('data.server.agent'))->toBeNull()
        ->and($response->json('data.publicKey'))->toBeNull()
        ->and($response->json('data.agentInstallation.command'))
        ->toMatch('#^curl -fsSL \'https://panel\.example\.com/agent/install\.sh\' \| sudo HELIX_TOKEN=[0-9a-f]{64} sh$#');

    $server = Server::query()->findOrFail($response->json('data.server.id'));
    expect($server->credential_id)->toBeNull()
        ->and($server->ssh_user)->toBe('deploy')
        ->and($server->status)->toBe(ServerStatus::CONNECTING)
        ->and($server->hasConnection())->toBeFalse();
    Queue::assertNothingPushed();
});

it('still needs the SSH settings for other servers', function (): void {
    [, $user, $organization] = agentFixture();

    $this->actingAs($user)->postJson("/api/v1/organizations/{$organization->id}/servers", [
        'name' => 'web', 'hostname' => 'web-1', 'ipAddress' => '203.0.113.5',
        'provider' => 'generic', 'managementMode' => 'managed', 'authMethod' => 'generate',
    ])->assertJsonValidationErrors(['sshPort', 'sshUser']);
});

it('creates no server when agents are not set up', function (): void {
    [, $user, $organization] = agentFixture();
    config(['helixdeploy.agent.gateway_secret' => '']);
    $servers = Server::query()->count();

    $this->actingAs($user)->postJson("/api/v1/organizations/{$organization->id}/servers", [
        'name' => 'web', 'hostname' => 'web-1', 'ipAddress' => '203.0.113.5',
        'provider' => 'generic', 'managementMode' => 'managed', 'authMethod' => 'agent',
    ])->assertUnprocessable();

    expect(Server::query()->count())->toBe($servers);
});

it('allows the users that the server needs', function (string $user, array $body, ?string $expected): void {
    [$server, $actor] = agentFixture();
    $server->forceFill(['ssh_user' => $user])->save();

    $command = $this->actingAs($actor)->postJson("/api/v1/servers/{$server->id}/agent", $body)->assertCreated()->json('data.command');

    $expected === null
        ? expect($command)->not->toContain('HELIX_USERS')
        : expect($command)->toContain(" HELIX_USERS={$expected} sh");
})->with([
    ['deploy', [], null],
    ['deploy', ['allowRoot' => true], "'deploy,root'"],
    ['root', [], "'root,deploy'"],
    ['ubuntu', [], "'ubuntu'"],
    ["x; reboot'", [], "'x; reboot'\\'''"],
]);

it('refuses a panel address that agents would refuse', function (string $url, bool $works): void {
    [$server, $user] = agentFixture();
    config(['helixdeploy.agent.panel_url' => $url]);

    $this->actingAs($user)->postJson("/api/v1/servers/{$server->id}/agent")->assertStatus($works ? 201 : 422);
})->with([
    ['https://panel.example.com', true],
    ['http://panel.example.com', false],
    ['http://localhost:8085', true],
    ['http://localhost.example.com', false],
]);

it('connects an agent to its server', function (): void {
    [$server, $user] = agentFixture();
    $token = agentToken($server, $user);
    expect($server->fresh()->connection_type)->toBe(ConnectionType::SSH);

    $answer = $this->postJson('/api/v1/agent/enroll', enrolment($token))->assertOk();

    expect($answer->json())->toHaveKeys(['agent_id', 'connect_url'])
        ->and($answer->json('connect_url'))->toBe('wss://panel.example.com/agent/v1/connect');
    $server = $server->fresh();
    expect($server->connection_type)->toBe(ConnectionType::AGENT)
        ->and($server->status)->toBe(ServerStatus::CONNECTING)
        ->and($server->hasConnection())->toBeTrue()
        ->and($server->agent->agent_id)->toBe($answer->json('agent_id'))
        ->and($server->agent->hostname)->toBe('web-1');

    askForKey($answer->json('agent_id'))->assertOk()
        ->assertExactJson(['public_key' => base64_encode(sodium_crypto_sign_publickey($this->keyPair))]);

    Queue::assertPushed(VerifyServerConnectionJob::class, fn ($job): bool => $job->serverId === $server->id && $job->delay !== null);
    Queue::assertNotPushed(DisconnectAgentJob::class);

    $this->actingAs($user)->getJson("/api/v1/servers/{$server->id}")
        ->assertJsonPath('data.connectionType', 'agent')
        ->assertJsonPath('data.agent.version', '0.1.0');
});

it('stores only a hash of the token', function (): void {
    [$server, $user] = agentFixture();
    $token = agentToken($server, $user);

    expect(ServerAgent::query()->firstOrFail()->getAttributes())->toContain(hash('sha256', $token))->not->toContain($token)
        ->and(AuditLog::query()->get()->toJson())->not->toContain($token)->toContain('server.agent_installation_created');
});

it('repeats the answer for the same token and key', function (): void {
    [$server, $user] = agentFixture();
    $body = enrolment(agentToken($server, $user));

    $first = $this->postJson('/api/v1/agent/enroll', $body)->assertOk()->json();
    $second = $this->postJson('/api/v1/agent/enroll', $body)->assertOk()->json();

    expect($second)->toBe($first)
        ->and(AuditLog::query()->where('operation', 'server.agent_enrolled')->count())->toBe(1);
});

it('refuses a used token with another key', function (): void {
    [$server, $user] = agentFixture();
    $token = agentToken($server, $user);
    $id = $this->postJson('/api/v1/agent/enroll', enrolment($token))->json('agent_id');

    $this->postJson('/api/v1/agent/enroll', enrolment($token, sodium_crypto_sign_keypair()))->assertConflict();

    expect($server->fresh()->agent->agent_id)->toBe($id);
});

it('refuses tokens that are unknown, replaced or expired', function (): void {
    [$server, $user] = agentFixture();
    $this->postJson('/api/v1/agent/enroll', enrolment(str_repeat('a', 64)))->assertUnauthorized();

    $replaced = agentToken($server, $user);
    $token = agentToken($server, $user);
    $this->postJson('/api/v1/agent/enroll', enrolment($replaced))->assertUnauthorized();

    $this->travel(31)->minutes();
    $this->postJson('/api/v1/agent/enroll', enrolment($token))->assertUnauthorized();
    expect($server->fresh()->connection_type)->toBe(ConnectionType::SSH);
});

it('refuses an agent that does not have the private key', function (array $changes): void {
    [$server, $user] = agentFixture();

    $this->postJson('/api/v1/agent/enroll', enrolment(agentToken($server, $user), null, $changes))->assertUnprocessable();

    expect($server->fresh()->agent->isEnrolled())->toBeFalse();
})->with([
    'another key' => [['public_key' => base64_encode(str_repeat('k', 32))]],
    'short key' => [['public_key' => base64_encode('short')]],
    'other signature' => [['signature' => base64_encode(str_repeat('s', 64))]],
    'short signature' => [['signature' => base64_encode('short')]],
    'not base64' => [['signature' => '!!!']],
    'no signature' => [['signature' => null]],
    'a list' => [['public_key' => ['x']]],
]);

it('accepts what the Go agent sends', function (): void {
    [$server, $user] = agentFixture();
    agentToken($server, $user);
    // Made by protocol.SignEnroll with a key of 32 bytes that are all 7.
    $vector = json_decode((string) file_get_contents(base_path('tests/Fixtures/agent-enrolment.json')), true);
    $server->agent()->firstOrFail()->forceFill(['token_hash' => hash('sha256', $vector['token'])])->save();

    $this->postJson('/api/v1/agent/enroll', $vector)->assertOk();
});

it('replaces the key when a server is connected again', function (): void {
    [$server, $user] = agentFixture();
    $old = $this->postJson('/api/v1/agent/enroll', enrolment(agentToken($server, $user)))->json('agent_id');
    $token = agentToken($server, $user);
    askForKey($old)->assertOk(); // Works until the new agent is there.

    $new = $this->postJson('/api/v1/agent/enroll', enrolment($token, sodium_crypto_sign_keypair()))->assertOk()->json('agent_id');

    expect($new)->not->toBe($old);
    askForKey($old)->assertNotFound();
    askForKey($new)->assertOk();
    Queue::assertPushed(DisconnectAgentJob::class, fn (DisconnectAgentJob $job): bool => $job->agentId === $old);
});

it('gives keys only to the gateway', function (?string $configured, ?string $sent): void {
    [$server] = agentFixture();
    $agent = installAgent($server);
    config(['helixdeploy.agent.gateway_secret' => $configured]);

    askForKey($agent->agent_id, $sent)->assertUnauthorized();
})->with([
    'no secret' => [TEST_GATEWAY_SECRET, null],
    'wrong secret' => [TEST_GATEWAY_SECRET, 'wrong'],
    'nothing configured' => ['', ''],
    'too short to be used' => ['short', 'short'],
]);

it('does not know other agents', function (): void {
    agentFixture();

    askForKey((string) Str::uuid())->assertNotFound();
    askForKey('not-a-uuid')->assertNotFound();
});

it('goes back to SSH when the agent is revoked and there is a key', function (): void {
    [, $server, $user] = databaseFixture();
    agentSettings();
    $agent = installAgent($server);

    $this->actingAs($user)->deleteJson("/api/v1/servers/{$server->id}/agent")->assertNoContent();

    expect($server->fresh()->connection_type)->toBe(ConnectionType::SSH)
        ->and($server->fresh()->status)->toBe(ServerStatus::CONNECTING)
        ->and(AuditLog::query()->where('operation', 'server.agent_revoked')->count())->toBe(1);
    askForKey($agent->agent_id)->assertNotFound();
    Queue::assertPushed(VerifyServerConnectionJob::class);
    Queue::assertPushed(DisconnectAgentJob::class, fn (DisconnectAgentJob $job): bool => $job->agentId === $agent->agent_id);
});

it('leaves a server without a key disconnected when the agent is revoked', function (): void {
    [$server, $user] = agentFixture();
    $server->forceFill(['credential_id' => null])->save();
    installAgent($server);

    $this->actingAs($user)->deleteJson("/api/v1/servers/{$server->id}/agent")->assertNoContent();

    expect($server->fresh()->connection_type)->toBe(ConnectionType::AGENT)
        ->and($server->fresh()->status)->toBe(ServerStatus::DISCONNECTED)
        ->and($server->fresh()->hasConnection())->toBeFalse();
    Queue::assertNotPushed(VerifyServerConnectionJob::class);
});

it('deletes the SSH key of a server that uses the agent', function (): void {
    [, $server, $user] = databaseFixture();
    $keyId = $server->credential_id;
    installAgent($server);
    $this->actingAs($user)->getJson("/api/v1/servers/{$server->id}")->assertJsonPath('data.hasSshKey', true);

    $this->actingAs($user)->deleteJson("/api/v1/servers/{$server->id}/ssh-key")->assertNoContent();
    $this->actingAs($user)->deleteJson("/api/v1/servers/{$server->id}/ssh-key")->assertNoContent();

    $this->actingAs($user)->getJson("/api/v1/servers/{$server->id}")->assertJsonPath('data.hasSshKey', false);
    expect(Credential::query()->whereKey($keyId)->exists())->toBeFalse()
        ->and(AuditLog::query()->where('operation', 'server.ssh_key_deleted')->count())->toBe(1);
});

it('keeps the SSH key while the server needs it', function (): void {
    [, $server, $user] = databaseFixture();
    agentSettings();
    agentToken($server, $user); // An unused command is not enough.

    $this->actingAs($user)->deleteJson("/api/v1/servers/{$server->id}/ssh-key")->assertConflict();

    expect($server->fresh()->credential_id)->not->toBeNull();
});

it('withdraws an unused token, and leaves an SSH server as it is', function (): void {
    [$server, $user] = agentFixture();
    $status = $server->fresh()->status;
    $token = agentToken($server, $user);

    $this->actingAs($user)->deleteJson("/api/v1/servers/{$server->id}/agent")->assertNoContent();

    $this->postJson('/api/v1/agent/enroll', enrolment($token))->assertUnauthorized();
    expect($server->fresh()->connection_type)->toBe(ConnectionType::SSH)
        ->and($server->fresh()->status)->toBe($status);
    Queue::assertNothingPushed();
});

it('disconnects the agent of a deleted server', function (): void {
    [$server, $user] = agentFixture();
    $server = $server->replicate(); // Without the site of the other one.
    $server->save();
    $agent = installAgent($server);

    app()->call([new DeleteServerJob($server->id, (string) $user->getKey()), 'handle']);

    askForKey($agent->agent_id)->assertNotFound();
    Queue::assertPushed(DisconnectAgentJob::class, fn (DisconnectAgentJob $job): bool => $job->agentId === $agent->agent_id);
});

it('asks the gateway to close the session', function (): void {
    agentFixture();
    Http::fake(['*' => Http::response('', 204)]);
    $id = (string) Str::uuid();

    app()->call([new DisconnectAgentJob($id), 'handle']);

    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE' && $request->url() === "http://gateway:8091/v1/agents/{$id}/session");
});

it('is only for owners and admins of the organization', function (): void {
    [$server, $developer] = agentFixture(TeamRole::DEVELOPER);
    $this->actingAs($developer)->postJson("/api/v1/servers/{$server->id}/agent")->assertForbidden();
    $this->actingAs($developer)->deleteJson("/api/v1/servers/{$server->id}/agent")->assertForbidden();
    $this->actingAs($developer)->deleteJson("/api/v1/servers/{$server->id}/ssh-key")->assertForbidden();

    [, $outsider] = agentFixture(TeamRole::OWNER);
    $this->actingAs($outsider)->postJson("/api/v1/servers/{$server->id}/agent")->assertForbidden();
    $this->actingAs($outsider)->deleteJson("/api/v1/servers/{$server->id}/agent")->assertForbidden();
    $this->actingAs($outsider)->deleteJson("/api/v1/servers/{$server->id}/ssh-key")->assertForbidden();

    expect(ServerAgent::query()->count())->toBe(0);
});
