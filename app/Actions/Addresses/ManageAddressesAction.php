<?php

declare(strict_types=1);

namespace App\Actions\Addresses;

use App\Actions\Addresses\Data\AddressData;
use App\Enums\AddressType;
use App\Exceptions\InvariantViolationException;
use App\Models\Address;
use App\Models\Constituent;
use App\Models\Household;
use App\Services\Constituents\MatchKeyService;
use Illuminate\Support\Facades\DB;

/**
 * Adds, changes, and removes the postal addresses of a household or a
 * constituent.
 *
 * An address has one owner. An owner with any address has exactly one
 * primary address, which is where its mail goes: the first address added is
 * primary, making another one primary demotes the one that was, and removing
 * the primary address promotes the oldest that remains.
 */
final class ManageAddressesAction
{
    /**
     * The longest value each column holds.
     */
    private const array LIMITS = [
        'line1' => 255,
        'line2' => 255,
        'city' => 120,
        'region' => 64,
        'postal_code' => 20,
    ];

    private const array NAMES = [
        'line1' => 'The street address',
        'line2' => 'The second address line',
        'city' => 'The city',
        'region' => 'The state or province',
        'postal_code' => 'The postal code',
    ];

    public function __construct(
        private readonly MatchKeyService $matchKeys,
    ) {}

    /**
     * Add an address. It becomes the primary address when asked, and when
     * the owner has no primary address yet.
     *
     * @throws InvariantViolationException
     */
    public function add(Household|Constituent $owner, AddressData $data, bool $makePrimary = false): Address
    {
        $attributes = $this->attributes($data);

        return DB::transaction(function () use ($owner, $attributes, $makePrimary): Address {
            $owner = $this->lock($owner);
            $hasPrimary = $owner->addresses()->where('is_primary', true)->exists();

            if ($makePrimary && $hasPrimary) {
                // Demoted first, so the one-primary index never sees two at once.
                $owner->addresses()->where('is_primary', true)->update(['is_primary' => false]);
            }

            $address = $owner->addresses()->create([...$attributes, 'is_primary' => $makePrimary || ! $hasPrimary]);

            $this->refreshMatchKeys($owner);

            return $address;
        });
    }

    /**
     * Change what an address says. Its owner and whether it is primary stay
     * as they are.
     *
     * @throws InvariantViolationException
     */
    public function update(Address $address, AddressData $data): Address
    {
        $attributes = $this->attributes($data);

        return DB::transaction(function () use ($address, $attributes): Address {
            $owner = $this->lock($this->owner($address));

            $address = Address::query()->whereKey($address->getKey())->lockForUpdate()->firstOrFail();
            $address->update($attributes);

            $this->refreshMatchKeys($owner);

            return $address;
        });
    }

    /**
     * Make an address the one its owner's mail goes to.
     */
    public function makePrimary(Address $address): Address
    {
        return DB::transaction(function () use ($address): Address {
            $owner = $this->lock($this->owner($address));
            $address = Address::query()->whereKey($address->getKey())->lockForUpdate()->firstOrFail();

            if ($address->is_primary) {
                return $address;
            }

            $owner->addresses()->where('is_primary', true)->update(['is_primary' => false]);
            $address->update(['is_primary' => true]);

            return $address;
        });
    }

    /**
     * Remove an address. If it was the primary one, the oldest address that
     * remains takes its place.
     */
    public function remove(Address $address): void
    {
        DB::transaction(function () use ($address): void {
            $owner = $this->lock($this->owner($address));
            $address = Address::query()->whereKey($address->getKey())->lockForUpdate()->firstOrFail();

            $address->delete();

            if ($address->is_primary) {
                $owner->addresses()->orderBy('id')->first()?->update(['is_primary' => true]);
            }

            $this->refreshMatchKeys($owner);
        });
    }

    /**
     * The values to store, checked against the rules the columns keep.
     *
     * @return array{type: AddressType, line1: string, line2: string|null, city: string|null, region: string|null, postal_code: string|null, country: string}
     *
     * @throws InvariantViolationException
     */
    private function attributes(AddressData $data): array
    {
        $text = fn (?string $value): ?string => filled($value) ? trim((string) $value) : null;

        $values = [
            'line1' => $text($data->line1),
            'line2' => $text($data->line2),
            'city' => $text($data->city),
            'region' => $text($data->region),
            'postal_code' => $text($data->postalCode),
        ];

        if ($values['line1'] === null) {
            throw new InvariantViolationException('An address needs a street address.');
        }

        foreach (self::LIMITS as $field => $limit) {
            if ($values[$field] !== null && mb_strlen($values[$field]) > $limit) {
                throw new InvariantViolationException(sprintf('%s can be at most %d characters.', self::NAMES[$field], $limit));
            }
        }

        $country = mb_strtoupper(trim($data->country));

        if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            throw new InvariantViolationException('The country is a two-letter code, such as US or CA.');
        }

        return [
            'type' => $data->type,
            'line1' => $values['line1'],
            'line2' => $values['line2'],
            'city' => $values['city'],
            'region' => $values['region'],
            'postal_code' => $values['postal_code'],
            'country' => $country,
        ];
    }

    /**
     * Lock the owner's row, so two changes to its addresses cannot interleave.
     */
    private function lock(Household|Constituent $owner): Household|Constituent
    {
        return $owner->newQuery()->whereKey($owner->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * A household's address is each member's, so each member's keys follow it.
     */
    private function refreshMatchKeys(Household|Constituent $owner): void
    {
        $owner instanceof Household
            ? $this->matchKeys->refreshHousehold($owner)
            : $this->matchKeys->refresh($owner);
    }

    private function owner(Address $address): Household|Constituent
    {
        return $address->household()->first() ?? $address->constituent()->firstOrFail();
    }
}
