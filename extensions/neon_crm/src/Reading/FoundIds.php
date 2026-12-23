<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Reading;

/**
 * The next IDs of a search, in order, and whether they are the last.
 */
final readonly class FoundIds
{
    /**
     * @param  list<string>  $ids
     */
    public function __construct(
        public array $ids,
        public bool $isLast,
        public IdPosition $position,
    ) {}
}
