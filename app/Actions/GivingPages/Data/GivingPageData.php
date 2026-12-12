<?php

declare(strict_types=1);

namespace App\Actions\GivingPages\Data;

use App\Models\Campaign;
use App\Models\Fund;
use App\Models\GivingPage;

/**
 * A giving page as staff set it up.
 */
final readonly class GivingPageData
{
    /**
     * @param  string  $slug  The last part of the page's address: lower-case letters, digits, and hyphens.
     * @param  Fund|null  $fund  The fund every gift goes to. Null lets the donor choose among the funds offered to the public.
     * @param  list<int>  $presetAmounts  The amounts offered as buttons, in cents.
     * @param  bool  $isDefault  Whether the page also answers at /give.
     */
    public function __construct(
        public string $title,
        public string $slug,
        public ?string $intro = null,
        public ?Fund $fund = null,
        public ?Campaign $campaign = null,
        public array $presetAmounts = GivingPage::STANDARD_AMOUNTS,
        public bool $allowRecurring = true,
        public bool $allowFeeCoverage = true,
        public bool $isPublished = false,
        public bool $isDefault = false,
    ) {}
}
