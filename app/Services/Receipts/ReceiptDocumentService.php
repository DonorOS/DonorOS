<?php

declare(strict_types=1);

namespace App\Services\Receipts;

use App\Enums\PaymentMethod;
use App\Enums\ReceiptType;
use App\Exceptions\InvariantViolationException;
use App\Models\Address;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\GiftDesignation;
use App\Models\Household;
use App\Services\Giving\Data\Period;
use App\Services\Receipts\Data\ReceiptDocument;
use App\Services\Receipts\Data\ReceiptLine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use stdClass;

/**
 * Works out what a receipt or annual statement states.
 *
 * Every figure comes from posted gifts through `gifts.donor_id`: the hard
 * credit. Soft credits are not read, so a person recognized for a gift from
 * a donor-advised fund or an employer is never receipted for it.
 */
final class ReceiptDocumentService
{
    /**
     * A receipt for one gift, addressed to its donor, net of any refund.
     *
     * @throws InvariantViolationException
     */
    public function forGift(Gift $gift): ReceiptDocument
    {
        if (! $gift->isPosted() || $gift->isReversal()) {
            throw new InvariantViolationException('A receipt can only be issued for a posted gift.');
        }

        $lines = $this->lines(
            Gift::query()->where(fn (Builder $query) => $query
                ->whereKey($gift->id)
                ->orWhere('reverses_gift_id', $gift->id)),
            Period::allTime(),
            $gift->currency,
        );

        if ($lines === []) {
            throw new InvariantViolationException("Gift {$gift->id} has been reversed in full and cannot be receipted.");
        }

        return $this->document(ReceiptType::SingleGift, $gift->donor, null, $gift->currency, $lines);
    }

    /**
     * An annual statement of one constituent's own gifts.
     */
    public function forConstituentYear(Constituent $constituent, int $year, string $currency = 'USD'): ReceiptDocument
    {
        $period = Period::year($year);

        $lines = $this->lines(Gift::query()->where('donor_id', $constituent->id), $period, $currency);

        return $this->document(ReceiptType::AnnualStatement, $constituent, $period, $currency, $lines);
    }

    /**
     * A joint annual statement listing the gifts of every member of a household.
     */
    public function forHouseholdYear(Household $household, int $year, string $currency = 'USD'): ReceiptDocument
    {
        $period = Period::year($year);
        $members = Constituent::query()->where('household_id', $household->id)->select('id');

        $lines = $this->lines(Gift::query()->whereIn('donor_id', $members), $period, $currency);

        return $this->document(ReceiptType::AnnualStatement, $household, $period, $currency, $lines);
    }

    /**
     * One line per gift with its reversals netted in. A gift reversed in full
     * is left out.
     *
     * @param  Builder<Gift>  $gifts
     * @return list<ReceiptLine>
     */
    private function lines(Builder $gifts, Period $period, string $currency): array
    {
        $rows = $period->constrain($gifts->posted()->where('currency', $currency), 'gift_date')
            ->toBase()
            ->selectRaw(<<<'SQL'
                coalesce(reverses_gift_id, id) as original_id,
                donor_id,
                payment_method,
                min(gift_date) as gift_date,
                sum(amount_cents) as amount_cents,
                sum(fair_market_value_cents) as fair_market_value_cents,
                sum(tax_deductible_cents) as tax_deductible_cents,
                max(asset_description) as asset_description
                SQL)
            ->groupByRaw('coalesce(reverses_gift_id, id), donor_id, payment_method')
            ->havingRaw('sum(amount_cents) <> 0')
            ->orderByRaw('min(gift_date), coalesce(reverses_gift_id, id)')
            ->get();

        $donorNames = Constituent::query()
            ->whereKey($rows->pluck('donor_id')->unique()->all())
            ->pluck('display_name', 'id');

        $designations = $this->designations(array_values($rows->pluck('original_id')->map(fn (mixed $id): int => (int) $id)->all()));

        return array_values($rows
            ->map(fn (stdClass $row): ReceiptLine => new ReceiptLine(
                giftId: (int) $row->original_id,
                giftDate: substr((string) $row->gift_date, 0, 10),
                donorId: (int) $row->donor_id,
                donorName: (string) $donorNames->get((int) $row->donor_id),
                paymentMethod: (string) $row->payment_method,
                isNonCash: PaymentMethod::from((string) $row->payment_method)->isNonCash(),
                amountCents: (int) $row->amount_cents,
                fairMarketValueCents: (int) $row->fair_market_value_cents,
                taxDeductibleCents: (int) $row->tax_deductible_cents,
                assetDescription: $row->asset_description === null ? null : (string) $row->asset_description,
                designation: $designations[(int) $row->original_id] ?? null,
            ))
            ->all());
    }

    /**
     * The funds each gift was designated to, by gift, in the order entered.
     *
     * @param  list<int>  $giftIds
     * @return array<int, string>
     */
    private function designations(array $giftIds): array
    {
        return GiftDesignation::query()
            ->whereIn('gift_id', $giftIds)
            ->join('funds', 'funds.id', '=', 'gift_designations.fund_id')
            ->orderBy('gift_designations.id')
            ->toBase()
            ->get(['gift_designations.gift_id', 'funds.name'])
            ->groupBy('gift_id')
            ->map(fn (Collection $funds): string => $funds->pluck('name')->unique()->join(', '))
            ->all();
    }

    /**
     * @param  list<ReceiptLine>  $lines
     */
    private function document(
        ReceiptType $type,
        Constituent|Household $recipient,
        ?Period $period,
        string $currency,
        array $lines,
    ): ReceiptDocument {
        $isHousehold = $recipient instanceof Household;

        return new ReceiptDocument(
            type: $type,
            constituentId: $isHousehold ? null : $recipient->id,
            householdId: $isHousehold ? $recipient->id : null,
            recipientName: $isHousehold ? $recipient->formal_salutation : $recipient->display_name,
            recipientAddress: $this->addressLines($recipient),
            recipientEmail: $isHousehold ? null : $recipient->emailAddresses()->where('is_primary', true)->value('email'),
            periodStart: $period?->from,
            periodEnd: $period?->to,
            currency: $currency,
            lines: $lines,
        );
    }

    /**
     * The address mail to the recipient uses: a constituent's own primary
     * address if there is one, and the household's otherwise.
     *
     * @return list<string>|null
     */
    private function addressLines(Constituent|Household $recipient): ?array
    {
        $address = $recipient->addresses()->where('is_primary', true)->first();

        if ($address === null && $recipient instanceof Constituent) {
            $address = $recipient->loadMissing('household')->household?->addresses()->where('is_primary', true)->first();
        }

        if (! $address instanceof Address) {
            return null;
        }

        return $address->lines();
    }
}
