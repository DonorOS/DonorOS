<?php

declare(strict_types=1);

namespace App\Mcp\Concerns;

use App\Actions\Addresses\Data\AddressData;
use App\Actions\Mcp\Data\DraftContactData;
use App\Enums\AddressType;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/**
 * The email address, phone number, and mailing address a draft tool takes,
 * the same in every tool that takes them.
 */
trait TakesContact
{
    /**
     * @return array<string, Type>
     */
    protected function contactSchema(JsonSchema $schema): array
    {
        return [
            'email' => $schema->string()->format('email')->max(255)->description('Email address. Becomes the primary one.'),
            'phone' => $schema->string()->max(50)->description('Phone number. Becomes the primary one.'),
            'address_line1' => $schema->string()->max(255)->description('Street address. With it, the address becomes the primary mailing address: a person\'s is their household\'s.'),
            'address_line2' => $schema->string()->max(255),
            'city' => $schema->string()->max(255),
            'region' => $schema->string()->max(255)->description('State or province.'),
            'postal_code' => $schema->string()->max(20),
            'country' => $schema->string()->pattern('^[A-Za-z]{2}$')->description('Two-letter country code, such as US. Defaults to US.'),
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    protected function contactRules(): array
    {
        return [
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'address_line1' => ['nullable', 'string', 'max:255'],
            'address_line2' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:255'],
            'region' => ['nullable', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'country' => ['nullable', 'string', 'size:2'],
        ];
    }

    /**
     * The details as a person reads them before they agree to them.
     *
     * @return array<string, string|null>
     */
    protected function contactDetails(DraftContactData $contact): array
    {
        $address = $contact->address;

        return [
            'Email address' => $contact->email,
            'Phone number' => $contact->phone,
            'Mailing address' => $address === null ? null : implode(', ', array_filter([
                $address->line1,
                $address->line2,
                $address->city,
                trim("{$address->region} {$address->postalCode}"),
                $address->country === 'US' ? null : $address->country,
            ])),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    protected function contactFrom(array $input, AddressType $addressType): DraftContactData
    {
        $text = fn (string $key): ?string => filled($input[$key] ?? null) ? trim((string) $input[$key]) : null;
        $hasAddress = collect(['address_line1', 'address_line2', 'city', 'region', 'postal_code'])->contains(fn (string $key): bool => $text($key) !== null);

        return new DraftContactData(
            email: $text('email'),
            phone: $text('phone'),
            address: $hasAddress ? new AddressData(
                line1: $text('address_line1'),
                line2: $text('address_line2'),
                city: $text('city'),
                region: $text('region'),
                postalCode: $text('postal_code'),
                country: $text('country') ?? 'US',
                type: $addressType,
            ) : null,
        );
    }
}
