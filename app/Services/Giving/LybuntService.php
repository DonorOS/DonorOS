<?php

declare(strict_types=1);

namespace App\Services\Giving;

use App\Models\Gift;
use App\Services\Giving\Data\LapsedDonor;
use App\Services\Giving\Data\Period;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Finds lapsed donors: those who gave last year but not this year, often
 * called LYBUNT.
 *
 * A donor gave in a period when their posted gifts in it, net of reversals,
 * total more than zero. Only hard credit counts: a person recognized for
 * someone else's gift has not given.
 */
final class LybuntService
{
    /**
     * Donors who gave in the year before `$year` and have not given in `$year`.
     *
     * @return Collection<int, LapsedDonor>
     */
    public function forYear(int $year): Collection
    {
        return $this->between(Period::year($year - 1), Period::year($year));
    }

    /**
     * Donors who gave in the earlier period and not in the later one, largest
     * earlier total first.
     *
     * @return Collection<int, LapsedDonor>
     */
    public function between(Period $previous, Period $current): Collection
    {
        return $this->lapsedQuery($previous, $current)
            ->orderByDesc('cents')
            ->orderBy('donor_id')
            ->get()
            ->map(fn (stdClass $row): LapsedDonor => LapsedDonor::fromRow($row));
    }

    /**
     * The donors who gave in the earlier period and not in the later one,
     * as a query: one row for a donor and currency, with `donor_id`,
     * `currency`, `cents` (their giving in the earlier period), and
     * `last_gift_on`. Filter, count, sort, and page it in the database,
     * and read a row with `LapsedDonor::fromRow()`. A list of every lapsed
     * donor's id does not fit in a query once there are tens of thousands.
     *
     * A donor's giving in a period is one sum. The date of their last gift
     * takes each gift net of its reversals, so it is worked out for the
     * rows that are read and for no others: a count, a total, or a list of
     * ids never asks for it.
     */
    public function lapsedQuery(Period $previous, Period $current): Builder
    {
        $lapsed = DB::query()
            ->fromSub($this->donorTotals($previous), 'previous')
            ->select('previous.donor_id', 'previous.currency', 'previous.cents')
            ->selectSub($this->lastStandingGiftOn($previous), 'last_gift_on')
            ->whereNotExists(fn (Builder $query) => $query
                ->fromSub($this->donorTotals($current), 'current')
                ->whereColumn('current.donor_id', 'previous.donor_id'));

        return DB::query()->fromSub($lapsed, 'lapsed');
    }

    /**
     * How many donors gave in the earlier period and not in the later one,
     * in one currency or in any. Nothing is loaded.
     */
    public function count(Period $previous, Period $current, ?string $currency = null): int
    {
        return $this->lapsedQuery($previous, $current)
            ->when($currency !== null, fn (Builder $query): Builder => $query->where('currency', $currency))
            ->count();
    }

    /**
     * Each donor's net giving in the period, for donors whose total is
     * above zero. A reversal is a negative entry, so the sum is the net.
     */
    private function donorTotals(Period $period): Builder
    {
        $query = Gift::query()->posted();

        return $period->constrain($query, 'gift_date')
            ->toBase()
            ->selectRaw('donor_id, currency, sum(amount_cents) as cents')
            ->groupBy('donor_id', 'currency')
            ->havingRaw('sum(amount_cents) > 0');
    }

    /**
     * The date of the latest gift in the period that still stands, for the
     * donor and currency of the `previous` row around it. Each gift is
     * taken net of its reversals in the period, so a returned payment or a
     * refund never counts as a gift.
     */
    private function lastStandingGiftOn(Period $period): Builder
    {
        $query = Gift::query()->posted();

        $netPerGift = $period->constrain($query, 'gift_date')
            ->toBase()
            ->whereColumn('gifts.donor_id', 'previous.donor_id')
            ->whereColumn('gifts.currency', 'previous.currency')
            ->selectRaw('sum(amount_cents) as net_cents, min(gift_date) as gift_date')
            ->groupByRaw('coalesce(reverses_gift_id, id)');

        return DB::query()
            ->fromSub($netPerGift, 'net')
            ->selectRaw('max(case when net_cents > 0 then gift_date end)');
    }
}
