<?php

declare(strict_types=1);

namespace App\Services\Views;

use App\Enums\PledgeStatus;
use App\Enums\RecurringPlanStatus;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\Pledge;
use App\Models\RecurringPlan;
use App\Services\Giving\Data\Period;
use App\Services\Giving\LybuntService;
use App\Services\Organization\OrganizationSettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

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
}
