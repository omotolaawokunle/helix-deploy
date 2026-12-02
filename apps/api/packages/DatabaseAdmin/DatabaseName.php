<?php

declare(strict_types=1);

namespace App\Packages\DatabaseAdmin;

final class DatabaseName
{
    private const SYSTEM_DATABASES = [
        'postgres', 'template0', 'template1',
        'mysql', 'sys', 'information_schema', 'performance_schema',
    ];

    private const SYSTEM_USERS = ['deploy', 'postgres', 'root', 'mysql', 'debian-sys-maint', 'public', 'none'];

    /**
     * Names we create: lower case, so they work unquoted in both engines.
     */
    public static function isNewDatabase(string $name): bool
    {
        return preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $name) === 1
            && ! str_starts_with($name, 'pg_')
            && ! in_array($name, self::SYSTEM_DATABASES, true);
    }

    /**
     * Names that may already exist on an adopted server.
     */
    public static function isExistingDatabase(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9_][A-Za-z0-9_$-]{0,63}$/D', $name) === 1
            && ! in_array(strtolower($name), self::SYSTEM_DATABASES, true);
    }

    /**
     * 32 characters is MySQL's limit.
     */
    public static function isNewUser(string $name): bool
    {
        return preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $name) === 1
            && ! str_starts_with($name, 'pg_')
            && ! in_array($name, self::SYSTEM_USERS, true);
    }
}
