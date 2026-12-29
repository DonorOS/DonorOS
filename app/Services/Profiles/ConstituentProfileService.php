<?php

declare(strict_types=1);

namespace App\Services\Profiles;

use App\Enums\HouseholdRole;
use App\Enums\PledgeStatus;
use App\Enums\ProfileScope;
use App\Enums\RecurringPlanStatus;
use App\Models\Address;
use App\Models\Affiliation;
use App\Models\Constituent;
use App\Models\ConstituentConnection;
use App\Models\Pledge;
use App\Models\RecurringPlan;
use App\Services\Giving\Data\GivingSummary;
use App\Services\Giving\GivingSummaryService;
use App\Services\Giving\PledgeBalanceService;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Profiles\Data\ConstituentProfile;
use App\Services\Profiles\Data\PledgeProgress;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Assembles the giving rail of a constituent's profile.
 *
 * The household view is offered only when the household has two or more
 * members. In it, every figure covers all current members, counted once:
 * the totals come from `GivingSummaryService::forHousehold()`.
 */
final class ConstituentProfileService
{
    /**
     * How many of a constituent's affiliations and connections a profile
     * lists until more are asked for. An organization can have thousands of
     * people.
     */
    public const int LISTED = 8;

    public function __construct(
        private readonly GivingSummaryService $giving,
        private readonly PledgeBalanceService $pledgeBalances,
        private readonly OrganizationSettingsService $organization,
        private readonly MoneyService $money,
    ) {}

    /**
     * @param  int  $affiliationLimit  The most affiliations to list.
     * @param  int  $connectionLimit  The most connections to list.
     */
    public function for(
        Constituent $constituent,
        ProfileScope $scope = ProfileScope::Individual,
        int $affiliationLimit = self::LISTED,
        int $connectionLimit = self::LISTED,
    ): ConstituentProfile {
        $constituent->loadMissing(['household', 'primaryEmail', 'primaryPhone', 'tags']);

        $members = $this->members($constituent);
        $hasHouseholdView = $members->count() > 1;
        $household = $constituent->household;

        if (! $hasHouseholdView || $household === null) {
            $scope = ProfileScope::Individual;
        }

        $currency = $this->organization->currency();
        $year = $this->organization->fiscalYearToDate();

        $lifetime = $scope === ProfileScope::Household
            ? $this->giving->forHousehold($household)
            : $this->giving->forConstituent($constituent);

        $yearToDate = $scope === ProfileScope::Household
            ? $this->giving->forHousehold($household, $year)
            : $this->giving->forConstituent($constituent, $year);

        $covered = $scope === ProfileScope::Household
            ? $members->modelKeys()
            : [$constituent->id];

        return new ConstituentProfile(
            constituent: $constituent,
            scope: $scope,
            hasHouseholdView: $hasHouseholdView,
            household: $household,
            members: $members->toBase(),
            affiliations: $this->affiliations($constituent, $affiliationLimit),
            affiliationCount: $constituent->isOrganization() ? $constituent->affiliates()->count() : $constituent->affiliations()->count(),
            connections: $this->connections($constituent, $connectionLimit),
            connectionCount: $constituent->isOrganization() ? 0 : ConstituentConnection::query()->involving($constituent->id)->count(),
            currency: $currency,
            lifetime: $lifetime->get($currency) ?? $this->nothing($currency),
            yearToDate: $yearToDate->get($currency) ?? $this->nothing($currency),
            yearLabel: $this->organization->fiscalYearLabel(),
            otherCurrencies: $lifetime->except([$currency])->values(),
            recurringPlans: $this->recurringPlans($covered),
            pledges: $this->pledges($covered),
            tags: $scope === ProfileScope::Household
                ? $constituent->tags->toBase()->concat($household->tags)->unique('id')->values()
                : $constituent->tags->toBase(),
            addresses: $this->addresses($constituent, $scope),
        );
    }

