<?php

declare(strict_types=1);

namespace App\Modules\Servers\Exceptions;

use App\Modules\Servers\Models\Server;
use App\Modules\Sites\Models\Site;
use RuntimeException;

class ServerHasSitesException extends RuntimeException
{
    private const NAMED = 3;

    /**
     * @throws self if the server still has sites, also those that were only discovered there.
     */
    public static function throwIfAny(Server $server): void
    {
        $sites = Site::query()
            ->withoutGlobalScopes()
            ->where('server_id', (string) $server->getKey())
            ->orderBy('domain')
            ->pluck('domain');

        if ($sites->isEmpty()) {
            return;
        }

        $more = $sites->count() - self::NAMED;

        throw new self(sprintf(
            'This server still has sites: %s%s. Delete them first. Sites that HelixDeploy only discovered keep their files.',
            $sites->take(self::NAMED)->implode(', '),
            $more > 0 ? sprintf(' and %d more', $more) : '',
        ));
    }
}
