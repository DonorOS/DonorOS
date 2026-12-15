<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Filament\Pages\Extensions;
use App\Filament\Pages\Home;
use App\Filament\Resources\Constituents\Pages\ViewConstituent;
use App\Models\Constituent;
use App\Models\User;
use App\Services\Extensions\ExtensionRegistry;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationItem;
use Livewire\Livewire;
use Tests\Fixtures\Extensions\SampleExtension;

/*
 * What an enabled extension adds to the Home page and to a constituent's
 * profile, through the hooks the core offers.
 */

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    organizationReadyForReceipts();

    app(ExtensionRegistry::class)->register(new SampleExtension);
    config(['donoros.extensions.enabled' => ['sample']]);
});

it('shows an extension\'s widget on Home to those the widget allows', function (UserRole $role, bool $shown) {
    $this->actingAs(User::factory()->role($role)->create());

    $home = Livewire::test(Home::class)->assertOk();

    $shown
        ? $home->assertSee('Seats sold this week: 42')
        : $home->assertDontSee('Seats sold this week');
})->with([
    'admin' => [UserRole::Admin, true],
    'finance' => [UserRole::Finance, true],
    'viewer' => [UserRole::Viewer, false],
]);

it('lists an extension\'s destination under Extensions, below the core\'s and above any other group', function () {
    // As a plugin adds them, with the group of its own first.
    Filament::getPanel('app')->navigationItems([
        NavigationItem::make('Box office')->group('Events')->url('/box-office'),
        NavigationItem::make('Seating chart')->group(Extensions::NAVIGATION_GROUP)->url('/seating-chart'),
    ]);

    $this->actingAs(User::factory()->create())
        ->get('/')
        ->assertOk()
        ->assertSeeInOrder(['AI Connections', 'Settings', 'Extensions', 'Seating chart', 'Events', 'Box office']);
});

it('leaves Home as it was while the extension is disabled', function () {
    config(['donoros.extensions.enabled' => []]);
    $this->actingAs(User::factory()->create());

    Livewire::test(Home::class)->assertOk()->assertDontSee('Seats sold this week');
});

it('adds an extension\'s sections to a profile for those each section allows', function () {
    $person = Constituent::factory()->create();

    $this->actingAs(User::factory()->create());

    Livewire::test(ViewConstituent::class, ['record' => $person->id])
        ->assertOk()
        ->assertSeeInOrder(['Receipts and statements', 'Attendance', "Sample section for constituent {$person->id}", 'Pastoral notes'])
        ->assertSeeHtml('data-extension-section="sample-attendance"')
        ->assertSeeHtml('data-extension-section="sample-notes"');

    $this->actingAs(User::factory()->finance()->create());

    Livewire::test(ViewConstituent::class, ['record' => $person->id])
        ->assertOk()
        ->assertSee('Attendance')
        ->assertDontSee('Pastoral notes')
        ->assertDontSeeHtml('data-extension-section="sample-notes"');
});

it('adds an extension\'s action to a profile, and runs it for the constituent on show', function () {
    $person = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $this->actingAs(User::factory()->create());

    Livewire::test(ViewConstituent::class, ['record' => $person->id])
        ->assertActionVisible('ext_sample_check_in')
        ->callAction('ext_sample_check_in')
        ->assertNotified('Checked in Ada Lovelace');
});

it('refuses an extension\'s action to a role the action does not allow', function () {
    $person = Constituent::factory()->create();
    $this->actingAs(User::factory()->finance()->create());

    Livewire::test(ViewConstituent::class, ['record' => $person->id])
        ->assertActionHidden('ext_sample_check_in')
        ->call('mountAction', 'ext_sample_check_in')
        ->assertActionNotMounted()
        ->assertNotNotified();
});

it('leaves a profile as it was while the extension is disabled', function () {
    config(['donoros.extensions.enabled' => []]);
    $person = Constituent::factory()->create();
    $this->actingAs(User::factory()->create());

    Livewire::test(ViewConstituent::class, ['record' => $person->id])
        ->assertOk()
        ->assertDontSee('Attendance')
        ->assertDontSeeHtml('data-extension-section')
        ->assertActionDoesNotExist('ext_sample_check_in');
});
