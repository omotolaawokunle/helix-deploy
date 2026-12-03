<?php

declare(strict_types=1);

namespace App\Packages\Agent;

use App\Packages\Agent\Exceptions\AgentConnectionException;
use App\Packages\Agent\Exceptions\GatewayUnreachableException;
use App\Packages\SSH\Exceptions\SSHTimeoutException;
use App\Packages\SSH\SSHResult;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Throwable;

/**
 * One command on one agent, from sending it to its result. It survives lost connections:
 * the agent keeps the output, and this remembers how much of it was read.
 */
final class AgentCommand
{
    private const RETRY_SECONDS = [1, 2, 5];

    /** The agent never starts a command twice with the same ID. */
    private readonly string $id;

    private bool $accepted = false;

    /** Whether the agent may have received the command, even though it did not say so. */
    private bool $maybeSent = false;

    private int $lastEvent = 0;

    private string $output = '';

    private string $stderr = '';

    private string $partialLine = '';

    /** @var callable(string): void|null */
    private $lineCallback;

    /** @var callable(): void|null */
    private $onWait;

    /**
     * @param  callable(string): void|null  $lineCallback
     * @param  callable(): void|null  $onWait  Called about every second while there is no output.
     * @param  int  $patienceSeconds  How long to wait for the agent when it is not connected.
     */
    public function __construct(
        private readonly AgentGateway $gateway,
        private readonly string $agentId,
        private readonly string $user,
        private readonly string $script,
        private readonly int $timeoutSeconds,
        private readonly int $patienceSeconds,
        private readonly ?string $stdin = null,
        ?callable $lineCallback = null,
        ?callable $onWait = null,
    ) {
        $this->id = (string) Str::uuid();
        $this->lineCallback = $lineCallback;
        $this->onWait = $onWait;
    }

    public function run(): SSHResult
    {
        $exit = $this->waitForExit();

        // The agent deletes the output by itself after a day.
        $this->tryTo(fn () => $this->gateway->release($this->agentId, $this->id));

        if (trim($this->partialLine) !== '') {
            $this->reportLine(trim($this->partialLine));
        }
        if (($exit['truncated'] ?? false) === true) {
            Log::warning('The agent did not keep all output of a command.', [
                'agentId' => $this->agentId,
                'commandId' => $this->id,
            ]);
        }

        return $this->result($exit);
    }

    /**
     * @return array<string, mixed>
     */
    private function waitForExit(): array
    {
        $giveUpAt = $this->giveUpAt();
        $attempt = 0;

        while (true) {
            $messages = $this->connect();

            foreach ($messages ?? [] as $message) {
                if ($message === null) {
                    $this->callBack($this->onWait);

                    continue; // Silence is no sign that the gateway is still there.
                }

                $type = $message['type'] ?? null;

                if ($type === 'exit') {
                    return $message;
                }
                if ($type === 'rejected') {
                    if (! $this->accepted && ($message['code'] ?? null) === 'stopping') {
                        // It is restarting. It would not say this about a command it knows.
                        $this->maybeSent = false;
                        break;
                    }
                    throw $this->rejected($message);
                }
                if ($type === 'interrupted') {
                    break;
                }

                if ($type === 'accepted') {
                    $this->accepted = true;
                } elseif ($type === 'output') {
                    $this->lastEvent = (int) $message['seq'];
                    $this->takeOutput((string) $message['stream'], (string) base64_decode((string) $message['data']));
                }
                // Until it is accepted, the time is not extended: something that answers but
                // never accepts would otherwise keep this here forever.
                if ($this->accepted) {
                    $giveUpAt = $this->giveUpAt();
                    $attempt = 0;
                }
            }

            $wait = self::RETRY_SECONDS[min($attempt++, count(self::RETRY_SECONDS) - 1)];
            if (CarbonImmutable::now()->addSeconds($wait)->greaterThan($giveUpAt)) {
                throw $this->accepted || $this->maybeSent
                    ? $this->unknown('The connection to the agent was lost')
                    : new AgentConnectionException('The agent is not connected. The command did not run.');
            }
            $this->callBack($this->onWait);
            Sleep::for($wait)->seconds();
        }
    }

