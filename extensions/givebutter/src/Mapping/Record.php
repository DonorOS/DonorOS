<?php

declare(strict_types=1);

namespace DonorOS\Givebutter\Mapping;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Throwable;

/**
 * One record as Givebutter gave it, read a value at a time. Every value
 * comes out as text, so that nothing but text reaches a row: a number was
 * read as the exact text it was written as, and a value of any other kind
 * is blank.
 */
final readonly class Record
{
    private const string MOMENT = '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?$/';

    /**
     * @param  array<mixed>  $values
     */
    public function __construct(private array $values) {}

    /**
     * Whether text is an identifier: letters, digits, dashes, and
     * underscores, and nothing else.
     */
    public static function isId(string $value): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,255}$/', $value) === 1;
    }

    /**
     * Whether the record holds a key at all, whatever its value.
     */
    public function has(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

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
     * An identifier. Blank when it is not one.
     */
    public function id(string $key): string
    {
        $value = $this->text($key);

        return self::isId($value) ? $value : '';
    }

    /**
     * Whether the record says yes. Givebutter's reference gives a yes or no
     * as text in some places, so the word and the digit are read as well.
     */
    public function isYes(string $key): bool
    {
        $value = $this->values[$key] ?? null;

        return $value === true || $value === '1' || (is_string($value) && strtolower(trim($value)) === 'true');
    }

    /**
     * A moment, in the time zone it was written in. One written without a
     * time zone is in UTC. Null when it is not a moment.
     */
    public function moment(string $key): ?CarbonImmutable
    {
        $value = $this->text($key);

        if (preg_match(self::MOMENT, $value) !== 1) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, 'UTC');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The day a date or a moment falls on, as 2024-03-15. Blank when it is
     * neither.
     *
     * With a time zone, a moment falls on the day it was there, so that a
     * gift made on the evening of December 31 stays in its year. A moment
     * at midnight exactly is a date that was given without a time of day,
     * and is never moved to the day before.
     */
    public function day(string $key, string $timezone = ''): string
    {
        $value = $this->text($key);

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            return $value;
        }

        $moment = $this->moment($key);

        if ($moment !== null && $timezone !== '' && $moment->format('H:i:s') !== '00:00:00') {
            try {
                $moment = $moment->setTimezone(new DateTimeZone($timezone));
            } catch (Throwable) {
                // Not a time zone: the day stays as it was written.
            }
        }

        return $moment?->format('Y-m-d') ?? '';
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
}
