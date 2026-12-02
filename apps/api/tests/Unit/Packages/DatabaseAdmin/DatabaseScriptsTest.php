<?php

declare(strict_types=1);

use App\Packages\DatabaseAdmin\DatabaseName;
use App\Packages\DatabaseAdmin\DatabaseScripts;
use App\Packages\DatabaseBrowser\Enums\DatabaseEngine;
use Symfony\Component\Process\Process;

/**
 * These check the text of the scripts and that bash can parse them. They do not run
 * against PostgreSQL or MySQL.
 *
 * @return array<string, string>
 */
function databaseScripts(DatabaseEngine $engine): array
{
    $url = 'https://s3.example.test/bucket/key?X-Amz-Signature=abc&X-Amz-Expires=60';
    $sum = str_repeat('a', 64);

    return [
        'create' => DatabaseScripts::createDatabase($engine, 'my_app', null, null),
        'create with user' => DatabaseScripts::createDatabase($engine, 'my_app', 'my_user', 'Secret123'),
        'drop' => DatabaseScripts::dropDatabase($engine, 'My-App$1'),
        'create user' => DatabaseScripts::createUser($engine, 'my_user', 'Secret123', 'my_app'),
        'drop user' => DatabaseScripts::dropUser($engine, 'my_user'),
        'backup' => DatabaseScripts::backup($engine, 'my_app', $url),
        'restore as new' => DatabaseScripts::restoreAsNew($engine, 'my_copy', 'my_user', 'Secret123', $url, $sum, 10, 20),
        'restore over' => DatabaseScripts::restoreOver($engine, 'my_app', 'my_app_before_20260101000000', $url, $sum, 10, 20),
    ];
}

it('generates scripts bash can parse', function (DatabaseEngine $engine): void {
    foreach (databaseScripts($engine) as $name => $command) {
        // Parse both the command line and the script it passes to bash -c.
        $inner = Process::fromShellCommandline(str_replace('bash -c ', 'printf %s ', $command))->mustRun()->getOutput();

        foreach ([$command, $inner] as $script) {
            $check = new Process(['bash', '-n', '-c', $script]);
            $check->run();
            expect($check->isSuccessful())->toBeTrue("{$engine->value} {$name}: ".$check->getErrorOutput());
        }

        // psql refuses -1 unless the input comes through -f.
        expect(preg_match('/pg -1(?! -f -)/', $inner))->toBe(0, $name);
    }
})->with(DatabaseEngine::cases());

it('escapes the grant wildcard so a user cannot reach a similarly named database', function (): void {
    expect(databaseScripts(DatabaseEngine::MYSQL)['create user'])->toContain('my\_app')
        ->toContain('\`$pattern\`.*');
});

it('verifies the download before touching the live database', function (DatabaseEngine $engine): void {
    $script = databaseScripts($engine)['restore over'];
    $verified = strpos($script, 'sha256sum');

    expect($verified)->not->toBeFalse();

    foreach (['ALLOW_CONNECTIONS false', 'DROP DATABASE', 'RENAME TO'] as $change) {
        $position = strpos($script, $change);
        expect($position === false || $position > $verified)->toBeTrue($change);
    }
})->with(DatabaseEngine::cases());

it('copies the current mysql data before dropping the database', function (): void {
    $script = databaseScripts(DatabaseEngine::MYSQL)['restore over'];

    expect(strpos($script, 'mysql "$keep"'))->toBeLessThan(strpos($script, 'DROP DATABASE \`$db\`'));
});

it('refuses values that could break out of a script', function (string $value): void {
    expect(fn () => DatabaseScripts::dropDatabase(DatabaseEngine::MYSQL, $value))->toThrow(InvalidArgumentException::class);
})->with(["a'b", 'a`b', 'a"b', 'a\\b', "a\nb"]);

it('recognises usable names', function (): void {
    expect(DatabaseName::isNewDatabase('my_app'))->toBeTrue()
        ->and(DatabaseName::isExistingDatabase('My-App$1'))->toBeTrue()
        ->and(DatabaseName::isNewUser('my_app'))->toBeTrue()
        ->and(DatabaseName::isNewUser(str_repeat('a', 33)))->toBeFalse();

    foreach (['postgres', 'mysql', 'pg_x', 'My', '1a', 'a-b', "a\n", ''] as $name) {
        expect(DatabaseName::isNewDatabase($name))->toBeFalse($name);
    }

    foreach (['postgres', 'MySQL', 'information_schema', "a\n", 'a b', '-d', ''] as $name) {
        expect(DatabaseName::isExistingDatabase($name))->toBeFalse($name);
    }

    foreach (['deploy', 'root', 'postgres', 'pg_monitor'] as $name) {
        expect(DatabaseName::isNewUser($name))->toBeFalse($name);
    }
});
