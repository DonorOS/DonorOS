<?php

declare(strict_types=1);

namespace App\Filament\Resources\Constituents\Schemas;

use App\Actions\Addresses\Data\AddressData;
use App\Enums\AddressType;
use App\Models\Address;

/**
 * Translates between `AddressForm` and `ManageAddressesAction`.
 */
final class AddressFormState
{
    /**
     * @param  array<string, mixed>  $state
     * @param  AddressType  $type  The type to use when the form did not ask for one.
     */
    public static function toData(array $state, AddressType $type = AddressType::Home): AddressData
    {
        $text = fn (string $key): ?string => filled($state[$key] ?? null) ? trim((string) $state[$key]) : null;
        $chosen = $state['type'] ?? null;

        return new AddressData(
            line1: $text('line1'),
            line2: $text('line2'),
            city: $text('city'),
            region: $text('region'),
            postalCode: $text('postal_code'),
            country: $text('country') ?? 'US',
            type: match (true) {
                $chosen instanceof AddressType => $chosen,
                filled($chosen) => AddressType::from((string) $chosen),
                default => $type,
            },
        );
    }

    /**
     * The address on a form where it may be left out, or null when no street
     * address was given.
     *
     * @param  array<string, mixed>  $state
     */
    public static function toOptionalData(array $state, AddressType $type): ?AddressData
    {
        return filled($state['line1'] ?? null) ? self::toData($state, $type) : null;
    }

    /**
     * The values that fill the form for an existing address.
     *
     * @return array<string, mixed>
     */
    public static function fromAddress(Address $address): array
    {
        return $address->only(['type', 'line1', 'line2', 'city', 'region', 'postal_code', 'country']);
    }
}
