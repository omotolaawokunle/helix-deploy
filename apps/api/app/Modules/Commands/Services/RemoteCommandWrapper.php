<?php

declare(strict_types=1);

namespace App\Modules\Commands\Services;

/**
 * Wraps a user command so the job can (a) notice a cancel even while the command is
 * silent, and (b) actually stop it on the server.
 *
 * - The shell first prints its PID and process group, so a cancel or timeout can kill
 *   the whole group over a second connection. Without a PTY, closing the SSH channel
 *   does not signal the remote process, so it would otherwise keep running.
 * - A background ticker prints a heartbeat every few seconds. phpseclib only calls back
 *   on output, so without it a silent command (`sleep`, a long migration) could not see
 *   a cancel until it finished or timed out.
 *
 * Both marker lines are removed from the output the user sees.
 */
final class RemoteCommandWrapper
{
    public const PID_MARKER = '__HELIX_PID__';

    public const TICK_MARKER = '__HELIX_TICK__';

    private const TICK_SECONDS = 2;

    public function wrap(string $command): string
    {
        $pid = self::PID_MARKER;
        $tick = self::TICK_MARKER;
        $seconds = self::TICK_SECONDS;

        // The ticker's `sleep` gets its own stdio so an orphaned sleep cannot hold the
        // channel open after the command exits. The user command follows on its own
        // line so multi-line scripts, heredocs and comments keep working.
        return "printf '{$pid}:%s:%s\\n' \"\$\$\" \"\$(ps -o pgid= -p \$\$ 2>/dev/null | tr -d ' ')\"; "
            ."( while :; do sleep {$seconds} </dev/null >/dev/null 2>&1; printf '{$tick}\\n'; done ) & __helix_tick=\$!; "
            ."trap 'kill \$__helix_tick 2>/dev/null' EXIT\n"
            .$command;
    }

    /**
     * Shell lines that put a site command in context: run from the current release
     * (or the site's base directory for sites not using the releases layout), and for
     * PHP sites make `php` and `composer` use the site's PHP version, as deploys do.
     */
    public function sitePrelude(string $currentPath, string $basePath, ?string $phpBinary): string
    {
        $current = escapeshellarg($currentPath);
        $base = escapeshellarg($basePath);

        $prelude = "if [ -d {$current} ]; then cd {$current}; "
            ."elif [ -d {$base} ]; then cd {$base}; "
            ."else echo \"Site directory not found: \"{$current}\" (has the site been deployed?)\" >&2; exit 1; fi\n";

        if ($phpBinary !== null) {
            $php = escapeshellarg($phpBinary);
            $prelude .= "php() { command {$php} \"\$@\"; }\n"
                ."composer() { command {$php} \"\$(command -v composer)\" \"\$@\"; }\n";
        }

        return $prelude;
    }

    /**
     * @return array{pid: int, pgid: int|null}|null
     */
    public function parseProcessLine(string $line): ?array
    {
        if (preg_match('/'.self::PID_MARKER.':(\d+):(\d*)/', $line, $matches) !== 1) {
            return null;
        }

        return [
            'pid' => (int) $matches[1],
            'pgid' => $matches[2] !== '' ? (int) $matches[2] : null,
        ];
    }

    /**
     * The line with heartbeat markers removed (a tick can land mid-line), or null when
     * nothing of the user's output is left.
     */
    public function cleanLine(string $line): ?string
    {
        $cleaned = str_replace(self::TICK_MARKER, '', $line);

        return trim($cleaned) === '' ? null : $cleaned;
    }

    /**
     * @param array{pid: int, pgid: int|null} $process
     */
    public function killCommand(array $process): string
    {
        if ($process['pgid'] !== null && $process['pgid'] > 1) {
            return sprintf('kill -TERM -- -%d 2>/dev/null; sleep 1; kill -KILL -- -%d 2>/dev/null; true', $process['pgid'], $process['pgid']);
        }

        return sprintf('pkill -TERM -P %d 2>/dev/null; kill -TERM %d 2>/dev/null; true', $process['pid'], $process['pid']);
    }
}
