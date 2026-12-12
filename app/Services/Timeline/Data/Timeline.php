<?php

declare(strict_types=1);

namespace App\Services\Timeline\Data;

use Illuminate\Support\Collection;

/**
 * A page of a profile's timeline, newest first.
 */
final readonly class Timeline
{
    /**
     * @param  Collection<int, TimelineEntry>  $entries
     * @param  bool  $hasMore  Whether older entries were left out.
     */
    public function __construct(
        public Collection $entries,
        public bool $hasMore,
    ) {}
}
