<?php

declare(strict_types=1);

use App\Packages\Agent\AgentConnection;
use App\Packages\Agent\AgentGateway;
use App\Packages\Agent\Exceptions\AgentConnectionException;
use App\Packages\SSH\Exceptions\SSHTimeoutException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

const UNKNOWN_RESULT = 'may have run completely, partly or not at all';

beforeEach(function (): void {
    [$this->server] = agentFixture();
    $this->agent = installAgent($this->server);
    Sleep::fake(syncWithCarbon: true);
    $this->freezeTime();
});

function agentConnection(int $patience = 300): AgentConnection
{
    return (new AgentConnection(app(AgentGateway::class), test()->agent, 'deploy', $patience))->connect();
}

it('runs a command and reads its output', function (): void {
    fakeGateway([accepted(), output(1, "one\ntw"), output(2, "careful\n", 'stderr'), output(3, "o\r\nthree"), exited(4, ['exit_code' => 3])]);
    $lines = [];

    $result = agentConnection()->run('make ü', function (string $line) use (&$lines): void {
        $lines[] = $line;
    }, 60);

    expect($result->command)->toBe('make ü')
        ->and($result->exitCode)->toBe(3)
        ->and($result->stdout)->toBe("one\ntwcareful\no\r\nthree")
        ->and($result->stderr)->toBe("careful\n")
        ->and($result->duration)->toBe(1.5)
        ->and($lines)->toBe(['one', 'twcareful', 'o', 'three']);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && preg_match('#^http://gateway:8091/v1/agents/'.test()->agent->agent_id.'/commands/[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$#', $request->url()) === 1
        && $request->hasHeader('Authorization', 'Bearer '.TEST_GATEWAY_SECRET)
        // With HTTP/1.1, PHP would hold lines back.
        && $request->toPsrRequest()->getProtocolVersion() === '1.0'
        && $request->data() === ['script' => 'make ü', 'user' => 'deploy', 'timeout_ms' => 60000]);
    expect(gatewayGot('DELETE', '/commands/[0-9a-f-]{36}'))->toBeTrue();
});

it('gives each command its own ID and the right time limit', function (): void {
    fakeGateway([accepted(), exited(1)], [accepted(), exited(1)], [accepted(), exited(1)]);
    $connection = agentConnection();

    $connection->run('a');
    $connection->run('b', null, 0);
    $connection->run('c', null, 999999);

    $requests = Http::recorded(fn (Request $request): bool => $request->method() === 'PUT')->map(fn (array $pair): Request => $pair[0]);
    expect($requests->map(fn (Request $request): int => $request->data()['timeout_ms'])->values()->all())->toBe([30_000, 86_400_000, 86_400_000])
        ->and($requests->map(fn (Request $request): string => $request->url())->unique())->toHaveCount(3);
});

it('sends the same command again until the agent has accepted it', function (array|int|null $first): void {
    fakeGateway($first, [accepted(), output(1, 'done'), exited(2)]);

    expect(agentConnection()->run('deploy')->stdout)->toBe('done');

    $requests = commandRequests();
    expect($requests)->toHaveCount(2)
        ->and($requests[0])->toStartWith('PUT ')
        ->and($requests[1])->toBe($requests[0]);
})->with([
    'not connected' => 503,
    'gateway down' => null,
    'gateway broken' => 502,
    'interrupted' => [[interrupted()]],
    'gateway died' => [[]],
    'agent restarting' => [[rejected('stopping')]],
]);

it('continues after the last event it has read', function (array $last): void {
    fakeGateway(
        [accepted(), output(1, 'a'), output(2, 'b'), ...$last],
        503,
        null,
        [output(3, 'c'), exited(4)],
    );

    expect(agentConnection()->run('deploy')->stdout)->toBe('abc')
        ->and(array_map(fn (string $request): string => preg_replace('#[0-9a-f-]{36}#', 'ID', $request), commandRequests()))
        ->toBe(['PUT /commands/ID', 'GET /commands/ID/events?after=2', 'GET /commands/ID/events?after=2', 'GET /commands/ID/events?after=2']);

    Sleep::assertSequence([Sleep::for(1)->seconds(), Sleep::for(2)->seconds(), Sleep::for(5)->seconds()]);
})->with([
    'told about it' => [[interrupted()]],
    'without a last line' => [[]],
]);

