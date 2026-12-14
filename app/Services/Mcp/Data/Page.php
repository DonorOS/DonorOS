<?php

declare(strict_types=1);

namespace App\Services\Mcp\Data;

use Illuminate\Support\Collection;

/**
 * One page of a list an AI connection asked for. A page holds at most
 * `PER_PAGE` rows, and says how many there are in all.
 *
 * @template TItem
 */
final readonly class Page
{
    /**
     * The most rows one answer holds (RFC 003, section 2).
     */
    public const int PER_PAGE = 50;

    /**
     * @param  Collection<int, TItem>  $items
     */
    public function __construct(
        public Collection $items,
        public int $total,
        public int $page,
    ) {}

    public function hasMore(): bool
    {
        return $this->page * self::PER_PAGE < $this->total;
    }

    /**
     * How many rows to skip for a page, counted from 1.
     */
    public static function offset(int $page): int
    {
        return (max(1, $page) - 1) * self::PER_PAGE;
    }

    /**
     * What the answer says about the list, beside its rows.
     *
     * @return array{total: int, page: int, per_page: int, has_more: bool, next_page: int|null}
     */
    public function meta(): array
    {
        return [
            'total' => $this->total,
            'page' => $this->page,
            'per_page' => self::PER_PAGE,
            'has_more' => $this->hasMore(),
            'next_page' => $this->hasMore() ? $this->page + 1 : null,
        ];
    }
}
