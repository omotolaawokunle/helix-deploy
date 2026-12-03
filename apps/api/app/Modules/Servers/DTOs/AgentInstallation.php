<?php

declare(strict_types=1);

namespace App\Modules\Servers\DTOs;

use Illuminate\Support\Carbon;

/**
 * How to install the agent. The command has a secret token that cannot be shown again.
 */
readonly class AgentInstallation
{
    public function __construct(
        public string $command,
        public Carbon $expiresAt,
    ) {}
}
