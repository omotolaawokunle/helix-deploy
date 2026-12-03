<?php

declare(strict_types=1);

use App\Packages\DatabaseBrowser\Validation\SqlIdentifierValidator;
use Illuminate\Validation\ValidationException;

it('rejects names that could mean something else to the shell, psql or SQL', function (string $name): void {
    expect(fn () => (new SqlIdentifierValidator)->assertDatabaseName($name))
        ->toThrow(ValidationException::class);
})->with(['users;drop', '-h', 'host=evil', 'a b', "a'b", 'a"b', 'a`b', 'a/b', "a\n", '']);

it('accepts the names people give databases', function (string $name): void {
    (new SqlIdentifierValidator)->assertDatabaseName($name);
    (new SqlIdentifierValidator)->assertTableName($name);
})->with(['app_production', 'my-shop', '2024_orders', 'a$b'])->throwsNoExceptions();
