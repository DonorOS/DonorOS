<?php

declare(strict_types=1);

namespace App\Services\Imports\Data;

use App\Models\Gift;

/**
 * A gift on file that a row describes.
 */
final readonly class GiftMatch
{
    /**
     * @param  bool  $isCertain  Matched by legacy ID, which names one gift and no other.
     */
    public function __construct(
        public Gift $gift,
        public bool $isCertain = false,
    ) {}
}
