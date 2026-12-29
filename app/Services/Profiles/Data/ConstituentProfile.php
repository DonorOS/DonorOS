<?php

declare(strict_types=1);

namespace App\Services\Profiles\Data;

use App\Enums\ProfileScope;
use App\Models\Address;
use App\Models\Affiliation;
use App\Models\Constituent;
use App\Models\ConstituentConnection;
use App\Models\Household;
use App\Models\RecurringPlan;
use App\Models\Tag;
use App\Services\Giving\Data\GivingSummary;
use Illuminate\Support\Collection;

/**
 * Everything the giving rail of a profile shows, for one constituent or for
 * their whole household.
 */
final readonly class ConstituentProfile
{
    /**
     * @param  bool  $hasHouseholdView  Whether the household has two or more members, so that a household view means something.
     * @param  Collection<int, Constituent>  $members  The household's members, the primary member first. Empty for an organization.
     * @param  Collection<int, Affiliation>  $affiliations  A person's organizations, or an organization's people: the current ones first, and no more than were asked for.
     * @param  int  $affiliationCount  How many there are in all.
     * @param  Collection<int, ConstituentConnection>  $connections  The people a person is connected to, no more than were asked for. Empty for an organization.
     * @param  int  $connectionCount  How many there are in all.
     * @param  GivingSummary  $lifetime  In the organization's base currency.
     * @param  GivingSummary  $yearToDate  The current fiscal year so far, in the base currency.
     * @param  Collection<int, GivingSummary>  $otherCurrencies  Lifetime giving in any other currency.
     * @param  Collection<int, RecurringPlan>  $recurringPlans  Plans that have not been canceled.
     * @param  Collection<int, PledgeProgress>  $pledges  Pledges still being paid.
     * @param  Collection<int, Tag>  $tags
     * @param  Collection<int, Address>  $addresses  A constituent's own addresses, then the household's, the primary of each first.
     */
    public function __construct(
        public Constituent $constituent,
        public ProfileScope $scope,
        public bool $hasHouseholdView,
        public ?Household $household,
        public Collection $members,
        public Collection $affiliations,
        public int $affiliationCount,
        public Collection $connections,
        public int $connectionCount,
        public string $currency,
        public GivingSummary $lifetime,
        public GivingSummary $yearToDate,
        public string $yearLabel,
        public Collection $otherCurrencies,
        public Collection $recurringPlans,
        public Collection $pledges,
        public Collection $tags,
        public Collection $addresses,
    ) {}
}
