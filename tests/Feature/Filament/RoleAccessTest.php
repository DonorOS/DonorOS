<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Filament\Clusters\CampaignsAndFunds\Resources\Campaigns\Pages\ManageCampaigns;
use App\Filament\Clusters\CampaignsAndFunds\Resources\Funds\Pages\ManageFunds;
use App\Filament\Pages\AiConnections;
use App\Filament\Pages\Duplicates;
use App\Filament\Pages\Home;
use App\Filament\Pages\Reports\ActiveDonors;
use App\Filament\Pages\Reports\UnacknowledgedGifts;
use App\Filament\Resources\Constituents\Pages\ListConstituents;
use App\Filament\Resources\Constituents\Pages\ViewConstituent;
use App\Filament\Resources\GiftBatches\Pages\EnterGiftBatch;
use App\Livewire\HomeFigures;
use App\Livewire\QuickGift;
use App\Models\Affiliation;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\ConstituentConnection;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\ImportMigration;
use App\Models\ImportRun;
use App\Models\Interaction;
use App\Models\ReceiptRun;
use App\Models\User;
use Filament\Livewire\GlobalSearch;
use Livewire\Livewire;

/*
 * The workspace as each role finds it: the pages that open, the sidebar,
 * and the actions that are offered. A page or action that is not offered
 * is also refused when it is asked for directly.
 */

/**
 * A user with the role.
 */
function staff(UserRole $role): User
{
    return User::factory()->role($role)->create();
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    organizationReadyForReceipts();
});

it('opens each page to the roles that may use it', function (Closure $path, array $allowed) {
    $path = $path();

    foreach (UserRole::cases() as $role) {
        $response = $this->actingAs(staff($role))->get($path);

        in_array($role, $allowed, true)
            ? $response->assertOk()
            : $response->assertForbidden();
    }
})->with([
    'Home' => [fn () => '/', UserRole::cases()],
    'Sign-in security' => [fn () => '/account/sign-in-security', UserRole::cases()],
    'People & Households' => [fn () => '/people', [UserRole::Admin, UserRole::Development, UserRole::Finance]],
    'a profile' => [fn () => '/people/'.Constituent::factory()->create()->id, [UserRole::Admin, UserRole::Development, UserRole::Finance]],
    'Data Health' => [fn () => '/data-health', [UserRole::Admin, UserRole::Development, UserRole::Finance]],
    'a data health check' => [fn () => '/data-health?check=no-way-to-reach', [UserRole::Admin, UserRole::Development, UserRole::Finance]],
    'Duplicates' => [fn () => '/data-health/duplicates', [UserRole::Admin, UserRole::Development, UserRole::Finance]],
    'Gifts' => [fn () => '/gifts', [UserRole::Admin, UserRole::Development, UserRole::Finance]],
    'a gift' => [fn () => '/gifts/'.recordGift(Constituent::factory()->create(), 12_500)->id, [UserRole::Admin, UserRole::Development, UserRole::Finance]],
    'Batches' => [fn () => '/gift-batches', [UserRole::Admin, UserRole::Development, UserRole::Finance]],
    'a batch' => [fn () => '/gift-batches/'.GiftBatch::factory()->create()->id, [UserRole::Admin, UserRole::Development, UserRole::Finance]],
    'Receipts' => [fn () => '/receipts', [UserRole::Admin, UserRole::Development, UserRole::Finance]],
    'a receipt\'s PDF' => [fn () => '/receipts/'.acknowledge(recordGift(Constituent::factory()->create(), 12_500))->id.'/pdf', [UserRole::Admin, UserRole::Development, UserRole::Finance]],
    'a deposit summary' => [fn () => '/gift-batches/'.GiftBatch::factory()->create()->id.'/deposit-summary', [UserRole::Admin, UserRole::Development, UserRole::Finance]],
    'Campaigns' => [fn () => '/campaigns/all', UserRole::cases()],
    'Funds' => [fn () => '/campaigns/funds', UserRole::cases()],
    'Views & Reports' => [fn () => '/reports', UserRole::cases()],
    'a pinned view' => [fn () => '/reports/lybunt', UserRole::cases()],
    'the first-time donors view' => [fn () => '/reports/first-time-donors', UserRole::cases()],
    'the expiring cards view' => [fn () => '/reports/expiring-cards', UserRole::cases()],
    'AI Connections' => [fn () => '/ai', UserRole::cases()],
    'Settings' => [fn () => '/settings', [UserRole::Admin]],
    'Team & Access' => [fn () => '/settings/team', [UserRole::Admin]],
    'Imports' => [fn () => '/settings/imports', [UserRole::Admin]],
    'an import' => [fn () => '/settings/imports/'.ImportRun::factory()->create()->id, [UserRole::Admin]],
    'a migration' => [fn () => '/settings/imports/migrations/'.ImportMigration::factory()->create()->id, [UserRole::Admin]],
    'Extensions' => [fn () => '/settings/extensions', [UserRole::Admin]],
]);

