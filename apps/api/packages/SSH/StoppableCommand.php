<?php

declare(strict_types=1);

namespace App\Packages\SSH;

use Illuminate\Support\Str;

/**
 * Closing an SSH connection does not stop what runs on the server. So the shell prints its
 * process ID first, and the command can be stopped over another connection.
 *
 * sshd starts each command in its own process group, whose ID is that of the shell.
 */
final class StoppableCommand
{
    private readonly string $marker;

    private ?int $processId = null;

    public function __construct(private readonly string $command)
    {
        $this->marker = 'helix-'.Str::random(16).':';
    }

    public function script(): string
    {
        return sprintf("echo %s$$\n%s", $this->marker, $this->command);
    }

    /**
     * Whether the line is ours, and so not part of the command's output.
     */
    public function takes(string $line): bool
    {
        if (preg_match('/^'.$this->marker.'(\d+)$/', $line, $match) !== 1) {
            return false;
        }
        $this->processId = (int) $match[1];

        return true;
    }

    public function withoutMarker(string $output): string
    {
        return (string) preg_replace('/^'.$this->marker.'\d+\r?\n/m', '', $output, 1);
    }

    /**
     * Null if the command did not start.
     */
    public function stopScript(): ?string
    {
        // 0 and 1 would mean "this group" and "every process".
        if ($this->processId === null || $this->processId <= 1) {
            return null;
        }

        return sprintf(
            'kill -TERM -- -%1$d 2>/dev/null; for i in 1 2 3 4 5 6 7 8 9 10; do kill -0 -- -%1$d 2>/dev/null || exit 0; sleep 0.5; done; kill -KILL -- -%1$d',
            $this->processId,
        );
    }
}
