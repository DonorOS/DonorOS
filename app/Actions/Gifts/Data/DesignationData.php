<?php

declare(strict_types=1);

namespace App\Actions\Gifts\Data;

use App\Models\Campaign;
use App\Models\Fund;

/**
 * One part of a gift's split: the fund the money goes to, the campaign it is
 * attributed to, and how much.
 *
 * Give every designation of a gift an amount, or give every one a share. A
 * gift with a single designation needs neither: it takes the whole amount.
 */
final readonly class DesignationData
{
    /**
     * @param  int|null  $amountCents  In the gift's currency, with the gift's sign.
     * @param  int|null  $share  A relative weight, such as 60 beside 40.
     */
    public function __construct(
        public Fund $fund,
        public ?int $amountCents = null,
        public ?Campaign $campaign = null,
        public ?int $share = null,
    ) {}

    /**
     * A designation entered as a share of the gift, such as a percentage.
     * Shares are allocated cent by cent so that they total the gift amount.
     */
    public static function share(Fund $fund, int $share, ?Campaign $campaign = null): self
    {
        return new self($fund, campaign: $campaign, share: $share);
    }
}
