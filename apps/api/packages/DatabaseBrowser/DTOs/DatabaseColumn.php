<?php

declare(strict_types=1);

namespace App\Packages\DatabaseBrowser\DTOs;

final class DatabaseColumn
{
    public function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly bool $nullable,
        public readonly bool $primaryKey,
    ) {}

    /**
     * @return array{name: string, type: string, nullable: bool, primaryKey: bool}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'type' => $this->type,
            'nullable' => $this->nullable,
            'primaryKey' => $this->primaryKey,
        ];
    }
}
