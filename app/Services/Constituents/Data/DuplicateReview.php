<?php

declare(strict_types=1);

namespace App\Services\Constituents\Data;

use Illuminate\Pagination\LengthAwarePaginator;

/**
 * A page of the pairs to review, with how many pairs of each confidence
 * are waiting.
 */
final readonly class DuplicateReview
{
    /**
     * @param  LengthAwarePaginator<int, DuplicatePair>  $pairs
     * @param  array{likely: int, possible: int}  $counts  By the value of a `DuplicateConfidence`.
     */
    public function __construct(
        public LengthAwarePaginator $pairs,
        public array $counts,
    ) {}
}
