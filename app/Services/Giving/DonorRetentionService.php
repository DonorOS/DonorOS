<?php

declare(strict_types=1);

namespace App\Services\Giving;

use App\Models\Gift;
use App\Services\Giving\Data\DonorRetention;
use App\Services\Giving\Data\Period;
use App\Services\Giving\Data\RetainedDonors;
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
            retainedDonors: $this->count($this->retainedIn($previous, $current)),
            newDonors: $this->count(
                $this->donors($current)->whereNotExists(fn (Builder $before) => $before
                    ->fromSub($this->totals($earlier), 'earlier')
                    ->whereColumn('earlier.donor_id', 'gave.donor_id')),
            ),
        );
    }

    /**
     * How many of the earlier period's donors gave again in the later one.
     * Unlike `between()`, it reads only the two periods' gifts, so it costs
     * the same however long the ledger's history.
     */
    public function retained(Period $previous, Period $current): RetainedDonors
    {
        return new RetainedDonors(
            previousDonors: $this->count($this->donors($previous)),
            retainedDonors: $this->count($this->retainedIn($previous, $current)),
        );
    }

    /**
     * The ids of the later period's donors who also gave in the earlier one.
     */
    private function retainedIn(Period $previous, Period $current): Builder
    {
        return $this->donors($current)->whereIn('gave.donor_id', $this->donors($previous));
    }

    /**
     * The ids of the donors who gave in the period.
     */
    private function donors(Period $period): Builder
    {
        return DB::query()->fromSub($this->totals($period), 'gave')->select('gave.donor_id')->distinct();
    }

    /**
     * Each donor's net giving in the period in each currency, where it came
     * to more than zero.
     */
    private function totals(Period $period): Builder
    {
        return $period->constrain(Gift::query()->posted(), 'gift_date')
            ->toBase()
            ->select('donor_id')
            ->groupBy('donor_id', 'currency')
            ->havingRaw('sum(amount_cents) > 0');
    }

    private function count(Builder $donors): int
    {
        return DB::query()->fromSub($donors, 'donors')->count();
    }
}
