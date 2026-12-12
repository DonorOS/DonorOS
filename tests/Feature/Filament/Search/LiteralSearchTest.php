<?php

declare(strict_types=1);

use App\Filament\Clusters\CampaignsAndFunds\Resources\Campaigns\Pages\ManageCampaigns;
use App\Filament\Clusters\CampaignsAndFunds\Resources\Funds\Pages\ManageFunds;
use App\Filament\Forms\ConstituentSelect;
use App\Filament\Pages\Reports\ActiveDonors;
use App\Filament\Pages\Reports\UnacknowledgedGifts;
use App\Filament\Resources\Constituents\Pages\ListConstituents;
use App\Filament\Resources\Gifts\Pages\ListGifts;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\Fund;
use App\Models\Household;
use App\Models\User;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\Livewire\GlobalSearch;
use Livewire\Livewire;

/*
 * Each case makes two records: one that holds the text that is typed, and
 * one that would also be found if `%` stood for anything or `_` for any one
 * character. Only the first may be found.
 */

/**
 * An organization by name.
 */
function organizationNamed(string $name): Constituent
{
    return Constituent::factory()->organization()->create(['organization_name' => $name]);
}

/**
 * A person reached at the email address.
 */
function personWithEmail(string $name, string $email): Constituent
{
    $person = Constituent::factory()->create(['first_name' => $name, 'last_name' => 'Lovelace']);
    EmailAddress::factory()->create(['constituent_id' => $person->id, 'email' => $email]);

    return $person;
}

/**
 * A household of two, by name.
 */
function householdNamed(string $name): Household
{
    $household = Household::factory()->create(['name' => $name]);
    Constituent::factory()->inHousehold($household)->count(2)->create();

    return $household;
}

/**
 * The titles the search in the top bar finds, by category.
 *
 * @return array<string, list<string>>
 */
function workspaceTitles(string $typed): array
{
    $search = Livewire::actingAs(User::factory()->create())->test(GlobalSearch::class)->set('search', $typed);

    return $search->instance()->getResults()?->getCategories()
        ->map(fn (iterable $results): array => collect($results)
            ->map(fn (GlobalSearchResult $result): string => (string) $result->title)
            ->values()
            ->all())
        ->all() ?? [];
}

it('reads % and _ in a table search as they were typed', function (string $page, string $typed, Closure $records) {
    $this->travelTo('2026-12-12 10:00:00');
    [$match, $decoy] = $records();

    Livewire::actingAs(User::factory()->create())
        ->test($page)
        ->searchTable($typed)
        ->assertCanSeeTableRecords([$match])
        ->assertCanNotSeeTableRecords([$decoy]);
})->with([
    'constituents by a name with a percent sign' => [ListConstituents::class, '100%', fn () => [
        organizationNamed('100% Club'),
        organizationNamed('1000 Friends'),
    ]],
    'constituents by an email address with an underscore' => [ListConstituents::class, 'ada_l', fn () => [
        personWithEmail('Ada', 'ada_lovelace@example.org'),
        personWithEmail('Augusta', 'adaxlovelace@example.org'),
    ]],
    'gifts by a donor with a percent sign' => [ListGifts::class, '100%', fn () => [
        recordGift(organizationNamed('100% Club'), 10_000),
        recordGift(organizationNamed('1000 Friends'), 10_000),
    ]],
    'gifts by a check number with an underscore' => [ListGifts::class, 'A_17', fn () => [
        recordGift(Constituent::factory()->create(), 10_000, checkNumber: 'A_17'),
        recordGift(Constituent::factory()->create(), 10_000, checkNumber: 'AX17'),
    ]],
    'funds by a name with a percent sign' => [ManageFunds::class, '100%', fn () => [
        Fund::factory()->create(['name' => '100% Match Fund']),
        Fund::factory()->create(['name' => '1000 Friends Fund']),
    ]],
    'funds by a GL code with an underscore' => [ManageFunds::class, '40_10', fn () => [
        Fund::factory()->create(['gl_code' => '40_10']),
        Fund::factory()->create(['gl_code' => '40-10']),
    ]],
    'campaigns by a name with a percent sign' => [ManageCampaigns::class, '100%', fn () => [
        Campaign::factory()->create(['name' => '100% Board Giving']),
        Campaign::factory()->create(['name' => '1000 Voices']),
    ]],
    'campaigns by a code with an underscore' => [ManageCampaigns::class, 'GALA_26', fn () => [
        Campaign::factory()->create(['code' => 'GALA_26']),
        Campaign::factory()->create(['code' => 'GALA-26']),
    ]],
    'a view of donors' => [ActiveDonors::class, '100%', fn () => [
        recordGift(organizationNamed('100% Club'), 10_000)->donor,
        recordGift(organizationNamed('1000 Friends'), 10_000)->donor,
    ]],
    'a view of gifts' => [UnacknowledgedGifts::class, '100%', fn () => [
        recordGift(organizationNamed('100% Club'), 10_000),
        recordGift(organizationNamed('1000 Friends'), 10_000),
    ]],
]);

it('reads % and _ in the workspace search as they were typed', function (string $typed, string $category, string $found, Closure $records) {
    $records();

    expect(workspaceTitles($typed)[$category] ?? [])->toBe([$found]);
})->with([
    'a constituent with a percent sign' => ['100%', 'People & Households', '100% Club', fn () => [
        organizationNamed('100% Club'),
        organizationNamed('1000 Friends'),
    ]],
    'a constituent by an email address with an underscore' => ['ada_l', 'People & Households', 'Ada Lovelace', fn () => [
        personWithEmail('Ada', 'ada_lovelace@example.org'),
        personWithEmail('Augusta', 'adaxlovelace@example.org'),
    ]],
    'a household with an underscore' => ['smith_jones', 'Households', 'Smith_Jones Household', fn () => [
        householdNamed('Smith_Jones Household'),
        householdNamed('Smith-Jones Household'),
    ]],
    'a household with a percent sign' => ['100%', 'Households', 'The 100% Household', fn () => [
        householdNamed('The 100% Household'),
        householdNamed('The 1000 Household'),
    ]],
    'a gift by a check number with an underscore' => ['A_17', 'gifts', '$100.00 from Ada Lovelace', fn () => [
        recordGift(Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']), 10_000, checkNumber: 'A_17'),
        recordGift(Constituent::factory()->create(['first_name' => 'Grace', 'last_name' => 'Hopper']), 10_000, checkNumber: 'AX17'),
    ]],
    'a fund with a percent sign' => ['100%', 'funds', '100% Match Fund', fn () => [
        Fund::factory()->create(['name' => '100% Match Fund']),
        Fund::factory()->create(['name' => '1000 Friends Fund']),
    ]],
    'a campaign with a percent sign' => ['100%', 'campaigns', '100% Board Giving', fn () => [
        Campaign::factory()->create(['name' => '100% Board Giving']),
        Campaign::factory()->create(['name' => '1000 Voices']),
    ]],
]);

it('reads % and _ in the constituent picker as they were typed', function () {
    $match = organizationNamed('100% Club');
    organizationNamed('1000 Friends');

    expect(ConstituentSelect::make('donor_id')->getSearchResults('100%'))->toBe([$match->id => '100% Club']);
});
