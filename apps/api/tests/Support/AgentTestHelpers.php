<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Servers\Enums\ConnectionType;
use App\Modules\Servers\Models\Server;
use App\Modules\Servers\Models\ServerAgent;
use App\Modules\Teams\Enums\TeamRole;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

const TEST_GATEWAY_SECRET = 'a-gateway-secret-for-tests-only-0123456789';

function agentSettings(): void
{
    config([
        'helixdeploy.agent.gateway_secret' => TEST_GATEWAY_SECRET,
        'helixdeploy.agent.gateway_url' => 'http://gateway:8091',
        'helixdeploy.agent.panel_url' => 'https://panel.example.com/',
    ]);
}

/**
 * @return array{0: Server, 1: User, 2: Organization} A server that uses SSH.
 */
function agentFixture(TeamRole $role = TeamRole::ADMIN): array
{
    agentSettings();

    [$organization, $server, , $deployment] = executionFixture();
    $user = User::query()->findOrFail($deployment->triggered_by);
    $user->forceFill(['email_verified_at' => now(), 'current_organization_id' => (string) $organization->getKey()])->save();
    $organization->users()->attach($user->getKey(), ['role' => $role->value]);

    return [$server, $user, $organization];
}

function installAgent(Server $server): ServerAgent
{
    $agent = (new ServerAgent)->forceFill([
        'server_id' => (string) $server->getKey(),
        'agent_id' => (string) Str::uuid(),
        'public_key' => base64_encode(random_bytes(32)),
        'version' => '0.1.0',
        'enrolled_at' => now(),
    ]);
    $agent->save();
    $server->forceFill(['connection_type' => ConnectionType::AGENT])->save();
    $server->setRelation('agent', $agent);

    return $agent;
}

/**
 * Plays the gateway. Each answer is for one request that runs a command or reads its events:
 * a list of messages, an HTTP status, or null if the gateway cannot be reached.
 *
 * @param  list<array<string, mixed>>|int|null  ...$answers
 */
function fakeGateway(array|int|null ...$answers): void
{
    Http::fake(function (Request $request) use (&$answers) {
        if (! str_contains($request->url(), '/commands/')) {
            return Http::response(['connected' => true, 'agent_version' => '0.1.0']);
        }
        if ($request->method() === 'DELETE' || $request->method() === 'POST') {
            return Http::response('', 202);
        }
        if ($answers === []) {
            throw new LogicException('The gateway got more requests than expected.');
        }

        $answer = array_shift($answers);
        if ($answer === null) {
            return Http::failedConnection();
        }
        if (is_int($answer)) {
            return Http::response(['error' => $answer === 503 ? 'agent_not_connected' : 'failed'], $answer);
        }

        // The empty line is how the gateway starts.
        return Http::response("\n".implode('', array_map(
            static fn (array $message): string => json_encode($message, JSON_THROW_ON_ERROR)."\n",
            $answer,
        )));
    });
}

/** @return array<string, mixed> */
function accepted(bool $duplicate = false): array
{
    return ['type' => 'accepted', 'duplicate' => $duplicate];
}

/** @return array<string, mixed> */
function output(int $seq, string $data, string $stream = 'stdout'): array
{
    return ['type' => 'output', 'seq' => $seq, 'stream' => $stream, 'data' => base64_encode($data)];
}

/**
 * @param  array<string, mixed>  $fields
 * @return array<string, mixed>
 */
function exited(int $seq, array $fields = []): array
{
    return ['type' => 'exit', 'seq' => $seq, 'outcome' => 'exited', 'exit_code' => 0, 'duration_ms' => 1500, 'truncated' => false, ...$fields];
}

/** @return array<string, mixed> */
function interrupted(): array
{
    return ['type' => 'interrupted', 'reason' => 'agent_disconnected'];
}

/** @return array<string, mixed> */
function rejected(string $code, string $request = 'exec'): array
{
    return ['type' => 'rejected', 'request' => $request, 'code' => $code, 'message' => 'because of '.$code];
}

/**
 * @return list<string> For example "PUT /commands/<id>", without the requests that get no answer.
 */
function commandRequests(): array
{
    return Http::recorded()
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => in_array($request->method(), ['PUT', 'GET'], true) && str_contains($request->url(), '/commands/'))
        ->map(fn (Request $request): string => $request->method().' '.strstr($request->url(), '/commands/'))
        ->values()
        ->all();
}

function gatewayGot(string $method, string $end): bool
{
    return Http::recorded(fn (Request $request, ?Response $response): bool => $request->method() === $method
        && preg_match('#/v1/agents/[0-9a-f-]{36}'.$end.'$#', $request->url()) === 1)->isNotEmpty();
}
