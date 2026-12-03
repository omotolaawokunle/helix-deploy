<?php

declare(strict_types=1);

namespace App\Packages\DatabaseBrowser\Contracts;

use App\Packages\DatabaseBrowser\DTOs\DatabaseColumn;
use App\Packages\DatabaseBrowser\DTOs\DatabaseConnectionConfig;
use App\Packages\DatabaseBrowser\DTOs\DatabaseRowQuery;
use App\Packages\DatabaseBrowser\DTOs\DatabaseTable;
use App\Packages\SSH\Contracts\SSHConnectionInterface;

interface ReadOnlyDatabaseClientInterface
{
    /**
     * @return list<string>
     */
    public function listDatabases(SSHConnectionInterface $ssh, DatabaseConnectionConfig $config): array;

    /**
     * @return list<DatabaseTable>
     */
    public function listTables(SSHConnectionInterface $ssh, DatabaseConnectionConfig $config, string $database): array;

    /**
     * A null in a row is SQL NULL. Values longer than `valueLimit` characters are cut to one
     * character more than that, which is how the reader can tell.
     *
     * @return array{
     *     columns: list<DatabaseColumn>,
     *     rows: list<list<string|null>>,
     *     hasMore: bool,
     *     page: int,
     *     limit: int,
     *     offset: int,
     *     valueLimit: int
     * }
     */
    public function fetchRows(
        SSHConnectionInterface $ssh,
        DatabaseConnectionConfig $config,
        string $database,
        string $table,
        DatabaseRowQuery $query,
    ): array;
}
