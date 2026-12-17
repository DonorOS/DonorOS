<?php

declare(strict_types=1);

namespace DonorOS\Bloomerang\Mapping;

/**
 * One record as Bloomerang gave it, read a value at a time. Every value comes
 * out as text, so that nothing but text reaches a row: a number was read as
 * the exact text it was written as, and a value of any other kind is blank.
 */
final readonly class Record
{
    /**
     * @param  array<mixed>  $values
     */
    public function __construct(private array $values) {}

    /**
     * A value as text, without the space around it. Blank when it is
     * missing, null, or not a value.
     */
    public function text(string $key): string
    {
        $value = $this->values[$key] ?? null;

        return is_string($value) ? trim($value) : '';
    }

    /**
     * An identifier: a whole number, as its digits. Blank when it is not one.
     */
    public function id(string $key): string
    {
        $value = $this->text($key);

        return ctype_digit($value) ? $value : '';
    }

    /**
     * A yes or no, or null when the record does not say.
     */
    public function flag(string $key): ?bool
    {
        $value = $this->values[$key] ?? null;

        return is_bool($value) ? $value : null;
    }

    /**
     * The date part of a date or a moment, as 2024-03-15. Blank when it is
     * not one: a moment is read as the date Bloomerang gave it, never moved
     * into another time zone.
     */
    public function date(string $key): string
    {
        return preg_match('/^(\d{4}-\d{2}-\d{2})(?:$|T)/', $this->text($key), $match) === 1 ? $match[1] : '';
    }

    /**
     * A list of identifiers, as their digits. Anything else in it is passed over.
     *
     * @return list<string>
     */
    public function ids(string $key): array
    {
        return array_values(array_filter(array_map(
            fn (mixed $value): string => is_string($value) && ctype_digit(trim($value)) ? trim($value) : '',
            $this->list($key),
        ), fn (string $id): bool => $id !== ''));
    }

    /**
     * A list of words, such as a constituent's communication restrictions.
     *
     * @return list<string>
     */
    public function words(string $key): array
    {
        return array_values(array_filter(array_map(
            fn (mixed $value): string => is_string($value) ? trim($value) : '',
            $this->list($key),
        ), fn (string $word): bool => $word !== ''));
    }

    public function record(string $key): ?self
    {
        $value = $this->values[$key] ?? null;

        return is_array($value) ? new self($value) : null;
    }

    /**
     * @return list<self>
     */
    public function records(string $key): array
    {
        $value = $this->values[$key] ?? null;

        if (! is_array($value)) {
            return [];
        }

        return array_values(array_map(fn (array $item): self => new self($item), array_filter($value, is_array(...))));
    }

    /**
     * @return list<mixed>
     */
    private function list(string $key): array
    {
        $value = $this->values[$key] ?? null;

        return is_array($value) ? array_values($value) : [];
    }
}
