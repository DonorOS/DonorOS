<?php

declare(strict_types=1);

namespace DonorOS\VolunteerHours\Services;

use App\Services\Giving\Data\Period;
use App\Services\Organization\OrganizationSettingsService;
use DonorOS\VolunteerHours\Models\Shift;

/**
 * The hours people have given.
 *
 * The profile, the view, and the AI tool all take their figures from here,
 * so that they never disagree. A page or a Blade view shows what it is
 * given, and adds nothing up itself.
 *
 * "This year" is the organization's fiscal year, as it is everywhere in
 * DonorOS. A figure about giving would come from `App\Services\Giving`.
 */
final class HoursService
{
    public function __construct(
        private readonly OrganizationSettingsService $organization,
    ) {}

    public function thisYear(): Period
    {
        return $this->organization->fiscalYear();
    }

    /**
     * @param  int|null  $constituentId  One person, or null for everyone.
     */
    public function minutes(Period $period, ?int $constituentId = null): int
    {
        return (int) $period->constrain(Shift::query(), 'worked_on')
            ->when($constituentId !== null, fn ($shifts) => $shifts->where('constituent_id', $constituentId))
            ->sum('minutes');
    }

    /**
     * How many people gave time in a period.
     */
    public function volunteers(Period $period): int
    {
        return $period->constrain(Shift::query(), 'worked_on')->distinct()->count('constituent_id');
    }

    /**
     * Minutes as a person reads them, such as "2 h 30 min".
     */
    public function format(int $minutes): string
    {
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return match (true) {
            $rest === 0 => number_format($hours).' h',
            $hours === 0 => "{$rest} min",
            default => number_format($hours)." h {$rest} min",
        };
    }
}
