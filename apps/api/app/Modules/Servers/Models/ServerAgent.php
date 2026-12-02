<?php

declare(strict_types=1);

namespace App\Modules\Servers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The agent on a server, and the token to connect a new one. There is nothing secret in it:
 * the agent keeps its private key, and only a hash of the token is stored.
 *
 * @property string $server_id
 * @property string|null $agent_id
 * @property string|null $public_key
 * @property string|null $version
 * @property string|null $hostname
 * @property string|null $arch
 * @property Carbon|null $enrolled_at
 * @property string|null $token_hash
 * @property Carbon|null $token_expires_at
 * @property Carbon|null $token_used_at
 */
class ServerAgent extends Model
{
    protected $table = 'server_agents';

    protected $primaryKey = 'server_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [];

    protected $hidden = ['token_hash'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'enrolled_at' => 'datetime',
            'token_expires_at' => 'datetime',
            'token_used_at' => 'datetime',
        ];
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function isEnrolled(): bool
    {
        return $this->agent_id !== null;
    }
}
