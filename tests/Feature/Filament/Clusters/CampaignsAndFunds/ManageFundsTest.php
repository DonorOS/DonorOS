<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\FundRestriction;
use App\Enums\ReversalReason;
use App\Filament\Clusters\CampaignsAndFunds\Resources\Funds\Pages\ManageFunds;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\OrganizationSetting;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * The funds page on 12 December 2026, opened by a signed-in member of staff.
 */
function manageFunds(): Testable
{
    test()->travelTo('2026-12-12 10:00:00');

    return Livewire::actingAs(User::factory()->create())->test(ManageFunds::class);
}

it('shows what each fund raised this year and in all, from posted designations', function () {
    $donor = Constituent::factory()->create();
    $general = Fund::factory()->create(['name' => 'General Fund', 'gl_code' => '4000-10']);
    $building = Fund::factory()->restricted()->create(['name' => 'Building Fund', 'gl_code' => '4200-10']);
    $unused = Fund::factory()->create(['name' => 'Scholarship Fund']);
    recordGift($donor, 10_000, giftDate: '2025-06-01', designations: [new DesignationData($general)]);
    recordGift($donor, 100_000, giftDate: '2026-06-01', designations: [new DesignationData($general, 30_000), new DesignationData($building, 70_000)]);
    recordGift($donor, 99_900, giftDate: '2026-06-01', asDraft: true, designations: [new DesignationData($general)]);
    app(ReverseGiftAction::class)->handle(
        recordGift($donor, 20_000, giftDate: '2026-07-01', designations: [new DesignationData($general)]),
        ReversalReason::Refund,
        amountCents: 5_000,
        reversedOn: '2026-07-02',
    );

    manageFunds()
        ->assertSee('2026 raised')
        ->call('loadFigures')
        ->assertTableColumnFormattedStateSet('year_to_date', '$450.00', record: $general)
        ->assertTableColumnFormattedStateSet('lifetime', '$550.00', record: $general)
        ->assertTableColumnFormattedStateSet('year_to_date', '$700.00', record: $building)
        ->assertTableColumnFormattedStateSet('lifetime', '$700.00', record: $building)
        ->assertTableColumnFormattedStateSet('year_to_date', '$0.00', record: $unused)
        ->assertTableColumnFormattedStateSet('restriction', 'Restricted', record: $building)
        ->assertTableColumnFormattedStateSet('restriction', 'Unrestricted', record: $general)
        ->assertTableColumnStateSet('gl_code', '4200-10', record: $building)
        ->assertTableColumnStateSet('archived_at', 'Active', record: $general);
});

it('opens without what the funds raised, and adds it up once the page is shown', function () {
    $fund = Fund::factory()->create(['name' => 'General Fund']);
    recordGift(Constituent::factory()->create(), 10_000, giftDate: '2026-06-01', designations: [new DesignationData($fund)]);
    $ledgerReads = 0;
    DB::listen(function ($query) use (&$ledgerReads): void {
        $ledgerReads += (int) str_contains($query->sql, 'gift_designations');
    });

    $page = manageFunds()
        ->assertDispatched('fund-figures-wanted')
        ->assertCanSeeTableRecords([$fund])
        ->assertSee('Adding up…')
        ->assertTableColumnFormattedStateSet('lifetime', null, record: $fund);

    expect($ledgerReads)->toBe(0);

    $page->dispatch('fund-figures-wanted')
        ->assertDontSee('Adding up…')
        ->assertTableColumnFormattedStateSet('year_to_date', '$100.00', record: $fund)
        ->assertTableColumnFormattedStateSet('lifetime', '$100.00', record: $fund);

    // The figures are kept while the page is open: sorting the table reads the ledger no more.
    $ledgerReads = 0;
    $page->sortTable('name')->assertTableColumnFormattedStateSet('lifetime', '$100.00', record: $fund);

    expect($ledgerReads)->toBe(0);
});

