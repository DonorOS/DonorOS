<?php

declare(strict_types=1);

namespace App\Actions\Gifts;

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\GiftData;
use App\Actions\Gifts\Data\SoftCreditData;
use App\Actions\Gifts\Data\TributeData;
use App\Enums\PaymentMethod;
use App\Enums\ReversalReason;
use App\Events\GiftAdjusted;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\Pledge;
use App\Models\RecurringPlan;
use App\Models\User;
use App\Services\Events\DomainEventDispatcher;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Corrects a posted gift whose frozen values were entered wrongly.
 *
 * The gift is not edited. What remains of it is reversed as an entry error,
 * dated the original gift date, and a corrected gift is recorded that
 * replaces it. The three entries net to the corrected values.
 */
final class AdjustGiftAction
{
    public function __construct(
        private readonly ReverseGiftAction $reverseGift,
        private readonly RecordGiftAction $recordGift,
        private readonly DomainEventDispatcher $events,
    ) {}

    /**
     * Record the correction and return the corrected gift.
     *
     * `$changes` names the values that were wrong, with the names `GiftData`
     * uses. Everything else is carried over from the original. When the amount
     * changes and no designations are given, the new amount is split across
     * the original funds in the original proportions.
     *
     * @param  array{
     *     donor?: Constituent,
     *     giftDate?: DateTimeInterface|string,
     *     amountCents?: int,
     *     currency?: string,
     *     paymentMethod?: PaymentMethod,
     *     designations?: list<DesignationData>,
     *     fairMarketValueCents?: int,
     *     taxDeductibleCents?: int|null,
     *     checkNumber?: string|null,
     *     checkDate?: DateTimeInterface|string|null,
     *     assetDescription?: string|null,
     *     isAnonymous?: bool,
     *     pledge?: Pledge|null,
     *     recurringPlan?: RecurringPlan|null,
     *     softCredits?: list<SoftCreditData>,
     *     tribute?: TributeData|null,
     *     customFields?: array<string, mixed>,
     * }  $changes
     *
     * @throws InvariantViolationException
     */
    public function handle(Gift $gift, array $changes, ?User $adjustedBy = null, ?string $memo = null): Gift
    {
        return DB::transaction(function () use ($gift, $changes, $adjustedBy, $memo): Gift {
            $original = Gift::query()->whereKey($gift->getKey())->lockForUpdate()->firstOrFail();

            if (! $original->isPosted() || $original->isReversal()) {
                throw new InvariantViolationException('Only a posted gift can be adjusted.');
            }

            if ($original->replacement()->exists()) {
                throw new InvariantViolationException("Gift {$original->id} has already been replaced by a corrected entry.");
            }

            $reversal = $this->reverseGift->handle(
                $original,
                ReversalReason::EntryError,
                memo: $memo,
                reversedBy: $adjustedBy,
            );

            $entry = $this->remainder($original, $reversal, $adjustedBy, $memo);
            $replacement = $this->recordGift->handle($entry->with(...$this->carryOver($entry, $changes)));

            $this->events->raise(new GiftAdjusted(
                originalGiftId: $original->id,
                reversalGiftId: $reversal->id,
                replacementGiftId: $replacement->id,
                constituentId: $replacement->donor_id,
            ));

            return $replacement;
        });
    }

    /**
     * What remained of the original before it was reversed, as a new entry:
     * the figures the reversal took out, with the original's own details.
     */
    private function remainder(Gift $original, Gift $reversal, ?User $adjustedBy, ?string $memo): GiftData
    {
        $reversal->load(['designations.fund', 'designations.campaign', 'softCredits.constituent']);

        return new GiftData(
            donor: $original->donor,
            giftDate: $original->gift_date,
            amountCents: -$reversal->amount_cents,
            paymentMethod: $original->payment_method,
            designations: array_values($reversal->designations
                ->map(fn ($row): DesignationData => new DesignationData($row->fund, -$row->amount_cents, $row->campaign))
                ->all()),
            currency: $original->currency,
            fairMarketValueCents: -$reversal->fair_market_value_cents,
            taxDeductibleCents: -$reversal->tax_deductible_cents,
            checkNumber: $original->check_number,
            checkDate: $original->check_date,
            processor: $original->processor,
            processorPaymentId: $original->processor_payment_id,
            assetDescription: $original->asset_description,
            memo: $memo ?? $original->memo,
            isAnonymous: $original->is_anonymous,
            pledge: $original->pledge,
            recurringPlan: $original->recurringPlan,
            givingPage: $original->givingPage,
            acknowledgedElsewhere: $original->acknowledged_elsewhere,
            softCredits: array_values($reversal->softCredits
                ->map(fn ($row): SoftCreditData => new SoftCreditData($row->constituent, $row->type, -$row->amount_cents))
                ->all()),
            tribute: $original->tribute === null ? null : TributeData::fromTribute($original->tribute),
            customFields: $original->custom_fields,
            recordedBy: $adjustedBy,
            replaces: $original,
        );
    }

    /**
     * Fill in what follows from the stated changes, so that a caller who
     * corrects one value does not have to restate the rest.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function carryOver(GiftData $entry, array $changes): array
    {
        $amountCents = $changes['amountCents'] ?? $entry->amountCents;
        $amountChanged = $amountCents !== $entry->amountCents;
        $benefitChanged = ($changes['fairMarketValueCents'] ?? $entry->fairMarketValueCents) !== $entry->fairMarketValueCents;

        if ($amountChanged && ! array_key_exists('designations', $changes)) {
            $changes['designations'] = array_map(
                fn (DesignationData $row): DesignationData => DesignationData::share($row->fund, (int) $row->amountCents, $row->campaign),
                $entry->designations,
            );
        }

        if (($amountChanged || $benefitChanged) && ! array_key_exists('taxDeductibleCents', $changes)) {
            $changes['taxDeductibleCents'] = match (true) {
                // Deductible in full after the benefit: keep that rule for the new figures.
                $entry->taxDeductibleCents === $entry->amountCents - $entry->fairMarketValueCents => null,
                // Not deductible at all, such as a qualified charitable distribution.
                $entry->taxDeductibleCents === 0 => 0,
                default => throw new InvariantViolationException('State the tax-deductible amount of the corrected gift.'),
            };
        }

        if (! array_key_exists('softCredits', $changes)) {
            $donor = $changes['donor'] ?? $entry->donor;

            $changes['softCredits'] = array_values(array_map(
                fn (SoftCreditData $row): SoftCreditData => new SoftCreditData(
                    $row->constituent,
                    $row->type,
                    // A credit for the whole gift follows the new amount. A partial credit is kept, up to the new amount.
                    $row->amountCents === $entry->amountCents ? null : min((int) $row->amountCents, $amountCents),
                ),
                array_filter($entry->softCredits, fn (SoftCreditData $row): bool => $row->constituent->isNot($donor)),
            ));
        }

        return $changes;
    }
}
