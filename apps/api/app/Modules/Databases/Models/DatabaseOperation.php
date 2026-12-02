<?php

declare(strict_types=1);

namespace App\Modules\Databases\Models;

use App\Models\User;
use App\Modules\Databases\Enums\DatabaseOperationType;
use App\Modules\Databases\Enums\DatabaseTaskStatus;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Servers\Models\Server;
use App\Modules\Shared\Concerns\OwnedByOrganization;
use App\Packages\DatabaseBrowser\Enums\DatabaseEngine;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DatabaseOperation extends Model
{
    use HasUuids;
    use OwnedByOrganization;

    protected $table = 'database_operations';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'organization_id',
        'server_id',
        'database_backup_id',
        'engine',
        'type',
        'database',
        'username',
        'kept_as',
        'status',
        'error',
        'triggered_by',
        'started_at',
        'finished_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'engine' => DatabaseEngine::class,
            'type' => DatabaseOperationType::class,
            'status' => DatabaseTaskStatus::class,
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function backup(): BelongsTo
    {
        return $this->belongsTo(DatabaseBackup::class, 'database_backup_id');
    }

    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }
}
