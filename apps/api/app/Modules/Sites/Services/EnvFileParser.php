<?php

declare(strict_types=1);

namespace App\Modules\Sites\Services;

/**
 * Reads a .env file by the same rules as parseEnvText in the frontend: a # after a space starts
 * a comment, text in single quotes is taken as it is, and text in double quotes can have escapes
 * such as \n. Text in quotes can go over more than one line.
 *
 * ${NAME} is not filled in here. EnvVarReferences does that when the file is written.
 */
final class EnvFileParser
{
    private const string VALID_KEY_PATTERN = '/^[A-Z][A-Z0-9_]*$/D';

    private const array DOUBLE_QUOTE_ESCAPES = [
        'n' => "\n",
        'r' => "\r",
        't' => "\t",
        '"' => '"',
        '\\' => '\\',
        '$' => '$',
    ];

    /**
     * A skipped key can exist in Helix. Its value on the server is not known, but it is not gone.
     *
     * @return array{
     *     entries: array<string, string>,
     *     skipped: list<array{key: string, reason: string}>
     * }
     */
    public function parse(string $content): array
    {
        $entries = [];
        $skipped = [];
        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];

        for ($index = 0; $index < count($lines); $index++) {
            $line = trim($lines[$index]);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $assignment = (string) preg_replace('/^export\s+/', '', $line);
            $separator = strpos($assignment, '=');

            if ($separator === false || $separator === 0) {
                continue;
            }

            $key = trim(substr($assignment, 0, $separator));
            $value = ltrim(substr($assignment, $separator + 1));
            $quote = $value[0] ?? '';
            $reason = null;

            if ($quote === '"' || $quote === "'") {
                // The trimmed line may have lost spaces that are inside the quotes.
                $raw = $lines[$index];
                $start = strpos($raw, $quote, (int) strpos($raw, '=')) + 1;
                $quoted = $this->readQuoted($lines, $index, $start, $quote);

                if ($quoted === null) {
                    $reason = 'The quote is never closed';
                } elseif (preg_match('/^\s*$|^\s+#/', $quoted['after']) !== 1) {
                    $reason = 'There is text after the closing quote';
                } else {
                    $value = $quoted['value'];
                    $index = $quoted['line'];
                }
            } else {
                $value = rtrim((string) preg_replace('/(^|\s+)#.*$/', '', $value));
            }

            if (preg_match(self::VALID_KEY_PATTERN, $key) !== 1) {
                $reason = 'Key must match ^[A-Z][A-Z0-9_]*$';
            }

            if ($reason !== null) {
                $skipped[] = ['key' => $key, 'reason' => $reason];

                continue;
            }

            $entries[$key] = $value;
        }

        return [
            'entries' => $entries,
            'skipped' => array_values(array_filter(
                $skipped,
                static fn (array $item): bool => ! array_key_exists($item['key'], $entries),
            )),
        ];
    }

    /**
     * Reads up to the closing quote, which can be on a later line.
     *
     * @param  list<string>  $lines
     * @return array{value: string, line: int, after: string}|null
     */
    private function readQuoted(array $lines, int $index, int $start, string $quote): ?array
    {
        $value = '';

        for ($line = $index; $line < count($lines); $line++) {
            $text = $lines[$line];
            $length = strlen($text);

            for ($position = $line === $index ? $start : 0; $position < $length; $position++) {
                $character = $text[$position];

                if ($character === $quote) {
                    return ['value' => $value, 'line' => $line, 'after' => substr($text, $position + 1)];
                }

                $escaped = $quote === '"' && $character === '\\'
                    ? self::DOUBLE_QUOTE_ESCAPES[$text[$position + 1] ?? ''] ?? null
                    : null;

                if ($escaped !== null) {
                    $character = $escaped;
                    $position++;
                }

                $value .= $character;
            }

            $value .= "\n";
        }

        return null;
    }
}
