<?php

declare(strict_types=1);

namespace App\Modules\Databases\Services;

use App\Modules\Shared\Services\BaseTableFilterService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

final class DatabaseOperationTableFilterService extends BaseTableFilterService
{
    /**
     * @return list<string>
     */
    protected function searchableColumns(): array
    {
        return ['database_operations.database', 'database_operations.username'];
    }

    /**
     * @return array<string, string|Closure(Builder, mixed, Request): void>
     */
    protected function filterableColumns(): array
    {
        return ['engine' => 'database_operations.engine', 'status' => 'database_operations.status'];
    }

    /**
     * @return list<string>
     */
    protected function sortableColumns(): array
    {
        return ['database_operations.created_at', 'database_operations.database', 'database_operations.username'];
    }

    protected function defaultSort(): string
    {
        return '-database_operations.created_at';
    }
}
