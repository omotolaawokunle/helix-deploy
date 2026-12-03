<?php

declare(strict_types=1);

namespace App\Modules\Credentials;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/**
 * Work that uses credentials again and again without telling anyone anything new: health
 * checks on a schedule, and jobs whose request is already in the audit log with its user.
 * While it runs, the vault records each credential once a day instead of every time.
 */
final class RoutineCredentialUse
{
    private static int $depth = 0;

    /**
     * @template TResult
     *
     * @param  callable(): TResult  $work
     * @return TResult
     */
    public static function during(callable $work): mixed
    {
        self::$depth++;

        try {
            return $work();
        } finally {
            self::$depth--;
        }
    }

    public static function shouldRecord(string $credentialId): bool
    {
        // What a signed-in person does is always recorded.
        return self::$depth === 0
            || Auth::id() !== null
            || Cache::add("credential_routine_use:{$credentialId}", true, now()->addDay());
    }
}
