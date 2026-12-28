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
 *
 * The arguments are read before they are checked, so a model may have put
 * a name where an id belongs. Text is therefore kept only when it has the
 * shape of what is meant to be kept: a number, a date, or a fixed choice
 * such as `posted` or `first-time-donors`. Anything else is a marker.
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

    /**
     * A number, a date with or without a time, or a fixed choice.
     */
    private const string KEPT_TEXT = '/^(-?\d{1,18}(\.\d{1,4})?|\d{4}-\d{2}-\d{2}([T ][0-9:.+Z-]{1,20})?|[a-z][a-z0-9_-]{0,39})$/D';

    private function isPlain(mixed $value): bool
    {
        if (is_array($value)) {
            return array_is_list($value) && count($value) <= 20 && array_all($value, fn (mixed $item): bool => $this->isPlainValue($item));
        }

        return $this->isPlainValue($value);
    }

    private function isPlainValue(mixed $value): bool
    {
        return match (true) {
            is_string($value) => preg_match(self::KEPT_TEXT, $value) === 1,
            default => is_scalar($value) || $value === null,
        };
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
