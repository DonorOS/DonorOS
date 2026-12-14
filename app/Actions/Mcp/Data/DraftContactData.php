<?php

declare(strict_types=1);

namespace App\Actions\Mcp\Data;

use App\Actions\Addresses\Data\AddressData;

/**
 * How a constituent is reached, as an AI connection gives it. A value left
 * out changes nothing.
 */
final readonly class DraftContactData
{
    public function __construct(
        public ?string $email = null,
        public ?string $phone = null,
        public ?AddressData $address = null,
    ) {}

    public function isEmpty(): bool
    {
        return blank($this->email) && blank($this->phone) && $this->address === null;
    }
}
