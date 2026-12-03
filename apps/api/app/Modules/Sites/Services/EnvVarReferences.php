<?php

declare(strict_types=1);

namespace App\Modules\Sites\Services;

/**
 * Fills in ${NAME} with the value of another variable of the same site, as in
 * MAIL_FROM_NAME="${APP_NAME}".
 *
 * This is done before the file is written, because not every reader of the file does it: Laravel
 * does, systemd and the PM2 config do not.
 */
final class EnvVarReferences
{
    private const int MAX_LENGTH = 65535;

    private const int MAX_REPLACEMENTS = 1000;

    private int $replacements = 0;

    /**
     * @var array<string, array{value: string, literal: bool}|null>
     */
    private array $found = [];

    /**
     * A variable is literal when ${NAME} in its value must not be filled in.
     *
     * @param  \Closure(string): (array{value: string, literal: bool}|null)  $find
     */
    public function __construct(private readonly \Closure $find) {}

    /**
     * A name that the site does not have stays as it is, and so does one that refers to itself.
     * A value that grows too large is left as it was written.
     */
    public function expand(string $name, string $value): string
    {
        $this->replacements = 0;
        $expanded = $this->replace($value, [$name]);

        return $this->replacements > self::MAX_REPLACEMENTS || strlen($expanded) > self::MAX_LENGTH
            ? $value
            : $expanded;
    }

    /**
     * @param  list<string>  $path  The variables that led here
     */
    private function replace(string $value, array $path): string
    {
        return preg_replace_callback(
            '/\$\{([A-Z][A-Z0-9_]*)\}/',
            function (array $match) use ($path): string {
                $name = $match[1];

                if (in_array($name, $path, true) || ++$this->replacements > self::MAX_REPLACEMENTS) {
                    return $match[0];
                }

                if (! array_key_exists($name, $this->found)) {
                    $this->found[$name] = ($this->find)($name);
                }

                $variable = $this->found[$name];

                return match (true) {
                    $variable === null => $match[0],
                    $variable['literal'] => $variable['value'],
                    default => $this->replace($variable['value'], [...$path, $name]),
                };
            },
            $value,
        ) ?? $value;
    }
}