it('refuses a run\'s packet to a viewer', function () {
    $run = ReceiptRun::factory()->create();

    $this->actingAs(staff(UserRole::Viewer))->get("/receipt-runs/{$run->id}/packet")->assertForbidden();
});

it('lists in the sidebar only where a role may go', function (UserRole $role, array $destinations) {
    $page = $this->actingAs(staff($role))->get('/')->assertOk()->getContent();

    preg_match_all('~class="fi-sidebar-item-label"\s*>\s*([^<]+?)\s*<~', (string) $page, $labels);

    expect(array_map(html_entity_decode(...), $labels[1]))->toBe($destinations);
})->with([
    'admin' => [UserRole::Admin, ['Home', 'People & Households', 'Gifts', 'Campaigns & Funds', 'Views & Reports', 'AI Connections', 'Settings']],
    'development staff' => [UserRole::Development, ['Home', 'People & Households', 'Gifts', 'Campaigns & Funds', 'Views & Reports', 'AI Connections']],
    'finance' => [UserRole::Finance, ['Home', 'People & Households', 'Gifts', 'Campaigns & Funds', 'Views & Reports', 'AI Connections']],
    'viewer' => [UserRole::Viewer, ['Home', 'Campaigns & Funds', 'Views & Reports', 'AI Connections']],
]);

/*
 * Finance reads people and households, and changes nothing about them.
 */

it('shows finance a profile without the means to change it', function () {
    [$ada, $william] = couple();
    $task = Interaction::factory()->task()->create(['constituent_id' => $ada->id]);
    $affiliation = Affiliation::factory()->create(['constituent_id' => $ada->id]);
    $connection = ConstituentConnection::factory()->create(['from_constituent_id' => $ada->id]);

    $page = Livewire::actingAs(staff(UserRole::Finance))->test(ViewConstituent::class, ['record' => $ada->id]);

    $page->assertOk()->assertSee($ada->display_name)->assertDontSee('Add to timeline');

    foreach (['edit', 'addHouseholdMember', 'merge', 'archive', 'addAddress', 'addAffiliation', 'addConnection'] as $action) {
        $page->assertActionHidden($action);
    }

    $page->assertActionHidden('changeHouseholdRole', ['member' => $william->id])
        ->assertActionHidden('removeHouseholdMember', ['member' => $william->id])
        ->assertActionHidden('editAffiliation', ['affiliation' => $affiliation->id])
        ->assertActionHidden('removeAffiliation', ['affiliation' => $affiliation->id])
        ->assertActionHidden('editConnection', ['connection' => $connection->id])
        ->assertActionHidden('removeConnection', ['connection' => $connection->id])
        ->assertActionHidden('completeTask', ['task' => $task->id])
        ->assertActionHidden('reopenTask', ['task' => $task->id])
        ->assertActionVisible('annualStatement');
});

it('refuses finance an Undo of a completed task that is asked for directly', function () {
    $ada = Constituent::factory()->create();
    $task = Interaction::factory()->task()->create(['constituent_id' => $ada->id, 'completed_at' => '2026-12-12 10:00:00']);

    Livewire::actingAs(staff(UserRole::Finance))->test(ViewConstituent::class, ['record' => $ada->id])
        ->dispatch('undo-complete-task', task: $task->id)
        ->assertActionNotMounted();

    expect($task->refresh()->completed_at)->not->toBeNull();
});

it('refuses finance a change to a person that is asked for directly', function () {
    [$ada, $william] = couple();
    $page = Livewire::actingAs(staff(UserRole::Finance))->test(ViewConstituent::class, ['record' => $ada->id]);

    $page->call('mountAction', 'removeHouseholdMember', ['member' => $william->id])->assertActionNotMounted();
    $page->call('mountAction', 'archive')->assertActionNotMounted();
    $page->set('note.body', 'Called about the gala.')->call('logInteraction')->assertForbidden();

    expect($william->refresh()->household_id)->toBe($ada->household_id)
        ->and($ada->refresh()->isArchived())->toBeFalse();
    $this->assertDatabaseCount('interactions', 0);
});

