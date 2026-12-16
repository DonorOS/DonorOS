<?php

declare(strict_types=1);

namespace App\Services\Stewardship;

use App\Enums\StewardshipCueType;
use App\Models\Constituent;
use App\Services\Stewardship\Data\StewardshipCue;
use App\Services\Views\OperationalViewService;
use Illuminate\Database\Eloquent\Builder;

/**
 * The donors worth getting in touch with now, as counts with the lists
 * behind them. Each cue is one of the pinned views, counted in the
 * database. It sits beside the stewardship queue and creates no task.
 */
final class StewardshipCuesService
{
    public function __construct(
        private readonly OperationalViewService $views,
    ) {}

    /**
     * Every cue with how many it concerns, in the order of the cases.
     *
     * @return list<StewardshipCue>
     */
    public function cues(): array
    {
        return array_map(fn (StewardshipCueType $type): StewardshipCue => $this->cue($type), StewardshipCueType::cases());
    }

    /**
     * The cues that concern someone today.
     *
     * @return list<StewardshipCue>
     */
    public function waiting(): array
    {
        return array_values(array_filter($this->cues(), fn (StewardshipCue $cue): bool => $cue->count > 0));
    }

    public function find(string $key): ?StewardshipCue
    {
        $type = StewardshipCueType::tryFrom($key);

        return $type === null ? null : $this->cue($type);
    }

    /**
     * The donors behind a cue, with `period_cents`, `lifetime_cents`, and
     * `last_gift_on` as the pinned views carry them. A donor with two
     * recurring gifts that need attention, or two with a card that is
     * expiring, is listed once.
     *
     * @return Builder<Constituent>
     */
    public function donors(StewardshipCueType $type): Builder
    {
        return match ($type) {
            StewardshipCueType::FirstTimeDonors => $this->views->firstTimeDonorsNotReceipted(),
            StewardshipCueType::LapsedDonors => $this->views->lybunt(),
            StewardshipCueType::RecurringAttention => $this->views->donorsOfTroubledRecurringPlans(),
            StewardshipCueType::ExpiringCards => $this->views->donorsWithExpiringCards(),
        };
    }

    private function cue(StewardshipCueType $type): StewardshipCue
    {
        return new StewardshipCue($type, match ($type) {
            StewardshipCueType::FirstTimeDonors => $this->views->firstTimeDonorsNotReceipted()->count(),
            StewardshipCueType::LapsedDonors => $this->views->lybuntCount(),
            StewardshipCueType::RecurringAttention => $this->views->troubledRecurringPlans()->count(),
            StewardshipCueType::ExpiringCards => $this->views->plansWithExpiringCards()->count(),
        });
    }
}
