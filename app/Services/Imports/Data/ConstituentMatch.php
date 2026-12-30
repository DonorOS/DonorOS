<?php

declare(strict_types=1);

namespace App\Services\Imports\Data;

use App\Models\Constituent;

/**
 * A constituent on file that a row describes.
 */
final readonly class ConstituentMatch
{
    /**
     * @param  string  $by  What the two have in common, such as "email".
     * @param  bool  $isCertain  Matched by legacy ID, which names one record and no other.
     * @param  bool  $hasAnotherId  The row has a legacy ID of its own, and the record carries another from the same source. Their source numbers them apart, so the row is not this record: it only looks like it.
     */
    public function __construct(
        public Constituent $constituent,
        public string $by,
        public bool $isCertain = false,
        public bool $hasAnotherId = false,
    ) {}
}
