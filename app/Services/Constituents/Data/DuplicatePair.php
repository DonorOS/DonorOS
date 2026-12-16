<?php

declare(strict_types=1);

namespace App\Services\Constituents\Data;

use App\Enums\DuplicateConfidence;

/**
 * Two records that may be one constituent, and why.
 */
final readonly class DuplicatePair
{
    /**
     * @param  DuplicateRecord  $first  The record with the lower id.
     * @param  list<string>  $reasons  What the two share, the strongest first.
     */
    public function __construct(
        public DuplicateRecord $first,
        public DuplicateRecord $second,
        public DuplicateConfidence $confidence,
        public array $reasons,
    ) {}
}
