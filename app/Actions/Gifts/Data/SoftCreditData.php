<?php

declare(strict_types=1);

namespace App\Actions\Gifts\Data;

use App\Enums\SoftCreditType;
use App\Models\Constituent;

/**
 * Recognition for someone other than the donor.
 */
final readonly class SoftCreditData
{
    /**
     * @param  int|null  $amountCents  In the gift's currency. Null credits the whole gift.
     */
    public function __construct(
        public Constituent $constituent,
        public SoftCreditType $type,
        public ?int $amountCents = null,
    ) {}
}