    /**
     * Whether the constituent's household has two or more members.
     */
    public function hasHouseholdView(Constituent $constituent): bool
    {
        return $constituent->household_id !== null
            && Constituent::query()->where('household_id', $constituent->household_id)->count() > 1;
    }

    /**
     * @return EloquentCollection<int, Constituent>
     */
    private function members(Constituent $constituent): EloquentCollection
    {
        if ($constituent->household_id === null) {
            return new EloquentCollection;
        }

        return Constituent::query()
            ->where('household_id', $constituent->household_id)
            ->orderByRaw('case when household_role = ? then 0 else 1 end', [HouseholdRole::Primary->value])
            ->orderBy('id')
            ->get();
    }

    /**
     * The current ones first: an organization's primary contact, and then
     * everyone by name.
     *
     * @return Collection<int, Affiliation>
     */
    private function affiliations(Constituent $constituent, int $limit): Collection
    {
        [$own, $other, $relation] = $constituent->isOrganization()
            ? ['organization_id', 'constituent_id', 'constituent']
            : ['constituent_id', 'organization_id', 'organization'];

        return Affiliation::query()
            ->where("affiliations.{$own}", $constituent->id)
            ->join('constituents as others', 'others.id', '=', "affiliations.{$other}")
            ->select('affiliations.*')
            ->orderByRaw('case when affiliations.ended_on is null then 0 else 1 end')
            ->when($constituent->isOrganization(), fn (Builder $query) => $query->orderByDesc('affiliations.is_primary_contact'))
            ->orderBy('others.sort_name')
            ->orderBy('affiliations.id')
            ->limit($limit)
            ->with($relation)
            ->get()
            ->toBase();
    }

    /**
     * @return Collection<int, ConstituentConnection>
     */
    private function connections(Constituent $constituent, int $limit): Collection
    {
        if ($constituent->isOrganization()) {
            return new Collection;
        }

        return ConstituentConnection::query()
            ->involving($constituent->id)
            ->orderBy('id')
            ->limit($limit)
            ->with(['from', 'to'])
            ->get()
            ->toBase();
    }

    /**
     * @param  array<int, mixed>  $constituentIds
     * @return Collection<int, RecurringPlan>
     */
    private function recurringPlans(array $constituentIds): Collection
    {
        return RecurringPlan::query()
            ->whereIn('constituent_id', $constituentIds)
            ->where('status', '<>', RecurringPlanStatus::Canceled)
            ->with(['constituent', 'fund'])
            ->orderBy('id')
            ->get()
            ->toBase();
    }

    /**
     * @param  array<int, mixed>  $constituentIds
     * @return Collection<int, PledgeProgress>
     */
    private function pledges(array $constituentIds): Collection
    {
        return Pledge::query()
            ->whereIn('constituent_id', $constituentIds)
            ->where('status', PledgeStatus::Active)
            ->with(['constituent', 'fund', 'campaign'])
            ->orderBy('id')
            ->get()
            ->map(function (Pledge $pledge): PledgeProgress {
                $balance = $this->pledgeBalances->for($pledge);

                return new PledgeProgress(
                    $pledge,
                    $balance,
                    min(100, $this->money->percentOf($balance->receivedCents, $balance->pledgedCents)),
                );
            })
            ->toBase();
    }

    /**
     * The addresses mail can reach the profile at: a constituent's own, then
     * their household's. The household view has the household's alone. The
     * primary address of each comes first.
     *
     * @return Collection<int, Address>
     */
    private function addresses(Constituent $constituent, ProfileScope $scope): Collection
    {
        $own = $scope === ProfileScope::Household
            ? new Collection
            : $constituent->addresses()->orderByDesc('is_primary')->orderBy('id')->get()->toBase();

        $shared = $constituent->household?->addresses()->orderByDesc('is_primary')->orderBy('id')->get()->toBase()
            ?? new Collection;

        return $own->concat($shared)->values();
    }

    private function nothing(string $currency): GivingSummary
    {
        return new GivingSummary($currency, 0, 0, 0, null, null);
    }
}
