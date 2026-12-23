<?php

declare(strict_types=1);

namespace DonorOS\Salesforce\Mapping;

use DonorOS\Salesforce\Api\Soql;

/**
 * One record as Salesforce gave it, read a value at a time by its column.
 * A column read through another record, such as `Account.Name`, is found
 * inside that record. Every value comes out as text, so that nothing but
 * text reaches a row: a number was read as the exact text it was written
 * as, and a value of any other kind is blank.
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
    public function text(string $column): string
    {
        $value = $this->value($column);

        return is_string($value) ? trim($value) : '';
    }

    /**
     * An identifier. Blank when it is not a Salesforce ID.
     */
    public function id(string $column): string
    {
        $value = $this->text($column);

        return Soql::isId($value) ? $value : '';
    }

    /**
     * A yes or no, or null when the record does not say.
     */
    public function flag(string $column): ?bool
    {
        $value = $this->value($column);

        return is_bool($value) ? $value : null;
    }

    /**
     * The date part of a date or a moment, as 2024-03-15. Blank when it is
     * not one. A moment is read as the date Salesforce gave it, which is
     * the date in UTC.
     */
    public function date(string $column): string
    {
        return preg_match('/^(\d{4}-\d{2}-\d{2})(?:$|T)/', $this->text($column), $match) === 1 ? $match[1] : '';
    }

    private function value(string $column): mixed
    {
        $value = $this->values;

        foreach (explode('.', $column) as $step) {
            $value = is_array($value) ? ($value[$step] ?? null) : null;
        }

        return $value;
    }
}
