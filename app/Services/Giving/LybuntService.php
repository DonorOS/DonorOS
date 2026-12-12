<?php

declare(strict_types=1);

namespace App\Services\Giving;

use App\Models\Gift;
use App\Services\Giving\Data\LapsedDonor;
use App\Services\Giving\Data\Period;
use Carbon\CarbonImmutable;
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
        return DB::query()
            ->fromSub($this->donorTotals($previous), 'previous')
            ->whereNotIn('donor_id', DB::query()->fromSub($this->donorTotals($current), 'current')->select('donor_id'))
            ->orderByDesc('cents')
            ->orderBy('donor_id')
            ->get()
            ->map(fn (stdClass $row): LapsedDonor => new LapsedDonor(
                constituentId: (int) $row->donor_id,
                currency: (string) $row->currency,
                previousCents: (int) $row->cents,
                lastGiftOn: CarbonImmutable::parse(substr((string) $row->last_gift_on, 0, 10)),
            ));
    }

    /**
     * Each donor's net giving in the period, for donors whose total is above
     * zero. The last gift date is that of the latest gift still standing, so
     * a returned payment or a refund never counts as a gift.
     */
    private function donorTotals(Period $period): Builder
    {
        $query = Gift::query()->posted();

        $netPerGift = $period->constrain($query, 'gift_date')
            ->toBase()
            ->selectRaw('donor_id, currency, sum(amount_cents) as net_cents, min(gift_date) as gift_date')
            ->groupByRaw('donor_id, currency, coalesce(reverses_gift_id, id)');

        return DB::query()
            ->fromSub($netPerGift, 'net')
            ->selectRaw('donor_id, currency, sum(net_cents) as cents, max(case when net_cents > 0 then gift_date end) as last_gift_on')
            ->groupBy('donor_id', 'currency')
            ->havingRaw('sum(net_cents) > 0');
    }
}
