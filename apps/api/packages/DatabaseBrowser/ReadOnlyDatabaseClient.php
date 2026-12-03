<?php

declare(strict_types=1);

namespace App\Packages\DatabaseBrowser;

use App\Packages\DatabaseBrowser\Contracts\ReadOnlyDatabaseClientInterface;
use App\Packages\DatabaseBrowser\DTOs\DatabaseColumn;
use App\Packages\DatabaseBrowser\DTOs\DatabaseConnectionConfig;
use App\Packages\DatabaseBrowser\DTOs\DatabaseRowQuery;
use App\Packages\DatabaseBrowser\DTOs\DatabaseTable;
use App\Packages\DatabaseBrowser\Enums\DatabaseEngine;
use App\Packages\DatabaseBrowser\Exceptions\DatabaseQueryException;
use App\Packages\DatabaseBrowser\Support\SqlText;
use App\Packages\DatabaseBrowser\Validation\DatabaseRowWhereClauseBuilder;
use App\Packages\DatabaseBrowser\Validation\SqlIdentifierValidator;
use App\Packages\SSH\Contracts\SSHConnectionInterface;
use Illuminate\Validation\ValidationException;

/**
 * Reads databases through psql and mysql on the server. Every query runs in a read-only
 * transaction and is stopped after QUERY_TIMEOUT_SECONDS.
 */
final class ReadOnlyDatabaseClient implements ReadOnlyDatabaseClientInterface
{
    private const QUERY_TIMEOUT_SECONDS = 15;

    /** Characters shown of one value. Longer values are cut, so a large row stays small. */
    private const VALUE_LIMIT = 2000;

    /** The same for one value that was asked for. It travels through the cache to the browser. */
    private const FULL_VALUE_LIMIT = 1_000_000;

    /** Types PostgreSQL cannot sort. */
    private const UNSORTABLE = '/^(json|xml|point|line|lseg|box|path|polygon|circle)\b/';

    public function __construct(
        private readonly SqlIdentifierValidator $identifierValidator,
        private readonly DatabaseRowWhereClauseBuilder $whereClauseBuilder,
    ) {}

    public function listDatabases(SSHConnectionInterface $ssh, DatabaseConnectionConfig $config): array
    {
        $rows = match ($config->engine) {
            DatabaseEngine::POSTGRESQL => $this->query(
                $ssh,
                $config,
                'postgres',
                ['datname'],
                'FROM pg_database WHERE NOT datistemplate AND datallowconn ORDER BY datname',
            ),
            DatabaseEngine::MYSQL => $this->query(
                $ssh,
                $config,
                null,
                ['schema_name'],
                "FROM information_schema.schemata WHERE schema_name NOT IN ('information_schema', 'mysql', 'performance_schema', 'sys') ORDER BY schema_name",
            ),
        };

        return array_map(static fn (array $row): string => (string) $row[0], $rows);
    }

    public function listTables(SSHConnectionInterface $ssh, DatabaseConnectionConfig $config, string $database): array
    {
        $this->identifierValidator->assertDatabaseName($database);

        $rows = match ($config->engine) {
            DatabaseEngine::POSTGRESQL => $this->query(
                $ssh,
                $config,
                $database,
                [
                    'c.relname',
                    "CASE WHEN c.relkind IN ('v', 'm') THEN 1 ELSE 0 END",
                    "CASE WHEN c.relkind <> 'v' AND c.reltuples >= 0 THEN c.reltuples::bigint END",
                    "CASE WHEN c.relkind IN ('r', 'm') THEN pg_total_relation_size(c.oid) END",
                    'n.nspname',
                ],
                "FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname !~ '^pg_' AND n.nspname <> 'information_schema' AND has_schema_privilege(n.oid, 'USAGE') AND c.relkind IN ('r', 'p', 'v', 'm', 'f') ORDER BY n.nspname <> 'public', n.nspname, c.relname",
            ),
            DatabaseEngine::MYSQL => $this->query(
                $ssh,
                $config,
                $database,
                [
                    'table_name',
                    "CASE WHEN table_type LIKE '%VIEW' THEN 1 ELSE 0 END",
                    'table_rows',
                    'data_length + index_length',
                    'NULL',
                ],
                'FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY table_name',
            ),
        };

        return array_map(static fn (array $row): DatabaseTable => new DatabaseTable(
            name: (string) $row[0],
            isView: $row[1] === '1',
            rowEstimate: $row[2] === null ? null : (int) $row[2],
            sizeBytes: $row[3] === null ? null : (int) $row[3],
            schema: $row[4],
        ), $rows);
    }

