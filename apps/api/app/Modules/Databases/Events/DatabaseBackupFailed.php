<?php

declare(strict_types=1);

namespace App\Modules\Databases\Events;

use App\Modules\Databases\Models\DatabaseBackup;
use Illuminate\Foundation\Events\Dispatchable;

final class DatabaseBackupFailed
{
    use Dispatchable;

    public function __construct(
        public readonly DatabaseBackup $backup,
    ) {
    }
}
