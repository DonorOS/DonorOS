<?php

declare(strict_types=1);

namespace App\Actions\Gifts\Data;

use App\Enums\PaymentMethod;
use App\Models\Campaign;
use App\Models\Fund;
use DateTimeInterface;

/**
 * A batch's header: what it is called, when it is deposited, what each new
 * row starts from, and the control totals from the tally sheet.
 */
final readonly class GiftBatchData
{
    /**
     * @param  DateTimeInterface|string|null  $depositDate  Null means today.
     * @param  int|null  $expectedCount  The number of gifts on the tally sheet. Null means it is not checked.
     * @param  int|null  $expectedTotalCents  The total on the tally sheet. Null means it is not checked.
     */
    public function __construct(
        public ?string $name = null,
        public DateTimeInterface|string|null $depositDate = null,
        public PaymentMethod $defaultPaymentMethod = PaymentMethod::Check,
        public ?Fund $defaultFund = null,
        public ?Campaign $defaultCampaign = null,
        public ?int $expectedCount = null,
        public ?int $expectedTotalCents = null,
        public string $currency = 'USD',
    ) {}
}
