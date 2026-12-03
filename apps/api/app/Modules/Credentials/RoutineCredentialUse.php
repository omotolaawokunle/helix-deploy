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

    private static int $recordedByCallerDepth = 0;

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

    /**
     * For work on many credentials that writes one audit entry with all their names. The vault
     * records nothing while it runs, not even changes, so the caller must write that entry. If
     * values are read and not rolled back, it must also be written on failure.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $work
     * @return TResult
     */
    public static function recordedByCaller(callable $work): mixed
    {
        self::$recordedByCallerDepth++;

        try {
            return $work();
        } finally {
            self::$recordedByCallerDepth--;
        }
    }

    public static function isRecordedByCaller(): bool
    {
        return self::$recordedByCallerDepth > 0;
    }

    public static function shouldRecord(string $credentialId): bool
    {
        if (self::isRecordedByCaller()) {
            return false;
        }

        // What a signed-in person does is always recorded.
        return self::$depth === 0
            || Auth::id() !== null
            || Cache::add("credential_routine_use:{$credentialId}", true, now()->addDay());
    }
}
