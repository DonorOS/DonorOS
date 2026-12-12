<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

it('creates an admin who can sign in', function () {
    User::factory()->deactivated()->create();

    $this->artisan('donoros:admin')
        ->expectsQuestion('Name', 'Grace Hopper')
        ->expectsQuestion('Email', 'Grace@Example.org')
        ->expectsQuestion('Password', 'correct horse battery')
        ->expectsOutputToContain('Grace Hopper can now sign in as an admin with grace@example.org.')
        ->assertSuccessful();

    $admin = User::query()->where('email', 'grace@example.org')->sole();

    expect($admin->role)->toBe(UserRole::Admin)
        ->and($admin->isActive())->toBeTrue()
        ->and(Hash::check('correct horse battery', $admin->password))->toBeTrue();
});

it('takes the name and the email as options, and always asks for the password', function () {
    $this->artisan('donoros:admin', ['--name' => 'Grace Hopper', '--email' => 'grace@example.org'])
        ->expectsQuestion('Password', 'correct horse battery')
        ->assertSuccessful();

    expect(User::query()->sole()->only(['name', 'email']))->toBe(['name' => 'Grace Hopper', 'email' => 'grace@example.org']);
});

it('refuses an address that already has an account, and changes nothing', function () {
    $viewer = User::factory()->viewer()->create(['email' => 'grace@example.org']);

    $this->artisan('donoros:admin', ['--name' => 'Grace Hopper', '--email' => 'grace@example.org'])
        ->expectsQuestion('Password', 'correct horse battery')
        ->expectsOutputToContain('grace@example.org already has an account.')
        ->assertFailed();

    expect(User::query()->count())->toBe(1)
        ->and($viewer->refresh()->role)->toBe(UserRole::Viewer);
});
