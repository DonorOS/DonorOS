<?php

declare(strict_types=1);

namespace App\Actions\Organization\Data;

/**
 * What a receipt says about the organization that issues it.
 */
final readonly class ReceiptSettingsData
{
    /**
     * @param  string|null  $ein  The employer identification number, with or without its hyphen.
     * @param  string|null  $taxStatus  The sentence that states the organization's tax status, which may ask for `{legal_name}` and `{ein}` to be filled in. Null means the standard sentence for a 501(c)(3).
     * @param  string|null  $disclosure  The sentence a receipt carries when the donor received nothing in return. Null means the standard sentence.
     */
    public function __construct(
        public ?string $legalName = null,
        public ?string $ein = null,
        public ?string $addressLine1 = null,
        public ?string $addressLine2 = null,
        public ?string $city = null,
        public ?string $region = null,
        public ?string $postalCode = null,
        public string $country = 'US',
        public ?string $contactEmail = null,
        public ?string $contactPhone = null,
        public ?string $taxStatus = null,
        public ?string $disclosure = null,
        public ?string $signerName = null,
        public ?string $signerTitle = null,
        public ?string $closing = null,
    ) {}
}
