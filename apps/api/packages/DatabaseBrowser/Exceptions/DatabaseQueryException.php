<?php

declare(strict_types=1);

namespace App\Packages\DatabaseBrowser\Exceptions;

use RuntimeException;

/**
 * The database refused a query. The message is the database's own, so the person who
 * asked can see what is wrong (a filter value of the wrong type, no access, a timeout).
 */
final class DatabaseQueryException extends RuntimeException
{
    private const MAX_LENGTH = 300;

    public static function fromStderr(string $stderr): self
    {
        foreach (preg_split('/\R/', $stderr) ?: [] as $line) {
            // psql: "ERROR:  ..." or "psql: error: ... FATAL:  ...". mysql: "ERROR 1054 (42S22) at line 1: ...".
            if (preg_match('/statement timeout|max(imum statement|_statement_time|_execution_time)/i', $line) === 1) {
                return new self('The database needed too long, so the query was stopped. A filter on an indexed column can help.');
            }

            if (preg_match('/\b(?:ERROR|FATAL)(?:\s+\d+ \([0-9A-Z]+\)(?: at line \d+)?)?:\s+(.+)$/', $line, $match) === 1) {
                return new self('The database answered: '.mb_substr(mb_scrub(trim($match[1])), 0, self::MAX_LENGTH));
            }
        }

        return new self('The database did not answer. Check that it is running on the server.');
    }
}
