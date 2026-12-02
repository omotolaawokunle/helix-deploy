<?php

declare(strict_types=1);

namespace App\Modules\Databases\Models;

use App\Modules\Organizations\Models\Organization;
use App\Modules\Shared\Concerns\OwnedByOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BackupDestination extends Model
{
    use HasUuids;
    use OwnedByOrganization;

    protected $table = 'backup_destinations';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'organization_id',
        'name',
        'endpoint',
        'region',
        'bucket',
        'prefix',
        'created_by',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * Name of the vault entry that holds the access keys.
     */
    public function credentialName(): string
    {
        return 'backup-destination-'.$this->getKey();
    }
}
