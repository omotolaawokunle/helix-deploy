<?php

declare(strict_types=1);

namespace App\Packages\Agent;

use App\Packages\Agent\Exceptions\AgentConnectionException;
use App\Packages\Agent\Exceptions\GatewayUnreachableException;
use Generator;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use JsonException;
use RuntimeException;

/**
 * Talks to the gateway, which passes commands on to agents. The requests are described in
 * apps/agent/PROTOCOL.md, "Worker to gateway".
 */
class AgentGateway
{
    private const MIN_SECRET_LENGTH = 32;

    /** The gateway sends something every 10 seconds, so after this it is gone. */
    private const SILENCE_SECONDS = 30;

    private const WAIT_SECONDS = 1;

    public function __construct(
        private readonly Factory $http,
        private readonly string $url,
        private readonly string $secret,
    ) {}

    public function isConfigured(): bool
    {
        return strlen($this->secret) >= self::MIN_SECRET_LENGTH;
    }

    public function acceptsSecret(?string $secret): bool
    {
        return $this->isConfigured() && $secret !== null && hash_equals($this->secret, $secret);
    }

    /**
     * The version of the agent if it is connected, or null.
     */
    public function connectedVersion(string $agentId): ?string
    {
        $response = $this->send('GET', "agents/{$agentId}");

        return $response->json('connected') === true ? (string) $response->json('agent_version') : null;
    }

    public function disconnect(string $agentId): void
    {
        $this->send('DELETE', "agents/{$agentId}/session");
    }

    public function cancel(string $agentId, string $commandId): void
    {
        $this->send('POST', "agents/{$agentId}/commands/{$commandId}/cancel");
    }

    public function release(string $agentId, string $commandId): void
    {
        $this->send('DELETE', "agents/{$agentId}/commands/{$commandId}");
    }

    /**
     * Runs a command, or continues with it if the agent already knows its ID.
     *
     * @param  array{script: string, user: string, timeout_ms: int, stdin?: string}  $command
     * @return Generator<int, array<string, mixed>|null>|null See messages(), or null if the agent
     *                                                        is not connected and got nothing.
     */
    public function run(string $agentId, string $commandId, array $command): ?Generator
    {
        try {
            $body = json_encode($command, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new AgentConnectionException('The command cannot be sent to the agent, because it is not valid UTF-8.', previous: $exception);
        }

        return $this->stream('PUT', "agents/{$agentId}/commands/{$commandId}", $body);
    }

    /**
     * Reads the events of a command that come after the given one.
     *
     * @return Generator<int, array<string, mixed>|null>|null As for run().
     */
    public function events(string $agentId, string $commandId, int $after): ?Generator
    {
        return $this->stream('GET', "agents/{$agentId}/commands/{$commandId}/events?after={$after}");
    }

    private function stream(string $method, string $path, ?string $body = null): ?Generator
    {
        $request = $this->request()->withOptions([
            'stream' => true,
            'read_timeout' => self::WAIT_SECONDS,
            // With HTTP/1.1 the answer comes in chunks, and PHP then holds lines back until
            // it has 8 KB of them.
            'version' => '1.0',
        ]);

        if ($body !== null) {
            $request->withBody($body);
        }

        $response = $this->check(fn (): Response => $request->send($method, $path));

        return $response === null ? null : $this->messages($response);
    }

    /**
     * Yields an empty array when the gateway only shows that it is still there, and null
     * after each second without anything. Ends when the gateway does, which may be before the
     * command has ended.
     *
     * @return Generator<int, array<string, mixed>|null>
     */
    private function messages(Response $response): Generator
    {
        $body = $response->toPsrResponse()->getBody();
        $buffer = '';
        $lastSign = hrtime(true);

        try {
            while (true) {
                try {
                    $chunk = $body->read(65536);
                } catch (RuntimeException) {
                    $chunk = '';
                }
                if ($chunk === '') {
                    $silent = (hrtime(true) - $lastSign) / 1e9 >= self::SILENCE_SECONDS;
                    if ($silent || ($body->getMetadata('timed_out') ?? false) !== true) {
                        return;
                    }

                    yield null;

                    continue;
                }
                $lastSign = hrtime(true);

                $lines = explode("\n", $buffer.$chunk);
                $buffer = array_pop($lines);

                foreach ($lines as $line) {
                    $message = $line === '' ? [] : json_decode($line, true);
                    if (! is_array($message)) {
                        return;
                    }

                    yield $message;
                }
            }
        } finally {
            $body->close();
        }
    }

    private function send(string $method, string $path): Response
    {
        $response = $this->check(fn (): Response => $this->request()->send($method, $path));

        return $response ?? throw new AgentConnectionException('The agent is not connected.');
    }

    /**
     * @param  callable(): Response  $send
     * @return Response|null Null if the agent is not connected.
     */
    private function check(callable $send): ?Response
    {
        if (! $this->isConfigured()) {
            throw new AgentConnectionException('Agents are not set up. Set HELIX_GATEWAY_SECRET to at least 32 random characters.');
        }

        try {
            $response = $send();
        } catch (ConnectionException|TransferException $exception) {
            throw new GatewayUnreachableException('Cannot reach the agent gateway.', previous: $exception);
        }

        if ($response->successful()) {
            return $response;
        }
        if ($response->status() === 503 && $response->json('error') === 'agent_not_connected') {
            return null;
        }
        if ($response->serverError()) {
            throw new GatewayUnreachableException(sprintf('The agent gateway answered %d.', $response->status()));
        }

        throw new AgentConnectionException(sprintf(
            'The agent gateway refused the request (%s).',
            (string) ($response->json('error') ?? $response->status()),
        ));
    }

    private function request(): PendingRequest
    {
        return $this->http
            ->baseUrl(rtrim($this->url, '/').'/v1')
            ->withToken($this->secret)
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(10)
            // A proxy from the environment must not see commands, and cannot reach the gateway.
            ->withOptions(['proxy' => '', 'allow_redirects' => false]);
    }
}
