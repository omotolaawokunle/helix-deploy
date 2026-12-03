<?php

declare(strict_types=1);

use App\Packages\DatabaseBrowser\Validation\SqlIdentifierValidator;
use Illuminate\Validation\ValidationException;

it('rejects database names that could mean something else to psql or mysql', function (string $name): void {
    expect(fn () => (new SqlIdentifierValidator)->assertDatabaseName($name))
        ->toThrow(ValidationException::class);
})->with(['-h', 'host=evil', 'postgresql://evil', 'a\\b', "a\nb", "a\n", "a\0b", "\xff", str_repeat('a', 256), '']);

it('accepts the names people give databases', function (string $name): void {
    (new SqlIdentifierValidator)->assertDatabaseName($name);
    (new SqlIdentifierValidator)->assertTableName($name);
})->with(['app_production', 'my-shop', '2024_orders', 'a$b', 'my shop', "a'b", 'a"b', 'a`b', 'users;drop', 'größe'])->throwsNoExceptions();

it('rejects names with characters that start commands in the mysql client', function (string $name): void {
    expect(fn () => (new SqlIdentifierValidator)->assertTableName($name))->toThrow(ValidationException::class)
        ->and(fn () => (new SqlIdentifierValidator)->assertColumnName($name))->toThrow(ValidationException::class)
        ->and(fn () => (new SqlIdentifierValidator)->assertSchemaName($name))->toThrow(ValidationException::class);
})->with(['a\\b', "a\nb", '']);

it('accepts table names that are only odd', function (string $name): void {
    (new SqlIdentifierValidator)->assertTableName($name);
})->with(['-h', 'a/b', 'a=b', 'a.b'])->throwsNoExceptions();
