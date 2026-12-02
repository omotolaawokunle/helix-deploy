<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Services;

use App\Modules\Shared\Services\BaseTableFilterService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class NotificationChannelTableFilterService extends BaseTableFilterService
{
    /**
     * @return list<string>
     */
    protected function searchableColumns(): array
    {
        return ['notification_channels.name'];
    }

    /**
     * @return array<string, string|Closure(Builder, mixed, Request): void>
     */
    protected function filterableColumns(): array
    {
        return ['type' => 'notification_channels.type'];
    }

    /**
     * @return list<string>
     */
    protected function sortableColumns(): array
    {
        return ['notification_channels.name', 'notification_channels.created_at'];
    }

    protected function defaultSort(): string
    {
        return 'notification_channels.name';
    }
}
