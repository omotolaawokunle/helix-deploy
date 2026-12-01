<?php

declare(strict_types=1);

namespace App\Packages\Execution\Support;

/**
 * Strips credentials embedded in URLs (https://user:token@host/...) from text that is
 * shown to users or stored, such as deployment logs and failure reasons. Clones use a
 * token-bearing URL, and git echoes the URL back when a clone fails.
 */
final class CredentialRedactor
{
    private const URL_USERINFO = '#\b((?:https?|ssh|git)://)[^\s/@:]+(?::[^\s/@]*)?@#i';

    public static function redact(string $text): string
    {
        return (string) preg_replace(self::URL_USERINFO, '$1***@', $text);
    }

    /**
     * The URL with any user/token removed, for storing as a git remote.
     */
    public static function stripCredentials(string $url): string
    {
        return (string) preg_replace(self::URL_USERINFO, '$1', $url);
    }
}
