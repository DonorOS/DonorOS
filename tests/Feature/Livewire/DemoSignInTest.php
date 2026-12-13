<?php

declare(strict_types=1);

use App\Enums\DemoAccount;
use App\Enums\UserRole;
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
            'This is a public demo on sample data. No password is needed.',
            'Admin', 'Everything: settings, team, imports, extensions, and all the work below.',
            'Development staff', 'People and households, gifts, receipts, campaigns, funds, and reports.',
            'Finance or bookkeeper', 'Key a batch of checks, post it, and issue receipts.',
            'Viewer', 'Read-only: the Home page, campaigns, funds, and reports.',
            'Or sign in below with an account you were invited to.',
            'Email address', 'Password',
        ]);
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
