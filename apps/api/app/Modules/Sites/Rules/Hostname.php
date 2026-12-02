<?php

declare(strict_types=1);

namespace App\Modules\Sites\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A full domain name. These go into nginx config and certbot commands.
 */
final class Hostname implements ValidationRule
{
    private const LABEL = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)
            || strlen($value) > 253
            || preg_match('/^'.self::LABEL.'(?:\.'.self::LABEL.')+$/iD', $value) !== 1) {
            $fail('Enter a domain such as example.com or www.example.com.');
        }
    }
}
