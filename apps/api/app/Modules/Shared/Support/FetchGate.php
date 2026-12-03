<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Lets one job at a time fetch the same thing from a server. A page asks again every few
 * seconds while it waits for the answer in the cache, and without this each of those requests
 * would start another job and write another audit entry.
 */
final class FetchGate
{
    /** A job that died without an answer stops blocking after this. */
    private const SECONDS = 90;

    /**
     * True when nobody is fetching this yet. The caller then starts the job.
     */
    public static function enter(string $cacheKey): bool
    {
        return Cache::add($cacheKey.':pending', true, self::SECONDS);
    }

    public static function isFetching(string $cacheKey): bool
    {
        return Cache::has($cacheKey.':pending');
    }

    /**
     * For the end of the job, also when it failed.
     */
    public static function leave(string $cacheKey): void
    {
        Cache::forget($cacheKey.':pending');
    }
}
