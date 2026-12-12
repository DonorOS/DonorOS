<?php

declare(strict_types=1);

namespace App\Services\Timeline\Data;

use App\Enums\TimelineEntryType;
use App\Models\Gift;
use App\Models\Interaction;
use App\Models\SoftCredit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * One entry on a profile's timeline: a gift, a soft credit on someone else's
 * gift, or an interaction.
 */
final readonly class TimelineEntry
{
    /**
     * @param  Collection<int, SoftCredit>  $softCredits  For a soft credit entry, the credits the profile holds on the gift.
     * @param  int  $creditedCents  For a soft credit entry, those credits added together and capped at the gift amount.
     */
    public function __construct(
        public TimelineEntryType $type,
        public string $key,
        public CarbonImmutable $at,
        public ?Gift $gift = null,
        public Collection $softCredits = new Collection,
        public int $creditedCents = 0,
        public ?Interaction $interaction = null,
    ) {}
}
