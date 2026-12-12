<?php

declare(strict_types=1);

namespace App\Contracts\Payments\Data;

use App\Enums\TributeType;

/**
 * What a donor said on a giving page, beyond the amount and where it goes.
 *
 * A gateway carries it with the payment as metadata, under the names here,
 * and hands it back with the payment's events. The names are DonorOS's own
 * and the same for every gateway.
 */
final readonly class GivingDetails
{
    /**
     * The longest value a gateway is asked to carry.
     */
    private const int MAX_LENGTH = 250;

    /**
     * @param  int  $feeCoveredCents  The part of the amount the donor added to cover the gateway's fee.
     */
    public function __construct(
        public ?int $givingPageId = null,
        public ?string $firstName = null,
        public ?string $lastName = null,
        public ?TributeType $tributeType = null,
        public ?string $tributeName = null,
        public ?string $addressLine1 = null,
        public ?string $addressLine2 = null,
        public ?string $addressCity = null,
        public ?string $addressRegion = null,
        public ?string $addressPostalCode = null,
        public ?string $addressCountry = null,
        public int $feeCoveredCents = 0,
    ) {}

    /**
     * The details as metadata: only what was given, as short strings.
     *
     * @return array<string, string>
     */
    public function toMetadata(): array
    {
        $metadata = [
            'giving_page_id' => $this->givingPageId === null ? null : (string) $this->givingPageId,
            'donor_first_name' => $this->firstName,
            'donor_last_name' => $this->lastName,
            'tribute_type' => $this->tributeType?->value,
            'tribute_name' => $this->tributeName,
            'address_line1' => $this->addressLine1,
            'address_line2' => $this->addressLine2,
            'address_city' => $this->addressCity,
            'address_region' => $this->addressRegion,
            'address_postal_code' => $this->addressPostalCode,
            'address_country' => $this->addressCountry,
            'fee_covered_cents' => $this->feeCoveredCents > 0 ? (string) $this->feeCoveredCents : null,
        ];

        return array_map(
            fn (string $value): string => mb_substr($value, 0, self::MAX_LENGTH),
            array_filter($metadata, fn (?string $value): bool => $value !== null && trim($value) !== ''),
        );
    }

    /**
     * Read the details back from a payment's metadata. Null when the
     * payment did not come from a giving page.
     *
     * @param  array<array-key, mixed>  $metadata
     */
    public static function fromMetadata(array $metadata): ?self
    {
        $text = function (string $key) use ($metadata): ?string {
            $value = $metadata[$key] ?? null;

            return is_string($value) && trim($value) !== '' ? trim($value) : null;
        };
        $number = function (string $key) use ($text): ?int {
            $value = $text($key);

            return $value !== null && preg_match('/^[0-9]{1,12}$/', $value) === 1 && (int) $value > 0 ? (int) $value : null;
        };

        $details = new self(
            givingPageId: $number('giving_page_id'),
            firstName: $text('donor_first_name'),
            lastName: $text('donor_last_name'),
            tributeType: TributeType::tryFrom((string) $text('tribute_type')),
            tributeName: $text('tribute_name'),
            addressLine1: $text('address_line1'),
            addressLine2: $text('address_line2'),
            addressCity: $text('address_city'),
            addressRegion: $text('address_region'),
            addressPostalCode: $text('address_postal_code'),
            addressCountry: $text('address_country'),
            feeCoveredCents: $number('fee_covered_cents') ?? 0,
        );

        return $details->toMetadata() === [] ? null : $details;
    }

    public function hasAddress(): bool
    {
        return $this->addressLine1 !== null;
    }
}
