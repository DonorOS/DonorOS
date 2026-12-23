<?php

declare(strict_types=1);

namespace DonorOS\DonorPerfect\Mapping;

/**
 * One record as DonorPerfect gave it, read a value at a time. Its columns
 * are found whatever their case or spacing, as the API writes donor_id, an
 * exported file DONOR_ID, and a file made for people Donor ID. Every value
 * comes out as text.
 */
final readonly class Record
{
    /**
     * @var array<string, string>
     */
    private array $values;

    /**
     * @param  array<string, string>  $values
     */
    public function __construct(array $values)
    {
        $byName = [];

        foreach ($values as $name => $value) {
            // Of two columns with one name, the first that holds something is read.
            if (($byName[self::name($name)] ?? '') === '') {
                $byName[self::name($name)] = trim($value);
            }
        }

        $this->values = $byName;
    }

    /**
     * A column's name as it is compared.
     */
    public static function name(string $column): string
    {
        return (string) preg_replace('/[^a-z0-9]+/', '', strtolower($column));
    }

    /**
     * @return list<string> The columns the record came with, as they are compared.
     */
    public function columns(): array
    {
        return array_map(strval(...), array_keys($this->values));
    }

    /**
     * This record with the values of another, where it has none of its own.
     */
    public function with(self $other): self
    {
        return new self([...$other->values, ...array_filter($this->values, fn (string $value): bool => $value !== '')]);
    }

    public function has(string $column): bool
    {
        return isset($this->values[self::name($column)]);
    }

    /**
     * A value as text, blank when it is missing. The API writes NULL for
     * nothing in some answers.
     */
    public function text(string $column): string
    {
        $value = $this->values[self::name($column)] ?? '';

        return $value === 'NULL' ? '' : $value;
    }

    /**
     * An identifier: a whole number above zero, as its digits. Blank when
     * it is not one, as zero is how DonorPerfect says there is none.
     */
    public function id(string $column): string
    {
        $value = $this->text($column);

        return ctype_digit($value) && ltrim($value, '0') !== '' ? ltrim($value, '0') : '';
    }

    /**
     * Whether the record says yes.
     */
    public function isYes(string $column): bool
    {
        return in_array(strtoupper($this->text($column)), ['Y', 'YES', 'TRUE', '1'], true);
    }

    /**
     * An amount as exact text, such as -1250.00: $1,250.00 as a file writes
     * it, 99.9 as the API does, and 99.9000 as its database holds money. A
     * value that is not an amount comes back as it is, for DonorOS to set
     * the row aside with it.
     */
    public function amount(string $column): string
    {
        $value = $this->text($column);
        $bare = str_replace(['$', ',', ' '], '', $value);

        if (preg_match('/^(?:\((\d+(?:\.\d+)?)\)|(-?)(\d+(?:\.\d+)?))$/', $bare, $match) !== 1) {
            return $value;
        }

        [$sign, $number] = $match[1] !== '' ? ['-', $match[1]] : [$match[2], $match[3]];
        [$whole, $cents] = [...explode('.', $number), ''];
        $cents = str_pad(rtrim($cents, '0'), 2, '0');

        return "{$sign}{$whole}.{$cents}";
    }

    /**
     * The date part of a date or a moment, as 2024-03-15, from 3/15/2024 or
     * 3/15/2024 10:32:07 AM. A value that is not a date comes back as it is.
     */
    public function date(string $column): string
    {
        $value = $this->text($column);

        return match (1) {
            preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})(?:$|\s)/', $value, $m) => sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[1], (int) $m[2]),
            preg_match('/^(\d{4}-\d{2}-\d{2})(?:$|[T\s])/', $value, $m) => $m[1],
            default => $value,
        };
    }
}
