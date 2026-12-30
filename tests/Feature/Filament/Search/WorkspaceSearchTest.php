<?php

declare(strict_types=1);

use App\Enums\HouseholdRole;
use App\Enums\PaymentMethod;
use App\Filament\Clusters\CampaignsAndFunds\Resources\Campaigns\CampaignResource;
use App\Filament\Clusters\CampaignsAndFunds\Resources\Funds\FundResource;
use App\Filament\Resources\Constituents\ConstituentResource;
use App\Filament\Resources\Gifts\GiftResource;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\ExternalReference;
use App\Models\Fund;
use App\Models\Household;
use App\Models\Receipt;
use App\Models\User;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\Livewire\GlobalSearch;
use Livewire\Livewire;

/**
 * What the search in the top bar finds: each category with its results as
 * title => URL.
 *
 * @return array<string, array<string, string>>
 */
function searchWorkspace(string $term): array
{
    $search = Livewire::actingAs(User::factory()->create())->test(GlobalSearch::class)->set('search', $term);

    return $search->instance()->getResults()?->getCategories()
        ->map(fn (iterable $results): array => collect($results)
            ->mapWithKeys(fn (GlobalSearchResult $result): array => [(string) $result->title => $result->url])
            ->all())
        ->all() ?? [];
}

it('finds constituents by name or email address', function (string $term) {
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    EmailAddress::factory()->create(['constituent_id' => $ada->id, 'email' => 'countess@example.org']);
    Constituent::factory()->create(['first_name' => 'Grace', 'last_name' => 'Hopper']);

    expect(searchWorkspace($term))->toBe([
        'People & Households' => ['Ada Lovelace' => ConstituentResource::getUrl('view', ['record' => $ada])],
    ]);
})->with([
    'a name' => ['lovelace'],
    'last name first' => ['Lovelace, Ada'],
    'an email address' => ['countess@'],
]);

it('finds a household of two or more and opens it in the household view', function () {
    $household = Household::factory()->create(['name' => 'Stavros Household']);
    Constituent::factory()->inHousehold($household)->create(['first_name' => 'Clara', 'last_name' => 'Marsh']);
    $primary = Constituent::factory()->inHousehold($household, HouseholdRole::Primary)->create(['first_name' => 'Elena', 'last_name' => 'Petrov']);
    Constituent::factory()->create(['household_id' => Household::factory()->create(['name' => 'Stavros-Solo Household'])]);

    expect(searchWorkspace('stavros'))->toBe([
        'Households' => ['Stavros Household' => ConstituentResource::getUrl('view', ['record' => $primary, 'scope' => 'household'])],
    ]);
});

it('finds a gift by its donor, check number, payment id, receipt number, or an id from another system', function (string $term) {
    $gift = recordGift(
        Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']),
        25_000,
        paymentMethod: PaymentMethod::Check,
        checkNumber: '774410',
        processor: 'stripe',
        processorPaymentId: 'pi_3QxYz81',
    );
    Receipt::factory()->create(['constituent_id' => $gift->donor_id, 'receipt_number' => 5_550_142])->gifts()->attach($gift);
    ExternalReference::factory()->create(['referenceable_type' => 'gift', 'referenceable_id' => $gift->id, 'external_id' => 'LEGACY-90210']);
    recordGift(Constituent::factory()->create(['first_name' => 'Grace', 'last_name' => 'Hopper']), 10_000);

    expect(searchWorkspace($term)['gifts'] ?? [])->toBe(['$250.00 from Ada Lovelace' => GiftResource::getUrl('view', ['record' => $gift])]);
})->with([
    'the donor' => ['Lovelace'],
    'the check number' => ['774410'],
    'the payment id' => ['pi_3QxYz81'],
    'the receipt number' => ['5550142'],
    'an id from another system' => ['LEGACY-90210'],
    'the donor and the check number together' => ['ada 774410'],
    'two letters of the donor' => ['Lo'],
    'two digits of the check number' => ['77'],
    'two characters of the payment id' => ['Qx'],
    'two digits of the receipt number' => ['55'],
    'two characters of an id from another system' => ['Y-'],
    'two letters of the donor and the check number together' => ['Lo 774410'],
    'two short words' => ['Lo 77'],
]);

