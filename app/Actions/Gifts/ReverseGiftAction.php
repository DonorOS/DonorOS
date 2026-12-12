<?php

declare(strict_types=1);

namespace App\Actions\Gifts;

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\GiftData;
use App\Actions\Gifts\Data\SoftCreditData;
use App\Enums\ReversalReason;
use App\Exceptions\InvariantViolationException;
use App\Models\Gift;
use App\Models\SoftCredit;
use App\Models\User;
use App\Services\Gifts\SplitAllocationService;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reverses a posted gift, in full or in part, with a new ledger entry.
 *
 * The reversal carries negative amounts and points at the gift it reverses.
 * It copies the gift's designations, soft credits, and pledge link in
 * proportion to the amount reversed, so fund totals, recognition totals, and
 * pledge balances net out with the same sums used everywhere else. The gift
 * itself is never changed.
 */
final class ReverseGiftAction
{
    public function __construct(
        private readonly RecordGiftAction $recordGift,
        private readonly SplitAllocationService $allocator,
    ) {}

    /**
     * @param  int|null  $amountCents  The amount to reverse, as a positive number. Null reverses all that remains. Only a refund may be partial.
     * @param  DateTimeInterface|string|null  $reversedOn  Null dates an entry error back to the gift date and anything else today.
     * @param  string|null  $processorPaymentId  The processor's own identifier for the refund or dispute, if it issued one.
     *
     * @throws InvariantViolationException
     */
    public function handle(
        Gift $gift,
        ReversalReason $reason,
        ?int $amountCents = null,
        DateTimeInterface|string|null $reversedOn = null,
        ?string $memo = null,
        ?string $processor = null,
        ?string $processorPaymentId = null,
        ?User $reversedBy = null,
    ): Gift {
        return DB::transaction(function () use ($gift, $reason, $amountCents, $reversedOn, $memo, $processor, $processorPaymentId, $reversedBy): Gift {
            $original = Gift::query()->whereKey($gift->getKey())->lockForUpdate()->firstOrFail();

            if (! $original->isPosted() || $original->isReversal()) {
                throw new InvariantViolationException('Only a posted gift can be reversed.');
            }

            $earlier = $original->reversals()->posted()->orderBy('id')->get();
            $remainingCents = $original->amount_cents + (int) $earlier->sum('amount_cents');
            $amountCents ??= $remainingCents;

            if ($remainingCents <= 0) {
                throw new InvariantViolationException("Gift {$original->id} has already been reversed in full.");
            }

            if ($amountCents <= 0 || $amountCents > $remainingCents) {
                throw InvariantViolationException::reversalExceedsRemaining(
                    $original->id,
                    $amountCents,
                    $remainingCents,
                    $original->currency,
                );
            }

            if ($amountCents < $remainingCents && $reason !== ReversalReason::Refund) {
                throw new InvariantViolationException('Only a refund can reverse part of a gift.');
            }

            [$fairMarketValueCents, $taxDeductibleCents] = $this->benefitAndDeductible(
                $original,
                $earlier,
                $amountCents,
                $remainingCents,
            );

            return $this->recordGift->handle(new GiftData(
                donor: $original->donor,
                giftDate: $reversedOn ?? ($reason === ReversalReason::EntryError ? $original->gift_date : today()),
                amountCents: -$amountCents,
                paymentMethod: $original->payment_method,
                designations: $this->designations($original, $earlier, $amountCents),
                currency: $original->currency,
                fairMarketValueCents: -$fairMarketValueCents,
                taxDeductibleCents: -$taxDeductibleCents,
                processor: $processor,
                processorPaymentId: $processorPaymentId,
                assetDescription: $original->asset_description,
                memo: $memo,
                isAnonymous: $original->is_anonymous,
                pledge: $original->pledge,
                recurringPlan: $original->recurringPlan,
                givingPage: $original->givingPage,
                softCredits: $this->softCredits($original, $earlier, $amountCents, $remainingCents),
                recordedBy: $reversedBy,
                reverses: $original,
                reversalReason: $reason,
            ));
        });
    }

    /**
     * The benefit value and deductible amount to reverse, taken from what
     * remains of each so that a final reversal brings both to exactly zero.
     *
     * @param  Collection<int, Gift>  $earlier
     * @return array{int, int}
     */
    private function benefitAndDeductible(Gift $original, Collection $earlier, int $amountCents, int $remainingCents): array
    {
        $benefitLeft = $original->fair_market_value_cents + (int) $earlier->sum('fair_market_value_cents');
        $deductibleLeft = $original->tax_deductible_cents + (int) $earlier->sum('tax_deductible_cents');

        [$benefit, $deductible] = $this->allocator->allocate(
            $amountCents,
            [$benefitLeft, $deductibleLeft, $remainingCents - $benefitLeft - $deductibleLeft],
        );

        return [$benefit, $deductible];
    }

    /**
     * The reversal's designations: its amount shared across what remains of
     * each of the gift's designations.
     *
     * What remains is found by replaying the earlier reversals, which were
     * shared out the same way. A reversal of everything that remains
     * therefore brings every fund and campaign to exactly zero.
     *
     * @param  Collection<int, Gift>  $earlier
     * @return list<DesignationData>
     */
    private function designations(Gift $original, Collection $earlier, int $amountCents): array
    {
        $rows = $original->designations()->with(['fund', 'campaign'])->orderBy('id')->get();
        $left = array_values($rows->map(fn ($row): int => $row->amount_cents)->all());

        foreach ($earlier as $reversal) {
            $taken = $this->allocator->allocate(-$reversal->amount_cents, $left);
            $left = array_map(fn (int $cents, int $part): int => $cents - $part, $left, $taken);
        }

        $parts = $this->allocator->allocate($amountCents, $left);
        $designations = [];

        foreach ($rows->values() as $index => $row) {
            if ($parts[$index] !== 0) {
                $designations[] = new DesignationData($row->fund, -$parts[$index], $row->campaign);
            }
        }

        return $designations;
    }

    /**
     * The reversal's soft credits: the same share of what remains of each
     * soft credit as the reversal takes of what remains of the gift.
     *
     * @param  Collection<int, Gift>  $earlier
     * @return list<SoftCreditData>
     */
    private function softCredits(Gift $original, Collection $earlier, int $amountCents, int $remainingCents): array
    {
        $alreadyReversed = SoftCredit::query()
            ->whereIn('gift_id', $earlier->modelKeys())
            ->toBase()
            ->selectRaw('constituent_id, sum(amount_cents) as cents')
            ->groupBy('constituent_id')
            ->pluck('cents', 'constituent_id');

        $softCredits = [];

        foreach ($original->softCredits()->with('constituent')->orderBy('id')->get() as $softCredit) {
            $left = $softCredit->amount_cents + (int) $alreadyReversed->get($softCredit->constituent_id, 0);

            if ($left <= 0) {
                continue;
            }

            [$part] = $this->allocator->allocate($left, [$amountCents, $remainingCents - $amountCents]);

            if ($part !== 0) {
                $softCredits[] = new SoftCreditData($softCredit->constituent, $softCredit->type, -$part);
            }
        }

        return $softCredits;
    }
}
