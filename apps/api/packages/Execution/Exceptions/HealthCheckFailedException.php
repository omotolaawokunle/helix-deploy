<?php

declare(strict_types=1);

namespace App\Packages\Execution\Exceptions;

/**
 * The release went live but the site does not answer correctly. Distinct from other step
 * failures because it is the only one that may trigger an automatic rollback.
 */
final class HealthCheckFailedException extends DeploymentStepFailedException
{
}
