<?php

declare(strict_types=1);

namespace App\Modules\Servers\Enums;

/**
 * How HelixDeploy reaches a server.
 */
enum ConnectionType: string
{
    case SSH = 'ssh';
    case AGENT = 'agent';
}
