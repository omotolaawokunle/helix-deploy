<?php

declare(strict_types=1);

namespace App\Packages\DatabaseBrowser\Support;

use App\Packages\DatabaseBrowser\Exceptions\DatabaseQueryException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * What to tell the user when browsing failed. Anything unexpected is reported and gets the
 * general message, because its own text may hold details that are not for the user.
 */
final class BrowseFailure
{
    public static function message(Throwable $failure, string $general): string
    {
        if ($failure instanceof ValidationException) {
            $first = collect($failure->errors())->flatten()->first();

            return is_string($first) ? $first : $general;
        }

        if ($failure instanceof DatabaseQueryException || $failure instanceof AuthorizationException) {
            return $failure->getMessage();
        }

        report($failure);

        return $general;
    }
}
