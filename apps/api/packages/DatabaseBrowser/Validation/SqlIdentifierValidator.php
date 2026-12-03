<?php

declare(strict_types=1);

namespace App\Packages\DatabaseBrowser\Validation;

use Illuminate\Validation\ValidationException;

final class SqlIdentifierValidator
{
    /**
     * Names are always quoted, so hyphens and leading digits are safe. A leading hyphen would
     * look like an option to psql and mysql, and `=` would make psql read a connection string.
     */
    public const PATTERN = '/^[A-Za-z0-9_][A-Za-z0-9_$-]*\z/';

    public function assertDatabaseName(string $name): void
    {
        if (! preg_match(self::PATTERN, $name)) {
            throw ValidationException::withMessages([
                'database' => ['Invalid database name.'],
            ]);
        }
    }

    public function assertTableName(string $name): void
    {
        if (! preg_match(self::PATTERN, $name)) {
            throw ValidationException::withMessages([
                'table' => ['Invalid table name.'],
            ]);
        }
    }

    public function assertColumnName(string $name): void
    {
        if (! preg_match(self::PATTERN, $name)) {
            throw ValidationException::withMessages([
                'column' => ['Invalid column name.'],
            ]);
        }
    }
}
