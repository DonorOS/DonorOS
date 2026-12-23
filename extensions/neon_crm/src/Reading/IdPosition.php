<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Reading;

/**
 * Where reading accounts or activities in order of their IDs has got, kept
 * in the run's cursor: the last ID read, and how many were.
 */
final readonly class IdPosition
{
    /**
     * @param  string  $searchedBy  What Neon CRM calls the ID in a search.
     * @param  string  $shownAs  What it calls the ID in the results.
     * @param  int|null  $total  How many records there were when reading began.
     */
    public function __construct(
        public string $searchedBy,
        public string $shownAs,
        public string $last = '0',
        public int $seen = 0,
        public ?int $total = null,
    ) {}

    /**
     * @param  array<mixed>  $cursor
     */
    public static function from(array $cursor): self
    {
        $text = fn (string $key): string => is_string($cursor[$key] ?? null) ? $cursor[$key] : '';

        return new self(
            searchedBy: $text('searched_by'),
            shownAs: $text('shown_as'),
            last: $text('last') === '' ? '0' : $text('last'),
            seen: is_int($cursor['seen'] ?? null) ? $cursor['seen'] : 0,
            total: is_int($cursor['total'] ?? null) ? $cursor['total'] : null,
        );
    }

    /**
     * @return array{searched_by: string, shown_as: string, last: string, seen: int, total: int|null}
     */
    public function toCursor(): array
    {
        return ['searched_by' => $this->searchedBy, 'shown_as' => $this->shownAs, 'last' => $this->last, 'seen' => $this->seen, 'total' => $this->total];
    }

    /**
     * @param  list<string>  $ids  The IDs read since, in order.
     */
    public function past(array $ids): self
    {
        return $ids === []
            ? $this
            : new self($this->searchedBy, $this->shownAs, $ids[count($ids) - 1], $this->seen + count($ids), $this->total);
    }

    public function outOf(int $total): self
    {
        return new self($this->searchedBy, $this->shownAs, $this->last, $this->seen, $this->total ?? $total);
    }
}
