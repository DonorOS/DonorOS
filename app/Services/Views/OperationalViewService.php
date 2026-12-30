<?php

declare(strict_types=1);

namespace App\Services\Views;

use App\Enums\PaymentMethod;
use App\Enums\PledgeStatus;
use App\Enums\RecurringPlanStatus;
use App\Enums\StewardshipCueType;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\Pledge;
use App\Models\RecurringPlan;
use App\Services\Giving\Data\Period;
use App\Services\Giving\LybuntService;
use App\Services\Organization\OrganizationSettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The queries behind the pinned operational views. Each returns a query, so
 * a table can search, sort, and page it, and an export can read all of it.
 *
 * Views of constituents carry three extra columns: `period_cents`, the hard
 * credit in the period the view is about; `lifetime_cents`; and
 * `last_gift_on`. Amounts are in the organization's base currency.
 */
final class OperationalViewService
{
    /**
     * What a donor gives in twelve months to count as a major donor.
     */
    public const int MAJOR_DONOR_CENTS = 100_000;

    public function __construct(
        private readonly OrganizationSettingsService $organization,
        private readonly LybuntService $lybunt,
    ) {}

    /**
     * Constituents in use who have given since the start of the last fiscal year.
     *
     * @return Builder<Constituent>
     */
    public function activeDonors(): Builder
    {
        $period = Period::between(
            (string) $this->organization->previousFiscalYear()->from,
            CarbonImmutable::today(),
        );

        return $this->withGivingColumns(Constituent::query()->active(), $period)
            ->whereGave($period, $this->organization->currency());
    }

    /**
     * Constituents in use who gave the major donor amount or more in the
     * last twelve months.
     *
     * @return Builder<Constituent>
     */
    public function majorDonors(): Builder
    {
        $period = $this->lastTwelveMonths();

        return $this->withGivingColumns(Constituent::query()->active(), $period)
            ->whereGave($period, $this->organization->currency(), self::MAJOR_DONOR_CENTS);
    }

    /**
     * Constituents in use who gave last fiscal year and have not given in
     * this one. `period_cents` is what they gave last fiscal year.
     *
     * @return Builder<Constituent>
     */
    public function lybunt(): Builder
    {
        return $this->withGivingColumns($this->lapsed(), $this->organization->previousFiscalYear());
    }

    /**
     * How many constituents the LYBUNT view lists. No row is loaded.
     */
    public function lybuntCount(): int
    {
        return $this->lapsed()->count();
    }

    /**
     * Constituents in use whose first gift that stands came in the last
     * twelve months and is on no receipt in force. `first_gift_on` is the
     * date of that gift, and `period_cents` what they gave in those months.
     *
     * A first gift that was reversed in full is no first gift: the next one
     * that stands is. A donor whose first gift was acknowledged before it
     * was imported is not listed.
     *
     * @return Builder<Constituent>
     */
    public function firstTimeDonorsNotReceipted(): Builder
    {
        $period = $this->lastTwelveMonths();

        return $this->withGivingColumns(Constituent::query()->active(), $period)
            ->addSelect(['first_gift_on' => $this->firstStandingGift()->select('gifts.gift_date')])
            ->whereHas('gifts', fn (Builder $gift) => $period
                ->constrain($gift->unacknowledged(), 'gifts.gift_date')
                ->where('gifts.id', '=', $this->firstStandingGift()->select('gifts.id')));
    }

    /**
     * Recurring plans whose last charge failed.
     *
     * @return Builder<RecurringPlan>
     */
    public function troubledRecurringPlans(): Builder
    {
        return RecurringPlan::query()
            ->whereIn('status', [RecurringPlanStatus::Failed, RecurringPlanStatus::PastDue])
            ->with(['constituent.primaryEmail', 'constituent.primaryPhone', 'fund']);
    }

