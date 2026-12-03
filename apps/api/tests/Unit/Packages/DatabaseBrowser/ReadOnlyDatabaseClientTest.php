<?php

declare(strict_types=1);

use App\Packages\DatabaseBrowser\DTOs\DatabaseColumn;
use App\Packages\DatabaseBrowser\DTOs\DatabaseConnectionConfig;
use App\Packages\DatabaseBrowser\DTOs\DatabaseRowFilter;
use App\Packages\DatabaseBrowser\DTOs\DatabaseRowQuery;
use App\Packages\DatabaseBrowser\Enums\DatabaseEngine;
use App\Packages\DatabaseBrowser\Enums\DatabaseRowFilterOperator;
use App\Packages\DatabaseBrowser\Exceptions\DatabaseQueryException;
use App\Packages\DatabaseBrowser\ReadOnlyDatabaseClient;
use App\Packages\DatabaseBrowser\Validation\DatabaseRowWhereClauseBuilder;
use App\Packages\DatabaseBrowser\Validation\SqlIdentifierValidator;
use App\Packages\SSH\FakeSSHConnection;
use App\Packages\SSH\SSHResult;
use Illuminate\Validation\ValidationException;

/*
 * The output below is copied from PostgreSQL 16 and MySQL 8, because the old tests made up a
 * format that psql does not print.
 */

function browserClient(): ReadOnlyDatabaseClient
{
    $validator = new SqlIdentifierValidator;

    return new ReadOnlyDatabaseClient($validator, new DatabaseRowWhereClauseBuilder($validator));
}

function browserConfig(DatabaseEngine $engine): DatabaseConnectionConfig
{
    return new DatabaseConnectionConfig($engine, '127.0.0.1', 5432, 'deploy', 'secret');
}

function browserSsh(string $columns, string $rows, string $columnsFrom = 'pg_attribute'): FakeSSHConnection
{
    $ssh = new FakeSSHConnection;
    $ssh->addResponse("*{$columnsFrom}*", new SSHResult('columns', 0, $columns, '', 0.0));
    $ssh->addResponse('*', new SSHResult('rows', 0, $rows, '', 0.0));

    return $ssh;
}

it('reads postgresql rows with null, empty, and multi-line values apart', function (): void {
    $ssh = browserSsh(
        "id\tbigint\t0\t1\nnote\ttext\t1\t0\n",
        "1\ttab\\there\\nnew\\\\line\n2\t\\N\n3\t\n",
    );

    $result = browserClient()->fetchRows($ssh, browserConfig(DatabaseEngine::POSTGRESQL), 'shop', 'notes', new DatabaseRowQuery);

    expect($result['rows'])->toBe([['1', "tab\there\nnew\\line"], ['2', null], ['3', '']])
        ->and(array_map(static fn (DatabaseColumn $column): array => $column->toArray(), $result['columns']))->toBe([
            ['name' => 'id', 'type' => 'bigint', 'nullable' => false, 'primaryKey' => true],
            ['name' => 'note', 'type' => 'text', 'nullable' => true, 'primaryKey' => false],
        ]);
});

it('reads mysql rows with the word NULL and real null apart', function (): void {
    $ssh = browserSsh(
        "=id\t=int\t=0\t=1\n=note\t=text\t=1\t=0\n",
        "=1\t=NULL\n=2\t-\n=3\t=\n",
        'information_schema.columns',
    );

    $result = browserClient()->fetchRows($ssh, browserConfig(DatabaseEngine::MYSQL), 'shop', 'notes', new DatabaseRowQuery);

    expect($result['rows'])->toBe([['1', 'NULL'], ['2', null], ['3', '']]);
});

it('runs every query read-only and with a time limit', function (DatabaseEngine $engine, string $readOnly, string $limit): void {
    $ssh = new FakeSSHConnection;
    $ssh->addSequence('*', ...array_fill(0, 2, new SSHResult('', 0, '', '', 0.0)));

    browserClient()->listDatabases($ssh, browserConfig($engine));
    browserClient()->listTables($ssh, browserConfig($engine), 'shop');

    expect($ssh->getExecutedCommands())->toHaveCount(2)
        ->each(fn ($command) => $command->toContain($readOnly)->toContain($limit));
})->with([
    'postgresql' => [DatabaseEngine::POSTGRESQL, 'BEGIN READ ONLY', 'statement_timeout'],
    'mysql' => [DatabaseEngine::MYSQL, 'SET SESSION TRANSACTION READ ONLY', 'max_execution_time'],
]);

it('keeps the primary key as the last sort, so pages do not overlap', function (): void {
    $ssh = browserSsh("id\tbigint\t0\t1\nemail\ttext\t1\t0\n", "1\ta\n2\tb\n3\tc\n");

    $result = browserClient()->fetchRows(
        $ssh,
        browserConfig(DatabaseEngine::POSTGRESQL),
        'shop',
        'users',
        new DatabaseRowQuery(page: 3, limit: 2, sort: 'email', descending: true),
    );

    expect($ssh->getExecutedCommands()[1])->toContain('ORDER BY t."email" DESC, t."id" LIMIT 3 OFFSET 4')
        ->and($result['rows'])->toHaveCount(2)
        ->and($result['hasMore'])->toBeTrue();
});

it('does not sort by a type that postgresql cannot sort', function (): void {
    $ssh = browserSsh("payload\tjson\t1\t0\n", "{}\n");

    browserClient()->fetchRows($ssh, browserConfig(DatabaseEngine::POSTGRESQL), 'shop', 'events', new DatabaseRowQuery);

    expect($ssh->getExecutedCommands()[1])->not->toContain('ORDER BY');
});

