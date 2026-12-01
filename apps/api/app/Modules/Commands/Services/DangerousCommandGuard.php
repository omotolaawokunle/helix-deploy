<?php

declare(strict_types=1);

namespace App\Modules\Commands\Services;

use App\Modules\Commands\Enums\CommandWarningType;
use App\Modules\Commands\Exceptions\DangerousCommandException;

/**
 * A guardrail against accidental, catastrophic commands — not a security boundary.
 * Anyone allowed to run commands has a shell on the server and can get around a
 * pattern list; access is controlled by the command policy and every run is audited.
 *
 * Programs are only matched where they run as a command (start of input, after a
 * separator or `sudo`), so arguments that merely contain the word — `cat /etc/passwd`,
 * `git log --grep=reboot`, an `.htpasswd` file — are not blocked.
 */
final class DangerousCommandGuard
{
    /** Start of a command: beginning of input, after ; & | ( or a newline, or after sudo [opts]. */
    private const AT_COMMAND = '(?:^|[;&|(\n]\s*|\bsudo\s+(?:-\S+\s+)*)';

    /** End of a path argument. */
    private const ARG_END = '(?=\s|;|&|\||\)|$)';

    /**
     * @var list<array{pattern: string, label: string}>
     */
    private const BLOCKED_PATTERNS = [
        // rm with a recursive flag (-rf, -fr, -r -f, --recursive, …) whose target is / or /*.
        ['pattern' => '~'.self::AT_COMMAND.'rm\s+(?:-{1,2}[\w-]+\s+)*?(?:-\w*r\w*|--recursive)\s+(?:-{1,2}[\w-]+\s+)*/\*?'.self::ARG_END.'~im', 'label' => 'rm_rf_root'],
        ['pattern' => '/\bDROP\s+(DATABASE|TABLE|SCHEMA)\b/i', 'label' => 'sql_drop'],
        ['pattern' => '/'.self::AT_COMMAND.'(passwd|chpasswd)\b|\busermod\s+(?:\S+\s+)*-p\b/im', 'label' => 'credential_change'],
        ['pattern' => '/'.self::AT_COMMAND.'(?:shutdown|reboot|halt|poweroff|init\s+[06])\b|\bsystemctl\s+(?:reboot|poweroff|halt|kexec)\b/im', 'label' => 'system_power'],
        ['pattern' => '~\bdd\s+.*\bof=/dev/(?:sd|hd|vd|xvd|nvme|mmcblk)~i', 'label' => 'dd_disk'],
        ['pattern' => '~'.self::AT_COMMAND.'(?:mkfs(?:\.\w+)?|fdisk|wipefs|parted)\s+(?:-\S+\s+)*/dev/~im', 'label' => 'disk_format'],
        ['pattern' => '~(?:>\s*|\btee\s+(?:-\S+\s+)*)/etc/(?:passwd|shadow|sudoers)\b~i', 'label' => 'etc_overwrite'],
        ['pattern' => '~>\s*/dev/(?:sd|hd|vd|xvd|nvme|mmcblk)~i', 'label' => 'raw_disk_write'],
    ];

    /**
     * @var list<array{pattern: string, type: CommandWarningType}>
     */
    private const WARN_PATTERNS = [
        ['pattern' => '/^\s*sudo\s+/i', 'type' => CommandWarningType::SUDO],
        ['pattern' => '/mysql\s+-e|psql\s+-c/i', 'type' => CommandWarningType::DATABASE_CLI],
        ['pattern' => '/wget\s+|curl\s+/i', 'type' => CommandWarningType::REMOTE_DOWNLOAD],
        ['pattern' => '/\|\s*sh|\|\s*bash/i', 'type' => CommandWarningType::PIPED_SHELL],
        ['pattern' => '/rm\s+-rf\s+(?!\/)/i', 'type' => CommandWarningType::DESTRUCTIVE_RM],
    ];

    public function check(string $command): void
    {
        foreach (self::BLOCKED_PATTERNS as $blocked) {
            if (preg_match($blocked['pattern'], $command) === 1) {
                throw new DangerousCommandException(
                    blockedPattern: $blocked['label'],
                    message: 'This command is blocked for safety reasons.',
                );
            }
        }
    }

    public function warn(string $command): bool
    {
        return $this->warningType($command) !== null;
    }

    public function warningType(string $command): ?CommandWarningType
    {
        foreach (self::WARN_PATTERNS as $warn) {
            if (preg_match($warn['pattern'], $command) === 1) {
                return $warn['type'];
            }
        }

        return null;
    }
}
