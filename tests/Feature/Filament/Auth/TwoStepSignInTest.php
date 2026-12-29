<?php

declare(strict_types=1);

use App\Filament\Auth\Login;
use App\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\Email\Notifications\VerifyEmailAuthentication;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Two-step sign-in: after the password, a code from the person's
 * authenticator app or from an email. Nobody is signed in until the second
 * step has been passed.
 */

function enterPassword(User $user): Testable
{
    return Livewire::test(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate');
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    config(['auth.timebox_duration' => 0]);
});

it('signs in a person with no second step on their password alone', function () {
    $user = User::factory()->create();

    enterPassword($user)->assertHasNoFormErrors();

    $this->assertAuthenticatedAs($user);
});

it('asks for the code from an authenticator app, and signs in with it', function () {
    $user = User::factory()->withAuthenticatorApp()->create();

    $page = enterPassword($user)->assertHasNoFormErrors();
    $this->assertGuest();

    $page->set('data.multiFactor.app.code', '000000')->call('authenticate')->assertHasErrors();
    $this->assertGuest();

    $page->set('data.multiFactor.app.code', AppAuthentication::make()->getCurrentCode($user))->call('authenticate')->assertHasNoErrors();
    $this->assertAuthenticatedAs($user);
});

it('takes a recovery code in place of the app, once', function () {
    $user = User::factory()->withAuthenticatorApp()->create();
    $user->saveAppAuthenticationRecoveryCodes([Hash::make('first-code'), Hash::make('second-code')]);

    $signInWith = fn (string $code): Testable => enterPassword($user)
        ->set('data.multiFactor.app.useRecoveryCode', true)
        ->set('data.multiFactor.app.recoveryCode', $code)
        ->call('authenticate');

    $signInWith('first-code')->assertHasNoErrors();
    $this->assertAuthenticatedAs($user);
    expect($user->refresh()->getAppAuthenticationRecoveryCodes())->toHaveCount(1);

    auth()->logout();
    $this->travel(2)->minutes();

    $signInWith('first-code')->assertHasErrors();
    $this->assertGuest();
});

it('emails a code to a person who chose that, and signs in with it', function () {
    config(['mail.default' => 'smtp']);
    Notification::fake();
    $user = User::factory()->withEmailCodes()->create();

    $page = enterPassword($user)->assertHasNoFormErrors();
    $this->assertGuest();

    $code = null;
    Notification::assertSentTo($user, function (VerifyEmailAuthentication $notification) use (&$code): bool {
        $code = $notification->code;

        return true;
    });

    $page->set('data.multiFactor.email_code.code', $code)->call('authenticate')->assertHasNoErrors();
    $this->assertAuthenticatedAs($user);
});

it('asks for no emailed code while the installation cannot send email', function () {
    config(['mail.default' => 'log']);
    Notification::fake();
    $user = User::factory()->withEmailCodes()->create();

    enterPassword($user)->assertHasNoFormErrors();

    $this->assertAuthenticatedAs($user);
    Notification::assertNothingSent();
});