    /**
     * @return iterable<int, array<string, mixed>|null>|null
     */
    private function connect(): ?iterable
    {
        try {
            if ($this->accepted) {
                return $this->gateway->events($this->agentId, $this->id, $this->lastEvent);
            }

            $messages = $this->gateway->run($this->agentId, $this->id, array_filter([
                'script' => $this->script,
                'user' => $this->user,
                'timeout_ms' => $this->timeoutSeconds * 1000,
                'stdin' => $this->stdin === null ? null : base64_encode($this->stdin),
            ], static fn (mixed $value): bool => $value !== null));
            $this->maybeSent = $this->maybeSent || $messages !== null;

            return $messages;
        } catch (GatewayUnreachableException) {
            $this->maybeSent = true;

            return null;
        }
    }

    private function takeOutput(string $stream, string $data): void
    {
        // As with phpseclib, stdout has both streams in the order they arrived.
        $this->output .= $data;
        if ($stream === 'stderr') {
            $this->stderr .= $data;
        }
        if ($this->lineCallback === null) {
            return;
        }

        $lines = preg_split('/\r\n|\r|\n/', $this->partialLine.$data) ?: [''];
        $this->partialLine = (string) array_pop($lines);

        foreach ($lines as $line) {
            if ($line !== '') {
                $this->reportLine($line);
            }
        }
    }

    private function reportLine(string $line): void
    {
        $this->callBack($this->lineCallback, $line);
    }

    private function callBack(?callable $callback, string ...$arguments): void
    {
        if ($callback === null) {
            return;
        }

        try {
            $callback(...$arguments);
        } catch (Throwable $exception) {
            // This is how callers cancel a command.
            $this->tryTo(fn () => $this->gateway->cancel($this->agentId, $this->id));

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $exit
     */
    private function result(array $exit): SSHResult
    {
        $message = (string) ($exit['message'] ?? '');

        return match ($exit['outcome'] ?? null) {
            'exited' => new SSHResult(
                command: $this->script,
                // Shells report a signal this way too.
                exitCode: isset($exit['signal']) ? 128 + (int) $exit['signal'] : (int) ($exit['exit_code'] ?? 0),
                stdout: $this->output,
                stderr: $this->stderr,
                duration: (int) ($exit['duration_ms'] ?? 0) / 1000,
            ),
            'timed_out' => throw new SSHTimeoutException(sprintf(
                'Command timed out after %d seconds and was stopped: %s',
                $this->timeoutSeconds,
                $this->script,
            )),
            'cancelled' => throw new AgentConnectionException('The command was cancelled.'),
            'start_failed' => throw new AgentConnectionException('The agent could not start the command: '.$message),
            default => throw $this->unknown('The agent stopped while the command was running'),
        };
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function rejected(array $message): AgentConnectionException
    {
        $code = (string) ($message['code'] ?? '');
        $reason = (string) ($message['message'] ?? $code);

        if ($this->accepted || $code === 'released') {
            return $this->unknown('The agent no longer has the result: '.$reason);
        }
        if ($code === 'user_not_allowed') {
            return new AgentConnectionException(sprintf(
                'The agent may not run commands as %1$s. To allow it, add "%1$s" to users in /etc/helix-agent/config.json on the server and run: sudo systemctl reload helix-agent',
                $this->user,
            ));
        }

        return new AgentConnectionException('The agent refused the command: '.$reason);
    }

    private function unknown(string $reason): AgentConnectionException
    {
        return new AgentConnectionException($reason.'. The command may have run completely, partly or not at all.');
    }

    private function giveUpAt(): CarbonImmutable
    {
        return CarbonImmutable::now()->addSeconds($this->patienceSeconds);
    }

    private function tryTo(callable $action): void
    {
        try {
            $action();
        } catch (AgentConnectionException) {
            // The agent stops and cleans up by itself in the end.
        }
    }
}
