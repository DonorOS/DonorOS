<?php

declare(strict_types=1);

use App\Models\User;
use Filament\Auth\Pages\Login;
use Livewire\Livewire;

it('redirects guests to the sign-in page', function () {
    $this->get('/')->assertRedirect('/login');
});

it('renders the sign-in page', function () {
    $this->get('/login')
        ->assertOk()
        ->assertSee('DonorOS');
});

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

it('renders each sidebar destination', function (string $path, string $title) {
    $this->actingAs(User::factory()->create())
        ->get($path)
        ->assertOk()
        ->assertSee($title)
        ->assertSee('Coming soon');
})->with([
    'Home' => ['/', 'Home'],
    'People & Households' => ['/people', 'People & Households'],
    'Gifts' => ['/gifts', 'Gifts'],
    'Campaigns & Funds' => ['/campaigns', 'Campaigns & Funds'],
    'Views & Reports' => ['/reports', 'Views & Reports'],
    'Settings' => ['/settings', 'Settings'],
]);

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
