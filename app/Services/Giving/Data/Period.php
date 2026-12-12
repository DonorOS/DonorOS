<?php

declare(strict_types=1);

namespace App\Services\Giving\Data;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * A range of business dates, both ends included. Either end may be open.
 *
 * Dates are held as `Y-m-d` strings and compared with date columns as they
 * are, so a gift's year never depends on a time zone conversion.
 */
final readonly class Period
{
    private function __construct(
        public ?string $from,
        public ?string $to,
    ) {}

    public static function allTime(): self
    {
        return new self(null, null);
    }

    public static function year(int $year): self
    {
        return new self(sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year));
    }

    public static function between(DateTimeInterface|string $from, DateTimeInterface|string $to): self
    {
        return new self(self::date($from), self::date($to));
    }

    /**
     * Everything up to and including the day before the given date.
     */
    public static function before(DateTimeInterface|string $date): self
    {
        return new self(null, CarbonImmutable::parse(self::date($date))->subDay()->format('Y-m-d'));
    }

    /**
     * Limit a query to rows whose date column falls in the period.
     *
     * @template TQuery of EloquentBuilder<*>|QueryBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public function constrain(EloquentBuilder|QueryBuilder $query, string $column): EloquentBuilder|QueryBuilder
    {
        if ($this->from !== null) {
            $query->where($column, '>=', $this->from);
        }

        if ($this->to !== null) {
            $query->where($column, '<=', $this->to);
        }

        return $query;
    }

    private static function date(DateTimeInterface|string $date): string
    {
        return $date instanceof DateTimeInterface
            ? $date->format('Y-m-d')
            : CarbonImmutable::parse($date)->format('Y-m-d');
    }
}
