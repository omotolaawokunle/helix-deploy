<?php

declare(strict_types=1);

namespace App\Packages\DatabaseBrowser\DTOs;

final class DatabaseRowQuery
{
    /**
     * @param  list<DatabaseRowFilter>  $filters
     * @param  string|null  $sort  column to sort by; null for the primary key
     * @param  string|null  $schema  PostgreSQL schema of the table; null for public
     * @param  string|null  $column  the one column to read in full, for a value
     */
    public function __construct(
        public readonly int $page = 1,
        public readonly int $limit = 50,
        public readonly array $filters = [],
        public readonly ?string $sort = null,
        public readonly bool $descending = false,
        public readonly ?string $schema = null,
        public readonly ?string $column = null,
    ) {}

    public function offset(): int
    {
        return ($this->page - 1) * $this->limit;
    }

    /**
     * For the audit log.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'schema' => $this->schema,
            'column' => $this->column,
        ], static fn (?string $name): bool => $name !== null) + [
            'page' => $this->page,
            'limit' => $this->limit,
            'filters' => $this->filtersToArray(),
            'sort' => $this->sort,
            'direction' => $this->descending ? 'desc' : 'asc',
        ];
    }

    public function fetchLimit(): int
    {
        return $this->limit + 1;
    }

    /**
     * @return list<array{column: string, operator: string, value: string|null}>
     */
    public function filtersToArray(): array
    {
        return array_map(static fn (DatabaseRowFilter $filter): array => $filter->toArray(), $this->filters);
    }

    public function fingerprint(): string
    {
        return hash('xxh128', json_encode([
            'page' => $this->page,
            'limit' => $this->limit,
            'filters' => $this->filtersToArray(),
            'sort' => $this->sort,
            'descending' => $this->descending,
            'schema' => $this->schema,
            'column' => $this->column,
        ], JSON_THROW_ON_ERROR));
    }
}
