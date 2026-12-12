<?php

declare(strict_types=1);

namespace App\Actions\Payments;

use App\Actions\Addresses\Data\AddressData;
use App\Actions\Addresses\ManageAddressesAction;
use App\Actions\Gifts\Data\GiftData;
use App\Actions\Gifts\Data\TributeData;
use App\Contracts\Payments\Data\GivingDetails;
use App\Exceptions\InvariantViolationException;
use App\Models\Address;
use App\Models\Constituent;
use App\Models\GivingPage;
use App\Services\Money\MoneyService;
use Illuminate\Support\Facades\DB;

/**
 * Carries what a donor said on a giving page into the gift a gateway
 * payment becomes: the page, the tribute, and the fee they covered. Their
 * mailing address is kept when DonorOS has none for them.
 *
 * What the donor typed never replaces what staff have on file. An existing
 * constituent keeps their name and their addresses.
 */
final class ApplyGivingDetailsAction
{
    public function __construct(
        private readonly ManageAddressesAction $addresses,
        private readonly MoneyService $money,
    ) {}

    /**
     * The gift with the page, the tribute, and a memo of the fee covered.
     */
    public function toGift(GiftData $gift, ?GivingDetails $details): GiftData
    {
        if ($details === null) {
            return $gift;
        }

        return $gift->with(
            givingPage: $this->page($details) ?? $gift->givingPage,
            tribute: $details->tributeType !== null && $details->tributeName !== null
                ? new TributeData($details->tributeType, $details->tributeName)
                : $gift->tribute,
            memo: $details->feeCoveredCents > 0 && $details->feeCoveredCents < $gift->amountCents
                ? "Includes {$this->money->format($details->feeCoveredCents, $gift->currency)} added to cover processing fees."
                : $gift->memo,
        );
    }

    public function page(?GivingDetails $details): ?GivingPage
    {
        return $details?->givingPageId === null
            ? null
            : GivingPage::query()->whereKey($details->givingPageId)->first();
    }

    /**
     * Keep the donor's mailing address if there is none on file for them or
     * their household. An address that cannot be kept is passed over, and
     * the note returned says why: it never holds up the gift.
     */
    public function keepAddress(Constituent $donor, ?GivingDetails $details): ?string
    {
        if ($details === null || ! $details->hasAddress()) {
            return null;
        }

        $onFile = Address::query()
            ->where(fn ($query) => $query
                ->where('constituent_id', $donor->id)
                ->when($donor->household_id !== null, fn ($query) => $query->orWhere('household_id', $donor->household_id)))
            ->exists();

        if ($onFile) {
            return null;
        }

        try {
            DB::transaction(fn () => $this->addresses->add(
                $donor->household ?? $donor,
                new AddressData(
                    line1: $details->addressLine1,
                    line2: $details->addressLine2,
                    city: $details->addressCity,
                    region: $details->addressRegion,
                    postalCode: $details->addressPostalCode,
                    country: $details->addressCountry ?? 'US',
                ),
                makePrimary: true,
            ));
        } catch (InvariantViolationException $exception) {
            return "The mailing address the donor gave was not kept: {$exception->getMessage()}";
        }

        return null;
    }
}
