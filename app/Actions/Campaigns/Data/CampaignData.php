<?php

declare(strict_types=1);

namespace App\Actions\Campaigns\Data;

use App\Models\Campaign;
use DateTimeInterface;

/**
 * A campaign or an appeal as staff set it up.
 */
final readonly class CampaignData
{
    /**
     * @param  string|null  $code  A short code for data entry, which no other campaign has.
     * @param  Campaign|null  $parent  The campaign this one is part of, when it is an appeal.
     * @param  int|null  $goalCents  What it sets out to raise. Null means it has no goal.
     * @param  string|null  $currency  Null gives a new campaign the organization's currency, and leaves one on file as it is.
     */
    public function __construct(
        public string $name,
        public ?string $code = null,
        public ?Campaign $parent = null,
        public DateTimeInterface|string|null $startsOn = null,
        public DateTimeInterface|string|null $endsOn = null,
        public ?int $goalCents = null,
        public ?string $description = null,
        public ?string $currency = null,
    ) {}
}
