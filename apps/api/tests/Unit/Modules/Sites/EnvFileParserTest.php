<?php

declare(strict_types=1);

use App\Modules\Sites\Services\EnvFileParser;

it('parses env file content with comments export and quoted values', function (): void {
    $content = <<<'ENV'
# comment
export APP_ENV=production
APP_KEY="base64:secret"
DB_HOST='localhost'
INVALID-KEY=bad
lowercase=skip
ENV;

    $result = app(EnvFileParser::class)->parse($content);

    expect($result['entries'])->toBe([
        'APP_ENV' => 'production',
        'APP_KEY' => 'base64:secret',
        'DB_HOST' => 'localhost',
    ]);
    expect($result['skipped'])->toHaveCount(2);
    expect($result['skipped'][0]['key'])->toBe('INVALID-KEY');
    expect($result['skipped'][1]['key'])->toBe('lowercase');
});

it('returns empty entries for blank content', function (): void {
    $result = app(EnvFileParser::class)->parse("\n\n# only comment\n");

    expect($result['entries'])->toBe([]);
    expect($result['skipped'])->toBe([]);
});

it('reads quotes, escapes, comments and values of more than one line', function (string $line, string $expected): void {
    $result = app(EnvFileParser::class)->parse("BEFORE=1\n{$line}\nAFTER=2\n");

    expect($result['skipped'])->toBe([]);
    expect($result['entries'])->toBe(['BEFORE' => '1', 'A' => $expected, 'AFTER' => '2']);
})->with([
    'escaped quote' => ['A="say \"hi\""', 'say "hi"'],
    'escaped dollar and backslash' => ['A="a\$b\\\\c"', 'a$b\\c'],
    'escaped line break' => ['A="one\ntwo"', "one\ntwo"],
    'backslash that escapes nothing' => ['A="\d+"', '\d+'],
    'single quotes' => ["A='a\\\$b\\n\"c\"'", 'a\$b\n"c"'],
    'spaces in quotes' => ['A="  x  "', '  x  '],
    'empty quotes' => ['A=""', ''],
    'comment after quotes' => ['A="x" # note', 'x'],
    'comment with a quote in it' => ['A="x" # "note"', 'x'],
    'comment without quotes' => ['A=x # note', 'x'],
    'hash in a value' => ['A=x#y', 'x#y'],
    'quotes in the middle' => ['A=x"y"', 'x"y"'],
    'real line breaks' => ["A=\"-----BEGIN-----\nB=c\n-----END-----\n\"", "-----BEGIN-----\nB=c\n-----END-----\n"],
    'reference' => ['A="${BEFORE}"', '${BEFORE}'],
]);

it('reports a value it cannot read, and goes on with the next line', function (string $line): void {
    $result = app(EnvFileParser::class)->parse("{$line}\nB=\"2\"\n");

    expect($result['entries'])->toBe(['B' => '2']);
    expect(array_column($result['skipped'], 'key'))->toBe(['A']);
})->with(['A="never closed', "A='never closed", 'A="x"y']);
