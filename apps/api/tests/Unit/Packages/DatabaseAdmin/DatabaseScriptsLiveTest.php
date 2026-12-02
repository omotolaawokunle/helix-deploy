<?php

declare(strict_types=1);

use App\Packages\DatabaseAdmin\DatabaseScripts;
use App\Packages\DatabaseBrowser\Enums\DatabaseEngine;
use Symfony\Component\Process\Process;

/*
 * Runs the generated scripts against real, DISPOSABLE servers. Skipped unless
 * HELIX_LIVE_PG_DIR and HELIX_LIVE_MYSQL_DIR name the data directories of the servers that
 * PGHOST/PGPORT and MYSQL_HOST/MYSQL_TCP_PORT point at; a mismatch stops the test before
 * it changes anything. The superusers (postgres, root) must need no password.
 *
 * sudo is stripped from the scripts, so that part is not covered here.
 */

const LIVE_PG = DatabaseEngine::POSTGRESQL;
const LIVE_MY = DatabaseEngine::MYSQL;

function liveShell(string $command): Process
{
    $process = Process::fromShellCommandline($command, timeout: 120);
    $process->run();

    return $process;
}

function liveScript(string $command): Process
{
    // mysqldump does not read MYSQL_HOST.
    $mysql = '--no-defaults -uroot -h"$MYSQL_HOST" -P"$MYSQL_TCP_PORT" ';

    return liveShell(strtr($command, [
        'sudo -n -u postgres ' => '',
        'sudo -n -H mysqldump ' => 'mysqldump '.$mysql,
        'sudo -n -H mysql ' => 'mysql '.$mysql,
        'need_space /var/lib ' => 'need_space /var/tmp ',
    ]));
}

function liveOk(string $command): string
{
    $process = liveScript($command);
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput().$process->getOutput());

    return $process->getOutput();
}

function liveFails(string $command): string
{
    $process = liveScript($command);
    expect($process->isSuccessful())->toBeFalse('Expected the script to fail.');

    return $process->getErrorOutput();
}

function pgSql(string $database, string $sql, string $user = 'postgres'): string
{
    $process = liveShell(sprintf('psql -X -qAt -v ON_ERROR_STOP=1 -U %s -d %s -c %s', escapeshellarg($user), escapeshellarg($database), escapeshellarg($sql)));

    return $process->isSuccessful() ? trim($process->getOutput()) : 'ERROR '.trim($process->getErrorOutput());
}

function mySql(string $database, string $sql, string $user = 'root', string $password = ''): string
{
    $process = liveShell(sprintf(
        'MYSQL_PWD=%s mysql --no-defaults -NB -u %s %s -e %s',
        escapeshellarg($password),
        escapeshellarg($user),
        escapeshellarg($database),
        escapeshellarg($sql),
    ));

    return $process->isSuccessful() ? trim($process->getOutput()) : 'ERROR '.trim($process->getErrorOutput());
}

/**
 * @return array{url: string, sum: string, size: int, db: int}
 */
function liveBackup(DatabaseEngine $engine, string $database, string $file): array
{
    $url = test()->storage.'/'.$file;
    $output = liveOk(DatabaseScripts::backup($engine, $database, $url));
    expect(preg_match('/^HELIX_BACKUP (\d+) ([0-9a-f]{64}) (\d+)$/m', $output, $m))->toBe(1, $output);
    expect(filesize(test()->root.'/'.$file))->toBe((int) $m[1])
        ->and(hash_file('sha256', test()->root.'/'.$file))->toBe($m[2]);

    return ['url' => $url, 'sum' => $m[2], 'size' => (int) $m[1], 'db' => (int) $m[3]];
}

/**
 * A file with a valid checksum that is not a dump.
 *
 * @return array{0: string, 1: string, 2: int, 3: int}
 */
function liveGarbage(DatabaseEngine $engine): array
{
    $body = $engine === LIVE_MY ? gzencode("CREATE TABLE half (id int);\nTHIS IS NOT SQL;\n") : 'not a dump';
    file_put_contents(test()->root.'/garbage', $body);

    return [test()->storage.'/garbage', hash('sha256', $body), strlen($body), 1];
}