it('finds a gift only when a word of one or two characters names it too', function () {
    recordGift(Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']), 25_000, checkNumber: '774410');
    recordGift(Constituent::factory()->create(['first_name' => 'Grace', 'last_name' => 'Hopper']), 10_000, checkNumber: '1201');

    expect(searchWorkspace('Ho 774410')['gifts'] ?? [])->toBe([])
        ->and(searchWorkspace('Lo 12')['gifts'] ?? [])->toBe([])
        ->and(searchWorkspace('_')['gifts'] ?? [])->toBe([])
        ->and(array_keys(searchWorkspace('Ho 12')['gifts'] ?? []))->toBe(['$100.00 from Grace Hopper'])
        ->and(array_keys(searchWorkspace('e')['gifts'] ?? []))->toBe(['$100.00 from Grace Hopper', '$250.00 from Ada Lovelace']);
});

it('finds constituents by one or two characters of a name or an email address', function () {
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    EmailAddress::factory()->create(['constituent_id' => $ada->id, 'email' => 'countess@example.org']);
    Constituent::factory()->create(['first_name' => 'Grace', 'last_name' => 'Hopper']);

    expect(array_keys(searchWorkspace('Lo')['People & Households'] ?? []))->toBe(['Ada Lovelace'])
        ->and(array_keys(searchWorkspace('@')['People & Households'] ?? []))->toBe(['Ada Lovelace'])
        ->and(array_keys(searchWorkspace('Lo @')['People & Households'] ?? []))->toBe(['Ada Lovelace'])
        ->and(searchWorkspace('zq'))->toBe([]);
});

it('finds a gift only when every word names it', function () {
    recordGift(Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']), 25_000, checkNumber: '774410');
    recordGift(Constituent::factory()->create(['first_name' => 'Grace', 'last_name' => 'Hopper']), 10_000, checkNumber: '1201');

    expect(searchWorkspace('Hopper 774410')['gifts'] ?? [])->toBe([])
        ->and(array_keys(searchWorkspace('"Grace Hopper"')['gifts'] ?? []))->toBe(['$100.00 from Grace Hopper']);
});

it('finds funds by name or GL code and campaigns by name or code', function () {
    $fund = Fund::factory()->create(['name' => 'Building Fund', 'gl_code' => '4200-10']);
    $campaign = Campaign::factory()->create(['name' => 'Building Campaign', 'code' => 'BLDG26']);
    Fund::factory()->create(['name' => 'General Fund', 'gl_code' => '4000-10']);

    $byName = searchWorkspace('building');

    expect(array_keys($byName))->toBe(['funds', 'campaigns'])
        ->and(array_keys($byName['funds']))->toBe(['Building Fund'])
        ->and($byName['funds']['Building Fund'])->toStartWith(FundResource::getUrl())
        ->and(array_keys($byName['campaigns']))->toBe(['Building Campaign'])
        ->and($byName['campaigns']['Building Campaign'])->toStartWith(CampaignResource::getUrl())
        ->and(array_keys(searchWorkspace('4200-10')['funds']))->toBe(['Building Fund'])
        ->and(array_keys(searchWorkspace('BLDG26')['campaigns']))->toBe(['Building Campaign']);
});

it('finds nothing for text that matches nothing', function () {
    Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);

    expect(searchWorkspace('zzzz'))->toBe([]);
});

it('opens from the keyboard on every page', function () {
    $this->actingAs(User::factory()->create())
        ->get('/')
        ->assertOk()
        ->assertSeeLivewire(GlobalSearch::class)
        ->assertSee('x-mousetrap.global.mod-k', false);
});
