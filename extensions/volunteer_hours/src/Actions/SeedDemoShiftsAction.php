<?php

declare(strict_types=1);

namespace DonorOS\VolunteerHours\Actions;

use App\Contracts\Extensions\PublicDemo;
use App\Enums\ConstituentType;
use App\Models\Constituent;
use Carbon\CarbonImmutable;
use DonorOS\VolunteerHours\Models\Shift;
use Illuminate\Support\Facades\DB;

/**
 * Gives a public demo a few shifts to look at, logged by the same action the
 * workspace uses. It does nothing anywhere else, or where a shift is on file.
 */
final class SeedDemoShiftsAction
{
    /**
     * Days ago, minutes, and what was done.
     */
    private const array SHIFTS = [
        [3, 180, 'Packing holiday boxes'],
        [10, 120, 'Sorting donated food'],
        [17, 150, 'Front desk'],
        [24, 240, 'Harvest Gala setup'],
        [38, 90, 'Tutoring'],
        [52, 120, 'Delivery route'],
    ];

    public function __construct(
        private readonly PublicDemo $demo,
        private readonly LogShiftAction $log,
    ) {}

    /**
     * @return int How many were added.
     */
    public function handle(): int
    {
        if (! $this->demo->isEnabled() || Shift::query()->exists()) {
            return 0;
        }

        $people = Constituent::query()->active()->where('type', ConstituentType::Individual)->orderBy('id')->limit(4)->get();

        return DB::transaction(function () use ($people): int {
            $added = 0;

            foreach ($people as $place => $person) {
                foreach (self::SHIFTS as $shift => [$daysAgo, $minutes, $activity]) {
                    // Not everyone works every shift.
                    if (($shift + $place) % 2 === 0) {
                        $this->log->handle($person, CarbonImmutable::today()->subDays($daysAgo + $place), $minutes, $activity);
                        $added++;
                    }
                }
            }

            return $added;
        });
    }
}
