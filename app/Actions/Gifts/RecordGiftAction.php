<?php

declare(strict_types=1);

namespace App\Actions\Gifts;

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\GiftData;
use App\Actions\Gifts\Data\SoftCreditData;
use App\Enums\GiftBatchStatus;
use App\Enums\GiftEntryType;
use App\Exceptions\InvariantViolationException;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Services\Gifts\SoftCreditRulesService;
use App\Services\Gifts\SplitAllocationService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Records a ledger entry with its designations, soft credits, and tribute.
 *
 * A gift on its own is posted in the same transaction. A gift in a batch
 * stays a draft until the batch is posted. Every entry is inserted as a draft
 * and posted by `PostGiftAction`, so every entry passes the same checks.
 */
final class RecordGiftAction
{
    /**
     * What a draft keeps when it is revised: where it came from and who keyed it.
     */
    private const array KEPT_ON_REVISION = [
        'entry_type',
        'batch_id',
        'reverses_gift_id',
        'reversal_reason',
        'replaces_gift_id',
        'created_by',
    ];

    public function __construct(
        private readonly PostGiftAction $postGift,
        private readonly SplitAllocationService $allocator,
        private readonly SoftCreditRulesService $softCreditRules,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(GiftData $data): Gift
    {
        $this->validate($data);

        $designations = $this->designationAmounts($data);
        $softCredits = $this->softCreditRules->resolve($data->donor->id, $data->amountCents, $data->softCredits);

        return DB::transaction(function () use ($data, $designations, $softCredits): Gift {
            if ($data->batch !== null) {
                $this->assertBatchAccepts($data->batch, $data);
            }

            $gift = Gift::create($this->attributes($data));

            $this->writeDetails($gift, $data, $designations, $softCredits);

            if ($data->batch !== null || $data->asDraft) {
                return $gift;
            }

            return $this->postGift->handle($gift, $data->recordedBy);
        });
    }

    /**
     * Replace everything about a draft with the given entry. The gift stays a
     * draft, in the batch it was keyed into, until it is posted.
     *
     * @throws InvariantViolationException
     */
    public function revise(Gift $draft, GiftData $data): Gift
    {
        if ($data->reverses !== null) {
            throw new InvariantViolationException('A reversal is recorded once and cannot be revised.');
        }

        $this->validate($data);

        $designations = $this->designationAmounts($data);
        $softCredits = $this->softCreditRules->resolve($data->donor->id, $data->amountCents, $data->softCredits);

        return DB::transaction(function () use ($draft, $data, $designations, $softCredits): Gift {
            $gift = Gift::query()->whereKey($draft->getKey())->lockForUpdate()->firstOrFail();

            if ($gift->isPosted() || $gift->isReversal()) {
                throw new InvariantViolationException("Gift {$gift->id} is posted. Reverse or adjust it instead.");
            }

            if ($gift->batch !== null) {
                $this->assertBatchAccepts($gift->batch, $data);
            }

            $gift->fill(Arr::except($this->attributes($data), self::KEPT_ON_REVISION))->save();

            $gift->designations()->delete();
            $gift->softCredits()->delete();
            $gift->tribute()->delete();

            $this->writeDetails($gift, $data, $designations, $softCredits);

            return $gift->unsetRelations();
        });
    }

    /**
     * @param  list<array{DesignationData, int}>  $designations
     * @param  list<array{SoftCreditData, int}>  $softCredits
     */
    private function writeDetails(Gift $gift, GiftData $data, array $designations, array $softCredits): void
    {
        foreach ($designations as [$designation, $amountCents]) {
            $gift->designations()->create([
                'fund_id' => $designation->fund->id,
                'campaign_id' => $designation->campaign?->id,
                'amount_cents' => $amountCents,
            ]);
        }

        foreach ($softCredits as [$softCredit, $amountCents]) {
            $gift->softCredits()->create([
                'constituent_id' => $softCredit->constituent->id,
                'type' => $softCredit->type,
                'amount_cents' => $amountCents,
                'created_by' => $data->recordedBy?->id,
            ]);
        }

        if ($data->tribute !== null) {
            $gift->tribute()->create($data->tribute->toAttributes());
        }
    }

    /**
     * The rules PostgreSQL also enforces with check constraints, applied here
     * so that they hold on every database and fail with a clear message.
     */
    private function validate(GiftData $data): void
    {
        $isReversal = $data->reverses !== null;
        $sign = $isReversal ? -1 : 1;
        $amountCents = $data->amountCents * $sign;
        $fairMarketValueCents = $data->fairMarketValueCents * $sign;

        if ($amountCents <= 0) {
            throw new InvariantViolationException(
                $isReversal ? 'A reversal amount must be less than zero.' : 'A gift amount must be greater than zero.',
            );
        }

        if ($isReversal !== ($data->reversalReason !== null)) {
            throw new InvariantViolationException('A reversal needs a reason, and only a reversal has one.');
        }

        if ($isReversal && $data->replaces !== null) {
            throw new InvariantViolationException('A reversal cannot replace another entry.');
        }

        if (preg_match('/^[A-Z]{3}$/', $data->currency) !== 1) {
            throw new InvariantViolationException('The currency must be a three-letter ISO 4217 code in upper case.');
        }

        if ($fairMarketValueCents < 0 || $fairMarketValueCents > $amountCents) {
            throw new InvariantViolationException('The fair market value must be between zero and the gift amount.');
        }

        if ($data->taxDeductibleCents !== null) {
            $taxDeductibleCents = $data->taxDeductibleCents * $sign;

            if ($taxDeductibleCents < 0 || $taxDeductibleCents > $amountCents - $fairMarketValueCents) {
                throw new InvariantViolationException(
                    'The tax-deductible amount must be between zero and the gift amount less the fair market value.',
                );
            }
        }

        if ($data->paymentMethod->isNonCash() && blank($data->assetDescription)) {
            throw new InvariantViolationException('A stock or in-kind gift needs a description of what was given.');
        }

        if (($data->processor === null) !== ($data->processorPaymentId === null)) {
            throw new InvariantViolationException('A processor and its payment identifier are recorded together.');
        }

        $pledge = $data->pledge ?? $data->recurringPlan?->pledge;

        if ($pledge !== null && $pledge->currency !== $data->currency) {
            throw new InvariantViolationException("The gift must be in the pledge's currency, {$pledge->currency}.");
        }

        if ($data->replaces !== null && $data->replaces->replacement()->exists()) {
            throw new InvariantViolationException("Gift {$data->replaces->id} has already been replaced by a corrected entry.");
        }
    }

    /**
     * Resolve each designation to an amount in cents with the gift's sign.
     *
     * A draft may be out of balance while it is being keyed, so the total is
     * not checked here. It is checked when the gift is posted.
     *
     * @return list<array{DesignationData, int}>
     */
    private function designationAmounts(GiftData $data): array
    {
        $designations = $data->designations;
        $count = count($designations);
        $withAmount = count(array_filter($designations, fn (DesignationData $row): bool => $row->amountCents !== null));
        $withShare = count(array_filter($designations, fn (DesignationData $row): bool => $row->share !== null));

        if ($count === 0) {
            return [];
        }

        if ($count === 1 && $withAmount === 0 && $withShare === 0) {
            return [[$designations[0], $data->amountCents]];
        }

        if ($withShare === $count && $withAmount === 0) {
            return $this->allocateShares($data);
        }

        if ($withAmount !== $count || $withShare !== 0) {
            throw new InvariantViolationException('Give every designation an amount, or give every designation a share.');
        }

        $resolved = [];

        foreach ($designations as $designation) {
            $amountCents = (int) $designation->amountCents;

            if (($amountCents <=> 0) !== ($data->amountCents <=> 0)) {
                throw new InvariantViolationException(
                    'Each designation needs an amount that is not zero and has the same sign as the gift.',
                );
            }

            $resolved[] = [$designation, $amountCents];
        }

        return $resolved;
    }

    /**
     * Split the gift amount by the designations' shares. A share too small to
     * receive a cent is dropped.
     *
     * @return list<array{DesignationData, int}>
     */
    private function allocateShares(GiftData $data): array
    {
        $shares = [];

        foreach ($data->designations as $designation) {
            $share = (int) $designation->share;

            if ($share < 0) {
                throw new InvariantViolationException('A designation share cannot be negative.');
            }

            $shares[] = $share;
        }

        if (array_sum($shares) === 0) {
            throw new InvariantViolationException('At least one designation share must be more than zero.');
        }

        $parts = $this->allocator->allocate(abs($data->amountCents), $shares);
        $sign = $data->amountCents <=> 0;
        $resolved = [];

        foreach ($data->designations as $index => $designation) {
            if ($parts[$index] !== 0) {
                $resolved[] = [$designation, $parts[$index] * $sign];
            }
        }

        return $resolved;
    }

    private function assertBatchAccepts(GiftBatch $batch, GiftData $data): void
    {
        $batch = GiftBatch::query()->whereKey($batch->getKey())->lockForUpdate()->firstOrFail();

        if ($batch->status !== GiftBatchStatus::Open) {
            throw new InvariantViolationException("Batch {$batch->id} is not open, so gifts cannot be added to it.");
        }

        if ($batch->currency !== $data->currency) {
            throw new InvariantViolationException("Every gift in batch {$batch->id} must be in {$batch->currency}.");
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(GiftData $data): array
    {
        $attributes = [
            'entry_type' => $data->reverses === null ? GiftEntryType::Gift : GiftEntryType::Reversal,
            'donor_id' => $data->donor->id,
            'gift_date' => $data->giftDate,
            'amount_cents' => $data->amountCents,
            'currency' => $data->currency,
            'fair_market_value_cents' => $data->fairMarketValueCents,
            'tax_deductible_cents' => $data->taxDeductibleCents ?? $data->amountCents - $data->fairMarketValueCents,
            'payment_method' => $data->paymentMethod,
            'check_number' => $data->checkNumber,
            'check_date' => $data->checkDate,
            'processor' => $data->processor,
            'processor_payment_id' => $data->processorPaymentId,
            'asset_description' => $data->assetDescription,
            'memo' => $data->memo,
            'is_anonymous' => $data->isAnonymous ?? $data->donor->anonymous_donor,
            'batch_id' => $data->batch?->id,
            'pledge_id' => ($data->pledge ?? $data->recurringPlan?->pledge)?->id,
            'recurring_plan_id' => $data->recurringPlan?->id,
            'giving_page_id' => $data->givingPage?->id,
            'acknowledged_elsewhere' => $data->acknowledgedElsewhere,
            'reverses_gift_id' => $data->reverses?->id,
            'reversal_reason' => $data->reversalReason,
            'replaces_gift_id' => $data->replaces?->id,
            'created_by' => $data->recordedBy?->id,
        ];

        if ($data->customFields !== []) {
            $attributes['custom_fields'] = $data->customFields;
        }

        return $attributes;
    }
}