it('shows finance the possible duplicates without the means to merge them or set them aside', function () {
    $first = personOnFile('Ada', 'Lovelace', email: 'ada@example.org');
    $second = personOnFile('Ada', 'Lovelace', email: 'ada@example.org');
    buildMatchKeys();
    $pair = ['first' => $first->id, 'second' => $second->id];

    $page = Livewire::actingAs(staff(UserRole::Finance))->test(Duplicates::class)
        ->assertSee('Same name and email address')
        ->assertActionHidden('merge', $pair)
        ->assertActionHidden('dismiss', $pair);

    $page->call('mountAction', 'merge', $pair)->assertActionNotMounted();
    $page->call('mountAction', 'dismiss', $pair)->assertActionNotMounted();

    Livewire::actingAs(staff(UserRole::Development))->test(Duplicates::class)
        ->assertActionVisible('merge', $pair)
        ->assertActionVisible('dismiss', $pair);

    $this->assertDatabaseCount('duplicate_dismissals', 0);
    $this->assertDatabaseCount('constituents', 2);
});

it('lets finance add the donor of a gift it is entering, with a name and an email address', function () {
    $page = Livewire::actingAs(staff(UserRole::Finance))
        ->test(EnterGiftBatch::class, ['record' => GiftBatch::factory()->create()->getRouteKey()])
        ->call('startNewDonor')
        ->set('newDonor.first_name', 'Grace')
        ->set('newDonor.last_name', 'Hopper')
        ->set('newDonor.email', 'grace@navy.example')
        ->call('createDonor')
        ->assertHasNoErrors();

    $grace = Constituent::query()->where('last_name', 'Hopper')->sole();

    expect($grace->primaryEmail?->email)->toBe('grace@navy.example');
    $page->assertSet('entry.donor_id', $grace->id);
});

it('offers development staff every change to a person', function () {
    [$ada] = couple();

    $page = Livewire::actingAs(staff(UserRole::Development))->test(ViewConstituent::class, ['record' => $ada->id]);

    $page->assertSee('Add to timeline');

    foreach (['edit', 'addHouseholdMember', 'merge', 'archive', 'addAddress', 'addAffiliation', 'addConnection', 'annualStatement'] as $action) {
        $page->assertActionVisible($action);
    }
});

it('offers a new constituent only to those who keep people', function (UserRole $role, bool $offered) {
    $page = Livewire::actingAs(staff($role))->test(ListConstituents::class);

    $offered ? $page->assertActionVisible('create') : $page->assertActionHidden('create');
})->with([
    'admin' => [UserRole::Admin, true],
    'development staff' => [UserRole::Development, true],
    'finance' => [UserRole::Finance, false],
]);

/*
 * A viewer reads campaigns, funds, and reports.
 */

it('shows campaigns and funds to a role without the means to change them', function (UserRole $role) {
    $campaign = Campaign::factory()->create();
    $fund = Fund::factory()->create();
    $user = staff($role);

    Livewire::actingAs($user)->test(ManageCampaigns::class)
        ->assertCanSeeTableRecords([$campaign])
        ->assertActionHidden('create')
        ->assertTableActionHidden('edit', $campaign)
        ->assertTableActionHidden('archive', $campaign);

    Livewire::actingAs($user)->test(ManageFunds::class)
        ->assertCanSeeTableRecords([$fund])
        ->assertActionHidden('create')
        ->assertTableActionHidden('edit', $fund)
        ->assertTableActionHidden('archive', $fund)
        ->call('mountTableAction', 'archive', (string) $fund->id)
        ->assertActionNotMounted();

    expect($fund->refresh()->isArchived())->toBeFalse();
})->with([
    'finance' => [UserRole::Finance],
    'viewer' => [UserRole::Viewer],
]);

/*
 * A page's own method is called as its buttons are: a browser can name any
 * public method of a page it has open, whatever the page offers.
 */

