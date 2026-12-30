<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\ReversalReason;
use App\Filament\Clusters\CampaignsAndFunds\Resources\Campaigns\Pages\ManageCampaigns;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * The campaigns page, opened by a signed-in member of staff.
 */
function manageCampaigns(): Testable
{
    return Livewire::actingAs(User::factory()->create())->test(ManageCampaigns::class);
}

it('rolls up what a campaign raised from the designations made to it and to the appeals beneath it', function () {
    $donor = Constituent::factory()->create();
    $fund = Fund::factory()->create();
    $campaign = Campaign::factory()->create(['name' => 'Spring Appeal', 'goal_cents' => 100_000, 'starts_on' => '2026-03-01', 'ends_on' => '2026-05-31']);
    $mailing = Campaign::factory()->childOf($campaign)->create(['name' => 'Spring Mailing']);
    $other = Campaign::factory()->create(['name' => 'Year-End Appeal', 'goal_cents' => 50_000, 'starts_on' => '2026-11-01']);
    recordGift($donor, 25_000, designations: [new DesignationData($fund, campaign: $campaign)]);
    recordGift($donor, 15_000, designations: [new DesignationData($fund, campaign: $mailing)]);
    recordGift($donor, 10_000, designations: [new DesignationData($fund, 4_000, $campaign), new DesignationData($fund, 6_000)]);
    recordGift($donor, 99_900, asDraft: true, designations: [new DesignationData($fund, campaign: $campaign)]);
    recordGift($donor, 60_000, designations: [new DesignationData($fund, campaign: $other)]);
    app(ReverseGiftAction::class)->handle(
        recordGift($donor, 8_000, designations: [new DesignationData($fund, campaign: $campaign)]),
        ReversalReason::Refund,
    );

    manageCampaigns()
        ->call('loadFigures')
        ->assertTableColumnFormattedStateSet('raised', '$440.00', record: $campaign)
        ->assertTableColumnFormattedStateSet('goal_cents', '$1,000.00', record: $campaign)
        ->assertTableColumnStateSet('progress', 44, record: $campaign)
        ->assertTableColumnStateSet('starts_on', 'Mar 1, 2026 – May 31, 2026', record: $campaign)
        ->assertTableColumnFormattedStateSet('raised', '$150.00', record: $mailing)
        ->assertTableColumnStateSet('progress', null, record: $mailing)
        ->assertTableColumnHasDescription('name', 'Part of Spring Appeal', $mailing)
        ->assertTableColumnFormattedStateSet('raised', '$600.00', record: $other)
        ->assertTableColumnStateSet('progress', 120, record: $other)
        ->assertTableColumnStateSet('starts_on', 'From Nov 1, 2026', record: $other);
});

it('opens without what the campaigns raised, and adds it up in one reading once the page is shown', function () {
    $fund = Fund::factory()->create();
    $campaign = Campaign::factory()->create(['name' => 'Spring Appeal', 'goal_cents' => 100_000]);
    $quiet = Campaign::factory()->create(['name' => 'Year-End Appeal', 'goal_cents' => 50_000]);
    recordGift(Constituent::factory()->create(), 25_000, designations: [new DesignationData($fund, campaign: $campaign)]);
    $ledgerReads = 0;
    DB::listen(function ($query) use (&$ledgerReads): void {
        $ledgerReads += (int) str_contains($query->sql, 'gift_designations');
    });

    $page = manageCampaigns()
        ->assertDispatched('campaign-figures-wanted')
        ->assertCanSeeTableRecords([$campaign, $quiet])
        ->assertSee('Adding up…')
        ->assertTableColumnFormattedStateSet('raised', null, record: $campaign)
        ->assertTableColumnStateSet('progress', null, record: $campaign);

    expect($ledgerReads)->toBe(0);

    $page->dispatch('campaign-figures-wanted')
        ->assertDontSee('Adding up…')
        ->assertTableColumnFormattedStateSet('raised', '$250.00', record: $campaign)
        ->assertTableColumnStateSet('progress', 25, record: $campaign)
        ->assertTableColumnFormattedStateSet('raised', '$0.00', record: $quiet);

    expect($ledgerReads)->toBe(1);

    // The figures are kept while the page is open: sorting the table reads the ledger no more.
    $page->sortTable('name')->assertTableColumnFormattedStateSet('raised', '$250.00', record: $campaign);

    expect($ledgerReads)->toBe(1);
});

