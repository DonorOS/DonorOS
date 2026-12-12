<?php

declare(strict_types=1);

namespace App\Services\Profiles\Data;

use App\Models\Pledge;
use App\Services\Giving\Data\PledgeBalance;

/**
 * A pledge with what has been received against it.
 */
final readonly class PledgeProgress
{
    /**
     * @param  int  $percent  How much of the pledge has been received, as a whole percentage.
     */
    public function __construct(
        public Pledge $pledge,
        public PledgeBalance $balance,
        public int $percent,
    ) {}
}