it('refuses to save a campaign or fund for a role that may only read them', function (UserRole $role) {
    $campaign = Campaign::factory()->create(['name' => 'Spring Appeal']);
    $fund = Fund::factory()->create(['name' => 'General Fund']);
    $user = staff($role);

    Livewire::actingAs($user)->test(ManageFunds::class)
        ->call('save', ['name' => 'Renamed', 'restriction' => 'unrestricted'], $fund->id)
        ->assertForbidden();

    Livewire::actingAs($user)->test(ManageFunds::class)
        ->call('save', ['name' => 'A fund of my own', 'restriction' => 'unrestricted'])
        ->assertForbidden();

    Livewire::actingAs($user)->test(ManageCampaigns::class)
        ->call('save', ['name' => 'Renamed'], $campaign->id)
        ->assertForbidden();

    Livewire::actingAs($user)->test(ManageCampaigns::class)
        ->call('save', ['name' => 'A campaign of my own'])
        ->assertForbidden();

    expect($fund->refresh()->name)->toBe('General Fund')
        ->and($campaign->refresh()->name)->toBe('Spring Appeal')
        ->and(Fund::query()->where('name', 'A fund of my own')->exists())->toBeFalse()
        ->and(Campaign::query()->where('name', 'A campaign of my own')->exists())->toBeFalse();
})->with([
    'finance' => [UserRole::Finance],
    'viewer' => [UserRole::Viewer],
]);

it('lets development staff change campaigns and funds', function () {
    $fund = Fund::factory()->create();

    Livewire::actingAs(staff(UserRole::Development))->test(ManageFunds::class)
        ->assertActionVisible('create')
        ->assertTableActionVisible('edit', $fund)
        ->callTableAction('archive', $fund);

    expect($fund->refresh()->isArchived())->toBeTrue();
});

it('lets a viewer read and export a view without a way into its records', function () {
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $gift = recordGift($ada, 12_500, giftDate: '2026-11-03');
    $viewer = staff(UserRole::Viewer);

    Livewire::actingAs($viewer)->test(ActiveDonors::class)
        ->assertCanSeeTableRecords([$ada])
        ->assertDontSee("/people/{$ada->id}")
        ->assertActionVisible('export')
        ->assertExports('all-active-donors-2026-12-12.csv');

    Livewire::actingAs($viewer)->test(UnacknowledgedGifts::class)
        ->assertCanSeeTableRecords([$gift])
        ->assertDontSee("/gifts/{$gift->id}");

    Livewire::actingAs(staff(UserRole::Finance))->test(ActiveDonors::class)->assertSee("/people/{$ada->id}");
});

it('shows a viewer Home without a way into its records or its work', function () {
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $gift = recordGift($ada, 12_500, giftDate: '2026-11-03');
    $task = Interaction::factory()->task()->create(['constituent_id' => $ada->id, 'due_on' => '2026-12-10']);

    $page = Livewire::actingAs(staff(UserRole::Viewer))->test(Home::class);

    Livewire::actingAs(staff(UserRole::Viewer))->withoutLazyLoading()->test(HomeFigures::class)
        ->assertSee('Waiting to be thanked')
        ->assertDontSee('Review the queue')
        ->assertDontSee('/gifts');

    $page->assertOk()
        ->assertSee('Ada Lovelace')
        ->assertDontSee("/people/{$ada->id}")
        ->assertDontSee("/gifts/{$gift->id}")
        ->assertDontSee('All gifts')
        ->assertDontSee('Open profile')
        ->assertActionHidden('completeTask', ['task' => $task->id])
        ->assertActionHidden('logOutreach', ['constituent' => $ada->id]);

    $page->call('mountAction', 'completeTask', ['task' => $task->id])->assertActionNotMounted();

    expect($task->refresh()->completed_at)->toBeNull();

    $done = Interaction::factory()->task()->create(['constituent_id' => $ada->id, 'completed_at' => '2026-12-12 10:00:00']);

    $page->assertActionHidden('reopenTask', ['task' => $done->id])
        ->dispatch('undo-complete-task', task: $done->id)
        ->assertActionNotMounted();

    expect($done->refresh()->completed_at)->not->toBeNull();
});

it('shows finance the stewardship queue to read, and development staff to work', function () {
    $ada = Constituent::factory()->create();
    recordGift($ada, 12_500, giftDate: '2026-11-03');
    $task = Interaction::factory()->task()->create(['constituent_id' => $ada->id, 'due_on' => '2026-12-10']);

    Livewire::actingAs(staff(UserRole::Finance))->test(Home::class)
        ->assertSee("/people/{$ada->id}")
        ->assertActionHidden('completeTask', ['task' => $task->id]);

    Livewire::actingAs(staff(UserRole::Finance))->withoutLazyLoading()->test(HomeFigures::class)
        ->assertSee('Review the queue')
        ->assertSee('/gifts');

    Livewire::actingAs(staff(UserRole::Development))->test(Home::class)
        ->assertActionVisible('completeTask', ['task' => $task->id])
        ->assertActionVisible('reopenTask', ['task' => $task->id])
        ->assertActionVisible('logOutreach', ['constituent' => $ada->id]);
});

