<?php

declare(strict_types=1);

namespace App\Packages\DatabaseBrowser\DTOs;

final class DatabaseTable
{
    /**
     * @param  int|null  $rowEstimate  the database's own estimate; null for views and tables it has not counted yet
     * @param  string|null  $schema  null with MySQL, which has no schemas
     */
    public function __construct(
        public readonly string $name,
        public readonly bool $isView,
        public readonly ?int $rowEstimate,
        public readonly ?int $sizeBytes,
        public readonly ?string $schema = null,
    ) {}

    /**
     * @return array{name: string, isView: bool, rowEstimate: int|null, sizeBytes: int|null, schema: string|null}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'isView' => $this->isView,
            'rowEstimate' => $this->rowEstimate,
            'sizeBytes' => $this->sizeBytes,
            'schema' => $this->schema,
        ];
    }
}
