<?php

declare(strict_types=1);

namespace App\Actions\Gifts\Data;

use App\Enums\PaymentMethod;
use App\Enums\ReversalReason;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\GivingPage;
use App\Models\Pledge;
use App\Models\RecurringPlan;
use App\Models\User;
use DateTimeInterface;

/**
 * Everything needed to record one ledger entry.
 *
 * Only the first four values are required. A gift with one designation and
 * no other detail is a few lines:
 *
 *     new GiftData(
 *         donor: $donor,
 *         giftDate: '2026-06-01',
 *         amountCents: 5_000,
 *         paymentMethod: PaymentMethod::Check,
 *         designations: [new DesignationData($fund)],
 *     )
 *
 * No value here may hold a card number, bank account number, routing number,
 * or security code. A payment is identified by its check number or by the
 * identifier the processor issued.
 */
final readonly class GiftData
{
    /**
     * @param  int  $amountCents  Positive for a gift. Negative for a reversal.
     * @param  list<DesignationData>  $designations
     * @param  int  $fairMarketValueCents  The value of goods or services the donor received in return.
     * @param  int|null  $taxDeductibleCents  Null means the amount less the fair market value. Set it lower, down to zero, for a payment that is not deductible.
     * @param  string|null  $assetDescription  Required for stock and in-kind gifts.
     * @param  bool|null  $isAnonymous  Null means the donor's own preference.
     * @param  GiftBatch|null  $batch  A gift in a batch stays a draft and is posted with the batch.
     * @param  list<SoftCreditData>  $softCredits
     * @param  array<string, mixed>  $customFields
     * @param  bool  $asDraft  Keep a gift outside a batch as a draft instead of posting it.
     * @param  Gift|null  $reverses  The entry this reversal reverses.
     * @param  Gift|null  $replaces  The entry this corrected re-entry replaces.
     * @param  bool  $acknowledgedElsewhere  The donor was thanked and receipted before the gift came to DonorOS, so it asks for no receipt here.
     */
    public function __construct(
        public Constituent $donor,
        public DateTimeInterface|string $giftDate,
        public int $amountCents,
        public PaymentMethod $paymentMethod,
        public array $designations = [],
        public string $currency = 'USD',
        public int $fairMarketValueCents = 0,
        public ?int $taxDeductibleCents = null,
        public ?string $checkNumber = null,
        public DateTimeInterface|string|null $checkDate = null,
        public ?string $processor = null,
        public ?string $processorPaymentId = null,
        public ?string $assetDescription = null,
        public ?string $memo = null,
        public ?bool $isAnonymous = null,
        public ?GiftBatch $batch = null,
        public ?Pledge $pledge = null,
        public ?RecurringPlan $recurringPlan = null,
        public ?GivingPage $givingPage = null,
        public array $softCredits = [],
        public ?TributeData $tribute = null,
        public array $customFields = [],
        public ?User $recordedBy = null,
        public bool $asDraft = false,
        public ?Gift $reverses = null,
        public ?ReversalReason $reversalReason = null,
        public ?Gift $replaces = null,
        public bool $acknowledgedElsewhere = false,
    ) {}

    /**
     * A copy with some values changed, named as in the constructor.
     */
    public function with(mixed ...$changes): self
    {
        return new self(...array_merge(get_object_vars($this), $changes));
    }
}
