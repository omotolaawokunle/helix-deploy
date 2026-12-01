<?php

declare(strict_types=1);

namespace App\Modules\Deployments\Exceptions;

use RuntimeException;

/**
 * The push was accepted but not started: a deployment is already running, so it will
 * be deployed when the site is idle.
 */
final class DeploymentQueuedException extends RuntimeException
{
}
