<?php

declare(strict_types=1);

namespace App\Actions\Mcp\Data;

use App\Enums\PaymentMethod;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\GiftBatch;

/**
 * A gift an AI connection keys into an open batch. What is left out is
 * taken from the batch's defaults, and the organization's default fund.
 */
final readonly class DraftGiftData
{
    public function __construct(
        public GiftBatch $batch,
        public Constituent $donor,
        public int $amountCents,
        public ?string $giftDate = null,
        public ?PaymentMethod $paymentMethod = null,
        public ?string $checkNumber = null,
        public ?Fund $fund = null,
        public ?Campaign $campaign = null,
        public ?string $memo = null,
    ) {}
}
