<?php

declare(strict_types=1);

use App\Enums\Ability;
use App\Enums\DemoAccount;
use App\Enums\UserRole;
use App\Filament\Auth\Login;
use App\Livewire\DemoSignIn;
use App\Models\User;
use Livewire\Livewire;
use Tests\Fixtures\Demo\BootsInDemoMode;

uses(BootsInDemoMode::class);

/*
 * The sign-in page of a public demo: a visitor chooses a role and is
 * signed in as its account, with no password.
 */

/**
 * The four demo accounts, as the demo nonprofit's seeder makes them.
 */
function demoTeam(): void
{
    foreach (DemoAccount::cases() as $account) {
        User::factory()->role($account->role())->create(['name' => $account->displayName(), 'email' => $account->email()]);
    }
}

it('offers the four roles on the sign-in page, each with a line on what it can do', function () {
    demoTeam();

    $this->get('/login')
        ->assertOk()
        ->assertSeeInOrder([
            'Choose a role to explore',
            'This is a working copy of DonorOS with the records of a made-up nonprofit.', 'There is no password.',
            'Admin', 'Sees and changes everything, including settings, the team, imports, and extensions.',
            'Development staff', 'Keeps people and households, gifts, receipts, campaigns, and funds. Does not see settings.',
            'Finance or bookkeeper', 'Keys a batch of checks, posts it, and issues receipts. Reads people, campaigns, and funds without changing them.',
            'Viewer', 'Reads Home, campaigns, funds, and reports, and changes nothing. Made for a board member.',
            'The sample data is put back every 6 hours, nothing is emailed, and no card is charged.',
            'Sign in with an email address',
            'Email address', 'Password',
            'Back to donoros.org',
        ])
        ->assertDontSeeHtml('autofocus');
});

it('says of each role only what the role allows', function (DemoAccount $account, array $can, array $cannot) {
    foreach ($can as $ability) {
        expect($account->role()->allows($ability))->toBeTrue();
    }

    foreach ($cannot as $ability) {
        expect($account->role()->allows($ability))->toBeFalse();
    }
})->with([
    'admin' => [DemoAccount::Admin, Ability::cases(), []],
    'development' => [
        DemoAccount::Development,
        [Ability::ManageConstituents, Ability::ManageGifts, Ability::ManageCampaignsAndFunds, Ability::ViewReports],
        [Ability::ManageSettings],
    ],
    'finance' => [
        DemoAccount::Finance,
        [Ability::ManageGifts, Ability::ViewConstituents, Ability::ViewCampaignsAndFunds],
        [Ability::ManageConstituents, Ability::ManageCampaignsAndFunds],
    ],
    'viewer' => [
        DemoAccount::Viewer,
        [Ability::ViewCampaignsAndFunds, Ability::ViewReports],
        [Ability::ViewConstituents, Ability::ManageGifts, Ability::ManageCampaignsAndFunds],
    ],
]);

it('still signs in someone with an email address and a password', function () {
    $user = User::factory()->finance()->create(['password' => 'correct horse battery']);

    Livewire::test(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'correct horse battery'])
        ->call('authenticate')
        ->assertHasNoFormErrors();

    $this->assertAuthenticatedAs($user);
});

it('signs a visitor in as the account they chose', function (DemoAccount $account, UserRole $role) {
    demoTeam();

    Livewire::test(DemoSignIn::class)
        ->call('signIn', $account->value)
        ->assertRedirect('/');

    $this->assertAuthenticatedAs(User::query()->where('email', $account->email())->sole());

    expect(auth()->user())
        ->role->toBe($role)
        ->last_login_at->not->toBeNull();
})->with([
    'admin' => [DemoAccount::Admin, UserRole::Admin],
    'development' => [DemoAccount::Development, UserRole::Development],
    'finance' => [DemoAccount::Finance, UserRole::Finance],
    'viewer' => [DemoAccount::Viewer, UserRole::Viewer],
]);

it('signs no one in as an account that is not one of the four', function () {
    demoTeam();
    $invited = User::factory()->create(['email' => 'grace@example.org']);

    Livewire::test(DemoSignIn::class)
        ->call('signIn', $invited->email)
        ->assertNoRedirect();

    $this->assertGuest();
});

it('says the demo is being reset when the account is not there, and signs no one in', function () {
    Livewire::test(DemoSignIn::class)
        ->call('signIn', DemoAccount::Admin->value)
        ->assertNoRedirect()
        ->assertNotified('The demo is being reset');

    $this->assertGuest();
});

it('signs no one in as a demo account that was deactivated before demo mode was on', function () {
    User::factory()->deactivated()->create(['email' => DemoAccount::Admin->email()]);

    Livewire::test(DemoSignIn::class)
        ->call('signIn', DemoAccount::Admin->value)
        ->assertNoRedirect();

    $this->assertGuest();
});

it('slows a visitor who keeps asking', function () {
    $page = Livewire::test(DemoSignIn::class);

    foreach (range(1, 10) as $attempt) {
        $page->call('signIn', DemoAccount::Admin->value);
    }

    demoTeam();

    $page->call('signIn', DemoAccount::Admin->value)
        ->assertNoRedirect()
        ->assertNotified('Too many attempts');

    $this->assertGuest();
});