it('gives up when the agent stays away', function (array|int|null $first, string $message): void {
    fakeGateway($first, ...array_fill(0, 100, 503));

    expect(fn () => agentConnection(60)->run('deploy'))->toThrow(AgentConnectionException::class, $message);

    // 1 + 2 + 5 seconds each time, which may not be more than 60.
    expect(commandRequests())->toHaveCount(14);
})->with([
    'never sent' => [503, 'The command did not run.'],
    'refused while stopping' => [[rejected('stopping')], 'The command did not run.'],
    'maybe sent' => [null, UNKNOWN_RESULT],
    'interrupted before it was accepted' => [[interrupted()], UNKNOWN_RESULT],
    'accepted' => [[accepted(), interrupted()], UNKNOWN_RESULT],
]);

it('waits again from the last sign of life', function (): void {
    // Each break is shorter than 10 seconds, all together are longer.
    $part = fn (int $seq): array => [output($seq, 'x'), interrupted()];
    fakeGateway([accepted(), interrupted()], 503, 503, $part(1), 503, 503, $part(2), 503, 503, [exited(3)]);

    expect(agentConnection(10)->run('deploy')->stdout)->toBe('xx');
});

it('does not wait forever for an agent that never accepts', function (): void {
    fakeGateway(...array_fill(0, 100, [rejected('stopping')]));

    expect(fn () => agentConnection(60)->run('deploy'))->toThrow(AgentConnectionException::class, 'did not run');
});

it('reports how a command ended', function (array $exit, string $class, string $message): void {
    fakeGateway([accepted(), exited(1, $exit)]);

    expect(fn () => agentConnection()->run('deploy', null, 60))->toThrow($class, $message);
})->with([
    [['outcome' => 'timed_out'], SSHTimeoutException::class, 'timed out after 60 seconds'],
    [['outcome' => 'cancelled'], AgentConnectionException::class, 'cancelled'],
    [['outcome' => 'start_failed', 'message' => 'user deploy does not exist'], AgentConnectionException::class, 'user deploy does not exist'],
    [['outcome' => 'lost'], AgentConnectionException::class, UNKNOWN_RESULT],
    [['outcome' => 'something new'], AgentConnectionException::class, UNKNOWN_RESULT],
]);

it('reports a signal as shells do', function (): void {
    fakeGateway([accepted(), ['type' => 'exit', 'seq' => 1, 'outcome' => 'exited', 'signal' => 9, 'duration_ms' => 1, 'truncated' => false]]);

    expect(agentConnection()->run('deploy')->exitCode)->toBe(137);
});

it('does not send a refused command again', function (string $code, string $message): void {
    fakeGateway([rejected($code)]);

    expect(fn () => agentConnection()->run('deploy'))->toThrow(AgentConnectionException::class, $message);
})->with([
    ['user_not_allowed', 'add "deploy" to users in /etc/helix-agent/config.json'],
    ['busy', 'refused the command: because of busy'],
    ['storage_failed', 'refused the command'],
    ['released', UNKNOWN_RESULT],
]);

it('says that the result is unknown when the agent no longer has it', function (): void {
    fakeGateway([accepted(), interrupted()], [rejected('unknown_command', 'resume')]);

    expect(fn () => agentConnection()->run('deploy'))->toThrow(AgentConnectionException::class, UNKNOWN_RESULT);
});

it('does not try again after a mistake in the request', function (int $status): void {
    fakeGateway($status);

    expect(fn () => agentConnection()->run('deploy'))->toThrow(AgentConnectionException::class, 'refused the request');
})->with([400, 401]);

