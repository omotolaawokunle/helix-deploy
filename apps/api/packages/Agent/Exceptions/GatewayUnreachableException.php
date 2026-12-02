<?php

declare(strict_types=1);

namespace App\Packages\Agent\Exceptions;

/**
 * The gateway did not answer. It may still have received the request.
 */
class GatewayUnreachableException extends AgentConnectionException {}
