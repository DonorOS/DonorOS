<?php

declare(strict_types=1);

namespace App\Services\Mcp;

/**
 * Leaves in a request's arguments only what is safe to keep in the audit
 * log (RFC 003, section 3).
 *
 * Each tool, prompt, and resource names the arguments it keeps as they were
 * given: ids, amounts, dates, limits, and fixed choices. Every other value
 * is replaced by a marker of its type and size, so that a search term, a
 * name, an email address, a note, or pasted check details never reach the
 * log.
 */
final class McpArgumentRedactor
{
    /**
     * The longest kept value. A longer one is cut.
     */
    public const int KEPT_LENGTH = 100;

    /**
     * @param  array<array-key, mixed>  $arguments
     * @param  list<string>  $kept
     * @return array<string, mixed>
     */
    public function redact(array $arguments, array $kept): array
    {
        $redacted = [];

        foreach ($arguments as $key => $value) {
            $key = (string) $key;

            $redacted[$key] = in_array($key, $kept, true) && $this->isPlain($value)
                ? $this->keep($value)
                : $this->marker($value);
        }

        ksort($redacted);

        return $redacted;
    }

    private function isPlain(mixed $value): bool
    {
        if (is_array($value)) {
            return array_is_list($value) && count($value) <= 20 && array_all($value, fn (mixed $item): bool => is_scalar($item));
        }

        return is_scalar($value) || $value === null;
    }

    private function keep(mixed $value): mixed
    {
        if (is_string($value)) {
            return mb_substr($value, 0, self::KEPT_LENGTH);
        }

        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => is_string($item) ? mb_substr($item, 0, self::KEPT_LENGTH) : $item, $value);
        }

        return $value;
    }

    private function marker(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_string($value) => '[text, '.mb_strlen($value).' '.(mb_strlen($value) === 1 ? 'character' : 'characters').']',
            is_bool($value) => '[yes or no]',
            is_int($value), is_float($value) => '[number]',
            is_array($value) && array_is_list($value) => '[list, '.count($value).' '.(count($value) === 1 ? 'item' : 'items').']',
            is_array($value) => '[object, '.count($value).' '.(count($value) === 1 ? 'field' : 'fields').']',
            default => '[value]',
        };
    }
}
