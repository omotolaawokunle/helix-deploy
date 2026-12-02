<?php

declare(strict_types=1);

namespace App\Modules\Sites\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

/**
 * A URL, or git's SSH shorthand (git@github.com:org/repo.git), which is not a URL.
 */
final class GitRepositoryUrl implements ValidationRule
{
    private const SSH_SHORTHAND = '/^[A-Za-z0-9_][\w.-]*@[A-Za-z0-9][A-Za-z0-9.-]*:[\w.~\/][\w.~\/+-]*$/D';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && (Str::isUrl($value) || preg_match(self::SSH_SHORTHAND, $value) === 1)) {
            return;
        }

        $fail('Enter a repository address such as https://github.com/org/repo.git or git@github.com:org/repo.git.');
    }
}
