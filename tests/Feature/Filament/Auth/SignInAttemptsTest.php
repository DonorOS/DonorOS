<?php

declare(strict_types=1);

use App\Filament\Auth\Login;
use App\Filament\Auth\ResetPassword;
use App\Models\User;
use App\Services\Auth\SignInAttempts;
use Illuminate\Support\Facades\Password;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * What may be tried against one email address. The page's own limit counts
 * a visitor's address, so guesses spread over many addresses pass it. This
 * one counts the account.
 */

/**
 * Try to sign in. Each attempt comes more than a minute after the last, so
 * that the limit on one visitor's address never applies.
 */
function attemptSignIn(string $email, string $password): Testable
{
    test()->travel(61)->seconds();

    return Livewire::test(Login::class)
        ->fillForm(['email' => $email, 'password' => $password])
        ->call('authenticate');
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    config(['auth.timebox_duration' => 0]);
});

it('takes ten guesses at one address, and then not even the right password', function () {
    $user = User::factory()->create(['email' => 'ada@riverbend.example']);

    foreach (range(1, SignInAttempts::MOST) as $attempt) {
        attemptSignIn('ada@riverbend.example', "guess number {$attempt}")->assertHasFormErrors(['email']);
    }

    attemptSignIn('Ada@Riverbend.example ', 'password')
        ->assertHasNoFormErrors()
        ->assertNotified();

    $this->assertGuest();

    $this->travel(SignInAttempts::WINDOW_MINUTES)->minutes();
    attemptSignIn('ada@riverbend.example', 'password')->assertHasNoFormErrors();

    $this->assertAuthenticatedAs($user);
});

it('answers the same for an address with no account', function () {
    foreach (range(1, SignInAttempts::MOST) as $attempt) {
        attemptSignIn('nobody@riverbend.example', "guess number {$attempt}")->assertHasFormErrors(['email']);
    }

    attemptSignIn('nobody@riverbend.example', 'another guess')
        ->assertHasNoFormErrors()
        ->assertNotified();
});

it('starts the count again once the person signs in', function () {
    $user = User::factory()->create(['email' => 'ada@riverbend.example']);

    foreach (range(1, SignInAttempts::MOST - 1) as $attempt) {
        attemptSignIn('ada@riverbend.example', "guess number {$attempt}");
    }

    attemptSignIn('ada@riverbend.example', 'password');
    $this->assertAuthenticatedAs($user);

    expect(app(SignInAttempts::class)->tooMany('ada@riverbend.example'))->toBeFalse();

    auth()->logout();
    attemptSignIn('ada@riverbend.example', 'a wrong one')->assertHasFormErrors(['email']);
    attemptSignIn('ada@riverbend.example', 'password');

    $this->assertAuthenticatedAs($user);
});

it('lets a person back in once they choose a new password from a reset link', function () {
    $user = User::factory()->create(['email' => 'ada@riverbend.example']);

    foreach (range(1, SignInAttempts::MOST) as $attempt) {
        attemptSignIn('ada@riverbend.example', "guess number {$attempt}");
    }

    $this->travel(61)->seconds();
    Livewire::test(ResetPassword::class, ['email' => $user->email, 'token' => Password::broker()->createToken($user)])
        ->fillForm(['password' => 'a brand new password', 'passwordConfirmation' => 'a brand new password'])
        ->call('resetPassword')
        ->assertHasNoFormErrors();

    attemptSignIn('ada@riverbend.example', 'a brand new password')->assertHasNoFormErrors();

    $this->assertAuthenticatedAs($user);
});