    public function fetchRows(
        SSHConnectionInterface $ssh,
        DatabaseConnectionConfig $config,
        string $database,
        string $table,
        DatabaseRowQuery $query,
    ): array {
        $bounded = new DatabaseRowQuery(
            page: max(1, $query->page),
            limit: max(1, min($query->limit, 50)),
            filters: $query->filters,
            sort: $query->sort,
            descending: $query->descending,
            schema: $query->schema,
        );

        $columns = $this->columns($ssh, $config, $database, $table, $bounded);

        $rows = $columns === [] ? [] : $this->query(
            $ssh,
            $config,
            $database,
            array_map(fn (DatabaseColumn $column): string => $this->readableValue($config->engine, $column, self::VALUE_LIMIT), $columns),
            sprintf(
                'FROM %s t%s%s LIMIT %d OFFSET %d',
                $this->tableName($config->engine, $table, $bounded),
                $this->whereClauseBuilder->build($config->engine, $bounded, $columns),
                $this->orderBy($config->engine, $columns, $bounded),
                $bounded->fetchLimit(),
                $bounded->offset(),
            ),
        );

        return [
            'columns' => $columns,
            'rows' => array_slice($rows, 0, $bounded->limit),
            'hasMore' => count($rows) > $bounded->limit,
            'page' => $bounded->page,
            'limit' => $bounded->limit,
            'offset' => $bounded->offset(),
            'valueLimit' => self::VALUE_LIMIT,
        ];
    }

    public function countRows(
        SSHConnectionInterface $ssh,
        DatabaseConnectionConfig $config,
        string $database,
        string $table,
        DatabaseRowQuery $query,
    ): int {
        $columns = $this->columns($ssh, $config, $database, $table, $query);

        $rows = $this->query($ssh, $config, $database, ['COUNT(*)'], sprintf(
            'FROM %s t%s',
            $this->tableName($config->engine, $table, $query),
            $this->whereClauseBuilder->build($config->engine, $query, $columns),
        ));

        return (int) $rows[0][0];
    }

    public function fetchValue(
        SSHConnectionInterface $ssh,
        DatabaseConnectionConfig $config,
        string $database,
        string $table,
        DatabaseRowQuery $query,
    ): array {
        $columns = $this->columns($ssh, $config, $database, $table, $query);
        $wanted = array_values(array_filter($columns, static fn (DatabaseColumn $column): bool => $column->name === $query->column));

        if ($wanted === []) {
            throw ValidationException::withMessages(['column' => ['Choose a column of this table.']]);
        }

        $rows = $this->query(
            $ssh,
            $config,
            $database,
            [$this->readableValue($config->engine, $wanted[0], self::FULL_VALUE_LIMIT)],
            sprintf(
                'FROM %s t%s%s LIMIT 1 OFFSET %d',
                $this->tableName($config->engine, $table, $query),
                $this->whereClauseBuilder->build($config->engine, $query, $columns),
                $this->orderBy($config->engine, $columns, $query),
                $query->offset(),
            ),
        );

        if ($rows === []) {
            throw ValidationException::withMessages(['column' => ['This row is no longer there. Refresh the rows.']]);
        }

        return ['value' => $rows[0][0], 'valueLimit' => self::FULL_VALUE_LIMIT];
    }

    private function tableName(DatabaseEngine $engine, string $table, DatabaseRowQuery $query): string
    {
        $name = SqlText::identifier($engine, $table);

        return $engine === DatabaseEngine::POSTGRESQL
            ? SqlText::identifier($engine, $query->schema ?? 'public').'.'.$name
            : $name;
    }

