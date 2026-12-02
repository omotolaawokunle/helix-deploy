<?php

declare(strict_types=1);

namespace App\Modules\Databases\Services;

use App\Modules\Shared\Services\BaseTableFilterService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

final class DatabaseBackupTableFilterService extends BaseTableFilterService
{
    /**
     * @return list<string>
     */
    protected function searchableColumns(): array
    {
        return ['database_backups.database', 'database_backups.server_name'];
    }

    /**
     * @return array<string, string|Closure(Builder, mixed, Request): void>
     */
    protected function filterableColumns(): array
    {
        return ['engine' => 'database_backups.engine', 'database' => 'database_backups.database', 'status' => 'database_backups.status'];
    }

    /**
     * @return list<string>
     */
    protected function sortableColumns(): array
    {
        return ['database_backups.created_at', 'database_backups.database', 'database_backups.server_name'];
    }

    protected function defaultSort(): string
    {
        return '-database_backups.created_at';
    }
}
