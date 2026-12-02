<?php

declare(strict_types=1);

namespace App\Packages\DatabaseAdmin;

use App\Packages\DatabaseBrowser\Enums\DatabaseEngine;
use InvalidArgumentException;

/**
 * Bash for administering databases on a server. Everything runs as the engine's local
 * superuser through sudo, because the deploy role may not create users, and an adopted
 * server may have no deploy role at all.
 *
 * Callers validate names with DatabaseName; they are quoted here regardless.
 */
final class DatabaseScripts
{
    /** One presigned PUT cannot be larger than this on S3. */
    public const MAX_UPLOAD_BYTES = 5_368_709_120;

    private const PRELUDE = <<<'BASH'
set -euo pipefail
umask 077
cd /
export LC_ALL=C
trap 'exit 143' TERM
fail() { echo "$1" >&2; exit 1; }
pg() { sudo -n -u postgres psql -X -q -At -v ON_ERROR_STOP=1 "$@"; }
my() { sudo -n -H mysql -N -B "$@"; }
need_space() {
  local free
  free=$(df -Pk "$1" | awk 'NR==2 {printf "%.0f", $4 * 1024}')
  awk -v f="$free" -v n="$2" 'BEGIN { exit !(f > n) }' || fail "Not enough free disk space in $1: $2 bytes needed, $free available."
}
dump_flags() {
  local help
  help=$(mysqldump --help 2>/dev/null || true)
  flags="--single-transaction --quick --routines --triggers --no-tablespaces"
  case "$help" in *set-gtid-purged*) flags="$flags --set-gtid-purged=OFF" ;; esac
}

