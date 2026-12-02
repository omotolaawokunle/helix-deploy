<?php

declare(strict_types=1);

namespace App\Modules\Databases\Services;

use App\Modules\Shared\Services\BaseTableFilterService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

final class BackupDestinationTableFilterService extends BaseTableFilterService
{
    /**
     * @return list<string>
     */
    protected function searchableColumns(): array
    {
        return ['backup_destinations.name'];
    }

    /**
     * @return array<string, string|Closure(Builder, mixed, Request): void>
     */
    protected function filterableColumns(): array
    {
        return [];
    }

    /**
     * @return list<string>
     */
    protected function sortableColumns(): array
    {
        return ['backup_destinations.created_at', 'backup_destinations.name'];
    }

    protected function defaultSort(): string
    {
        return 'backup_destinations.name';
    }
}
