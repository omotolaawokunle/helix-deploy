<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Enums;

enum ProvisioningLogType: string
{
    case OUTPUT = 'output';
    case COMPLETED = 'completed';
    case FAILED = 'failed';
}
