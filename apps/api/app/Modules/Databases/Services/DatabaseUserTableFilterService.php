<?php

declare(strict_types=1);

namespace App\Modules\Databases\Services;

use App\Modules\Shared\Services\BaseTableFilterService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

final class DatabaseUserTableFilterService extends BaseTableFilterService
{
    /**
     * @return list<string>
     */
    protected function searchableColumns(): array
    {
        return ['database_users.username', 'database_users.database'];
    }

    /**
     * @return array<string, string|Closure(Builder, mixed, Request): void>
     */
    protected function filterableColumns(): array
    {
        return ['engine' => 'database_users.engine'];
    }

    /**
     * @return list<string>
     */
    protected function sortableColumns(): array
    {
        return ['database_users.created_at', 'database_users.username', 'database_users.database'];
    }

    protected function defaultSort(): string
    {
        return 'database_users.username';
    }
}
