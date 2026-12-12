<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\ReversalReason;
use App\Enums\UserRole;
use App\Filament\Clusters\CampaignsAndFunds\Resources\Funds\Pages\ManageFunds;
use App\Filament\Clusters\CampaignsAndFunds\Resources\GivingPages\Pages\ManageGivingPages;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\GivingPage;
use App\Models\User;
use Filament\Forms\Components\Repeater;
use Filament\Notifications\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * The giving pages list, opened by a member of staff with the role.
 */
function manageGivingPages(UserRole $role = UserRole::Admin): Testable
{
    return Livewire::actingAs(User::factory()->role($role)->create())->test(ManageGivingPages::class);
}

it('lists each page with its address, where its gifts go, and what it has raised', function () {
    $building = Fund::factory()->create(['name' => 'Building Fund']);
    $spring = GivingPage::factory()->forFund($building)->default()->create(['title' => 'Spring Appeal', 'slug' => 'spring-appeal']);
    $draft = GivingPage::factory()->unpublished()->create(['title' => 'Gala', 'slug' => 'gala']);
    $donor = Constituent::factory()->create();
    recordGift($donor, 10_000, designations: [new DesignationData($building)], givingPage: $spring);
    recordGift($donor, 2_500, designations: [new DesignationData($building)], givingPage: $spring);
    recordGift($donor, 99_900, designations: [new DesignationData($building)], givingPage: $spring, asDraft: true);
    app(ReverseGiftAction::class)->handle(
        recordGift($donor, 5_000, designations: [new DesignationData($building)], givingPage: $spring),
        ReversalReason::Refund,
    );

    manageGivingPages()
        ->assertSee('/give/spring-appeal · also at /give')
        ->assertSee('/give/gala')
        ->assertTableColumnStateSet('fund.name', 'Building Fund', record: $spring)
        ->assertTableColumnStateSet('status', 'Published', record: $spring)
        ->assertTableColumnStateSet('status', 'Draft', record: $draft)
        ->assertTableColumnStateSet('gifts', 2, record: $spring)
        ->assertTableColumnFormattedStateSet('raised', '$125.00', record: $spring)
        ->assertTableColumnFormattedStateSet('raised', '$0.00', record: $draft);
});

it('says when online giving is not connected', function () {
    manageGivingPages()->assertSee('Online giving is not connected yet.');

    connectStripe();

    manageGivingPages()->assertDontSee('Online giving is not connected yet.');
});

it('creates a giving page', function () {
    Repeater::fake();
    $fund = Fund::factory()->create();
    $campaign = Campaign::factory()->create();

    manageGivingPages()
        ->callAction('create', data: [
            'title' => 'Spring Appeal',
            'slug' => 'spring-appeal',
            'intro' => 'Help us open the doors.',
            'fund_id' => $fund->id,
            'campaign_id' => $campaign->id,
            'preset_amounts' => [['amount' => '10'], ['amount' => '1,000.00'], ['amount' => '25']],
            'allow_recurring' => false,
            'allow_fee_coverage' => true,
            'is_published' => true,
            'is_default' => true,
        ])
        ->assertHasNoErrors();

    expect(GivingPage::query()->sole()->only([
        'title', 'slug', 'intro', 'fund_id', 'campaign_id', 'preset_amounts', 'allow_recurring', 'allow_fee_coverage', 'is_published', 'is_default',
    ]))->toBe([
        'title' => 'Spring Appeal',
        'slug' => 'spring-appeal',
        'intro' => 'Help us open the doors.',
        'fund_id' => $fund->id,
        'campaign_id' => $campaign->id,
        'preset_amounts' => [1_000, 2_500, 100_000],
        'allow_recurring' => false,
        'allow_fee_coverage' => true,
        'is_published' => true,
        'is_default' => true,
    ]);
});

it('starts a new page with the standard amounts, as a draft', function () {
    manageGivingPages()
        ->callAction('create', data: ['title' => 'Gala', 'slug' => 'gala'])
        ->assertHasNoErrors();

    expect(GivingPage::query()->sole())
        ->preset_amounts->toBe(GivingPage::STANDARD_AMOUNTS)
        ->allow_recurring->toBeTrue()
        ->is_published->toBeFalse()
        ->is_default->toBeFalse();
});

it('asks again for a page it cannot save', function (array $data, array $errors) {
    Repeater::fake();
    GivingPage::factory()->create(['slug' => 'taken']);

    manageGivingPages()
        ->callAction('create', data: ['title' => 'Gala', 'slug' => 'gala', ...$data])
        ->assertHasFormErrors($errors);

    expect(GivingPage::query()->count())->toBe(1);
})->with([
    'no title' => [['title' => ''], ['title' => 'required']],
    'no address' => [['slug' => ''], ['slug' => 'required']],
    'an address with capitals and spaces' => [['slug' => 'Spring Appeal'], ['slug' => 'regex']],
    'an address in use' => [['slug' => 'taken'], ['slug' => 'unique']],
    'an amount that is not money' => [['preset_amounts' => [['amount' => 'ten']]], ['preset_amounts.0.amount']],
]);

