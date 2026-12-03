<?php

declare(strict_types=1);

namespace App\Packages\Agent\Exceptions;

use App\Packages\SSH\Exceptions\SSHConnectionException;

/**
 * Extends the SSH exception so that callers handle both kinds of connections the same way.
 */
class AgentConnectionException extends SSHConnectionException {}
