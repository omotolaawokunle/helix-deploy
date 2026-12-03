<?php

declare(strict_types=1);

namespace App\Packages\DatabaseBrowser\Support;

use App\Packages\DatabaseBrowser\Enums\DatabaseEngine;
use App\Packages\DatabaseBrowser\Validation\SqlIdentifierValidator;
use Illuminate\Validation\ValidationException;

/**
 * Writes names and values into SQL for each engine.
 */
final class SqlText
{
    public static function identifier(DatabaseEngine $engine, string $name): string
    {
        return match ($engine) {
            DatabaseEngine::POSTGRESQL => '"'.str_replace('"', '""', $name).'"',
            DatabaseEngine::MYSQL => '`'.str_replace('`', '``', self::readableByMysqlClient($name)).'`',
        };
    }

    /**
     * Columns are listed from the database, so their names did not pass the validation of a
     * request. SqlIdentifierValidator says why these characters are refused.
     */
    private static function readableByMysqlClient(string $name): string
    {
        if (preg_match(SqlIdentifierValidator::PATTERN, $name) !== 1) {
            throw ValidationException::withMessages([
                'column' => ['This table has a name with a backslash or a line break in it, which cannot be read safely.'],
            ]);
        }

        return $name;
    }

    /**
     * @param  string  $hex  an even number of hexadecimal digits
     */
    public static function binary(DatabaseEngine $engine, string $hex): string
    {
        return match ($engine) {
            DatabaseEngine::POSTGRESQL => "decode('{$hex}', 'hex')",
            DatabaseEngine::MYSQL => $hex === '' ? "''" : "0x{$hex}",
        };
    }

    /**
     * MySQL treats a backslash inside quotes as an escape, so doubling the quotes alone lets a
     * value end the string and add SQL of its own. Hex has no quotes to get out of.
     */
    public static function value(DatabaseEngine $engine, string $value): string
    {
        return match ($engine) {
            // The E form has fixed escaping rules, whatever standard_conforming_strings is set to.
            DatabaseEngine::POSTGRESQL => "E'".str_replace(['\\', "'"], ['\\\\', "''"], $value)."'",
            DatabaseEngine::MYSQL => $value === '' ? "''" : '_utf8mb4 0x'.bin2hex($value),
        };
    }
}
