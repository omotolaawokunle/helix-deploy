<?php

declare(strict_types=1);

namespace App\Packages\DatabaseBrowser\Support;

use App\Packages\DatabaseBrowser\Enums\DatabaseEngine;

/**
 * Writes names and values into SQL for each engine.
 */
final class SqlText
{
    public static function identifier(DatabaseEngine $engine, string $name): string
    {
        return match ($engine) {
            DatabaseEngine::POSTGRESQL => '"'.str_replace('"', '""', $name).'"',
            DatabaseEngine::MYSQL => '`'.str_replace('`', '``', $name).'`',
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