it('offers Quick Gift only to those who record gifts', function (UserRole $role, bool $offered) {
    $component = Livewire::actingAs(staff($role))->test(QuickGift::class);

    $offered
        ? $component->assertSee('Quick Gift')->assertActionVisible('quickGift')
        : $component->assertDontSee('Quick Gift')->assertActionHidden('quickGift');
})->with([
    'admin' => [UserRole::Admin, true],
    'development staff' => [UserRole::Development, true],
    'finance' => [UserRole::Finance, true],
    'viewer' => [UserRole::Viewer, false],
]);

it('refuses a gift from Quick Gift to a viewer', function () {
    Livewire::actingAs(staff(UserRole::Viewer))->test(QuickGift::class)
        ->call('mountAction', 'quickGift')
        ->assertActionNotMounted();

    expect(Gift::query()->count())->toBe(0);
});

it('finds people, households, and gifts only for those who may open them', function (UserRole $role, array $categories) {
    [$ada] = couple();
    $ada->household->update(['name' => 'The Lovelace Household']);
    Constituent::factory()->organization()->create(['organization_name' => 'Lovelace Foundation']);
    Campaign::factory()->create(['name' => 'Lovelace Memorial Appeal']);

    $results = Livewire::actingAs(staff($role))->test(GlobalSearch::class)->set('search', 'Lovelace')->instance()->getResults();

    expect($results?->getCategories()->keys()->all() ?? [])->toEqualCanonicalizing($categories);
})->with([
    'finance' => [UserRole::Finance, ['People & Households', 'campaigns', 'Households']],
    'viewer' => [UserRole::Viewer, ['campaigns']],
]);

it('tells staff who cannot open Settings to ask an admin for what receipts need', function (UserRole $role, string $seen, string $unseen) {
    $this->actingAs(staff($role));

    $this->view('filament.app.receipts.readiness')->assertSee($seen)->assertDontSee($unseen);
})->with([
    'admin' => [UserRole::Admin, 'Open Settings', 'Ask an admin'],
    'finance' => [UserRole::Finance, 'Ask an admin to add both in Settings', 'Open Settings'],
]);

it('lets only an admin set AI connections for the organization, or disconnect everyone', function (UserRole $role, bool $allowed) {
    $page = Livewire::actingAs(staff($role))->test(AiConnections::class, ['tab' => 'safety']);

    if ($allowed) {
        $page->assertActionVisible('switches')
            ->assertActionVisible('revokeEveryone')
            ->assertSeeHtml("mountAction('switches')")
            ->assertSeeHtml("mountAction('revokeEveryone')");

        return;
    }

    $page->assertActionHidden('switches')
        ->assertActionHidden('revokeEveryone')
        ->assertDontSeeHtml("mountAction('switches')")
        ->assertDontSeeHtml("mountAction('revokeEveryone')")
        ->call('mountAction', 'switches')
        ->assertActionNotMounted()
        ->call('mountAction', 'revokeEveryone')
        ->assertActionNotMounted();
})->with([
    'admin' => [UserRole::Admin, true],
    'development staff' => [UserRole::Development, false],
    'finance' => [UserRole::Finance, false],
    'viewer' => [UserRole::Viewer, false],
]);

it('lets only an admin turn the assistant on, limit it, or test its connection', function (UserRole $role, bool $allowed) {
    scriptAssistant();
    $page = Livewire::actingAs(staff($role))->test(AiConnections::class, ['tab' => 'assistant']);

    if ($allowed) {
        $page->assertActionVisible('assistant')->assertActionVisible('testAssistant');

        return;
    }

    $page->assertActionHidden('assistant')
        ->assertActionHidden('testAssistant')
        ->call('mountAction', 'assistant')
        ->assertActionNotMounted()
        ->call('mountAction', 'testAssistant')
        ->assertActionNotMounted();
})->with([
    'admin' => [UserRole::Admin, true],
    'development staff' => [UserRole::Development, false],
    'finance' => [UserRole::Finance, false],
    'viewer' => [UserRole::Viewer, false],
]);
