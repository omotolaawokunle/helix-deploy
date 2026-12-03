<?php

declare(strict_types=1);

namespace App\Packages\DatabaseBrowser\Validation;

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

    public function build(DatabaseEngine $engine, DatabaseRowQuery $query): string
    {
        if ($query->filters === []) {
            return '';
        }

        return ' WHERE '.implode(' AND ', array_map(
            fn (DatabaseRowFilter $filter): string => $this->buildClause($engine, $filter),
            $query->filters,
        ));
    }

    private function buildClause(DatabaseEngine $engine, DatabaseRowFilter $filter): string
    {
        $this->identifierValidator->assertColumnName($filter->column);
        $column = 't.'.SqlText::identifier($engine, $filter->column);

        return match ($filter->operator) {
            DatabaseRowFilterOperator::IS_NULL => $column.' IS NULL',
            DatabaseRowFilterOperator::IS_NOT_NULL => $column.' IS NOT NULL',
            DatabaseRowFilterOperator::EQ => $column.' = '.$this->value($engine, $filter),
            DatabaseRowFilterOperator::NEQ => $column.' <> '.$this->value($engine, $filter),
            DatabaseRowFilterOperator::GT => $column.' > '.$this->value($engine, $filter),
            DatabaseRowFilterOperator::GTE => $column.' >= '.$this->value($engine, $filter),
            DatabaseRowFilterOperator::LT => $column.' < '.$this->value($engine, $filter),
            DatabaseRowFilterOperator::LTE => $column.' <= '.$this->value($engine, $filter),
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

    private function value(DatabaseEngine $engine, DatabaseRowFilter $filter): string
    {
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
