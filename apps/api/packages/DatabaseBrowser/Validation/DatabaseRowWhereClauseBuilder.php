<?php

declare(strict_types=1);

namespace App\Packages\DatabaseBrowser\Validation;

use App\Packages\DatabaseBrowser\DTOs\DatabaseColumn;
use App\Packages\DatabaseBrowser\DTOs\DatabaseRowFilter;
use App\Packages\DatabaseBrowser\DTOs\DatabaseRowQuery;
use App\Packages\DatabaseBrowser\Enums\DatabaseEngine;
use App\Packages\DatabaseBrowser\Enums\DatabaseRowFilterOperator;
use App\Packages\DatabaseBrowser\Support\SqlText;
use Illuminate\Validation\ValidationException;

final class DatabaseRowWhereClauseBuilder
{
    public function __construct(
        private readonly SqlIdentifierValidator $identifierValidator,
    ) {}

    /**
     * @param  list<DatabaseColumn>  $columns  columns of the table, to compare binary values as such
     */
    public function build(DatabaseEngine $engine, DatabaseRowQuery $query, array $columns = []): string
    {
        if ($query->filters === []) {
            return '';
        }

        $binary = [];

        foreach ($columns as $column) {
            if ($column->isBinary()) {
                $binary[] = $column->name;
            }
        }

        return ' WHERE '.implode(' AND ', array_map(
            fn (DatabaseRowFilter $filter): string => $this->buildClause($engine, $filter, in_array($filter->column, $binary, true)),
            $query->filters,
        ));
    }

    private function buildClause(DatabaseEngine $engine, DatabaseRowFilter $filter, bool $isBinary): string
    {
        $this->identifierValidator->assertColumnName($filter->column);
        $column = 't.'.SqlText::identifier($engine, $filter->column);

        return match ($filter->operator) {
            DatabaseRowFilterOperator::IS_NULL => $column.' IS NULL',
            DatabaseRowFilterOperator::IS_NOT_NULL => $column.' IS NOT NULL',
            DatabaseRowFilterOperator::EQ => $column.' = '.$this->value($engine, $filter, $isBinary),
            DatabaseRowFilterOperator::NEQ => $column.' <> '.$this->value($engine, $filter, $isBinary),
            DatabaseRowFilterOperator::GT => $column.' > '.$this->value($engine, $filter, $isBinary),
            DatabaseRowFilterOperator::GTE => $column.' >= '.$this->value($engine, $filter, $isBinary),
            DatabaseRowFilterOperator::LT => $column.' < '.$this->value($engine, $filter, $isBinary),
            DatabaseRowFilterOperator::LTE => $column.' <= '.$this->value($engine, $filter, $isBinary),
            DatabaseRowFilterOperator::CONTAINS => $this->like($engine, $column, $filter, '%', '%'),
            DatabaseRowFilterOperator::STARTS_WITH => $this->like($engine, $column, $filter, '', '%'),
            DatabaseRowFilterOperator::ENDS_WITH => $this->like($engine, $column, $filter, '%', ''),
        };
    }

    /**
     * Compares as text, so it also works on numbers, dates and JSON. Ignores case.
     */
    private function like(
        DatabaseEngine $engine,
        string $column,
        DatabaseRowFilter $filter,
        string $before,
        string $after,
    ): string {
        $pattern = $before.str_replace(['|', '%', '_'], ['||', '|%', '|_'], $this->required($filter)).$after;

        return sprintf(
            $engine === DatabaseEngine::POSTGRESQL ? "%s::text ILIKE %s ESCAPE '|'" : "CAST(%s AS CHAR) LIKE %s ESCAPE '|'",
            $column,
            SqlText::value($engine, $pattern),
        );
    }

    private function value(DatabaseEngine $engine, DatabaseRowFilter $filter, bool $isBinary): string
    {
        // The way the browser shows binary values, so that one can be copied into a filter.
        if ($isBinary && preg_match('/^0x((?:[0-9a-f]{2})*)\z/i', $this->required($filter), $match) === 1) {
            return SqlText::binary($engine, $match[1]);
        }

        return SqlText::value($engine, $this->required($filter));
    }

    private function required(DatabaseRowFilter $filter): string
    {
        if ($filter->value === null || $filter->value === '') {
            throw ValidationException::withMessages([
                'filter' => ['Filter value is required for this operator.'],
            ]);
        }

        return $filter->value;
    }
}
