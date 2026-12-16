<?php

declare(strict_types=1);

use App\Enums\ConstituentType;
use App\Enums\GiftEntryType;
use App\Livewire\QuickGift;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\Household;
use App\Models\User;
use Filament\Auth\Pages\Login;
use Livewire\Livewire;

it('redirects guests to the sign-in page', function () {
    User::factory()->create();

    $this->get('/')->assertRedirect('/login');
});

it('renders the sign-in page', function () {
    User::factory()->create();

    $this->get('/login')
        ->assertOk()
        ->assertSee('DonorOS');
});

it('opens in light mode, whatever the device prefers', function () {
    User::factory()->create();

    $this->get('/login')
        ->assertOk()
        ->assertSee('--default-theme-mode: light', false);
});

it('leaves the choice of dark mode to each person', function () {
    $this->actingAs(User::factory()->create())
        ->get('/')
        ->assertOk()
        ->assertSee('--default-theme-mode: light', false)
        ->assertSee('fi-theme-switcher', false);
});

it('serves the logo and icons from the application', function (string $file) {
    User::factory()->create();

    $this->get('/login')
        ->assertOk()
        ->assertSee("/{$file}", false);

    expect(public_path($file))->toBeFile();
})->with([
    'logo on light surfaces' => ['brand/donoros-logo.svg'],
    'logo on dark surfaces' => ['brand/donoros-logo-dark-bg.svg'],
    'favicon' => ['favicon.svg'],
    'favicon for older browsers' => ['favicon.ico'],
    'home screen icon' => ['apple-touch-icon.png'],
]);

it('signs a user in', function () {
    $user = User::factory()->create();

    Livewire::test(Login::class)
        ->fillForm([
            'email' => $user->email,
            'password' => 'password',
        ])
        ->call('authenticate')
        ->assertHasNoFormErrors();

    $this->assertAuthenticatedAs($user);
});

it('rejects a wrong password', function () {
    $user = User::factory()->create();

    Livewire::test(Login::class)
        ->fillForm([
            'email' => $user->email,
            'password' => 'not-the-password',
        ])
        ->call('authenticate')
        ->assertHasFormErrors(['email']);

    $this->assertGuest();
});

it('renders each sidebar destination', function (string $path, string $heading) {
    $this->actingAs(User::factory()->create())
        ->get($path)
        ->assertOk()
        ->assertSee($heading)
        ->assertSeeLivewire(QuickGift::class);
})->with([
    'Home' => ['/', 'Today'],
    'People & Households' => ['/people', 'People & Households'],
    'Gifts' => ['/gifts', 'Gifts'],
    'Campaigns & Funds' => ['/campaigns/all', 'Campaigns'],
    'Views & Reports' => ['/reports', 'Views & Reports'],
    'Settings' => ['/settings', 'Settings'],
]);

it('opens Campaigns & Funds on the campaigns list', function () {
    $this->actingAs(User::factory()->create())
        ->get('/campaigns')
        ->assertRedirect('/campaigns/all');
});

it('keeps every page behind sign-in', function (string $path) {
    User::factory()->create();

    $this->get($path)->assertRedirect('/login');
})->with([
    'People & Households' => ['/people'],
    'a profile' => ['/people/1'],
    'Gifts' => ['/gifts'],
    'a gift' => ['/gifts/1'],
    'Campaigns' => ['/campaigns/all'],
    'Funds' => ['/campaigns/funds'],
    'Views & Reports' => ['/reports'],
    'a pinned view' => ['/reports/lybunt'],
    'Settings' => ['/settings'],
    'Team & Access' => ['/settings/team'],
    'Imports' => ['/settings/imports'],
    'an import' => ['/settings/imports/1'],
    'Giving pages' => ['/campaigns/giving-pages'],
]);

it('renders the workspace against the demo data', function () {
    seedDemoNonprofit();
    $this->actingAs(User::query()->firstOrFail());

    $household = Household::query()->has('members', '=', 2)->orderBy('id')->firstOrFail();
    $member = $household->members()->orderBy('id')->firstOrFail();
    $organization = Constituent::query()->where('type', ConstituentType::Organization)->orderBy('id')->firstOrFail();
    $posted = Gift::query()->standing()->orderBy('id')->firstOrFail();
    $reversal = Gift::query()->where('entry_type', GiftEntryType::Reversal)->orderBy('id')->firstOrFail();

    $this->get('/')->assertOk()->assertSeeInOrder([
        '2026 revenue', '$211,949.25', '70% of the $300,000 goal',
        'Donor retention', '71%',
        'Monthly sustainers', '14', '$435.00 each month',
        'Unacknowledged gifts', '72',
        'Stewardship queue', '13 items',
        'Recent gifts', 'Hard credit',
    ]);
    $this->get('/people')->assertOk()->assertSee('Showing 1 to 25 of 164 results');
    $this->get('/gifts')->assertOk()->assertSee('Showing 1 to 25 of 831 results');
    $this->get('/campaigns/all')->assertOk()->assertSee('Year-End Appeal 2026');
    $this->get('/campaigns/funds')->assertOk()->assertSee('General Fund')->assertSee('2026 raised');
    $this->get('/reports')->assertOk()->assertSeeInOrder([
        '>112<', 'All Active Donors',
        '>24<', 'Major Donors',
        '>27<', 'LYBUNT',
        '>4<', 'Failed &amp; Past-Due Recurring',
        '>72<', 'Unacknowledged Gifts',
        '>4<', 'Open Pledges',
    ], false);
    $this->get('/reports/active-donors')->assertOk()->assertSee('of 112 results');
    $this->get('/reports/major-donors')->assertOk()->assertSee('Showing 1 to 24 of 24 results');
    $this->get('/reports/lybunt')->assertOk()->assertSee('of 27 results');
    $this->get('/reports/recurring-attention')->assertOk()->assertSee('Showing 1 to 4 of 4 results');
    $this->get('/reports/unacknowledged-gifts')->assertOk()->assertSee('of 72 results');
    $this->get('/reports/open-pledges')->assertOk()->assertSee('Showing 1 to 4 of 4 results');
    $this->get('/settings')->assertOk()->assertSee('Cedar Hollow Community Center');
    $this->get("/people/{$member->id}")->assertOk()->assertSee($member->display_name)->assertSee('aria-label="View as"', false);
    $this->get("/people/{$member->id}?scope=household")->assertOk()->assertSee($household->name)->assertSee('Household lifetime giving');
    $this->get("/people/{$organization->id}")->assertOk()->assertSee($organization->display_name)->assertDontSee('aria-label="View as"', false);
    $this->get("/gifts/{$posted->id}")->assertOk()->assertSee('Posted. The amount, date, and funds are locked');
    $this->get("/gifts/{$reversal->id}")->assertOk()->assertSee('A reversal. It cannot be changed.');
});

it('lists the sidebar destinations in order', function () {
    $this->actingAs(User::factory()->create())
        ->get('/')
        ->assertSeeInOrder([
            'fi-sidebar-nav',
            'Home',
            'People & Households',
            'Gifts',
            'Campaigns & Funds',
            'Views & Reports',
            'Settings',
            'fi-main',
        ]);
});
