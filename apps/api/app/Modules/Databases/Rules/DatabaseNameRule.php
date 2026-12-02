<?php

declare(strict_types=1);

namespace App\Modules\Databases\Rules;

use App\Packages\DatabaseAdmin\DatabaseName;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

final class DatabaseNameRule implements ValidationRule
{
    /**
     * @param Closure(string): bool $isValid
     */
    private function __construct(
        private readonly Closure $isValid,
        private readonly string $message,
    ) {
    }

    public static function newDatabase(): self
    {
        return new self(
            DatabaseName::isNewDatabase(...),
            'Use lowercase letters, digits and underscores, starting with a letter. Names the database server uses itself are reserved.',
        );
    }

    public static function existingDatabase(): self
    {
        return new self(DatabaseName::isExistingDatabase(...), 'This database cannot be managed here.');
    }

    public static function newUser(): self
    {
        return new self(
            DatabaseName::isNewUser(...),
            'Use up to 32 lowercase letters, digits and underscores, starting with a letter. Names such as deploy and root are reserved.',
        );
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! ($this->isValid)($value)) {
            $fail($this->message);
        }
    }
}