BASH;

    public static function createDatabase(DatabaseEngine $engine, string $database, ?string $username, ?string $password): string
    {
        return self::wrap(match ($engine) {
            DatabaseEngine::POSTGRESQL => self::postgresqlCreate($database, $username, $password, 'template1'),
            DatabaseEngine::MYSQL => self::mysqlCreate($database, $username, $password),
        });
    }

    public static function dropDatabase(DatabaseEngine $engine, string $database): string
    {
        $vars = self::vars(['db' => $database]);

        return self::wrap($vars.match ($engine) {
            DatabaseEngine::POSTGRESQL => <<<'BASH'
pg -v db="$db" <<'SQL'
ALTER DATABASE :"db" ALLOW_CONNECTIONS false;
SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = :'db' AND pid <> pg_backend_pid();
SQL
if ! pg -v db="$db" <<< 'DROP DATABASE :"db";'; then
  pg -v db="$db" <<< 'ALTER DATABASE :"db" ALLOW_CONNECTIONS true;'
  exit 1
fi
BASH,
            DatabaseEngine::MYSQL => 'my <<< "DROP DATABASE \`$db\`;"',
        });
    }

    public static function createUser(DatabaseEngine $engine, string $username, string $password, string $database): string
    {
        $vars = self::vars(['db' => $database, 'usr' => $username, 'pw' => $password]);

        return self::wrap($vars.match ($engine) {
            DatabaseEngine::POSTGRESQL => <<<'BASH'
owner=$(pg -v db="$db" <<< "SELECT pg_get_userbyid(datdba) FROM pg_database WHERE datname = :'db';")
[ -n "$owner" ] || fail "Database $db does not exist."
pg -v usr="$usr" -v pw="$pw" <<< "CREATE ROLE :\"usr\" LOGIN PASSWORD :'pw';"
if ! pg -1 -f - -d "$db" -v db="$db" -v usr="$usr" -v owner="$owner" <<'SQL'
GRANT CONNECT, TEMPORARY, CREATE ON DATABASE :"db" TO :"usr";
GRANT USAGE, CREATE ON SCHEMA public TO :"usr";
GRANT ALL ON ALL TABLES IN SCHEMA public TO :"usr";
GRANT ALL ON ALL SEQUENCES IN SCHEMA public TO :"usr";
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" IN SCHEMA public GRANT ALL ON TABLES TO :"usr";
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" IN SCHEMA public GRANT ALL ON SEQUENCES TO :"usr";
ALTER DEFAULT PRIVILEGES FOR ROLE :"usr" IN SCHEMA public GRANT ALL ON TABLES TO :"owner";
ALTER DEFAULT PRIVILEGES FOR ROLE :"usr" IN SCHEMA public GRANT ALL ON SEQUENCES TO :"owner";
SQL
then
  pg -v usr="$usr" <<< 'DROP ROLE :"usr";'
  exit 1
fi
BASH,
            DatabaseEngine::MYSQL => <<<'BASH'
[ -n "$(my <<< "SELECT 1 FROM information_schema.schemata WHERE schema_name = '$db';")" ] || fail "Database $db does not exist."

BASH.self::mysqlUser($database),
        });
    }

    public static function dropUser(DatabaseEngine $engine, string $username): string
    {
        $vars = self::vars(['usr' => $username]);

        return self::wrap($vars.match ($engine) {
            // What the user owns goes to the deploy role, so the data outlives the login.
            DatabaseEngine::POSTGRESQL => <<<'BASH'
exists=$(pg -v usr="$usr" <<< "SELECT 1 FROM pg_roles WHERE rolname = :'usr';")
[ -n "$exists" ] || exit 0
heir=$(pg <<< "SELECT coalesce((SELECT rolname FROM pg_roles WHERE rolname = 'deploy'), 'postgres');")
pg <<< "SELECT datname FROM pg_database WHERE datallowconn AND datname <> 'template1';" | while IFS= read -r d; do
  pg -1 -f - -d "$d" -v usr="$usr" -v heir="$heir" <<'SQL'
REASSIGN OWNED BY :"usr" TO :"heir";
DROP OWNED BY :"usr";
SQL
done
pg -v usr="$usr" <<< 'DROP ROLE :"usr";'
BASH,
            DatabaseEngine::MYSQL => <<<'BASH'
my <<< "DROP USER IF EXISTS '$usr'@'localhost', '$usr'@'127.0.0.1';"
BASH,
        });
    }

    /**
     * Ends with a line "HELIX_BACKUP <dump bytes> <sha256> <database bytes>".
     */
    public static function backup(DatabaseEngine $engine, string $database, string $uploadUrl, int $maxBytes = self::MAX_UPLOAD_BYTES): string
    {
        $vars = self::vars(['db' => $database, 'url' => $uploadUrl, 'max' => (string) $maxBytes]);

        return self::wrap($vars.self::workDirectory().match ($engine) {
            DatabaseEngine::POSTGRESQL => <<<'BASH'
dbsize=$(pg -v db="$db" <<< "SELECT pg_database_size(oid) FROM pg_database WHERE datname = :'db';")
[ -n "$dbsize" ] || fail "Database $db does not exist."
need_space "$dir" "$dbsize"
sudo -n -u postgres pg_dump -Fc -d "$db" > "$dir/dump"
BASH,
            DatabaseEngine::MYSQL => <<<'BASH'
[ -n "$(my <<< "SELECT 1 FROM information_schema.schemata WHERE schema_name = '$db';")" ] || fail "Database $db does not exist."
dbsize=$(my <<< "SELECT CAST(coalesce(sum(data_length + index_length), 0) AS UNSIGNED) FROM information_schema.tables WHERE table_schema = '$db';")
need_space "$dir" "$dbsize"
dump_flags
sudo -n -H mysqldump $flags --events "$db" | gzip > "$dir/dump"
BASH,
        }.<<<'BASH'

size=$(wc -c < "$dir/dump" | tr -d ' ')
[ "$size" -le "$max" ] || fail "The backup is $size bytes. Backups larger than $max bytes are not supported yet."
sum=$(sha256sum < "$dir/dump" | cut -d ' ' -f 1)
curl -fsS --retry 3 -o /dev/null -T "$dir/dump" "$url"
echo "HELIX_BACKUP $size $sum $dbsize"
BASH);
    }

    /**
     * Restores into a database that does not exist yet.
     */
    public static function restoreAsNew(
        DatabaseEngine $engine,
        string $database,
        ?string $username,
        ?string $password,
        string $downloadUrl,
        string $sha256,
        int $dumpBytes,
        int $databaseBytes,
    ): string {
        // The database was created by this script, so on failure it is safe to remove.
        return self::wrap(
            self::download($downloadUrl, $sha256, $dumpBytes + $databaseBytes)
            .match ($engine) {
                DatabaseEngine::POSTGRESQL => self::postgresqlCreate($database, $username, $password, 'template0').<<<'BASH'

if ! sudo -n -u postgres pg_restore --exit-on-error --no-owner --no-privileges --role="$owner" -d "$db" < "$dir/dump"; then
  pg -v db="$db" <<< 'DROP DATABASE :"db";'
  [ -z "$usr" ] || pg -v usr="$usr" <<< 'DROP ROLE :"usr";'
  exit 1
fi
pg -d "$db" <<< 'ANALYZE;'
BASH,
                DatabaseEngine::MYSQL => self::mysqlCreate($database, $username, $password).<<<'BASH'

if ! gunzip -c "$dir/dump" | sudo -n -H mysql "$db"; then
  my <<< "DROP DATABASE \`$db\`;"
  [ -z "$usr" ] || my <<< "DROP USER IF EXISTS '$usr'@'localhost', '$usr'@'127.0.0.1';"
  exit 1
fi
BASH,
            },
        );
    }

    /**
     * Replaces an existing database and keeps its current contents as $keepAs.
     */
    public static function restoreOver(
        DatabaseEngine $engine,
        string $database,
        string $keepAs,
        string $downloadUrl,
        string $sha256,
        int $dumpBytes,
        int $databaseBytes,
    ): string {
        $vars = self::vars([
            'db' => $database,
            'keep' => $keepAs,
            'tmp' => substr($keepAs, 0, 55).'_tmp',
        ]);

        return self::wrap($vars.self::download($downloadUrl, $sha256, $dumpBytes + $databaseBytes).match ($engine) {
            // Restored beside the live database and swapped in by renaming, so a failed
            // restore changes nothing and the site is only interrupted for the rename.
            DatabaseEngine::POSTGRESQL => <<<'BASH'
create=$(pg -v db="$db" -v tmp="$tmp" <<'SQL'
SELECT format('CREATE DATABASE %I TEMPLATE template0 OWNER %I ENCODING %L LC_COLLATE %L LC_CTYPE %L',
  :'tmp', pg_get_userbyid(datdba), pg_encoding_to_char(encoding), datcollate, datctype)
FROM pg_database WHERE datname = :'db';
SQL
)
[ -n "$create" ] || fail "Database $db does not exist."
pg <<< "$create;"
swapped=
closed=
cleanup() {
  if [ -z "$swapped" ]; then
    [ -z "$closed" ] || pg -v db="$db" <<< 'ALTER DATABASE :"db" ALLOW_CONNECTIONS true;' || true
    pg -v tmp="$tmp" <<< 'DROP DATABASE IF EXISTS :"tmp";' || true
  fi
  rm -rf "$dir"
}
trap cleanup EXIT
sudo -n -u postgres pg_restore --exit-on-error -d "$tmp" < "$dir/dump"
pg -d "$tmp" <<< 'ANALYZE;'
pg -v db="$db" -v tmp="$tmp" <<'SQL' | pg -1 -f -
SELECT format('REVOKE ALL ON DATABASE %I FROM PUBLIC;', :'tmp') FROM pg_database WHERE datname = :'db' AND datacl IS NOT NULL;
SELECT format('GRANT %s ON DATABASE %I TO %s;', a.privilege_type, :'tmp',
  CASE WHEN a.grantee = 0 THEN 'PUBLIC' ELSE quote_ident(pg_get_userbyid(a.grantee)) END)
FROM pg_database d, aclexplode(d.datacl) a WHERE d.datname = :'db';
SELECT CASE WHEN split_part(c, '=', 1) IN ('search_path', 'session_preload_libraries', 'local_preload_libraries', 'temp_tablespaces')
  THEN format('ALTER DATABASE %I SET %I TO %s;', :'tmp', split_part(c, '=', 1), substr(c, strpos(c, '=') + 1))
  ELSE format('ALTER DATABASE %I SET %I TO %L;', :'tmp', split_part(c, '=', 1), substr(c, strpos(c, '=') + 1)) END
FROM pg_database d JOIN pg_db_role_setting s ON s.setdatabase = d.oid AND s.setrole = 0, unnest(s.setconfig) c
WHERE d.datname = :'db';
SQL
closed=1
pg -v db="$db" <<'SQL'
ALTER DATABASE :"db" ALLOW_CONNECTIONS false;
SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = :'db' AND pid <> pg_backend_pid();
SQL
if pg -1 -f - -v db="$db" -v tmp="$tmp" -v keep="$keep" <<'SQL'
ALTER DATABASE :"db" RENAME TO :"keep";
ALTER DATABASE :"tmp" RENAME TO :"db";
SQL
then
  swapped=1
  pg -v keep="$keep" <<< 'ALTER DATABASE :"keep" ALLOW_CONNECTIONS true;'
else
  fail "The restored data could not be swapped in. $db was not changed."
fi
BASH,
            // MySQL cannot rename a database, so the current one is copied first and
            // copied back if the import fails.
            DatabaseEngine::MYSQL => <<<'BASH'
charset=$(my <<< "SELECT concat('CHARACTER SET ', default_character_set_name, ' COLLATE ', default_collation_name) FROM information_schema.schemata WHERE schema_name = '$db';")
[ -n "$charset" ] || fail "Database $db does not exist."
dbsize=$(my <<< "SELECT CAST(coalesce(sum(data_length + index_length), 0) AS UNSIGNED) FROM information_schema.tables WHERE table_schema = '$db';")
need_space /var/lib "$dbsize"
dump_flags
my <<< "CREATE DATABASE \`$keep\` $charset;"
if ! sudo -n -H mysqldump $flags "$db" | sudo -n -H mysql "$keep"; then
  my <<< "DROP DATABASE \`$keep\`;"
  fail "The current data could not be copied, so nothing was restored. $db was not changed."
fi
my <<< "DROP DATABASE \`$db\`; CREATE DATABASE \`$db\` $charset;"
if ! gunzip -c "$dir/dump" | sudo -n -H mysql "$db"; then
  my <<< "DROP DATABASE \`$db\`; CREATE DATABASE \`$db\` $charset;"
  sudo -n -H mysqldump $flags "$keep" | sudo -n -H mysql "$db" || fail "The restore failed and $db could not be put back. Its data is in $keep."
  fail "The restore failed. The previous data was put back in $db (without scheduled events), and a copy is in $keep."
fi
BASH,
        });
    }

    private static function postgresqlCreate(string $database, ?string $username, ?string $password, string $template): string
    {
        return self::vars([
            'db' => $database,
            'usr' => (string) $username,
            'pw' => (string) $password,
            'tpl' => $template,
        ]).<<<'BASH'
[ -z "$(pg -v db="$db" <<< "SELECT 1 FROM pg_database WHERE datname = :'db';")" ] || fail "Database $db already exists."
deploy=$(pg <<< "SELECT rolname FROM pg_roles WHERE rolname = 'deploy';")
owner=${usr:-${deploy:-postgres}}
[ -z "$usr" ] || pg -v usr="$usr" -v pw="$pw" <<< "CREATE ROLE :\"usr\" LOGIN PASSWORD :'pw';"
if ! pg -v db="$db" -v owner="$owner" -v tpl="$tpl" <<< 'CREATE DATABASE :"db" OWNER :"owner" TEMPLATE :"tpl";'; then
  [ -z "$usr" ] || pg -v usr="$usr" <<< 'DROP ROLE :"usr";'
  exit 1
fi
pg -v db="$db" <<< 'REVOKE ALL ON DATABASE :"db" FROM PUBLIC;'
pg -d "$db" -v owner="$owner" <<< 'GRANT USAGE, CREATE ON SCHEMA public TO :"owner";'
if [ -n "$deploy" ]; then
  pg -d "$db" -v db="$db" -v owner="$owner" <<'SQL'
GRANT CONNECT, TEMPORARY, CREATE ON DATABASE :"db" TO deploy;
GRANT USAGE, CREATE ON SCHEMA public TO deploy;
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" IN SCHEMA public GRANT ALL ON TABLES TO deploy;
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" IN SCHEMA public GRANT ALL ON SEQUENCES TO deploy;
SQL
fi
BASH;
    }

    private static function mysqlCreate(string $database, ?string $username, ?string $password): string
    {
        $script = self::vars([
            'db' => $database,
            'usr' => (string) $username,
            'pw' => (string) $password,
        ]).<<<'BASH'
my <<< "CREATE DATABASE \`$db\` CHARACTER SET utf8mb4;"

BASH;

        return $username === null ? $script : $script.<<<'BASH'
grant_user() {

BASH.self::mysqlUser($database).<<<'BASH'

}
if ! grant_user; then
  my <<< "DROP DATABASE \`$db\`;"
  exit 1
fi
BASH;
    }

    /**
     * An underscore in a GRANT's database name is a wildcard unless escaped: my_app would
     * also open up my1app.
     */
    private static function mysqlUser(string $database): string
    {
        return 'pattern='.escapeshellarg(str_replace('_', '\\_', $database))."\n".<<<'BASH'
my <<SQL
CREATE USER '$usr'@'localhost' IDENTIFIED BY '$pw', '$usr'@'127.0.0.1' IDENTIFIED BY '$pw';
GRANT ALL PRIVILEGES ON \`$pattern\`.* TO '$usr'@'localhost', '$usr'@'127.0.0.1';
SQL
BASH;
    }

    private static function download(string $url, string $sha256, int $bytesNeeded): string
    {
        return self::vars(['url' => $url, 'sum' => $sha256, 'needed' => (string) $bytesNeeded])
            .self::workDirectory().<<<'BASH'
need_space "$dir" "$needed"
curl -fsS --retry 3 -o "$dir/dump" "$url"
[ "$(sha256sum < "$dir/dump" | cut -d ' ' -f 1)" = "$sum" ] || fail "The downloaded backup is damaged: its checksum does not match. Nothing was changed."

BASH;
    }

    private static function workDirectory(): string
    {
        return <<<'BASH'
dir=$(mktemp -d /var/tmp/helix-db.XXXXXXXX)
trap 'rm -rf "$dir"' EXIT

BASH;
    }

    /**
     * @param array<string, string> $values
     */
    private static function vars(array $values): string
    {
        $lines = '';

        foreach ($values as $name => $value) {
            if (preg_match('/[\x00-\x1F\'"\\\\`]/', $value) === 1) {
                throw new InvalidArgumentException("Unsafe value for {$name}.");
            }

            $lines .= $name.'='.escapeshellarg($value)."\n";
        }

        return $lines;
    }

    private static function wrap(string $script): string
    {
        return 'bash -c '.escapeshellarg(self::PRELUDE.$script);
    }
}