it('measures this year from the start of the fiscal year', function () {
    OrganizationSetting::factory()->fiscalYearStartingIn(7)->create();
    $fund = Fund::factory()->create();
    $donor = Constituent::factory()->create();
    recordGift($donor, 10_000, giftDate: '2026-06-30', designations: [new DesignationData($fund)]);
    recordGift($donor, 2_500, giftDate: '2026-07-01', designations: [new DesignationData($fund)]);

    manageFunds()
        ->assertSee('FY 2026–27 raised')
        ->call('loadFigures')
        ->assertTableColumnFormattedStateSet('year_to_date', '$25.00', record: $fund)
        ->assertTableColumnFormattedStateSet('lifetime', '$125.00', record: $fund);
});

it('hides archived funds until they are asked for, and finds a fund by its GL code', function () {
    $active = Fund::factory()->create(['gl_code' => '4000-10']);
    $archived = Fund::factory()->archived()->create(['gl_code' => '4999-00']);

    manageFunds()
        ->assertCanSeeTableRecords([$active])
        ->assertCanNotSeeTableRecords([$archived])
        ->filterTable('archived', true)
        ->assertCanSeeTableRecords([$archived])
        ->assertCanNotSeeTableRecords([$active])
        ->assertTableColumnStateSet('archived_at', 'Archived', record: $archived)
        ->filterTable('archived', false)
        ->searchTable('4999')
        ->assertCanSeeTableRecords([$archived])
        ->assertCanNotSeeTableRecords([$active]);
});

it('creates a fund', function () {
    manageFunds()
        ->callAction('create', data: [
            'name' => 'Scholarship Fund',
            'code' => 'SCHOLAR',
            'gl_code' => '4300-10',
            'restriction' => FundRestriction::Restricted->value,
            'description' => 'Tuition help for after-school programs.',
        ])
        ->assertHasNoErrors();

    expect(Fund::query()->sole()->only(['name', 'code', 'gl_code', 'restriction', 'description', 'archived_at']))->toBe([
        'name' => 'Scholarship Fund',
        'code' => 'SCHOLAR',
        'gl_code' => '4300-10',
        'restriction' => FundRestriction::Restricted,
        'description' => 'Tuition help for after-school programs.',
        'archived_at' => null,
    ]);
});

it('refuses a fund with no name or a name already in use', function (array $data, array $errors) {
    Fund::factory()->create(['name' => 'General Fund']);

    manageFunds()->callAction('create', data: $data)->assertHasFormErrors($errors);

    expect(Fund::query()->count())->toBe(1);
})->with([
    'no name' => [['name' => ''], ['name' => 'required']],
    'a name in use' => [['name' => 'General Fund'], ['name' => 'unique']],
]);

it('edits a fund, archives it, and restores it', function () {
    $fund = Fund::factory()->create(['name' => 'General Fund', 'gl_code' => '4000-10']);
    recordGift(Constituent::factory()->create(), 10_000, giftDate: '2026-06-01', designations: [new DesignationData($fund)]);

    manageFunds()
        ->callTableAction('edit', $fund, data: ['gl_code' => '4000-99'])
        ->assertHasNoErrors()
        ->assertTableActionHidden('restore', $fund)
        ->callTableAction('archive', $fund)
        ->assertCanNotSeeTableRecords([$fund]);

    expect($fund->refresh()->gl_code)->toBe('4000-99')
        ->and($fund->isArchived())->toBeTrue();

    manageFunds()
        ->filterTable('archived', true)
        ->call('loadFigures')
        ->assertTableColumnFormattedStateSet('lifetime', '$100.00', record: $fund)
        ->assertTableActionHidden('archive', $fund)
        ->callTableAction('restore', $fund);

    expect($fund->refresh()->isArchived())->toBeFalse();
});

it('shows the reason when a fund takes the code of another in a different case, and saves nothing', function () {
    Fund::factory()->create(['name' => 'General Fund', 'code' => 'GEN']);

    manageFunds()
        ->callAction('create', data: ['name' => 'Building Fund', 'code' => 'gen', 'restriction' => FundRestriction::Unrestricted->value])
        ->assertNotified(Notification::make()->danger()->title('That could not be saved')->body('Another fund already has the code gen.'));

    expect(Fund::query()->count())->toBe(1);
});
