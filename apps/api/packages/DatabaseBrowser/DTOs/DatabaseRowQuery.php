<?php

declare(strict_types=1);

namespace App\Packages\DatabaseBrowser\DTOs;

final class DatabaseRowQuery
{
    /**
     * @param  list<DatabaseRowFilter>  $filters
     * @param  string|null  $sort  column to sort by; null for the primary key
     */
    public function __construct(
        public readonly int $page = 1,
        public readonly int $limit = 50,
        public readonly array $filters = [],
        public readonly ?string $sort = null,
        public readonly bool $descending = false,
    ) {}

    public function offset(): int
    {
        return ($this->page - 1) * $this->limit;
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
        ], JSON_THROW_ON_ERROR));
    }
}