it('shows a rule the form cannot check, and keeps the form open', function () {
    Repeater::fake();

    manageGivingPages()
        ->callAction('create', data: ['title' => 'Gala', 'slug' => 'gala', 'preset_amounts' => [['amount' => '0.50']]])
        ->assertNotified(Notification::make()->danger()->title('That could not be saved')->body('Each suggested amount must be between $1 and $999,999.99.'))
        ->assertActionMounted('create');

    expect(GivingPage::query()->count())->toBe(0);
});

it('edits a page, keeps its amounts, and moves the default to it', function () {
    $first = GivingPage::factory()->default()->create();
    $page = GivingPage::factory()->unpublished()->create(['title' => 'Gala', 'slug' => 'gala', 'preset_amounts' => [1_000, 125_050]]);

    $form = manageGivingPages()->mountTableAction('edit', $page);

    expect(array_column($form->get('mountedActions.0.data.preset_amounts'), 'amount'))->toBe(['10.00', '1250.50']);

    $form->setTableActionData(['title' => 'Gala 2027', 'is_published' => true, 'is_default' => true])
        ->callMountedTableAction()
        ->assertHasNoErrors();

    expect($page->refresh()->only(['title', 'slug', 'preset_amounts', 'is_published', 'is_default']))
        ->toBe(['title' => 'Gala 2027', 'slug' => 'gala', 'preset_amounts' => [1_000, 125_050], 'is_published' => true, 'is_default' => true])
        ->and($first->refresh()->is_default)->toBeFalse();
});

it('does not make a draft the default', function () {
    $page = GivingPage::factory()->default()->create();

    manageGivingPages()
        ->callTableAction('edit', $page, data: ['is_published' => false, 'is_default' => true])
        ->assertHasNoErrors();

    expect($page->refresh()->only(['is_published', 'is_default']))->toBe(['is_published' => false, 'is_default' => false]);
});

it('shows the address and a button to paste into a website', function () {
    $page = GivingPage::factory()->create(['slug' => 'spring-appeal']);

    manageGivingPages()
        ->mountTableAction('share', $page)
        ->assertMountedActionModalSee('http://localhost:8000/give/spring-appeal')
        ->assertMountedActionModalSee('&lt;a href=&quot;http://localhost:8000/give/spring-appeal&quot;', false)
        ->assertMountedActionModalSee('Give now');
});

it('archives a page, which leaves the list and stops answering, and restores it', function () {
    connectStripe();
    $page = GivingPage::factory()->default()->create(['slug' => 'spring-appeal']);

    manageGivingPages()
        ->assertTableActionHidden('restore', $page)
        ->callTableAction('archive', $page)
        ->assertCanNotSeeTableRecords([$page]);

    expect($page->refresh()->isArchived())->toBeTrue();
    $this->get('/give/spring-appeal')->assertNotFound();

    manageGivingPages()
        ->filterTable('archived', true)
        ->assertTableColumnStateSet('status', 'Archived', record: $page)
        ->assertTableActionHidden('edit', $page)
        ->assertTableActionHidden('share', $page)
        ->callTableAction('restore', $page);

    expect($page->refresh()->isArchived())->toBeFalse();
});

it('shows giving pages to a role without the means to change them', function (UserRole $role) {
    $page = GivingPage::factory()->create();

    manageGivingPages($role)
        ->assertCanSeeTableRecords([$page])
        ->assertActionHidden('create')
        ->assertTableActionVisible('share', $page)
        ->assertTableActionHidden('edit', $page)
        ->assertTableActionHidden('archive', $page)
        ->call('mountTableAction', 'archive', (string) $page->id)
        ->assertActionNotMounted()
        ->call('mountTableAction', 'edit', (string) $page->id)
        ->assertActionNotMounted();

    expect($page->refresh()->isArchived())->toBeFalse();
})->with([
    'finance' => [UserRole::Finance],
    'viewer' => [UserRole::Viewer],
]);

it('lets development staff keep giving pages', function () {
    $page = GivingPage::factory()->create();

    manageGivingPages(UserRole::Development)
        ->assertActionVisible('create')
        ->assertTableActionVisible('edit', $page)
        ->callTableAction('archive', $page);

    expect($page->refresh()->isArchived())->toBeTrue();
});

it('offers a fund on giving pages from the fund\'s own form', function () {
    $fund = Fund::factory()->create();

    Livewire::actingAs(User::factory()->create())->test(ManageFunds::class)
        ->callTableAction('edit', $fund, data: ['is_public' => true])
        ->assertHasNoErrors();

    expect($fund->refresh()->is_public)->toBeTrue();
});
