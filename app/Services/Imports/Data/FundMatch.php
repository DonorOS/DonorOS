<?php

declare(strict_types=1);

namespace App\Services\Imports\Data;

use App\Models\Fund;

/**
 * A fund on file that a row describes.
 */
final readonly class FundMatch
{
    /**
     * @param  string  $by  What the two have in common, such as "name".
     * @param  bool  $isCertain  Matched by legacy ID, which names one fund and no other.
     */
    public function __construct(
        public Fund $fund,
        public string $by,
        public bool $isCertain = false,
    ) {}
}
