<?php

declare(strict_types=1);

namespace App\Actions\GivingPages\Data;

use App\Enums\TributeType;

/**
 * What a donor entered on a giving page.
 */
final readonly class GivingCheckoutData
{
    /**
     * @param  int  $amountCents  The gift, before any fee the donor covers.
     * @param  int|null  $fundId  The fund the donor chose, where the page lets them choose.
     */
    public function __construct(
        public int $amountCents,
        public string $firstName,
        public string $lastName,
        public string $email,
        public bool $monthly = false,
        public bool $coverFee = false,
        public ?int $fundId = null,
        public ?TributeType $tributeType = null,
        public ?string $tributeName = null,
        public ?string $addressLine1 = null,
        public ?string $addressLine2 = null,
        public ?string $addressCity = null,
        public ?string $addressRegion = null,
        public ?string $addressPostalCode = null,
        public ?string $addressCountry = null,
    ) {}
}
