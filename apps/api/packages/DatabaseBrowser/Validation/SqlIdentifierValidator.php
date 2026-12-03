<?php

declare(strict_types=1);

namespace App\Packages\DatabaseBrowser\Validation;

use Illuminate\Validation\ValidationException;

final class SqlIdentifierValidator
{
    /**
     * For tables, columns and schemas. Names are always quoted, so almost any character is safe.
     * Backslashes and line breaks are refused as a precaution: outside quotes the mysql client
     * runs shell commands after them, and how it finds the end of a name is up to its version.
     */
    public const PATTERN = '/^[^\x00-\x1F\x7F\\\\]{1,255}\z/u';

    /**
     * Databases are also an argument of psql and mysql. A leading hyphen would look like an
     * option, and psql reads a name with `=` or `://` as a connection string.
     */
    private const DATABASE_PATTERN = '/^(?!-)[^\x00-\x1F\x7F\\\\\/=]{1,255}\z/u';

    public function assertDatabaseName(string $name): void
    {
        if (! preg_match(self::DATABASE_PATTERN, $name)) {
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

    public function assertSchemaName(string $name): void
    {
        if (! preg_match(self::PATTERN, $name)) {
            throw ValidationException::withMessages([
                'schema' => ['Invalid schema name.'],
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
