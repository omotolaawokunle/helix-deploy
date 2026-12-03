<?php

declare(strict_types=1);

namespace App\Packages\DatabaseBrowser\Support;

use App\Packages\DatabaseBrowser\DTOs\DatabaseColumn;
use App\Packages\DatabaseBrowser\DTOs\DatabaseRowQuery;
use App\Packages\DatabaseBrowser\DTOs\DatabaseTable;

/**
 * The part of an answer that the server and the site browser share.
 */
final class BrowsePayload
{
    /**
     * @param  list<DatabaseTable>  $tables
     * @return array<string, mixed>
     */
    public static function tables(string $database, array $tables): array
    {
        return [
            'database' => $database,
            'tables' => array_map(static fn (DatabaseTable $table): string => $table->name, $tables),
            'tableDetails' => array_map(static fn (DatabaseTable $table): array => $table->toArray(), $tables),
        ];
    }

    /**
     * @param  array{columns: list<DatabaseColumn>, rows: list<list<string|null>>, hasMore: bool, page: int, limit: int, offset: int, valueLimit: int}  $result
     * @return array<string, mixed>
     */
    public static function rows(string $database, string $table, array $result): array
    {
        return [
            ...$result,
            'database' => $database,
            'table' => $table,
            'columns' => array_map(static fn (DatabaseColumn $column): string => $column->name, $result['columns']),
            'columnDetails' => array_map(static fn (DatabaseColumn $column): array => $column->toArray(), $result['columns']),
            'rowCount' => count($result['rows']),
        ];
    }

    /**
     * What was asked for, echoed back with every answer.
     *
     * @return array<string, mixed>
     */
    public static function query(?DatabaseRowQuery $query): array
    {
        $query ??= new DatabaseRowQuery;

        return [
            'limit' => $query->limit,
            'page' => $query->page,
            'offset' => $query->offset(),
            'filters' => $query->filtersToArray(),
            'sort' => $query->sort,
            'direction' => $query->descending ? 'desc' : 'asc',
            'schema' => $query->schema,
            'column' => $query->column,
        ];
    }
}
