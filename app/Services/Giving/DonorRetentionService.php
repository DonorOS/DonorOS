<?php

declare(strict_types=1);

namespace App\Services\Giving;

use App\Models\Gift;
use App\Services\Giving\Data\DonorRetention;
use App\Services\Giving\Data\Period;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Measures donor retention from one calendar year to the next.
 *
 * A donor gave in a period when their posted gifts in it, net of reversals,
 * total more than zero. Only hard credit counts.
 */
final class DonorRetentionService
{
    /**
     * Retention into `$year` from the year before it.
     */
    public function forYear(int $year): DonorRetention
    {
        return $this->between(Period::year($year - 1), Period::year($year));
    }

    /**
     * Retention into the later period from the earlier one, such as two
     * fiscal years. A new donor is one who never gave before the later period.
     */
    public function between(Period $previous, Period $current): DonorRetention
    {
        $start = CarbonImmutable::parse((string) $current->from);
        $earlier = Period::before($start);

        return new DonorRetention(
            year: $start->year,
            previousDonors: $this->count($this->donors($previous)),
            currentDonors: $this->count($this->donors($current)),
            retainedDonors: $this->count(
                $this->donors($current)->whereIn('donor_id', $this->donors($previous)),
            ),
            newDonors: $this->count(
                $this->donors($current)->whereNotIn('donor_id', $this->donors($earlier)),
            ),
        );
    }

    /**
     * The ids of the donors who gave in the period.
     */
    private function donors(Period $period): Builder
    {
        $query = Gift::query()->posted();

        $totals = $period->constrain($query, 'gift_date')
            ->toBase()
            ->select('donor_id')
            ->groupBy('donor_id', 'currency')
            ->havingRaw('sum(amount_cents) > 0');

        return DB::query()->fromSub($totals, 'gave')->select('donor_id')->distinct();
    }

    private function count(Builder $donors): int
    {
        return DB::query()->fromSub($donors, 'donors')->count();
    }
}
