<?php

declare(strict_types=1);

namespace App\Services\Receipts\Data;

use App\Enums\ReceiptChannel;

/**
 * How a receipt can reach one recipient.
 */
final readonly class DeliveryPlan
{
    /**
     * @param  string|null  $email  The address an emailed receipt goes to.
     * @param  string  $reason  Why this channel, in words a person can act on.
     */
    public function __construct(
        public ReceiptChannel $channel,
        public ?string $email,
        public string $reason,
    ) {}
}
