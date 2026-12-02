<?php

declare(strict_types=1);

namespace App\Modules\Databases\Models;

use App\Models\User;
use App\Modules\Databases\Enums\DatabaseTaskStatus;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Servers\Models\Server;
use App\Modules\Shared\Concerns\OwnedByOrganization;
use App\Packages\DatabaseBrowser\Enums\DatabaseEngine;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DatabaseBackup extends Model
{
    use HasUuids;
    use OwnedByOrganization;

    protected $table = 'database_backups';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'organization_id',
        'server_id',
        'server_name',
        'backup_destination_id',
        'schedule_id',
        'engine',
        'database',
        'status',
        'object_key',
        'size_bytes',
        'database_size_bytes',
        'checksum',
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
            'status' => DatabaseTaskStatus::class,
            'size_bytes' => 'integer',
            'database_size_bytes' => 'integer',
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

    public function destination(): BelongsTo
    {
        return $this->belongsTo(BackupDestination::class, 'backup_destination_id');
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(DatabaseBackupSchedule::class, 'schedule_id');
    }

    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }
}
