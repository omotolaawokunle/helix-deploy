<?php

declare(strict_types=1);

use App\Packages\DatabaseBrowser\DTOs\DatabaseRowFilter;
use App\Packages\DatabaseBrowser\DTOs\DatabaseRowQuery;
use App\Packages\DatabaseBrowser\Enums\DatabaseEngine;
use App\Packages\DatabaseBrowser\Enums\DatabaseRowFilterOperator;
use App\Packages\DatabaseBrowser\Validation\DatabaseRowWhereClauseBuilder;
use App\Packages\DatabaseBrowser\Validation\SqlIdentifierValidator;
use Illuminate\Validation\ValidationException;

function whereClause(DatabaseEngine $engine, string $column, DatabaseRowFilterOperator $operator, ?string $value = null): string
{
    return (new DatabaseRowWhereClauseBuilder(new SqlIdentifierValidator))->build(
        $engine,
        new DatabaseRowQuery(filters: [new DatabaseRowFilter($column, $operator, $value)]),
    );
}

it('matches wildcards in the value literally', function (): void {
    expect(whereClause(DatabaseEngine::POSTGRESQL, 'email', DatabaseRowFilterOperator::CONTAINS, '100%_|x'))
        ->toBe(" WHERE t.\"email\"::text ILIKE E'%100|%|_||x%' ESCAPE '|'")
        ->and(whereClause(DatabaseEngine::MYSQL, 'email', DatabaseRowFilterOperator::STARTS_WITH, 'a_'))
        ->toBe(' WHERE CAST(t.`email` AS CHAR) LIKE _utf8mb4 0x'.bin2hex('a|_%')." ESCAPE '|'");
});

it('keeps a value from ending its own string', function (): void {
    $attack = "\\'; DROP TABLE users; -- ";

    // MySQL reads \' as a quote inside the string, so nothing of the value may appear as is.
    expect(whereClause(DatabaseEngine::MYSQL, 'name', DatabaseRowFilterOperator::EQ, $attack))
        ->toBe(' WHERE t.`name` = _utf8mb4 0x'.bin2hex($attack))
        ->and(whereClause(DatabaseEngine::POSTGRESQL, 'name', DatabaseRowFilterOperator::EQ, $attack))
        ->toBe(" WHERE t.\"name\" = E'\\\\''; DROP TABLE users; -- '");
});

it('joins filters and needs no value for null checks', function (): void {
    $clause = (new DatabaseRowWhereClauseBuilder(new SqlIdentifierValidator))->build(
        DatabaseEngine::POSTGRESQL,
        new DatabaseRowQuery(filters: [
            new DatabaseRowFilter('deleted_at', DatabaseRowFilterOperator::IS_NULL, null),
            new DatabaseRowFilter('id', DatabaseRowFilterOperator::GTE, '5'),
        ]),
    );

    expect($clause)->toBe(" WHERE t.\"deleted_at\" IS NULL AND t.\"id\" >= E'5'");
});

it('rejects invalid column names', function (): void {
    whereClause(DatabaseEngine::MYSQL, 'users\\drop', DatabaseRowFilterOperator::EQ, '1');
})->throws(ValidationException::class);