beforeEach(function (): void {
    $pgDir = (string) getenv('HELIX_LIVE_PG_DIR');
    $myDir = (string) getenv('HELIX_LIVE_MYSQL_DIR');

    if ($pgDir === '' || $myDir === '') {
        $this->markTestSkipped('Set HELIX_LIVE_PG_DIR and HELIX_LIVE_MYSQL_DIR to run against disposable servers.');
    }

    expect(pgSql('postgres', 'SHOW data_directory'))->toBe(rtrim($pgDir, '/'))
        ->and(rtrim(mySql('mysql', 'SELECT @@datadir'), '/'))->toBe(rtrim($myDir, '/'));

    foreach (array_filter(explode("\n", pgSql('postgres', "SELECT datname FROM pg_database WHERE datname NOT IN ('postgres','template0','template1')"))) as $name) {
        pgSql('postgres', "DROP DATABASE \"{$name}\" WITH (FORCE)");
    }
    foreach (array_filter(explode("\n", pgSql('postgres', "SELECT rolname FROM pg_roles WHERE rolname !~ '^pg_' AND rolname <> 'postgres'"))) as $role) {
        pgSql('postgres', "DROP ROLE \"{$role}\"");
    }
    pgSql('postgres', 'CREATE ROLE deploy LOGIN CREATEDB');
    foreach (array_filter(explode("\n", mySql('mysql', "SELECT schema_name FROM information_schema.schemata WHERE schema_name NOT IN ('mysql','sys','information_schema','performance_schema')"))) as $name) {
        mySql('mysql', "DROP DATABASE `{$name}`");
    }
    foreach (array_filter(explode("\n", mySql('mysql', "SELECT concat(quote(user),'@',quote(host)) FROM user WHERE user NOT LIKE 'mysql.%' AND user <> 'root'"))) as $user) {
        mySql('mysql', "DROP USER {$user}");
    }

    $this->root = sys_get_temp_dir().'/helix-live-'.bin2hex(random_bytes(4));
    mkdir($this->root);
    file_put_contents($this->root.'/router.php', <<<'PHP'
<?php
$file = __DIR__.'/'.basename(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if ($_SERVER['REQUEST_METHOD'] === 'PUT') { copy('php://input', $file); return true; }
is_file($file) ? readfile($file) : http_response_code(404);
PHP);
    $port = random_int(20000, 40000);
    $this->storage = "http://127.0.0.1:{$port}";
    $this->server = new Process([PHP_BINARY, '-S', "127.0.0.1:{$port}", $this->root.'/router.php']);
    $this->server->start();
    usleep(500_000);
});

afterEach(function (): void {
    if (isset($this->server)) {
        $this->server->stop();
        (new Illuminate\Filesystem\Filesystem())->deleteDirectory($this->root);
    }
});

it('postgresql: gives a database its own user and keeps others out', function (): void {
    liveOk(DatabaseScripts::createDatabase(LIVE_PG, 'shop', 'shop_user', 'Secret123'));
    liveOk(DatabaseScripts::createDatabase(LIVE_PG, 'blog', 'blog_user', 'Secret456'));
    liveOk(DatabaseScripts::createDatabase(LIVE_PG, 'plain', null, null));

    expect(pgSql('shop', "CREATE TABLE items (id serial, name text); INSERT INTO items (name) VALUES ('a')", 'shop_user'))->toBe('')
        ->and(pgSql('shop', 'SELECT name FROM items', 'deploy'))->toBe('a')
        ->and(pgSql('shop', 'SELECT 1', 'blog_user'))->toContain('permission denied')
        ->and(pgSql('plain', 'CREATE TABLE t (id int)', 'deploy'))->toBe('')
        ->and(pgSql('postgres', "SELECT rolpassword LIKE 'SCRAM%' FROM pg_authid WHERE rolname = 'shop_user'"))->toBe('t');

    expect(liveFails(DatabaseScripts::createDatabase(LIVE_PG, 'shop', 'other', 'x')))->toContain('already exists')
        ->and(liveFails(DatabaseScripts::createDatabase(LIVE_PG, 'fresh', 'shop_user', 'x')))->toContain('already exists')
        ->and(pgSql('postgres', "SELECT count(*) FROM pg_database WHERE datname = 'fresh'"))->toBe('0')
        ->and(pgSql('postgres', "SELECT count(*) FROM pg_roles WHERE rolname = 'other'"))->toBe('0');
});

it('postgresql: adds a second user with access to present and future tables', function (): void {
    liveOk(DatabaseScripts::createDatabase(LIVE_PG, 'shop', 'shop_user', 'Secret123'));
    pgSql('shop', 'CREATE TABLE old_items (id serial)', 'shop_user');
    liveOk(DatabaseScripts::createUser(LIVE_PG, 'helper', 'Secret456', 'shop'));
    pgSql('shop', 'CREATE TABLE new_items (id serial)', 'shop_user');
    pgSql('shop', 'CREATE TABLE helper_items (id serial)', 'helper');

    expect(pgSql('shop', 'INSERT INTO old_items DEFAULT VALUES; INSERT INTO new_items DEFAULT VALUES', 'helper'))->toBe('')
        ->and(pgSql('shop', 'INSERT INTO helper_items DEFAULT VALUES', 'shop_user'))->toBe('');
    expect(liveFails(DatabaseScripts::createUser(LIVE_PG, 'nobody', 'x', 'missing')))->toContain('does not exist')
        ->and(pgSql('postgres', "SELECT count(*) FROM pg_roles WHERE rolname = 'nobody'"))->toBe('0');
});

it('postgresql: removes a user but not its data', function (): void {
    liveOk(DatabaseScripts::createDatabase(LIVE_PG, 'shop', 'shop_user', 'Secret123'));
    pgSql('shop', 'CREATE TABLE items (id int); INSERT INTO items VALUES (7)', 'shop_user');

    liveOk(DatabaseScripts::dropUser(LIVE_PG, 'shop_user'));
    liveOk(DatabaseScripts::dropUser(LIVE_PG, 'shop_user'));

    expect(pgSql('postgres', "SELECT count(*) FROM pg_roles WHERE rolname = 'shop_user'"))->toBe('0')
        ->and(pgSql('shop', 'SELECT id FROM items', 'deploy'))->toBe('7');
});

it('postgresql: drops a database that is in use', function (): void {
    pgSql('postgres', 'CREATE DATABASE "My-App$1"');
    $session = new Process(['psql', '-X', '-d', 'My-App$1', '-c', 'SELECT pg_sleep(60)']);
    $session->start();
    usleep(700_000);

    liveOk(DatabaseScripts::dropDatabase(LIVE_PG, 'My-App$1'));

    expect(pgSql('postgres', "SELECT count(*) FROM pg_database WHERE datname LIKE 'My%'"))->toBe('0');
    $session->stop();
});

it('postgresql: restores over a live database and keeps what it replaced', function (): void {
    liveOk(DatabaseScripts::createDatabase(LIVE_PG, 'shop', 'shop_user', 'Secret123'));
    liveOk(DatabaseScripts::createUser(LIVE_PG, 'helper', 'Secret456', 'shop'));
    pgSql('shop', "CREATE TABLE items (id serial, name text); INSERT INTO items (name) VALUES ('original')", 'shop_user');
    pgSql('postgres', "ALTER DATABASE shop SET timezone TO 'Africa/Lagos'");
    pgSql('postgres', 'ALTER DATABASE shop SET search_path TO "$user", public');
    $acl = pgSql('postgres', "SELECT array(SELECT unnest(datacl)::text ORDER BY 1), pg_get_userbyid(datdba) FROM pg_database WHERE datname = 'shop'");
    $backup = liveBackup(LIVE_PG, 'shop', 'shop.dump');
    pgSql('shop', "UPDATE items SET name = 'changed'; CREATE TABLE later (id int)", 'shop_user');

    $session = new Process(['psql', '-X', '-U', 'shop_user', '-d', 'shop', '-c', 'SELECT pg_sleep(60)']);
    $session->start();
    usleep(700_000);
    liveOk(DatabaseScripts::restoreOver(LIVE_PG, 'shop', 'shop_before_20260101000000', $backup['url'], $backup['sum'], $backup['size'], $backup['db']));
    $session->stop();

    expect(pgSql('shop', 'SELECT name FROM items', 'shop_user'))->toBe('original')
        ->and(pgSql('shop', "SELECT to_regclass('later') IS NULL", 'shop_user'))->toBe('t')
        ->and(pgSql('shop', "INSERT INTO items (name) VALUES ('x')", 'helper'))->toBe('')
        ->and(pgSql('shop', 'SELECT count(*) FROM items', 'deploy'))->toBe('2')
        ->and(pgSql('shop_before_20260101000000', 'SELECT name FROM items'))->toBe('changed')
        ->and(pgSql('shop', 'SHOW timezone'))->toBe('Africa/Lagos')
        ->and(pgSql('shop', 'SHOW search_path'))->toBe('"$user", public')
        ->and(pgSql('postgres', "SELECT array(SELECT unnest(datacl)::text ORDER BY 1), pg_get_userbyid(datdba) FROM pg_database WHERE datname = 'shop'"))->toBe($acl)
        ->and(pgSql('postgres', "SELECT count(*) FROM pg_database WHERE datname LIKE '%\\_tmp'"))->toBe('0');
});

it('postgresql: changes nothing when a restore fails', function (): void {
    liveOk(DatabaseScripts::createDatabase(LIVE_PG, 'shop', 'shop_user', 'Secret123'));
    pgSql('shop', 'CREATE TABLE items (id int); INSERT INTO items VALUES (7)', 'shop_user');
    $backup = liveBackup(LIVE_PG, 'shop', 'shop.dump');

    expect(liveFails(DatabaseScripts::restoreOver(LIVE_PG, 'shop', 'shop_before_1', $backup['url'], str_repeat('0', 64), 1, 1)))->toContain('checksum');
    liveFails(DatabaseScripts::restoreOver(LIVE_PG, 'shop', 'shop_before_1', ...liveGarbage(LIVE_PG)));
    // The swap itself fails when the name to keep the old data under is taken.
    pgSql('postgres', 'CREATE DATABASE shop_before_1');
    expect(liveFails(DatabaseScripts::restoreOver(LIVE_PG, 'shop', 'shop_before_1', $backup['url'], $backup['sum'], 1, 1)))->toContain('not changed');
    liveFails(DatabaseScripts::restoreAsNew(LIVE_PG, 'copy', 'copy_user', 'x', ...liveGarbage(LIVE_PG)));

    expect(pgSql('shop', 'SELECT id FROM items', 'shop_user'))->toBe('7')
        ->and(pgSql('postgres', "SELECT string_agg(datname, ',' ORDER BY datname) FROM pg_database WHERE datname NOT LIKE 'template%'"))->toBe('postgres,shop,shop_before_1')
        ->and(pgSql('postgres', "SELECT count(*) FROM pg_roles WHERE rolname = 'copy_user'"))->toBe('0');
});

it('postgresql: restores into a new database, even when the old owner is gone', function (): void {
    liveOk(DatabaseScripts::createDatabase(LIVE_PG, 'shop', 'shop_user', 'Secret123'));
    pgSql('shop', "CREATE EXTENSION IF NOT EXISTS pgcrypto; CREATE TABLE items (id serial, name text); INSERT INTO items (name) VALUES ('original'); CREATE VIEW v AS SELECT name FROM items", 'shop_user');
    $backup = liveBackup(LIVE_PG, 'shop', 'shop.dump');
    liveOk(DatabaseScripts::dropDatabase(LIVE_PG, 'shop'));
    liveOk(DatabaseScripts::dropUser(LIVE_PG, 'shop_user'));
    $file = [$backup['url'], $backup['sum'], $backup['size'], $backup['db']];

    liveOk(DatabaseScripts::restoreAsNew(LIVE_PG, 'copy', 'copy_user', 'Secret789', ...$file));
    liveOk(DatabaseScripts::restoreAsNew(LIVE_PG, 'copy2', null, null, ...$file));

    expect(pgSql('copy', 'ALTER TABLE items ADD extra int; SELECT name FROM v', 'copy_user'))->toBe('original')
        ->and(pgSql('copy', 'SELECT name FROM items', 'deploy'))->toBe('original')
        ->and(pgSql('copy2', 'SELECT name FROM items', 'deploy'))->toBe('original');
});

it('mysql: gives a database its own user and keeps others out', function (): void {
    liveOk(DatabaseScripts::createDatabase(LIVE_MY, 'my_app', 'my_user', 'Secret123'));
    liveOk(DatabaseScripts::createDatabase(LIVE_MY, 'my1app', null, null));
    liveOk(DatabaseScripts::createUser(LIVE_MY, 'helper', 'Secret456', 'my_app'));

    expect(mySql('my_app', 'CREATE TABLE items (id int); INSERT INTO items VALUES (7)', 'my_user', 'Secret123'))->toBe('')
        ->and(mySql('my_app', 'SELECT id FROM items', 'helper', 'Secret456'))->toBe('7')
        ->and(mySql('my1app', 'SELECT 1', 'my_user', 'Secret123'))->toContain('Access denied')
        ->and(mySql('my_app', 'SELECT 1', 'my_user', 'wrong'))->toContain('Access denied');

    expect(liveFails(DatabaseScripts::createDatabase(LIVE_MY, 'fresh', 'my_user', 'x')))->not->toBe('')
        ->and(mySql('mysql', "SHOW DATABASES LIKE 'fresh'"))->toBe('')
        ->and(liveFails(DatabaseScripts::createUser(LIVE_MY, 'nobody', 'x', 'missing')))->toContain('does not exist');

    liveOk(DatabaseScripts::dropUser(LIVE_MY, 'my_user'));
    expect(mySql('my_app', 'SELECT 1', 'my_user', 'Secret123'))->toStartWith('ERROR')
        ->and(mySql('my_app', 'SELECT id FROM items'))->toBe('7');

    liveOk(DatabaseScripts::dropDatabase(LIVE_MY, 'my_app'));
    expect(mySql('mysql', "SELECT schema_name FROM information_schema.schemata WHERE schema_name = 'my_app'"))->toBe('');
});

it('mysql: restores over a database and keeps what it replaced', function (): void {
    liveOk(DatabaseScripts::createDatabase(LIVE_MY, 'my-app$1', null, null));
    liveOk(DatabaseScripts::createUser(LIVE_MY, 'my_user', 'Secret123', 'my-app$1'));
    mySql('my-app$1', "CREATE TABLE items (id int, name varchar(20)); INSERT INTO items VALUES (1, 'original'); CREATE VIEW v AS SELECT name FROM items; CREATE TRIGGER t BEFORE INSERT ON items FOR EACH ROW SET NEW.id = NEW.id + 100; CREATE PROCEDURE p() SELECT 5");
    $backup = liveBackup(LIVE_MY, 'my-app$1', 'my.sql.gz');
    mySql('my-app$1', "UPDATE items SET name = 'changed'; CREATE TABLE later (id int)");

    liveOk(DatabaseScripts::restoreOver(LIVE_MY, 'my-app$1', 'my-app$1_before_1', $backup['url'], $backup['sum'], $backup['size'], $backup['db']));

    expect(mySql('my-app$1', 'SELECT name FROM v', 'my_user', 'Secret123'))->toBe('original')
        ->and(mySql('my-app$1', "INSERT INTO items VALUES (1, 'n'); SELECT max(id) FROM items; CALL p()", 'my_user', 'Secret123'))->toBe("101\n5")
        ->and(mySql('my-app$1', "SHOW TABLES LIKE 'later'"))->toBe('')
        ->and(mySql('my-app$1_before_1', 'SELECT name FROM v'))->toBe('changed');
});

it('mysql: puts the data back when an import fails half way', function (): void {
    liveOk(DatabaseScripts::createDatabase(LIVE_MY, 'my_app', null, null));
    mySql('my_app', 'CREATE TABLE items (id int); INSERT INTO items VALUES (7)');

    expect(liveFails(DatabaseScripts::restoreOver(LIVE_MY, 'my_app', 'my_app_before_1', ...liveGarbage(LIVE_MY))))->toContain('put back')
        ->and(mySql('my_app', 'SELECT id FROM items'))->toBe('7')
        ->and(mySql('my_app', 'SHOW TABLES'))->toBe('items')
        ->and(mySql('my_app_before_1', 'SELECT id FROM items'))->toBe('7');

    liveFails(DatabaseScripts::restoreAsNew(LIVE_MY, 'copy', 'copy_user', 'x', ...liveGarbage(LIVE_MY)));
    expect(mySql('mysql', "SHOW DATABASES LIKE 'copy'"))->toBe('')
        ->and(mySql('mysql', "SELECT count(*) FROM user WHERE user = 'copy_user'"))->toBe('0');
});

it('mysql: restores into a new database with its own user', function (): void {
    liveOk(DatabaseScripts::createDatabase(LIVE_MY, 'my_app', null, null));
    mySql('my_app', 'CREATE TABLE items (id int); INSERT INTO items VALUES (7)');
    $backup = liveBackup(LIVE_MY, 'my_app', 'my.sql.gz');

    liveOk(DatabaseScripts::restoreAsNew(LIVE_MY, 'copy', 'copy_user', 'Secret789', $backup['url'], $backup['sum'], $backup['size'], $backup['db']));

    expect(mySql('copy', 'SELECT id FROM items', 'copy_user', 'Secret789'))->toBe('7');
});

it('explains why a backup could not be made', function (DatabaseEngine $engine): void {
    liveOk(DatabaseScripts::createDatabase($engine, 'shop', null, null));

    expect(liveFails(DatabaseScripts::backup($engine, 'missing', $this->storage.'/x')))->toContain('does not exist')
        ->and(liveFails(DatabaseScripts::backup($engine, 'shop', $this->storage.'/x', 10)))->toContain('not supported yet')
        ->and(liveFails(DatabaseScripts::backup($engine, 'shop', 'http://127.0.0.1:1/x')))->toContain('curl')
        ->and(liveFails(DatabaseScripts::restoreAsNew($engine, 'big', null, null, $this->storage.'/x', 'a', PHP_INT_MAX - 10, 1)))->toContain('Not enough free disk space')
        ->and(glob('/var/tmp/helix-db.*'))->toBe([]);
})->with([LIVE_PG, LIVE_MY]);
