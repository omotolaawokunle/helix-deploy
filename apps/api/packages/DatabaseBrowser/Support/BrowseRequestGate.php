<?php

declare(strict_types=1);

namespace App\Packages\DatabaseBrowser\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Lets one job at a time read the same thing. The page asks again every two seconds while it
 * waits, and without this each of those requests would start another job.
 */
final class BrowseRequestGate
{
    /** A job that died without an answer stops blocking after this. */
    private const SECONDS = 90;

    public static function enter(string $cacheKey): bool
    {
        return Cache::add($cacheKey.':pending', true, self::SECONDS);
    }

    public static function leave(string $cacheKey): void
    {
        Cache::forget($cacheKey.':pending');
    }
}
