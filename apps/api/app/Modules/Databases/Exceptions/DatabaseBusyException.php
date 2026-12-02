<?php

declare(strict_types=1);

namespace App\Modules\Databases\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class DatabaseBusyException extends ConflictHttpException
{
    public function __construct(string $database)
    {
        parent::__construct("Another backup or change is in progress for {$database}. Wait for it to finish and try again.");
    }
}