    /**
     * The constituents whose recurring plans those are, each listed once.
     * `period_cents` is what they gave in the last twelve months, and
     * `troubled_plans_count` how many of their plans need attention.
     *
     * @return Builder<Constituent>
     */
    public function donorsOfTroubledRecurringPlans(): Builder
    {
        $troubled = fn (Builder $plan): Builder => $plan->whereIn('status', [RecurringPlanStatus::Failed, RecurringPlanStatus::PastDue]);

        return $this->withGivingColumns(Constituent::query()->whereHas('recurringPlans', $troubled), $this->lastTwelveMonths())
            ->withCount(['recurringPlans as troubled_plans_count' => $troubled]);
    }

    /**
     * Active recurring plans paid by a card that has expired, or expires
     * within `StewardshipCueType::CARD_EXPIRY_DAYS` days, as the gateway
     * last reported it. A plan whose charge has failed is in
     * `troubledRecurringPlans()`, not here.
     *
     * @return Builder<RecurringPlan>
     */
    public function plansWithExpiringCards(): Builder
    {
        return $this->withExpiringCard(RecurringPlan::query())
            ->with(['constituent.primaryEmail', 'constituent.primaryPhone', 'fund']);
    }

    /**
     * The constituents whose recurring plans those are, each listed once.
     * `period_cents` is what they gave in the last twelve months, and
     * `expiring_cards_count` how many of their plans have such a card.
     *
     * @return Builder<Constituent>
     */
    public function donorsWithExpiringCards(): Builder
    {
        $expiring = fn (Builder $plan): Builder => $this->withExpiringCard($plan);

        return $this->withGivingColumns(Constituent::query()->whereHas('recurringPlans', $expiring), $this->lastTwelveMonths())
            ->withCount(['recurringPlans as expiring_cards_count' => $expiring]);
    }

    /**
     * Gifts that stand and have no receipt in force.
     *
     * @return Builder<Gift>
     */
    public function unacknowledgedGifts(): Builder
    {
        return Gift::query()
            ->unacknowledged()
            ->with(['donor', 'designations.fund', 'designations.campaign']);
    }

    /**
     * Pledges that are still being paid.
     *
     * @return Builder<Pledge>
     */
    public function openPledges(): Builder
    {
        return Pledge::query()
            ->where('status', PledgeStatus::Active)
            ->with(['constituent', 'fund', 'campaign']);
    }

    /**
     * Constituents in use who gave last fiscal year and not in this one.
     * The lapsed donors are a subquery, so the statement is the same size
     * however many there are.
     *
     * @return Builder<Constituent>
     */
    private function lapsed(): Builder
    {
        $lapsed = $this->lybunt
            ->lapsedQuery($this->organization->previousFiscalYear(), $this->organization->fiscalYear())
            ->where('currency', $this->organization->currency())
            ->select('donor_id');

        return Constituent::query()->active()->whereIn('constituents.id', $lapsed);
    }

    /**
     * The earliest gift that stands of the constituent in the query around
     * it, by gift date and then by the order the gifts were entered.
     *
     * @return Builder<Gift>
     */
    private function firstStandingGift(): Builder
    {
        return Gift::query()
            ->standingForOneDonor()
            ->whereColumn('gifts.donor_id', 'constituents.id')
            ->orderBy('gifts.gift_date')
            ->orderBy('gifts.id')
            ->limit(1);
    }

    public function lastTwelveMonths(): Period
    {
        $today = CarbonImmutable::today();

        return Period::between($today->subYear()->addDay(), $today);
    }

    /**
     * @param  Builder<Constituent>  $constituents
     * @return Builder<Constituent>
     */
    private function withGivingColumns(Builder $constituents, Period $period): Builder
    {
        $currency = $this->organization->currency();

        return $constituents
            ->withGiving('period_cents', $period, $currency)
            ->withGiving('lifetime_cents', Period::allTime(), $currency)
            ->withLastGiftOn()
            ->with(['primaryEmail', 'primaryPhone']);
    }

    /**
     * Keep the plans that are charging a card which has expired or is about
     * to.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $plans
     * @return Builder<TModel>
     */
    private function withExpiringCard(Builder $plans): Builder
    {
        return $plans
            ->where('status', RecurringPlanStatus::Active)
            ->where('payment_method', PaymentMethod::Card)
            ->where('payment_method_expires_on', '<=', today()->addDays(StewardshipCueType::CARD_EXPIRY_DAYS)->toDateString());
    }
}
