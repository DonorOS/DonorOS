<?php

declare(strict_types=1);

namespace App\Services\Giving;

use App\Enums\GiftStatus;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\Household;
use App\Models\SoftCredit;
use App\Services\Giving\Data\GivingSummary;
use App\Services\Giving\Data\Period;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Giving totals for one constituent or one household.
 *
 * Hard credit and soft credit are totalled in separate queries and never
 * joined, so a gift with several designations or several soft credits is
 * counted once. A household is credited at most once per gift, and never for
 * more than the gift.
 */
final class GivingSummaryService
{
    /**
     * The constituent's giving, keyed by currency.
     *
     * @return Collection<string, GivingSummary>
     */
    public function forConstituent(Constituent $constituent, ?Period $period = null): Collection
    {
        $period ??= Period::allTime();

        $hard = $this->hardCredit(
            Gift::query()->where('donor_id', $constituent->id),
            $period,
        );

        $softQuery = $this->postedSoftCredits($period)
            ->where('soft_credits.constituent_id', $constituent->id);

        $soft = $softQuery
            ->toBase()
            ->selectRaw('gifts.currency, sum(soft_credits.amount_cents) as cents')
            ->groupBy('gifts.currency')
            ->pluck('cents', 'currency');

        return $this->combine($hard, $soft);
    }

    /**
     * The household's giving, keyed by currency: the gifts its current
     * members made, and the soft credits its members hold on other people's
     * gifts.
     *
     * When a member is the donor, soft credits to other members on that gift
     * are ignored. Otherwise the members' soft credits on a gift are capped
     * at the gift amount.
     *
     * @return Collection<string, GivingSummary>
     */
    public function forHousehold(Household $household, ?Period $period = null): Collection
    {
        $period ??= Period::allTime();
        $members = Constituent::query()->where('household_id', $household->id)->select('id');

        $hard = $this->hardCredit(
            Gift::query()->whereIn('donor_id', $members),
            $period,
        );

        $perGift = $this->postedSoftCredits($period)
            ->whereIn('soft_credits.constituent_id', $members)
            ->whereNotIn('gifts.donor_id', $members)
            ->toBase()
            ->selectRaw('gifts.currency, gifts.amount_cents as gift_cents, sum(soft_credits.amount_cents) as cents')
            ->groupBy('soft_credits.gift_id', 'gifts.currency', 'gifts.amount_cents');

        $soft = DB::query()
            ->fromSub($perGift, 'credited')
            ->selectRaw('currency, sum(case when abs(cents) > abs(gift_cents) then gift_cents else cents end) as cents')
            ->groupBy('currency')
            ->pluck('cents', 'currency');

        return $this->combine($hard, $soft);
    }

    /**
     * Hard credit by currency: the net amount, the net tax-deductible
     * amount, the number of gifts that net to more than zero, and the first
     * and last dates of those gifts.
     *
     * @param  Builder<Gift>  $gifts
     * @return Collection<string, stdClass>
     */
    private function hardCredit(Builder $gifts, Period $period): Collection
    {
        $netPerGift = $period->constrain($gifts->posted(), 'gift_date')
            ->toBase()
            ->selectRaw('coalesce(reverses_gift_id, id) as original_id, currency, sum(amount_cents) as net_cents, sum(tax_deductible_cents) as deductible_cents, min(gift_date) as gift_date')
            ->groupByRaw('coalesce(reverses_gift_id, id), currency');

        return DB::query()
            ->fromSub($netPerGift, 'net')
            ->selectRaw(<<<'SQL'
                currency,
                sum(net_cents) as cents,
                sum(deductible_cents) as tax_deductible_cents,
                sum(case when net_cents > 0 then 1 else 0 end) as gift_count,
                min(case when net_cents > 0 then gift_date end) as first_gift_on,
                max(case when net_cents > 0 then gift_date end) as last_gift_on
                SQL)
            ->groupBy('currency')
            ->get()
            ->keyBy(fn (stdClass $row): string => (string) $row->currency);
    }

    /**
     * Soft credits on posted gifts in the period, joined to their gifts.
     *
     * @return Builder<SoftCredit>
     */
    private function postedSoftCredits(Period $period): Builder
    {
        $query = SoftCredit::query()
            ->join('gifts', 'gifts.id', '=', 'soft_credits.gift_id')
            ->where('gifts.status', GiftStatus::Posted);

        return $period->constrain($query, 'gifts.gift_date');
    }

    /**
     * @param  Collection<string, stdClass>  $hard
     * @param  Collection<array-key, mixed>  $soft
     * @return Collection<string, GivingSummary>
     */
    private function combine(Collection $hard, Collection $soft): Collection
    {
        /** @var Collection<string, GivingSummary> $summaries */
        $summaries = new Collection;

        $currencies = $hard->keys()->merge($soft->keys())->map(fn (mixed $currency): string => (string) $currency)->unique()->sort();

        foreach ($currencies as $currency) {
            $row = $hard->get($currency);

            $summaries->put($currency, new GivingSummary(
                currency: $currency,
                hardCreditCents: (int) ($row->cents ?? 0),
                softCreditCents: (int) $soft->get($currency, 0),
                giftCount: (int) ($row->gift_count ?? 0),
                firstGiftOn: isset($row->first_gift_on) ? CarbonImmutable::parse(substr((string) $row->first_gift_on, 0, 10)) : null,
                lastGiftOn: isset($row->last_gift_on) ? CarbonImmutable::parse(substr((string) $row->last_gift_on, 0, 10)) : null,
                taxDeductibleCents: (int) ($row->tax_deductible_cents ?? 0),
            ));
        }

        return $summaries;
    }
}