it('says which column is missing instead of asking the database', function (DatabaseRowQuery $query): void {
    $ssh = browserSsh("id\tbigint\t0\t1\n", '');

    expect(fn () => browserClient()->fetchRows($ssh, browserConfig(DatabaseEngine::POSTGRESQL), 'shop', 'users', $query))
        ->toThrow(ValidationException::class, 'This table has no column named nope.')
        ->and($ssh->getExecutedCommands())->toHaveCount(1);
})->with([
    'sort' => [new DatabaseRowQuery(sort: 'nope')],
    'filter' => [new DatabaseRowQuery(filters: [new DatabaseRowFilter('nope', DatabaseRowFilterOperator::IS_NULL, null)])],
]);

it('lists tables with the size and the estimated rows', function (): void {
    $ssh = new FakeSSHConnection;
    $ssh->addResponse('*', new SSHResult('', 0, "active_users\t1\t\\N\t\\N\tpublic\norders\t0\t1200\t32768\tsales\n", '', 0.0));

    $tables = browserClient()->listTables($ssh, browserConfig(DatabaseEngine::POSTGRESQL), 'shop');

    expect($tables[0]->toArray())->toBe(['name' => 'active_users', 'isView' => true, 'rowEstimate' => null, 'sizeBytes' => null, 'schema' => 'public'])
        ->and($tables[1]->toArray())->toBe(['name' => 'orders', 'isView' => false, 'rowEstimate' => 1200, 'sizeBytes' => 32768, 'schema' => 'sales']);
});

it('passes on what the database said', function (string $stderr, string $message): void {
    expect(DatabaseQueryException::fromStderr($stderr)->getMessage())->toBe($message);
})->with([
    'psql' => ["ERROR:  relation \"public.x\" does not exist\nLINE 1: ...", 'The database answered: relation "public.x" does not exist'],
    'psql connection' => ['psql: error: connection to server at "127.0.0.1", port 5432 failed: FATAL:  password authentication failed for user "deploy"', 'The database answered: password authentication failed for user "deploy"'],
    'mysql' => ["ERROR 1045 (28000): Access denied for user 'deploy'@'localhost'", "The database answered: Access denied for user 'deploy'@'localhost'"],
    'mysql query' => ['ERROR 3024 (HY000) at line 1: Query execution was interrupted', 'The database answered: Query execution was interrupted'],
    'too slow, postgresql' => ['ERROR:  canceling statement due to statement timeout', 'The database needed too long, so the query was stopped. A filter on an indexed column can help.'],
    'too slow, mysql' => ['ERROR 3024 (HY000) at line 1: Query execution was interrupted, maximum statement execution time exceeded', 'The database needed too long, so the query was stopped. A filter on an indexed column can help.'],
    'nothing known' => ['sh: psql: not found', 'The database did not answer. Check that it is running on the server.'],
]);

it('reads a table in another schema, with odd names quoted', function (): void {
    $ssh = browserSsh("unit \"price\"\tnumeric\t0\t1\n", "1\n");

    browserClient()->fetchRows(
        $ssh,
        browserConfig(DatabaseEngine::POSTGRESQL),
        'my shop',
        'order items',
        new DatabaseRowQuery(schema: 'odd schema'),
    );

    expect($ssh->getExecutedCommands()[1])
        ->toContain('FROM "odd schema"."order items" t ORDER BY t."unit ""price"""')
        ->toContain("-d 'my shop'");
});

it('counts only the rows that match the filters', function (): void {
    $ssh = browserSsh("id\tbigint\t0\t1\n", "1234\n");

    $count = browserClient()->countRows(
        $ssh,
        browserConfig(DatabaseEngine::POSTGRESQL),
        'shop',
        'users',
        new DatabaseRowQuery(filters: [new DatabaseRowFilter('id', DatabaseRowFilterOperator::IS_NOT_NULL, null)]),
    );

    expect($count)->toBe(1234)
        ->and($ssh->getExecutedCommands()[1])->toContain('COUNT(*) FROM "public"."users" t WHERE t."id" IS NOT NULL');
});

it('finds one value by a binary key and reads far more of it', function (): void {
    $ssh = browserSsh("=id\t=binary(16)\t=0\t=1\n=doc\t=longtext\t=1\t=0\n", "=long\n", 'information_schema.columns');

    $result = browserClient()->fetchValue(
        $ssh,
        browserConfig(DatabaseEngine::MYSQL),
        'shop',
        'docs',
        new DatabaseRowQuery(limit: 1, column: 'doc', filters: [new DatabaseRowFilter('id', DatabaseRowFilterOperator::EQ, '0xAB01')]),
    );

    expect($result)->toBe(['value' => 'long', 'valueLimit' => 1_000_000])
        ->and($ssh->getExecutedCommands()[1])->toContain('WHERE t.`id` = 0xAB01 ORDER BY t.`id` LIMIT 1 OFFSET 0');
});

it('says when the row of a value is gone', function (): void {
    $ssh = browserSsh("doc\ttext\t1\t0\n", '');

    browserClient()->fetchValue($ssh, browserConfig(DatabaseEngine::POSTGRESQL), 'shop', 'docs', new DatabaseRowQuery(column: 'doc'));
})->throws(ValidationException::class, 'This row is no longer there.');

it('does not send a column name with a backslash to the mysql client', function (): void {
    $ssh = browserSsh("=x\\\\`\t=int\t=0\t=1\n", '', 'information_schema.columns');

    expect(fn () => browserClient()->fetchRows($ssh, browserConfig(DatabaseEngine::MYSQL), 'shop', 'odd', new DatabaseRowQuery))
        ->toThrow(ValidationException::class, 'cannot be read safely')
        ->and($ssh->getExecutedCommands())->toHaveCount(1);
});
