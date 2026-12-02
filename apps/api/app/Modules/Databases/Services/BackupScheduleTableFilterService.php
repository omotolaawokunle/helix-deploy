<?php

declare(strict_types=1);

namespace App\Modules\Databases\Services;

use App\Modules\Shared\Services\BaseTableFilterService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

final class BackupScheduleTableFilterService extends BaseTableFilterService
{
    /**
     * @return list<string>
     */
    protected function searchableColumns(): array
    {
        return ['database_backup_schedules.database'];
    }

    /**
     * @return array<string, string|Closure(Builder, mixed, Request): void>
     */
    protected function filterableColumns(): array
    {
        return ['engine' => 'database_backup_schedules.engine'];
    }

    /**
     * @return list<string>
     */
    protected function sortableColumns(): array
    {
        return ['database_backup_schedules.created_at', 'database_backup_schedules.database'];
    }

    protected function defaultSort(): string
    {
        return 'database_backup_schedules.database';
    }
}