    /**
     * Also checks every name in the query, so that the caller can use them.
     *
     * @return list<DatabaseColumn>
     */
    private function columns(
        SSHConnectionInterface $ssh,
        DatabaseConnectionConfig $config,
        string $database,
        string $table,
        DatabaseRowQuery $query,
    ): array {
        $this->identifierValidator->assertDatabaseName($database);
        $this->identifierValidator->assertTableName($table);

        if ($query->schema !== null) {
            $this->identifierValidator->assertSchemaName($query->schema);
        }

        $rows = match ($config->engine) {
            DatabaseEngine::POSTGRESQL => $this->query(
                $ssh,
                $config,
                $database,
                [
                    'a.attname',
                    'format_type(a.atttypid, a.atttypmod)',
                    'CASE WHEN a.attnotnull THEN 0 ELSE 1 END',
                    'CASE WHEN a.attnum = ANY (i.indkey) THEN 1 ELSE 0 END',
                ],
                sprintf(
                    'FROM pg_attribute a LEFT JOIN pg_index i ON i.indrelid = a.attrelid AND i.indisprimary WHERE a.attrelid = %s::regclass AND a.attnum > 0 AND NOT a.attisdropped ORDER BY a.attnum',
                    SqlText::value($config->engine, $this->tableName($config->engine, $table, $query)),
                ),
            ),
            DatabaseEngine::MYSQL => $this->query(
                $ssh,
                $config,
                $database,
                [
                    'column_name',
                    'column_type',
                    "CASE WHEN is_nullable = 'YES' THEN 1 ELSE 0 END",
                    "CASE WHEN column_key = 'PRI' THEN 1 ELSE 0 END",
                ],
                sprintf(
                    'FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = %s ORDER BY ordinal_position',
                    SqlText::value($config->engine, $table),
                ),
            ),
        };

        if ($rows === [] && $config->engine === DatabaseEngine::MYSQL) {
            throw ValidationException::withMessages(['table' => ["The table {$table} does not exist."]]);
        }

        $columns = array_map(static fn (array $row): DatabaseColumn => new DatabaseColumn(
            name: (string) $row[0],
            type: (string) $row[1],
            nullable: $row[2] === '1',
            primaryKey: $row[3] === '1',
        ), $rows);

        $this->assertColumnsExist($columns, $query);

        return $columns;
    }

    /**
     * @param  list<DatabaseColumn>  $columns
     */
    private function assertColumnsExist(array $columns, DatabaseRowQuery $query): void
    {
        $known = array_map(static fn (DatabaseColumn $column): string => $column->name, $columns);
        $wanted = array_column($query->filtersToArray(), 'column');

        if ($query->sort !== null) {
            $wanted[] = $query->sort;
        }

        foreach ($wanted as $name) {
            if (! in_array($name, $known, true)) {
                throw ValidationException::withMessages(['column' => ["This table has no column named {$name}."]]);
            }
        }
    }

    /**
     * Sorts by the primary key after the chosen column, so a row does not appear on two pages.
     *
     * @param  list<DatabaseColumn>  $columns
     */
    private function orderBy(DatabaseEngine $engine, array $columns, DatabaseRowQuery $query): string
    {
        $parts = [];

        if ($query->sort !== null) {
            $this->identifierValidator->assertColumnName($query->sort);
            $parts[] = 't.'.SqlText::identifier($engine, $query->sort).($query->descending ? ' DESC' : ' ASC');
        }

        foreach ($columns as $column) {
            if ($column->primaryKey && $column->name !== $query->sort) {
                $parts[] = 't.'.SqlText::identifier($engine, $column->name);
            }
        }

        if ($parts === [] && preg_match(self::UNSORTABLE, $columns[0]->type) !== 1) {
            $parts[] = 't.'.SqlText::identifier($engine, $columns[0]->name);
        }

        return $parts === [] ? '' : ' ORDER BY '.implode(', ', $parts);
    }

    /**
     * One character more than the limit tells the reader that a value was cut.
     */
    private function readableValue(DatabaseEngine $engine, DatabaseColumn $column, int $limit): string
    {
        $name = 't.'.SqlText::identifier($engine, $column->name);
        $characters = $limit + 1;
        // "0x" and two digits for each byte.
        $bytes = intdiv($limit, 2);

        if ($engine === DatabaseEngine::POSTGRESQL) {
            return $column->isBinary()
                ? "'0x' || encode(substring({$name} from 1 for {$bytes}), 'hex')"
                : "left({$name}::text, {$characters})";
        }

        return match (1) {
            (int) $column->isBinary() => "CONCAT('0x', LOWER(HEX(LEFT({$name}, {$bytes}))))",
            preg_match('/^bit/i', $column->type) => "CAST({$name} + 0 AS CHAR)",
            preg_match('/^(geom|(multi)?(point|linestring|polygon))/i', $column->type) => "LEFT(ST_AsText({$name}), {$characters})",
            default => "LEFT(CAST({$name} AS CHAR), {$characters})",
        };
    }

