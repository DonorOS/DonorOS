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
     */
    public function __construct(
        public Constituent $constituent,
        public string $by,
        public bool $isCertain = false,
    ) {}
}
