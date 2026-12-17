<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Models;

use App\Models\User;
use App\Modules\Notifications\Enums\NotificationEvent;
use App\Modules\Organizations\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One notification in one person's bell. Rows are per recipient, so read state is
 * per person, and are always queried by user and organization together.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $user_id
 * @property NotificationEvent $event
 * @property string $title
 * @property string|null $summary
 * @property string|null $path
 * @property string|null $path_label
 * @property \Illuminate\Support\Carbon|null $read_at
 */
class UserNotification extends Model
{
    use HasUuids;

    protected $table = 'user_notifications';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'organization_id',
        'user_id',
        'event',
        'title',
        'summary',
        'path',
        'path_label',
        'read_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'event' => NotificationEvent::class,
            'read_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @param Builder<UserNotification> $query
     * @return Builder<UserNotification>
     */
    public function scopeForRecipient(Builder $query, User $user, string $organizationId): Builder
    {
        return $query
            ->where('user_id', (string) $user->getKey())
            ->where('organization_id', $organizationId);
    }
}