    /**
     * @param  list<string>  $expressions
     * @return list<list<string|null>>
     */
    private function query(
        SSHConnectionInterface $ssh,
        DatabaseConnectionConfig $config,
        ?string $database,
        array $expressions,
        string $from,
    ): array {
        $command = match ($config->engine) {
            DatabaseEngine::POSTGRESQL => $this->postgresqlCommand($config, (string) $database, $expressions, $from),
            DatabaseEngine::MYSQL => $this->mysqlCommand($config, $database, $expressions, $from),
        };

        $result = $ssh->run($command);

        if ($result->exitCode !== 0) {
            throw DatabaseQueryException::fromStderr($result->stderr);
        }

        // Both formats print one row per line and escape line breaks and tabs inside values.
        // No trimming: a row can end in empty values.
        $output = $result->stdout;

        if (str_ends_with($output, "\n")) {
            $output = substr($output, 0, -1);
        }

        if ($output === '') {
            return [];
        }

        return array_map(
            fn (string $line): array => array_map(
                fn (string $field): ?string => $this->parseField($config->engine, $field),
                explode("\t", $line),
            ),
            explode("\n", $output),
        );
    }

    private function parseField(DatabaseEngine $engine, string $field): ?string
    {
        if ($engine === DatabaseEngine::POSTGRESQL) {
            return $field === '\\N' ? null : $this->unescape($field);
        }

        // See mysqlCommand: "=" starts a value, "-" is NULL.
        return str_starts_with($field, '=') ? $this->unescape(substr($field, 1)) : null;
    }

    private function unescape(string $value): string
    {
        // Scrubbed because one invalid byte would make the whole answer impossible to send as JSON.
        return mb_scrub(strtr($value, [
            '\\\\' => '\\',
            '\\n' => "\n",
            '\\r' => "\r",
            '\\t' => "\t",
            '\\b' => "\x08",
            '\\f' => "\f",
            '\\v' => "\v",
            '\\0' => "\0",
        ]), 'UTF-8');
    }

    /**
     * @param  list<string>  $expressions
     */
    private function postgresqlCommand(
        DatabaseConnectionConfig $config,
        string $database,
        array $expressions,
        string $from,
    ): string {
        return sprintf(
            'PGPASSWORD=%s PGCLIENTENCODING=UTF8 psql -X -q -v ON_ERROR_STOP=1 -h %s -p %d -U %s -d %s -c %s -c %s -c %s',
            escapeshellarg($config->password),
            escapeshellarg($config->host),
            $config->port,
            escapeshellarg($config->username),
            escapeshellarg($database),
            escapeshellarg('BEGIN READ ONLY'),
            escapeshellarg(sprintf("SET LOCAL statement_timeout = '%ds'", self::QUERY_TIMEOUT_SECONDS)),
            escapeshellarg(sprintf('COPY (SELECT %s %s) TO STDOUT', implode(', ', $expressions), $from)),
        );
    }

    /**
     * The mysql client prints NULL as the word NULL, so each value is marked instead.
     *
     * @param  list<string>  $expressions
     */
    private function mysqlCommand(
        DatabaseConnectionConfig $config,
        ?string $database,
        array $expressions,
        string $from,
    ): string {
        $marked = array_map(
            static fn (string $expression): string => "COALESCE(CONCAT('=', {$expression}), '-')",
            $expressions,
        );

        // MySQL and MariaDB name the time limit differently. Each skips the other's comment.
        $setup = sprintf(
            'SET SESSION TRANSACTION READ ONLY; SET @helix = 1 /*!50708 , SESSION max_execution_time = %d */ /*M!100101 , SESSION max_statement_time = %d */; ',
            self::QUERY_TIMEOUT_SECONDS * 1000,
            self::QUERY_TIMEOUT_SECONDS,
        );

        return sprintf(
            'MYSQL_PWD=%s mysql --default-character-set=utf8mb4 -h %s -P %d -u %s %s-N -B -e %s',
            escapeshellarg($config->password),
            escapeshellarg($config->host),
            $config->port,
            escapeshellarg($config->username),
            $database !== null ? sprintf('-D %s ', escapeshellarg($database)) : '',
            escapeshellarg($setup.sprintf('SELECT %s %s', implode(', ', $marked), $from)),
        );
    }
}
