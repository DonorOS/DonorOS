<?php

declare(strict_types=1);

namespace App\Actions\Addresses\Data;

use App\Enums\AddressType;

/**
 * A postal address as it was entered, before it is checked and tidied.
 */
final readonly class AddressData
{
    /**
     * @param  string  $country  An ISO 3166-1 alpha-2 code, in either case.
     */
    public function __construct(
        public ?string $line1,
        public ?string $line2 = null,
        public ?string $city = null,
        public ?string $region = null,
        public ?string $postalCode = null,
        public string $country = 'US',
        public AddressType $type = AddressType::Home,
    ) {}
}