it('cancels the command when the line callback throws', function (): void {
    fakeGateway([accepted(), output(1, "one\ntwo\n"), exited(2)]);
    $lines = [];
    $stop = function (string $line) use (&$lines): void {
        $lines[] = $line;
        throw new DomainException('stop');
    };

    expect(fn () => agentConnection()->run('deploy', $stop))->toThrow(DomainException::class, 'stop');

    expect($lines)->toBe(['one'])
        ->and(gatewayGot('POST', '/commands/[0-9a-f-]{36}/cancel'))->toBeTrue();
});

it('cancels a silent command when the wait callback throws', function (): void {
    $stop = function (): void {
        throw new DomainException('stop');
    };
    $gateway = Mockery::mock(AgentGateway::class);
    $gateway->shouldReceive('connectedVersion')->andReturn('0.1.0');
    $gateway->shouldReceive('run')->once()->andReturn((function (): Generator {
        yield accepted();
        yield null;
        throw new LogicException('It went on.');
    })());
    $gateway->shouldReceive('cancel')->once()->with(test()->agent->agent_id, Mockery::type('string'));
    $gateway->shouldIgnoreMissing();

    expect(fn () => (new AgentConnection($gateway, test()->agent, 'deploy', 300))->connect()->run('sleep 999', onWait: $stop))
        ->toThrow(DomainException::class, 'stop');
});

it('can be cancelled while it waits for the agent', function (): void {
    fakeGateway(503);

    expect(fn () => agentConnection()->run('deploy', onWait: fn () => throw new DomainException('stop')))
        ->toThrow(DomainException::class, 'stop');
});

it('uploads through stdin', function (): void {
    $content = "SECRET='1'\n\0\xff";
    fakeGateway([accepted(), exited(1)], [accepted(), exited(1, ['exit_code' => 1])]);
    $connection = agentConnection();

    expect($connection->upload($content, "/var/www/it's/.env"))->toBeTrue()
        ->and($connection->upload('', '/root/no'))->toBeFalse();

    $bodies = Http::recorded(fn (Request $request): bool => $request->method() === 'PUT')->map(fn (array $pair): array => $pair[0]->data())->values();
    expect($bodies[0]['script'])->toBe("cat > '/var/www/it'\\''s/.env'")
        ->and(base64_decode($bodies[0]['stdin']))->toBe($content)
        ->and($bodies[1]['stdin'])->toBe('');
});

it('refuses what cannot be sent', function (): void {
    fakeGateway();
    $connection = agentConnection();

    expect(fn () => $connection->upload(str_repeat('a', 512 * 1024 + 1), '/tmp/a'))->toThrow(AgentConnectionException::class, 'too large')
        ->and(fn () => $connection->run("echo \xff"))->toThrow(AgentConnectionException::class, 'UTF-8');
});

it('needs a connected agent', function (): void {
    Http::fake(['*' => Http::response(['connected' => false])]);

    expect(fn () => agentConnection())->toThrow(AgentConnectionException::class, 'The agent is not connected');
});

it('needs to be open to run commands', function (): void {
    fakeGateway();
    $connection = agentConnection();
    expect($connection->isConnected())->toBeTrue();

    $connection->interrupt();

    expect($connection->isConnected())->toBeFalse()
        ->and(fn () => $connection->run('deploy'))->toThrow(AgentConnectionException::class, 'not established');
});

it('remembers the version of an updated agent', function (): void {
    Http::fake(['*' => Http::response(['connected' => true, 'agent_version' => '0.2.0'])]);

    agentConnection();

    expect($this->agent->fresh()->version)->toBe('0.2.0');
});

it('does not use a gateway without a proper secret', function (string $secret): void {
    config(['helixdeploy.agent.gateway_secret' => $secret]);
    Http::fake();

    expect(fn () => agentConnection())->toThrow(AgentConnectionException::class, 'HELIX_GATEWAY_SECRET');
    Http::assertNothingSent();
})->with(['', 'too short']);