it('adds the figures up again when a campaign is moved beneath another', function () {
    $fund = Fund::factory()->create();
    $parent = Campaign::factory()->create(['name' => 'Spring Appeal']);
    $mailing = Campaign::factory()->create(['name' => 'Spring Mailing']);
    recordGift(Constituent::factory()->create(), 15_000, designations: [new DesignationData($fund, campaign: $mailing)]);

    manageCampaigns()
        ->call('loadFigures')
        ->assertTableColumnFormattedStateSet('raised', '$0.00', record: $parent)
        ->callTableAction('edit', $mailing, data: ['parent_id' => $parent->id])
        ->assertHasNoErrors()
        ->assertDispatched('campaign-figures-wanted')
        ->assertTableColumnFormattedStateSet('raised', null, record: $parent)
        ->call('loadFigures')
        ->assertTableColumnFormattedStateSet('raised', '$150.00', record: $parent);
});

it('creates a campaign with a goal typed as money', function () {
    $parent = Campaign::factory()->create();

    manageCampaigns()
        ->callAction('create', data: [
            'name' => 'Capital Campaign',
            'code' => 'CAP26',
            'goal_cents' => '250,000.00',
            'starts_on' => '2026-01-01',
            'ends_on' => '2027-12-31',
            'parent_id' => $parent->id,
        ])
        ->assertHasNoErrors();

    $campaign = Campaign::query()->where('name', 'Capital Campaign')->sole();

    expect($campaign->only(['code', 'goal_cents', 'currency', 'parent_id']))->toBe([
        'code' => 'CAP26',
        'goal_cents' => 25_000_000,
        'currency' => 'USD',
        'parent_id' => $parent->id,
    ])->and([$campaign->starts_on?->toDateString(), $campaign->ends_on?->toDateString()])->toBe(['2026-01-01', '2027-12-31']);
});

it('refuses a campaign that ends before it starts or has a goal that is not money', function (array $data, array $errors) {
    manageCampaigns()
        ->callAction('create', data: ['name' => 'Capital Campaign', ...$data])
        ->assertHasFormErrors($errors);

    $this->assertDatabaseCount('campaigns', 0);
})->with([
    'ends before it starts' => [['starts_on' => '2026-06-01', 'ends_on' => '2026-05-31'], ['ends_on']],
    'a goal in words' => [['goal_cents' => 'a lot'], ['goal_cents']],
]);

it('edits a campaign\'s goal, archives it, and restores it', function () {
    $campaign = Campaign::factory()->create(['goal_cents' => 100_000]);

    manageCampaigns()
        ->mountTableAction('edit', $campaign)
        ->assertSchemaStateSet(['goal_cents' => '1000.00'])
        ->fillForm(['goal_cents' => '1,500'])
        ->callMountedTableAction()
        ->assertHasNoErrors()
        ->callTableAction('archive', $campaign)
        ->assertCanNotSeeTableRecords([$campaign])
        ->filterTable('archived', true)
        ->assertCanSeeTableRecords([$campaign])
        ->callTableAction('restore', $campaign);

    expect($campaign->refresh()->goal_cents)->toBe(150_000)
        ->and($campaign->isArchived())->toBeFalse();
});

it('shows the reason when a campaign is made part of one beneath it, and saves nothing', function () {
    $annual = Campaign::factory()->create(['name' => 'Annual Fund']);
    $spring = Campaign::factory()->childOf($annual)->create(['name' => 'Spring Appeal']);

    manageCampaigns()
        ->callTableAction('edit', $annual, data: ['parent_id' => $spring->id])
        ->assertNotified(Notification::make()->danger()->title('That could not be saved')->body('Spring Appeal is part of Annual Fund, so Annual Fund cannot be part of it.'));

    expect($annual->refresh()->parent_id)->toBeNull();
});
